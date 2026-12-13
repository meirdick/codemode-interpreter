<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use Exception;

/** Ends an optional chain (a?.b) early. Never leaves the chain expression. */
final class ShortCircuit extends Exception {}
