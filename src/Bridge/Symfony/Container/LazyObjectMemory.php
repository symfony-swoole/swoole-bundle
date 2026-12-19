<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use Closure;
use FFI;
use FFI\CData;
use ReflectionClass;
use RuntimeException;
use stdClass;
use ZEngine\Core;
use ZEngine\System\Executor;

/**
 * What {@see CoroutineSafeLazyGhost} and {@see CoroutineSafeLazyProxy} do to an object's memory, through
 * z-engine. Field writes only, and one lookup in PHP's table of lazy objects - no callback is installed.
 *
 * The constants are PHP's own, from Zend/zend_types.h and Zend/zend_lazy_objects.h, and the object layout is
 * the one z-engine binds. Everything here depends on how PHP 8.4 and 8.5 initialize a lazy object, in
 * Zend/zend_lazy_objects.c:
 *
 * - a ghost, in zend_lazy_object_init(): on entry it clears IS_OBJ_LAZY_UNINITIALIZED and writes the default
 *   value into every lazy property, and keeps what it needs afterwards in locals of that call;
 * - a proxy, in zend_lazy_object_init_proxy(): on entry it clears IS_OBJ_LAZY_UNINITIALIZED and
 *   IS_OBJ_LAZY_PROXY, and when the factory has returned it releases the factory kept in the object's
 *   zend_lazy_object_info and stores the instance in its place - the two share a union.
 */
final class LazyObjectMemory
{
    private const int IS_OBJ_LAZY_UNINITIALIZED = 1 << 31;

    private const int IS_OBJ_LAZY_PROXY = 1 << 30;

    private const int IS_OBJ_DESTRUCTOR_CALLED = 1 << 8;

    private const int IS_PROP_UNINIT = 1;

    private const int IS_PROP_LAZY = 4;

    private const int IS_UNDEF = 0;

    /**
     * IS_TYPE_REFCOUNTED << Z_TYPE_FLAGS_SHIFT, in a zval's type_info.
     */
    private const int REFCOUNTED = 1 << 8;

    private const int IS_STRING = 6;

    private const int IS_ARRAY = 7;

    /**
     * ZEND_ACC_USE_GUARDS, which PHP 8.5 moved.
     */
    private const int ZEND_ACC_USE_GUARDS = PHP_VERSION_ID >= 80500 ? 1 << 30 : 1 << 11;

    /**
     * ZEND_GUARD_PROPERTY_MASK: a magic method being in progress for a property - __get(), __set(), __unset()
     * or __isset().
     */
    private const int GUARD_PROPERTY_MASK = 15;

    /**
     * A bit of a guard PHP does not use, set so that the guard is never zero: PHP takes the one guard an
     * object has room for away from a property whose guard is zero, to give it to another.
     */
    private const int GUARD_KEPT = 1 << 30;

    private const int ZEND_LAZY_OBJECT_STRATEGY_PROXY = 1 << 0;

    private const int ZEND_LAZY_OBJECT_INITIALIZED = 1 << 2;

    /**
     * zend_lazy_object_info, which PHP declares in zend_lazy_objects.c only, with the members of its union
     * spelled out: the zend_fcall_info_cache and the zval of the initializer. The instance of an initialized
     * proxy is where function_handler is.
     */
    private const string LAZY_OBJECT_INFO = <<<'C'
        typedef struct {
            void *function_handler;
            void *calling_scope;
            void *called_scope;
            void *object;
            void *closure;
            uint64_t initializer_value;
            uint32_t initializer_type_info;
            uint32_t initializer_extra;
            uint8_t flags;
            int lazy_properties_count;
        } lazy_object_info;

        lazy_object_info **zend_hash_index_find(const void *ht, uint64_t h);
        C;

    private static bool $warm = false;

    private static FFI $lazyObjects;

    /**
     * EG(lazy_objects_store).infos: object handle => zend_lazy_object_info.
     */
    private static CData $infos;

