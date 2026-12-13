<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Realm;

/** Boolean(x), new Boolean(x) (a wrapper object) and Boolean.prototype. */
final class BooleanBuiltins
{
    public static function install(Realm $realm): void
    {
        $realm->constructor(
            'Boolean',
            1,
            $realm->booleanProto,
            static fn (Interpreter $in, mixed $self, array $args): bool => Conv::truthy(Args::at($args, 0)),
            static fn (Interpreter $in, array $args): JsObject => new \CodeMode\Interpreter\Values\JsPrimitiveWrapper($in->realm->booleanProto, Conv::truthy($args[0] ?? false)),
        );
        $realm->method($realm->booleanProto, 'toString', 0, static fn (Interpreter $in, mixed $self, array $args): string => self::value($in, $self) ? 'true' : 'false');
        $realm->method($realm->booleanProto, 'valueOf', 0, static fn (Interpreter $in, mixed $self, array $args): bool => self::value($in, $self));
    }

    private static function value(Interpreter $in, mixed $self): bool
    {
        if ($self instanceof \CodeMode\Interpreter\Values\JsPrimitiveWrapper && is_bool($self->primitive)) {
            return $self->primitive;
        }
        if (! is_bool($self)) {
            throw $in->error('TypeError', 'Boolean.prototype method called on a value that is not a boolean');
        }

        return $self;
    }
}
