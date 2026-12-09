<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Container;

use FFI;
use FFI\CData;
use stdClass;
use SwooleBundle\SwooleBundle\Reflection\ClassModifier;
use ZEngine\Core;

/**
 * What {@see CoroutineSafeLazyGhost} does to an object's memory, through z-engine. Field writes only - no
 * engine function is called and no callback is installed.
 *
 * The constants are PHP's own, from Zend/zend_types.h, and the object layout is the one z-engine binds.
 * Everything here depends on how PHP 8.4 initializes a lazy ghost (zend_lazy_object_init() in
 * Zend/zend_lazy_objects.c): on entry it clears IS_OBJ_LAZY_UNINITIALIZED and writes the default value into
 * every lazy property, and keeps what it needs afterwards in locals of that call.
 */
final class LazyGhostMemory
{
    private const int IS_OBJ_LAZY_UNINITIALIZED = 1 << 31;

    private const int IS_OBJ_DESTRUCTOR_CALLED = 1 << 8;

    private const int IS_PROP_UNINIT = 1;

    private const int IS_PROP_LAZY = 4;

    private const int IS_UNDEF = 0;

    /**
     * IS_TYPE_REFCOUNTED << Z_TYPE_FLAGS_SHIFT, in a zval's type_info.
     */
    private const int REFCOUNTED = 1 << 8;

    private static bool $warm = false;

    /**
     * Loads everything the methods below use, so that the first real call cannot yield in an autoload: with
     * the coroutine hooks on, including a file can switch coroutines.
     */
    public static function warmUp(): void
    {
        if (self::$warm) {
            return;
        }

        ClassModifier::initialize();
        $object = new stdClass();
        self::referenceCount($object);
        self::slots(self::raw($object));
        self::$warm = true;
    }

    /**
     * Back to what ReflectionClass::newLazyGhost() made: every declared property unset and lazy, the object
     * uninitialized. Undoes what PHP did to the ghost before it called the initializer.
     */
    public static function makePristine(object $ghost): void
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
     * Moves the declared properties of a built instance into a pristine ghost of the same class, and makes
     * the ghost an initialized object. The built instance is left with every declared property unset.
     */
    public static function moveProperties(object $built, object $ghost): void
    {
        $from = self::raw($built);
        $to = self::raw($ghost);
        $fromSlots = self::slots($from);
        $toSlots = self::slots($to);

        for ($i = 0, $count = $to->ce->default_properties_count; $i < $count; ++$i) {
            if ($to->ce->properties_info_table[$i] === null) {
                continue;
            }

            FFI::memcpy($toSlots[$i], $fromSlots[$i], FFI::sizeof($toSlots[$i]));
            $fromSlots[$i]->u1->type_info = self::IS_UNDEF;
            $fromSlots[$i]->u2->extra = self::IS_PROP_UNINIT;
        }

        $to->extra_flags &= ~self::IS_OBJ_LAZY_UNINITIALIZED;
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
     * How many references there are to the object, not counting the ones this call makes itself.
     */
    public static function referenceCount(object $object): int
    {
        // this method's argument, and raw()'s
        return self::raw($object)->gc->refcount - 2;
    }

    /**
     * The object's zend_object, read from this very call's argument in its frame. z-engine's ReflectionValue
     * copies the value instead, and never gives the reference it takes for that back.
     */
    private static function raw(object $object): CData
    {
        return Core::$executor->getExecutionState()->getArgument(0)->getRawObject();
    }

    private static function slots(CData $raw): CData
    {
        return Core::cast('zval *', FFI::addr($raw->properties_table[0]));
    }
}