    /**
     * Loads everything the methods below use, so that the first real call cannot yield in an autoload: with
     * the coroutine hooks on, including a file can switch coroutines.
     */
    public static function warmUp(): void
    {
        if (self::$warm) {
            return;
        }

        // z-engine boots from Composer's autoloader, once per process; where it could not, init() throws why. Not
        // booted again where it did: init() is not a no-op the second time - it writes every static of its Core
        // anew - and the first lazy object of a process is made in a coroutine. Those statics then belonged to that
        // coroutine, and z-engine's shutdown function, which writes them as the process exits, outside any
        // coroutine, while it is still suspended, was reported by fiber_viber's concurrency checks:
        //
        //   [static_prop_fetch_func_arg] ZEngine\Core::$installedHooks, at Core::unregisterHook(), under
        //   Core::shutdown(), outside any coroutine, of what a task worker command's coroutine owned
        if (!Core::isInitialized()) {
            Core::init();
        }

        $object = new stdClass();
        self::referenceCount($object);
        self::slots(self::raw($object));
        self::resumePropertyGuards(self::suspendPropertyGuards($object));
        [$holder, $guard] = self::guardAt(0);
        unset($guard, $holder);

        self::warmUpLazyObjects();

        self::$warm = true;
    }

    /**
     * Back to what ReflectionClass::newLazyGhost() made: every declared property unset and lazy, the object
     * uninitialized. Undoes what PHP did to the ghost before it called the initializer.
     */
    public static function makeGhostPristine(object $ghost): void
    {
        $raw = self::raw($ghost);
        $slots = self::slots($raw);

        for ($i = 0, $count = $raw->ce->default_properties_count; $i < $count; ++$i) {
            if ($raw->ce->properties_info_table[$i] === null) {
                continue;
            }

            $slot = $slots[$i];

            // The default value PHP has just copied in. The class keeps a reference of its own to it, so
            // giving this one back never frees anything.
            if (($slot->u1->type_info & self::REFCOUNTED) !== 0) {
                --$slot->value->counted->gc->refcount;
            }

            $slot->u1->type_info = self::IS_UNDEF;
            $slot->u2->extra = self::IS_PROP_UNINIT | self::IS_PROP_LAZY;
        }

        $raw->extra_flags |= self::IS_OBJ_LAZY_UNINITIALIZED;
    }

    /**
     * Moves the declared properties of a built instance into an object of the same class whose declared
     * properties are all unset. The built instance is left with every declared property uninitialized.
     *
     * @param list<string> $except names of properties to leave where they are, in both objects
     */
    public static function moveProperties(object $built, object $ghost, array $except = []): void
    {
        $from = self::raw($built);
        $to = self::raw($ghost);
        $fromSlots = self::slots($from);
        $toSlots = self::slots($to);

        for ($i = 0, $count = $to->ce->default_properties_count; $i < $count; ++$i) {
            $info = $to->ce->properties_info_table[$i];

            if ($info === null) {
                continue;
            }

            if ($except !== [] && in_array(self::propertyName($info), $except, true)) {
                continue;
            }

            FFI::memcpy($toSlots[$i], $fromSlots[$i], FFI::sizeof($toSlots[$i]));
            $fromSlots[$i]->u1->type_info = self::IS_UNDEF;
            $fromSlots[$i]->u2->extra = self::IS_PROP_UNINIT;
        }
    }

    /**
     * Makes a native ghost whose properties are in place an initialized object.
     */
    public static function markGhostInitialized(object $ghost): void
    {
        self::raw($ghost)->extra_flags &= ~self::IS_OBJ_LAZY_UNINITIALIZED;
    }

    /**
     * Back to what ReflectionClass::newLazyProxy() made. PHP has not touched the properties of a proxy
     * before it called the factory, only the two flags.
     */
    public static function makeProxyPristine(object $proxy): void
    {
        self::raw($proxy)->extra_flags |= self::IS_OBJ_LAZY_UNINITIALIZED | self::IS_OBJ_LAZY_PROXY;
    }

