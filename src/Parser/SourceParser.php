<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Parser;

use CodeMode\ErrorType;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Profile;
use Peast\Syntax\Exception as PeastSyntaxError;
use Peast\Syntax\Node\ArrowFunctionExpression;
use Peast\Syntax\Node\ExpressionStatement;
use Peast\Syntax\Node\FunctionExpression;
use Peast\Syntax\Node\ParenthesizedExpression;

/**
 * The adapter to the peast parser (SPEC.md section 3). Every source is
 * strict-mode code (rule 3.2). Form 2 (rule 3.4) is found on the tokens of
 * the source. Form 1 is wrapped in an async function on the same line, so
 * that line numbers stay those of the source. Parsing runs under the Meter
 * (GuardedParser).
 */
final class SourceParser
{
    /** Form 1: the source is the body of this function. */
    public const PREFIX = '(async function(){';

    private const SUFFIX = "\n})";

    /** A larger source fails before parsing. Rule 8.9 asks for at least 65536 bytes. */
    public const MAX_SOURCE_BYTES = 262_144;

    /** Estimated parser bytes for one source byte before the first node exists (peast splits the source into characters). */
    private const PARSE_BYTES_PER_BYTE = 24;

    public function parse(string $source, Meter $meter): ParsedProgram
    {
        $started = hrtime(true);
        if (strlen($source) > self::MAX_SOURCE_BYTES) {
            throw ProgramFault::limit('Source limit exceeded: a program can be at most '.self::MAX_SOURCE_BYTES.' bytes.');
        }
        if (! mb_check_encoding($source, 'UTF-8')) {
            throw new ProgramFault(ErrorType::Syntax, 'SyntaxError: Invalid or unexpected token');
        }
        $meter->reserve(strlen($source) * self::PARSE_BYTES_PER_BYTE);

        if (preg_match('/\basync\b/', $source) === 1) {
            try {
                $expression = (new GuardedParser($source, $meter))->parseForm2();
            } catch (PeastSyntaxError) {
                $expression = null;
            }
            if (($expression instanceof ArrowFunctionExpression || $expression instanceof FunctionExpression)
                && $expression->getAsync() && ! ($expression instanceof FunctionExpression && ($expression->getId() !== null || $expression->getGenerator()))
                && $expression->getParams() === []) {
                return new ParsedProgram($expression, (hrtime(true) - $started) / 1e6, $source);
            }
        }

        $wrapped = self::PREFIX.$source.self::SUFFIX;
        try {
            $program = (new GuardedParser($wrapped, $meter))->parse();
        } catch (PeastSyntaxError $e) {
            // The wrapper can give the token or the position of an error (a missing } gave
            // "Unexpected: )" past the end). The source alone gives the error of the source.
            throw $this->moduleFault($source) ?? $this->bodyFault($source, $meter) ?? $this->syntaxFault($source, $e, strlen(self::PREFIX));
        }

        $body = $program->getBody();
        $statement = $body[0] ?? null;
        $wrapper = $statement instanceof ExpressionStatement ? $statement->getExpression() : null;
        $wrapper = $wrapper instanceof ParenthesizedExpression ? $wrapper->getExpression() : null;
        if (count($body) !== 1 || ! $wrapper instanceof FunctionExpression || $wrapper->getLocation()->getEnd()->getIndex() !== mb_strlen($wrapped) - 1) {
            // A } in the source closed the wrapper function early.
            [$line, $column] = $this->closingBrace($source);

            throw $this->moduleFault($source) ?? $this->bodyFault($source, $meter) ?? new ProgramFault(ErrorType::Syntax, "SyntaxError: Unexpected token '}'", $line, $column);
        }

        return new ParsedProgram($wrapper, (hrtime(true) - $started) / 1e6, $wrapped);
    }

    /** The syntax error of the source as a function body without the wrapper, or null when it parses. */
    private function bodyFault(string $source, Meter $meter): ?ProgramFault
    {
        $parser = new GuardedParser($source, $meter);
        try {
            $parser->checkBody();
        } catch (PeastSyntaxError $e) {
            if ($e->getMessage() === 'Unterminated string' && ($quote = self::quoteAfter($source, $parser->lastTokenEnd()->getIndex())) !== null) {
                return new ProgramFault(ErrorType::Syntax, 'SyntaxError: Unterminated string', $quote[0], $quote[1]);
            }

            return $this->syntaxFault($source, $e, 0);
        }

        return null;
    }

