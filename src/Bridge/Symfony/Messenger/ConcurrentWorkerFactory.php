<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Messenger;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\EventDispatcher\ScopedEventDispatcher;
use Symfony\Component\Messenger\Cooldown\CooldownStrategyInterface;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnFailureLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMemoryLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\EventDispatcher\ListenerIntrospectionInterface;

/**
 * EXPERIMENTAL. Builds the worker of `messenger:consume --concurrency=N` that handles messages in coroutines.
 *
 * It repeats what ConsumeMessagesCommand::execute() does between reading its options and running the worker, because
 * that method makes both the worker and its strategy itself, and offers no place to pass another strategy in.
 * ConcurrentConsumeMessagesCommandTest fails when the command gains an option or a dependency, which is when to look
 * at it again.
 *
 * One thing is different on purpose: `--fetch-size` is 1 unless given, not the concurrency. What the worker has
 * fetched and not started when it stops stays marked as delivered - the Doctrine transport hands it out again after
 * `redeliver_timeout`, an hour by default - and a fetch size of 40 would leave up to 39 such messages behind.
 */
final readonly class ConcurrentWorkerFactory
{
    /**
     * @param list<string> $receiverNames
     */
    public function __construct(
        private ServicePoolContainer $servicePools,
        private RoutableMessageBus $routableBus,
        private ContainerInterface $receiverLocator,
        private EventDispatcherInterface&ListenerIntrospectionInterface $eventDispatcher,
        private ?LoggerInterface $logger = null,
        private array $receiverNames = [],
        private ?ResetServicesListener $resetServicesListener = null,
        private ?ContainerInterface $rateLimiterLocator = null,
        private ?ContainerInterface $cooldownStrategyLocator = null,
    ) {}

    public function create(InputInterface $input): ConcurrentWorker
    {
        $receivers = $this->receivers($input);
        $busName = self::stringOption($input, 'bus');
        $strategy = new CoroutineMessageExecutionStrategy(
            $busName === null ? $this->routableBus : $this->routableBus->getMessageBus($busName),
            $this->servicePools,
            (int) self::stringOption($input, 'concurrency'),
        );
        /** @var array<string, CooldownStrategyInterface> $cooldownStrategies */
        $cooldownStrategies = self::pick($this->cooldownStrategyLocator, $receivers);
        $eventDispatcher = new ScopedEventDispatcher($this->eventDispatcher);

        foreach ($this->subscribers($input) as $subscriber) {
            $eventDispatcher->addSubscriber($subscriber);
        }

        $worker = new Worker(
            $receivers,
            $this->routableBus,
            $eventDispatcher,
            $this->logger,
            self::pick($this->rateLimiterLocator, $receivers),
            new Clock(),
            $strategy,
            $cooldownStrategies,
        );

        return new ConcurrentWorker($worker, $strategy, $this->workerOptions($input, $busName));
    }

    /**
     * @return array<string, ReceiverInterface>
     */
    private function receivers(InputInterface $input): array
    {
        $receivers = [];

        foreach ($this->receiverNames($input) as $receiverName) {
            if (!$this->receiverLocator->has($receiverName)) {
                $message = sprintf('The receiver "%s" does not exist.', $receiverName);

                if ($this->receiverNames !== []) {
                    $message .= sprintf(' Valid receivers are: %s.', implode(', ', $this->receiverNames));
                }

                throw new RuntimeException($message);
            }

            /** @var ReceiverInterface $receiver */
            $receiver = $this->receiverLocator->get($receiverName);

            // It handles a message as it is sent, so there is nothing to receive.
            if ($receiver instanceof SyncTransport) {
                continue;
            }

            $receivers[$receiverName] = $receiver;
        }

        return $receivers;
    }

    /**
     * @return array<string>
     */
    private function receiverNames(InputInterface $input): array
    {
        if ($input->getOption('all') === true) {
            /** @var list<string> $excluded */
            $excluded = $input->getOption('exclude-receivers');
            $receiverNames = array_diff($this->receiverNames, $excluded);

            if ($receiverNames === [] && $this->receiverNames !== []) {
                throw new RuntimeException(
                    'All transports/receivers have been excluded, please specify at least one to consume from.',
                );
            }
        } else {
            /** @var list<string> $patterns */
            $patterns = $input->getArgument('receivers');
            $receiverNames = [];

            foreach ($patterns as $pattern) {
                $matching = preg_grep(sprintf('{^%s$}', $pattern), $this->receiverNames);
                $receiverNames = [
                    ...$receiverNames,
                    ...($matching === false || $matching === [] ? [$pattern] : array_values($matching)),
                ];
            }

            $receiverNames = array_unique($receiverNames);
        }

        if ($receiverNames === []) {
            throw new RuntimeException('Please pass at least one receiver.');
        }

        return $receiverNames;
    }

    /**
     * @return list<EventSubscriberInterface>
     */
    private function subscribers(InputInterface $input): array
    {
        $subscribers = [];
        $resetInterval = self::resetInterval($input);
        $this->resetServicesListener?->setInterval(max(1, $resetInterval));

        if ($this->resetServicesListener !== null && $resetInterval > 0) {
            $subscribers[] = $this->resetServicesListener;
        }

        $limit = self::positiveNumber($input, 'limit');

        if ($limit !== null) {
            $subscribers[] = new StopWorkerOnMessageLimitListener($limit, $this->logger);
        }

        $failureLimit = (int) self::stringOption($input, 'failure-limit');

        if ($failureLimit !== 0) {
            $subscribers[] = new StopWorkerOnFailureLimitListener($failureLimit, $this->logger);
        }

        $memoryLimit = self::stringOption($input, 'memory-limit');

        if ($memoryLimit !== null && $memoryLimit !== '' && $memoryLimit !== '0') {
            $subscribers[] = new StopWorkerOnMemoryLimitListener(self::bytes($memoryLimit), $this->logger);
        }

        return $subscribers;
    }

    /**
     * @return array<string, mixed>
     */
    private function workerOptions(InputInterface $input, ?string $busName): array
    {
        $options = [
            'sleep' => (int) ((float) self::stringOption($input, 'sleep') * 1_000_000),
            'time_limit' => self::positiveNumber($input, 'time-limit'),
            'stop_when_empty' => $input->getOption('stop-when-empty') === true,
            'fetch_size' => (int) (self::stringOption($input, 'fetch-size') ?? 1),
        ];

        /** @var list<string> $queues */
        $queues = $input->getOption('queues');

        if ($queues !== []) {
            $options['queues'] = $queues;
        }

        if ($busName !== null) {
            $options['bus_name'] = $busName;
        }

        return $options;
    }

    /**
     * What the locator has for the receivers, by the name of the receiver.
     *
     * @param array<string, ReceiverInterface> $receivers
     * @return array<string, mixed>
     */
    private static function pick(?ContainerInterface $locator, array $receivers): array
    {
        $picked = [];

        foreach (array_keys($receivers) as $receiverName) {
            if ($locator?->has($receiverName) !== true) {
                continue;
            }

            $picked[$receiverName] = $locator->get($receiverName);
        }

        return $picked;
    }

    /**
     * After how many messages the services are reset, 0 for never: `--no-reset` says never, and `--no-reset=N` every N.
     */
    private static function resetInterval(InputInterface $input): int
    {
        $option = $input->getOption('no-reset');

        if ($option === false) {
            return 1;
        }

        if ($option === null) {
            return 0;
        }

        $interval = filter_var($option, FILTER_VALIDATE_INT);

        if ($interval === false || $interval < 0) {
            throw new InvalidOptionException(sprintf(
                'Option "no-reset" must be a positive integer, "%s" passed.',
                self::stringOption($input, 'no-reset'),
            ));
        }

        return $interval;
    }

    private static function positiveNumber(InputInterface $input, string $name): ?int
    {
        $option = self::stringOption($input, $name);

        if ($option === null) {
            return null;
        }

        if (!is_numeric($option) || $option <= 0) {
            throw new InvalidOptionException(
                sprintf('Option "%s" must be a positive integer, "%s" passed.', $name, $option),
            );
        }

        return (int) $option;
    }

    /**
     * An option that takes a value, or null where it was not given. Its default can be a number.
     */
    private static function stringOption(InputInterface $input, string $name): ?string
    {
        $option = $input->getOption($name);

        return is_scalar($option) ? (string) $option : null;
    }

    /**
     * Reads a size the way ConsumeMessagesCommand does: "128M", "1.5g", "0x8000000".
     */
    private static function bytes(string $size): int
    {
        $size = mb_strtolower($size);
        $number = mb_ltrim($size, '+');
        $bytes = match (true) {
            str_starts_with($number, '0x') => intval($number, 16),
            str_starts_with($number, '0') => intval($number, 8),
            default => (float) $number,
        };
        $power = match (mb_substr(mb_rtrim($size, 'b'), -1)) {
            't' => 4,
            'g' => 3,
            'm' => 2,
            'k' => 1,
            default => 0,
        };

        return (int) ($bytes * 1024 ** $power);
    }
}