    /**
     * Leaves the proxy as PHP expects to find it when its factory returns, whether this is the first call of
     * the factory to return for this proxy or a later one. Nothing may yield between this and the return.
     *
     * The flags go back to what PHP set on entry. For the first call that is all. A later one finds the
     * proxy initialized by the first: where PHP expects the factory it is about to release, there is the
     * instance now. So the instance is put where PHP's release of a callable looks for the object the
     * callable is bound to, and the rest is emptied. PHP then releases the reference the proxy held to the
     * instance, and takes the one the factory returns - the same instance.
     */
    public static function prepareProxyToBeInitialized(object $proxy): void
    {
        $raw = self::raw($proxy);
        $info = self::$lazyObjects->zend_hash_index_find(self::$infos, $raw->handle)[0];
        $raw->extra_flags &= ~(self::IS_OBJ_LAZY_UNINITIALIZED | self::IS_OBJ_LAZY_PROXY);

        if (($info->flags & self::ZEND_LAZY_OBJECT_INITIALIZED) === 0) {
            return;
        }

        $info->object = $info->function_handler;
        $info->function_handler = null;
        $info->initializer_type_info = self::IS_UNDEF;
    }

    /**
     * Lets the magic methods of the object be called again for the properties they are being called for
     * right now, until {@see self::resumePropertyGuards()}.
     *
     * While __get() runs for a property, PHP reads that property of that object directly - the guard that
     * keeps a magic method from calling itself. The guard is on the object and not on the coroutine: with
     * one coroutine inside __get() and yielded, another reading the same property is not sent to __get().
     * A lazy object of var-exporter's is initialized from inside its magic methods, so that is a coroutine
     * reading a property of an object that is still being built, without being made to wait.
     *
     * The guards are kept as zend_get_property_guard() in Zend/zend_object_handlers.c keeps them, which is
     * the same in PHP 8.4 and 8.5.
     *
     * @return list<array{int, int}> the address of each guard taken away, and what it held
     */
    public static function suspendPropertyGuards(object $object): array
    {
        $raw = self::raw($object);

        if (($raw->ce->ce_flags & self::ZEND_ACC_USE_GUARDS) === 0) {
            return [];
        }

        // zend_get_guard_value(): the slot after the last declared property
        $slot = self::slots($raw)[$raw->ce->default_properties_count];
        $type = $slot->u1->type_info & 0xFF;
        $suspended = [];

        if ($type === self::IS_STRING) {
            // the guard of the one property named by the string, kept in the slot itself
            $held = $slot->u2->extra & self::GUARD_PROPERTY_MASK;

            if ($held !== 0) {
                $suspended[] = [self::cdata(Core::cast('uintptr_t', FFI::addr($slot->u2)))->cdata, $held];
                $slot->u2->extra = ($slot->u2->extra & ~self::GUARD_PROPERTY_MASK) | self::GUARD_KEPT;
            }

            return $suspended;
        }

        if ($type !== self::IS_ARRAY) {
            return [];
        }

        // property name => pointer to its guard, the low bit set on the one that is still in the slot
        $guards = $slot->value->arr;

        for ($i = 0, $used = $guards->nNumUsed; $i < $used; ++$i) {
            $entry = $guards->arData[$i]->val;

            if (($entry->u1->type_info & 0xFF) === self::IS_UNDEF) {
                continue;
            }

            $address = $entry->value->lval & ~1;
            [$holder, $guard] = self::guardAt($address);
            $held = $guard[0] & self::GUARD_PROPERTY_MASK;

            if ($held !== 0) {
                $suspended[] = [$address, $held];
                $guard[0] &= ~self::GUARD_PROPERTY_MASK;
            }

            unset($guard, $holder);
        }

        return $suspended;
    }

    /**
     * Puts back what {@see self::suspendPropertyGuards()} took away, for the magic methods that are still
     * in progress and will take their guards away themselves when they return. Nothing may yield between
     * this and that return. The object has to be alive still.
     *
     * @param list<array{int, int}> $suspended
     */
    public static function resumePropertyGuards(array $suspended): void
    {
        foreach ($suspended as [$address, $held]) {
            [$holder, $guard] = self::guardAt($address);
            $guard[0] |= $held;
            unset($guard, $holder);
        }
    }