    /**
     * The line and column of the quote that opens an unclosed string, as V8
     * gives them. peast reports the end of the line, or the column after the
     * quote. The string starts after the last token, past spaces and
     * comments. Null when no quote is there.
     *
     * @param  int  $from  the character offset of the end of the last token
     * @return array{int, int}|null
     */
    private static function quoteAfter(string $source, int $from): ?array
    {
        $chars = mb_str_split($source);
        $count = count($chars);
        $i = $from;
        while ($i < $count) {
            $char = $chars[$i];
            if (preg_match('/^[\s\x{FEFF}]$/u', $char) === 1) {
                $i++;
            } elseif ($char === '/' && ($chars[$i + 1] ?? '') === '/') {
                while ($i < $count && ! in_array($chars[$i], ["\n", "\r", "\u{2028}", "\u{2029}"], true)) {
                    $i++;
                }
            } elseif ($char === '/' && ($chars[$i + 1] ?? '') === '*') {
                $end = mb_strpos($source, '*/', $i + 2);
                if ($end === false) {
                    return null;
                }
                $i = $end + 2;
            } else {
                break;
            }
        }
        if ($i >= $count || ($chars[$i] !== '"' && $chars[$i] !== "'")) {
            return null;
        }
        $before = implode('', array_slice($chars, 0, $i));
        $lines = preg_split('/\r\n|[\n\r]|\xE2\x80[\xA8\xA9]/', $before) ?: [''];

        return [count($lines), mb_strlen($lines[count($lines) - 1]) + 1];
    }

    /** @param  int  $prefix  characters of wrapper text before the source on line 1 */
    private function syntaxFault(string $source, PeastSyntaxError $e, int $prefix): ProgramFault
    {
        $message = self::message($e->getMessage());
        $line = $e->getPosition()->getLine();
        $column = $e->getPosition()->getColumn();
        if ($line === 1) {
            $column -= $prefix;
        }
        $lines = preg_split('/\r\n|[\n\r]|\xE2\x80[\xA8\xA9]/', $source) ?: [''];
        if ($line > count($lines) || $message === 'Unexpected end of input') {
            // Rule 3.7: an error at the end of the input is at the end of the last line.
            $line = count($lines);
            $column = mb_strlen($lines[$line - 1]);
        }

        return new ProgramFault(ErrorType::Syntax, 'SyntaxError: '.$message, $line, max(1, $column + 1));
    }

    /**
     * The V8 texts for the end of the input and for an unexpected token.
     * peast says "Unclosed {" at the end and "Unexpected: x" or "Unexpected x"
     * for a token.
     */
    private static function message(string $message): string
    {
        if (preg_match('/^Unclosed [(\[{]$/', $message) === 1 || rtrim($message) === 'Unexpected' || $message === 'Unexpected end of input') {
            return 'Unexpected end of input';
        }
        if (preg_match('/^Unexpected:? (.+)$/s', $message, $match) === 1) {
            return "Unexpected token '{$match[1]}'";
        }

        return $message;
    }

    /** @return array{int, int} */
    private function closingBrace(string $source): array
    {
        $lines = preg_split('/\r\n|[\n\r]|\xE2\x80[\xA8\xA9]/', $source) ?: [''];

        return [count($lines), mb_strlen($lines[count($lines) - 1]) + 1];
    }

    /**
     * Rule 3.8: a source that does not parse and uses `import` or `export`
     * as module syntax is unsupported. The test is the one of the node
     * reference (usesModuleSyntax): the keyword is not after `.` or `?.`,
     * and the next token can start a module declaration.
     */
    private function moduleFault(string $source): ?ProgramFault
    {
        $keyword = self::moduleKeyword($source);

        return $keyword === null ? null : ProgramFault::fixed('module', ['what' => $keyword]);
    }

    public static function moduleKeyword(string $source): ?string
    {
        if (preg_match('/\b(?:import|export)\b/', $source) !== 1) {
            return null;
        }
        $tokens = self::tokens($source);
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token !== 'import' && $token !== 'export') {
                continue;
            }
            $previous = $tokens[$i - 1] ?? null;
            if ($previous === '.' || $previous === '?.') {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if ($next === null) {
                continue;
            }
            $name = preg_match('/^[\p{L}_$\\\\][\p{L}\p{N}_$]*$/u', $next) === 1 && ! in_array($next, Profile::RESERVED_WORDS, true);
            $starts = $token === 'import'
                ? $name || $next === '{' || $next === '*' || $next === '.' || $next[0] === '"' || $next[0] === "'"
                : $name || $next === '{' || $next === '*' || in_array($next, ['default', 'var', 'const', 'function', 'class'], true);
            if ($starts) {
                return $token;
            }
        }

        return null;
    }

    /**
     * A rough token list: names, strings, punctuators. Comments, template
     * literals and white space are skipped. Enough for moduleKeyword().
     *
     * @return list<string>
     */
    private static function tokens(string $source): array
    {
        preg_match_all('~//[^\n\r]*|/\*.*?(?:\*/|$)|"(?:[^"\\\\\n]|\\\\.)*"?|\'(?:[^\'\\\\\n]|\\\\.)*\'?|`(?:[^`\\\\]|\\\\.)*`?|\?\.|[\p{L}_$\\\\][\p{L}\p{N}_$]*|\d[\w.]*|\S~su', $source, $matches);
        $tokens = [];
        foreach ($matches[0] as $token) {
            if (str_starts_with($token, '//') || str_starts_with($token, '/*') || $token[0] === '`') {
                continue;
            }
            $tokens[] = $token;
        }

        return $tokens;
    }
}
