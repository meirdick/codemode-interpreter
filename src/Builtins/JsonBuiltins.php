<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\JsonCodec;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsUndefined;

/** The JSON object. */
final class JsonBuiltins
{
    public static function install(Realm $realm): void
    {
        $json = $realm->newObject();
        $realm->method($json, 'stringify', 3, static fn (Interpreter $in, mixed $self, array $args): mixed => JsonCodec::stringify($in, Args::at($args, 0), Args::at($args, 1), Args::at($args, 2)) ?? JsUndefined::Value);
        $realm->method($json, 'parse', 2, static fn (Interpreter $in, mixed $self, array $args): mixed => JsonCodec::parse($in, $in->toStr(Args::at($args, 0)), Args::at($args, 1)));
        $json->tag = 'JSON';
        $realm->defineGlobal('JSON', $json);
    }
}
