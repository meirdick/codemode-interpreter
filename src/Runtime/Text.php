<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

/** Short forms of program text for messages. A message never holds a whole large value. */
final class Text
{
    /** At most $chars characters, with ... when cut. Reads only the start of a long string. */
    public static function cut(string $text, int $chars = 60): string
    {
        if (strlen($text) <= $chars) {
            return $text;
        }
        $head = mb_strcut($text, 0, $chars * 4);
        if (mb_strlen($head) <= $chars && strlen($head) === strlen($text)) {
            return $text;
        }

        return mb_substr($head, 0, $chars).'...';
    }

    /** At most $bytes bytes, cut on a character boundary, with a note when cut. */
    public static function cutBytes(string $text, int $bytes): string
    {
        if (strlen($text) <= $bytes) {
            return $text;
        }
        $note = ' ... (cut)';

        return mb_strcut($text, 0, max(0, $bytes - strlen($note))).$note;
    }
}
