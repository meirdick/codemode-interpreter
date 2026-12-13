<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

/** A regular expression: the JavaScript source and flags and the PCRE pattern made from them. */
final class JsRegExp extends JsObject
{
    public function __construct(
        JsObject $proto,
        public readonly string $source,
        public readonly string $flags,
        public readonly string $pcre,
    ) {
        parent::__construct($proto);
        $this->setHidden('lastIndex', 0);
    }

    /** Set at the first match: how much one start position can cost (RegExpBuiltins::costKind). */
    public ?int $costKind = null;

    /** Set with $costKind: an ASCII byte that each match starts with (RegExpBuiltins::leadByte). */
    public ?string $leadByte = null;

    private const FLAG_PROPERTIES = ['hasIndices' => 'd', 'global' => 'g', 'ignoreCase' => 'i', 'multiline' => 'm', 'dotAll' => 's', 'unicode' => 'u', 'unicodeSets' => 'v', 'sticky' => 'y'];

    /** The flags in the order JavaScript gives them. */
    public function canonicalFlags(): string
    {
        $out = '';
        foreach (self::FLAG_PROPERTIES as $flag) {
            if (str_contains($this->flags, $flag)) {
                $out .= $flag;
            }
        }

        return $out;
    }

    /** The source as the source property shows it: / and line terminators escaped. */
    public function shownSource(): string
    {
        if ($this->source === '') {
            return '(?:)';
        }
        $out = '';
        $inClass = false;
        $length = strlen($this->source);
        for ($i = 0; $i < $length; $i++) {
            $char = $this->source[$i];
            if ($char === '\\') {
                $out .= $char.($this->source[$i + 1] ?? '');
                $i++;

                continue;
            }
            if ($char === '[') {
                $inClass = true;
            } elseif ($char === ']') {
                $inClass = false;
            }
            $out .= match (true) {
                $char === '/' && ! $inClass => '\\/',
                $char === "\n" => '\\n',
                $char === "\r" => '\\r',
                default => $char,
            };
        }

        return str_replace(["\u{2028}", "\u{2029}"], ['\\u2028', '\\u2029'], $out);
    }

    public function sticky(): bool
    {
        return str_contains($this->flags, 'y');
    }

    public function hasOwn(int|string $key): bool
    {
        return $key === 'source' || $key === 'flags' || isset(self::FLAG_PROPERTIES[$key]) || parent::hasOwn($key);
    }

    public function getOwn(int|string $key): mixed
    {
        return match (true) {
            $key === 'source' => $this->shownSource(),
            $key === 'flags' => $this->canonicalFlags(),
            is_string($key) && isset(self::FLAG_PROPERTIES[$key]) => str_contains($this->flags, self::FLAG_PROPERTIES[$key]),
            default => parent::getOwn($key),
        };
    }

    public function global(): bool
    {
        return str_contains($this->flags, 'g');
    }

    public function className(): string
    {
        return 'RegExp';
    }
}
