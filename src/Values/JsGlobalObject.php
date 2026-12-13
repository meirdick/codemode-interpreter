<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

/**
 * The global object. Its own names are Profile::GLOBALS and
 * Profile::ABSENT_GLOBALS in the order of the node reference (SPEC.md
 * rule 13.4). A name that this runtime does not have holds an Unavailable
 * marker.
 */
final class JsGlobalObject extends JsObject
{
}