    /**
     * Marks the object as one whose destructor has run, which is what PHP does to an object whose
     * constructor threw.
     */
    public static function skipDestructor(object $object): void
    {
        self::raw($object)->gc->u->type_info |= self::IS_OBJ_DESTRUCTOR_CALLED;
    }

    /**
     * How many references there are to the object, not counting the one this call makes itself.
     *
     * @phpstan-impure the answer is another one once something else holds the object
     */
    public static function referenceCount(object $object): int
    {
        // This method's argument. The one raw() had is gone again: the count is read when raw() has returned.
        return self::raw($object)->gc->refcount - 1;
    }

    /**
     * Binds PHP's table of lazy objects, and checks on a lazy proxy made for it that an entry of the table
     * is laid out as {@see self::LAZY_OBJECT_INFO} says: what is written there later is written blind.
     */
    private static function warmUpLazyObjects(): void
    {
        self::$lazyObjects = FFI::cdef(self::LAZY_OBJECT_INFO);
        /** @var CData $executorGlobals */
        $executorGlobals = Closure::bind(fn(): CData => $this->pointer, Core::$executor, Executor::class)();
        self::$infos = FFI::addr($executorGlobals->lazy_objects_store->infos);

        $factory = static fn(): object => new LazyObjectLayoutProbe();
        $proxy = new ReflectionClass(LazyObjectLayoutProbe::class)->newLazyProxy($factory);
        $entry = self::$lazyObjects->zend_hash_index_find(self::$infos, self::raw($proxy)->handle);
        $info = $entry === null ? null : $entry[0];

        if (
            $info === null
            || $info->flags !== self::ZEND_LAZY_OBJECT_STRATEGY_PROXY
            || $info->lazy_properties_count !== 1
            || $info->function_handler === null
            || $info->object !== null
            || $info->closure === null
            || ($info->initializer_type_info & 0xFF) !== 8 // IS_OBJECT: the closure
        ) {
            throw new RuntimeException(sprintf(
                'PHP %s keeps its lazy objects in a way the bundle does not know. Lazy services cannot be made'
                . ' safe for coroutines on it.',
                PHP_VERSION,
            ));
        }

        // every path through it, once
        self::makeProxyPristine($proxy);
        self::prepareProxyToBeInitialized($proxy);
        self::makeProxyPristine($proxy);
    }

    /**
     * @return array{CData, CData} the integer the pointer is read from, which has to live as long as the
     *                             pointer is used, and the pointer to the guard
     */
    private static function guardAt(int $address): array
    {
        $holder = self::cdata(Core::new('uintptr_t'));
        $holder->cdata = $address;

        return [$holder, self::cdata(Core::cast('uint32_t *', $holder))];
    }

    private static function propertyName(CData $propertyInfo): string
    {
        $name = FFI::string(FFI::addr($propertyInfo->name->val[0]), $propertyInfo->name->len);
        $lastNul = strrpos($name, "\0");

        // "\0Class\0name" for a private property, "\0*\0name" for a protected one
        return $lastNul === false ? $name : substr($name, $lastNul + 1);
    }

    /**
     * The object's zend_object, read from this very call's argument in its frame. z-engine's ReflectionValue
     * copies the value instead, and never gives the reference it takes for that back.
     */
    private static function raw(object $object): CData
    {
        return self::cdata(Core::$executor->getExecutionState()->getArgument(0)->getRawObject());
    }

    private static function slots(CData $raw): CData
    {
        return self::cdata(Core::cast('zval *', FFI::addr($raw->properties_table[0])));
    }

    /**
     * What z-engine casts, allocates and reads is CData at runtime. Its signatures name the C type instead -
     * a generated stub class for a struct, and the type's own name for anything else - which this code does
     * not use: it reads the fields through CData.
     */
    private static function cdata(mixed $value): CData
    {
        assert($value instanceof CData);

        return $value;
    }
}
