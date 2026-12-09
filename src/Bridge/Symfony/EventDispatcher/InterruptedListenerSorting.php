<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\EventDispatcher;

use ReflectionProperty;
use Symfony\Component\EventDispatcher\Debug\TraceableEventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Finds the events whose listeners a dispatcher stopped sorting halfway, and so will not sort again.
 *
 * EventDispatcher::getListeners() sorts an event's listeners the first time it is asked for them, and
 * builds each lazy listener - a service the container has not built yet - as it goes. When building one
 * throws, the exception leaves through the dispatch that asked, but the dispatcher keeps what it had sorted
 * so far as the event's list: an empty one on Symfony 8.2, the listeners before the failing one on earlier
 * versions. It never sorts that event again, so every later dispatch of it skips the listeners left out.
 * When the event is kernel.request and RouterListener is one of them, every later request is a 404.
 *
 * In a PHP-FPM process that dispatcher ends with the request. A pooled dispatcher is handed to the next
 * request instead, so it is checked when it is given back, and dropped when an event's sorted list is
 * shorter than the listeners it has - which a complete sort never leaves. The debug dispatcher sorts on
 * every dispatch; the plain one only for getListeners() callers, its own dispatch builds a lazy listener
 * when it calls it and tries again the next time when that throws.
 */
final class InterruptedListenerSorting
{
    private static ?ReflectionProperty $inner = null;

    private static ?ReflectionProperty $sorted = null;

    private static ?ReflectionProperty $listeners = null;

    /**
     * False, and said so in the error log, when the dispatcher has an event whose sorting was interrupted.
     */
    public static function isStable(EventDispatcherInterface $dispatcher): bool
    {
        $events = self::eventsOf($dispatcher);

        if ($events === []) {
            return true;
        }

        error_log(sprintf(
            'A pooled event dispatcher stopped sorting the listeners of %s when one of them failed to be built, '
                . 'and would have left them out of every later dispatch, so it was dropped; the next use gets '
                . 'a new one.',
            implode(', ', $events),
        ));

        return false;
    }

    /**
     * @return list<string> the events whose sorting was interrupted
     */
    public static function eventsOf(EventDispatcherInterface $dispatcher): array
    {
        while ($dispatcher instanceof TraceableEventDispatcher) {
            self::$inner ??= new ReflectionProperty(TraceableEventDispatcher::class, 'dispatcher');
            $inner = self::$inner->getValue($dispatcher);

            if (!$inner instanceof EventDispatcherInterface) {
                return [];
            }

            $dispatcher = $inner;
        }

        if (!$dispatcher instanceof EventDispatcher) {
            return [];
        }

        self::$sorted ??= new ReflectionProperty(EventDispatcher::class, 'sorted');
        $sorted = self::$sorted->getValue($dispatcher);

        if (!is_array($sorted) || $sorted === []) {
            return [];
        }

        self::$listeners ??= new ReflectionProperty(EventDispatcher::class, 'listeners');
        $listeners = self::$listeners->getValue($dispatcher);

        if (!is_array($listeners)) {
            return [];
        }

        $interrupted = [];

        foreach ($sorted as $eventName => $sortedListeners) {
            $byPriority = $listeners[$eventName] ?? [];
            $count = 0;

            foreach (is_array($byPriority) ? $byPriority : [] as $atPriority) {
                $count += is_array($atPriority) ? count($atPriority) : 0;
            }

            if (!is_array($sortedListeners) || count($sortedListeners) >= $count) {
                continue;
            }

            $interrupted[] = (string) $eventName;
        }

        return $interrupted;
    }
}
