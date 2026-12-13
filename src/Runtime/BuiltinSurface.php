<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Builtins\NodeSurface;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\Unavailable;
use CodeMode\Profile;

/**
 * Rule 13.4, one level down: the own property names of each built-in of
 * Profile::BUILTIN_MEMBERS are node's. When a realm is built, this class
 * deletes every other own name of these objects, defines an accessor
 * (an Unavailable marker) for each listed name that this runtime does not
 * have, puts the names in node's order, and gives each name node's
 * attributes (NodeSurface::ATTRIBUTES). Date.prototype.toTemporalInstant
 * counts as the absent global Temporal.
 */
final class BuiltinSurface
{
    /** Members that count as an absent global (rule 13.4). */
    private const AS_GLOBAL = ['Date.prototype.toTemporalInstant' => 'Temporal'];

    /**
     * The result of shape() for each path, kept for the life of the process: every realm is built
     * the same way, so later realms copy the order, the markers and the attributes (about 0.25 ms
     * a run less). A marker holds no realm state, so realms share it.
     *
     * @var array<string, array{order: list<string>, markers: array<string, Unavailable>, hidden: array<int|string, true>, readonly: array<int|string, true>, loose: array<int|string, true>, fixed: array<int|string, true>}>
     */
    private static array $plans = [];

    public static function apply(Realm $realm): void
    {
        self::shapeOnce($realm, 'globalThis', $realm->global, NodeSurface::MEMBERS['globalThis'], false);
        foreach (Profile::BUILTIN_MEMBERS as $path => $names) {
            $object = self::resolve($realm, $path);
            if ($object !== null) {
                self::shapeOnce($realm, $path, $object, $names, true);
            }
        }
    }

    /** @param  list<string>  $names */
    private static function shapeOnce(Realm $realm, string $path, JsObject $object, array $names, bool $member): void
    {
        $plan = self::$plans[$path] ?? null;
        if ($plan === null) {
            self::shape($realm, $path, $object, $names, $member);
            $markers = [];
            $order = [];
            foreach ($object->props as $key => $value) {
                if (is_string($key)) {
                    $order[] = $key;
                    if ($value instanceof Unavailable) {
                        $markers[$key] = $value;
                    }
                }
            }
            self::$plans[$path] = ['order' => $order, 'markers' => $markers, 'hidden' => $object->hidden, 'readonly' => $object->readonly, 'loose' => $object->loose, 'fixed' => $object->fixed];

            return;
        }
        $props = $object->props;
        $sorted = [];
        foreach ($props as $key => $value) {
            if (is_int($key)) {
                $sorted[$key] = $value;
            }
        }
        foreach ($plan['order'] as $name) {
            $sorted[$name] = $plan['markers'][$name] ?? $props[$name] ?? null;
        }
        $object->props = $sorted;
        $object->hidden = $plan['hidden'];
        $object->readonly = $plan['readonly'];
        $object->loose = $plan['loose'];
        $object->fixed = $plan['fixed'];
        if ($plan['markers'] !== []) {
            $object->guarded = true;
        }
        $realm->paths[$object] = $path;
    }

    /** The object at a path such as Intl.DateTimeFormat.prototype, or null when a part is absent. */
    public static function resolve(Realm $realm, string $path): ?JsObject
    {
        $object = $realm->global;
        foreach (explode('.', $path) as $part) {
            if (! $object instanceof JsObject || ! $object->hasOwn($part) || ($object->props[$part] ?? null) instanceof Unavailable) {
                return null;
            }
            $object = $object->getOwn($part);
        }

        return $object instanceof JsObject ? $object : null;
    }

    /** @param  list<string>  $names */
    private static function shape(Realm $realm, string $path, JsObject $object, array $names, bool $member): void
    {
        $listed = array_fill_keys($names, true);
        $props = $object->props;
        foreach ($props as $key => $_) {
            if (is_string($key) && ! isset($listed[$key])) {
                $object->delete($key);
            }
        }
        foreach ($names as $name) {
            if (! $object->hasOwn($name)) {
                $full = $member ? "{$path}.{$name}" : $name;
                $message = Profile::absentMessage(self::AS_GLOBAL[$full] ?? $full);
                $object->setUnavailable($name, new Unavailable($message, true));
            }
        }
        // node's order of the names (rule 13.4: getOwnPropertyNames gives node's list).
        $order = NodeSurface::MEMBERS[$path] ?? $names;
        $sorted = [];
        foreach ($object->props as $key => $value) {
            if (is_int($key)) {
                $sorted[$key] = $value;
            }
        }
        foreach ($order as $name) {
            if (array_key_exists($name, $object->props)) {
                $sorted[$name] = $object->props[$name];
            }
        }
        $object->props = $sorted;
        foreach (NodeSurface::ATTRIBUTES[$path] ?? [] as $name => $code) {
            if (! array_key_exists($name, $object->props)) {
                continue;
            }
            $enumerable = $code[0] === 'a' ? $code[1] === '1' : $code[2] === '1';
            $configurable = $code[0] === 'a' ? $code[2] === '1' : $code[3] === '1';
            $writable = $code[0] === 'd' && $code[1] === '1';
            if ($enumerable) {
                unset($object->hidden[$name]);
            } else {
                $object->hidden[$name] = true;
            }
            unset($object->readonly[$name], $object->loose[$name], $object->fixed[$name]);
            if ($code[0] === 'a') {
                if (! $configurable) {
                    $object->fixed[$name] = true;
                }
                continue;
            }
            if (! $writable) {
                $object->readonly[$name] = true;
                if ($configurable) {
                    $object->loose[$name] = true;
                }
            } elseif (! $configurable) {
                $object->fixed[$name] = true;
            }
        }
        $realm->paths[$object] = $path;
    }
}
