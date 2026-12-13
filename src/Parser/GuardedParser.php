<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Parser;

use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use Peast\Peast;
use Peast\Syntax\ES2027\Features;
use Peast\Syntax\Node;
use Peast\Syntax\Parser;
use Peast\Syntax\Position;
use Peast\Syntax\Utils;
use WeakMap;

/**
 * The peast parser under the Meter. Three rules hold while the tree is
 * built, so no source can make the parser or the tree too big:
 * - Each node that the parser creates is a Meter tick: the time and memory
 *   limits apply to parsing.
 * - The recursive productions (statements, statement lists, assignment,
 *   unary and left-hand-side expressions, binding patterns) count their
 *   nesting. Every recursion cycle of the grammar passes through one of
 *   them, so PHP recursion stays bounded.
 * - Each completed node knows its height. A node higher than MAX_HEIGHT is
 *   refused. This also bounds trees that peast builds in loops, such as
 *   a + a + a or a.a.a, which have no recursion.
 */
final class GuardedParser extends Parser
{
    /** The syntax tree may not be higher than this. */
    public const MAX_HEIGHT = ProfileCheck::MAX_DEPTH;

    /** Nesting of the recursive productions. One bracket level costs about 3. */
    public const MAX_RECURSION = 3 * self::MAX_HEIGHT;

    private int $recursion = 0;

    /** @var WeakMap<Node\Node, int> */
    private WeakMap $heights;

    public function __construct(string $source, private readonly Meter $meter)
    {
        $this->heights = new WeakMap;
        parent::__construct($source, new Features, ['sourceType' => Peast::SOURCE_TYPE_SCRIPT]);
        // SPEC.md rule 3.2: every program is strict-mode code.
        $this->scanner->setStrictMode(true);
    }

    /**
     * SPEC.md rule 3.4 on the tokens of the source: one `;` at the end
     * goes, then one pair of parentheses around all other tokens. The rest
     * must be one expression. Gives that expression, or null when the
     * tokens are not of this shape. The caller checks the kind of function.
     */
    public function parseForm2(): ?Node\Node
    {
        $start = $this->scanner->getState();
        $paren = $this->scanner->getToken();
        if ($paren !== null && $paren->value === '(') {
            try {
                $this->scanner->consume('(');
                $expression = $this->isolateContext(['allowIn' => true], 'parseExpression');
                if ($expression !== null && $this->scanner->consume(')') && $this->atEnd()) {
                    return $expression;
                }
            } catch (\Peast\Syntax\Exception) {
                // Not of the shape ( expression ) ;
            }
            $this->scanner->setState($start);
        }
        try {
            $expression = $this->isolateContext(['allowIn' => true], 'parseExpression');

            return $expression !== null && $this->atEnd() ? $expression : null;
        } catch (\Peast\Syntax\Exception) {
            return null;
        }
    }

    /**
     * Parse the source as the body of an async function (form 1, rule 3.3)
     * with no wrapper text around it. The tree is not kept. This gives a
     * syntax error whose token and position are in the source: a missing
     * `}` is the end of the input, a stray `}` is that `}`.
     *
     * @throws \Peast\Syntax\Exception
     */
    public function checkBody(): void
    {
        $this->isolateContext(
            ['allowReturn' => true, 'allowAwait' => true, 'allowYield' => false, 'inSwitch' => false, 'inIteration' => false, 'inBlock' => true],
            'parseStatementList',
            [true],
        );
        if ($this->scanner->getToken() !== null) {
            $this->error();
        }
        $this->scanner->consumeEnd();
    }

    /** The end of the last token that the parser consumed. A token that fails to scan starts after it, past spaces and comments. */
    public function lastTokenEnd(): Position
    {
        return $this->scanner->getPosition();
    }

    /** An optional `;`, then the end of the source. */
    private function atEnd(): bool
    {
        $this->scanner->consume(';');

        return $this->scanner->getToken() === null;
    }

    protected function createNode($nodeType, $position)
    {
        $this->meter->tick();

        return parent::createNode($nodeType, $position);
    }

    protected function completeNode(Node\Node $node, $position = null)
    {
        $height = 0;
        foreach (Utils::getExpandedNodeProperties($node) as $child) {
            if ($child instanceof Node\Node) {
                $childHeight = $this->heights[$child] ?? 1;
                if ($childHeight > $height) {
                    $height = $childHeight;
                }
            }
        }
        if (++$height > self::MAX_HEIGHT) {
            throw self::tooDeep();
        }
        $this->heights[$node] = $height;

        return parent::completeNode($node, $position);
    }

    protected function parseStatementList($parseDirectivePrologues = false)
    {
        $this->enter();
        try {
            return parent::parseStatementList($parseDirectivePrologues);
        } finally {
            $this->recursion--;
        }
    }

    /**
     * peast refuses every expression statement that starts with `async`.
     * JavaScript refuses only `async function` there; `async () => 1;` and
     * `async(x);` are expression statements.
     */
    protected function parseExpressionStatement()
    {
        $token = $this->scanner->getToken();
        if ($token !== null && $token->value === 'async') {
            $state = $this->scanner->getState();
            $this->scanner->consume('async');
            $next = $this->scanner->getToken();
            $this->scanner->setState($state);
            if ($next === null || $next->value !== 'function') {
                $expression = $this->isolateContext(['allowIn' => true], 'parseExpression');
                if ($expression) {
                    $this->assertEndOfStatement();
                    $node = $this->createNode('ExpressionStatement', $expression);
                    $node->setExpression($expression);

                    return $this->completeNode($node);
                }

                return null;
            }
        }

        return parent::parseExpressionStatement();
    }

    protected function parseStatement()
    {
        $this->enter();
        try {
            return parent::parseStatement();
        } finally {
            $this->recursion--;
        }
    }

    protected function parseAssignmentExpression()
    {
        $this->enter();
        try {
            return parent::parseAssignmentExpression();
        } finally {
            $this->recursion--;
        }
    }

    protected function parseUnaryExpression()
    {
        $this->enter();
        try {
            return parent::parseUnaryExpression();
        } finally {
            $this->recursion--;
        }
    }

    protected function parseLeftHandSideExpression()
    {
        $this->enter();
        try {
            return parent::parseLeftHandSideExpression();
        } finally {
            $this->recursion--;
        }
    }

    protected function parseBindingPattern()
    {
        $this->enter();
        try {
            return parent::parseBindingPattern();
        } finally {
            $this->recursion--;
        }
    }

    private function enter(): void
    {
        if (++$this->recursion > self::MAX_RECURSION) {
            throw self::tooDeep();
        }
    }

    public static function tooDeep(): ProgramFault
    {
        return ProgramFault::limit('Nesting limit exceeded: the program can nest expressions and statements at most '.self::MAX_HEIGHT.' levels deep.');
    }
}
