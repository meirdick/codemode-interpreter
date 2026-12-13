<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Parser;

use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\RegExpTranslator;
use Peast\Syntax\Node;
use Peast\Syntax\Utils;

/**
 * Checks the whole tree against JavaScript profile version 1 (SPEC.md
 * section 13) before the program runs, so that an unsupported construct
 * fails before any tool call (rule 7.3). The check is an allowlist: a node
 * type that is not in it fails closed. Strict-mode early errors that peast
 * does not find are syntax errors here (rule 3.2).
 */
final class ProfileCheck
{
    /** The syntax tree may not be deeper than this. */
    public const MAX_DEPTH = 1000;

    /** @var array<class-string, true> */
    private const ALLOWED = [
        Node\ArrayExpression::class => true,
        Node\ArrayPattern::class => true,
        Node\ArrowFunctionExpression::class => true,
        Node\AssignmentExpression::class => true,
        Node\AssignmentPattern::class => true,
        Node\AssignmentProperty::class => true,
        Node\AwaitExpression::class => true,
        Node\BinaryExpression::class => true,
        Node\BlockStatement::class => true,
        Node\BooleanLiteral::class => true,
        Node\BreakStatement::class => true,
        Node\CallExpression::class => true,
        Node\CatchClause::class => true,
        Node\ChainExpression::class => true,
        Node\ConditionalExpression::class => true,
        Node\ContinueStatement::class => true,
        Node\DebuggerStatement::class => true,
        Node\DoWhileStatement::class => true,
        Node\EmptyStatement::class => true,
        Node\ExpressionStatement::class => true,
        Node\ForInStatement::class => true,
        Node\ForOfStatement::class => true,
        Node\ForStatement::class => true,
        Node\FunctionDeclaration::class => true,
        Node\FunctionExpression::class => true,
        Node\Identifier::class => true,
        Node\IfStatement::class => true,
        Node\LogicalExpression::class => true,
        Node\MemberExpression::class => true,
        Node\NewExpression::class => true,
        Node\NullLiteral::class => true,
        Node\NumericLiteral::class => true,
        Node\ObjectExpression::class => true,
        Node\ObjectPattern::class => true,
        Node\ParenthesizedExpression::class => true,
        Node\Property::class => true,
        Node\RegExpLiteral::class => true,
        Node\RestElement::class => true,
        Node\ReturnStatement::class => true,
        Node\SequenceExpression::class => true,
        Node\SpreadElement::class => true,
        Node\StringLiteral::class => true,
        Node\SwitchCase::class => true,
        Node\SwitchStatement::class => true,
        Node\TemplateElement::class => true,
        Node\TemplateLiteral::class => true,
        Node\ThisExpression::class => true,
        Node\ThrowStatement::class => true,
        Node\TryStatement::class => true,
        Node\UnaryExpression::class => true,
        Node\UpdateExpression::class => true,
        Node\VariableDeclaration::class => true,
        Node\VariableDeclarator::class => true,
        Node\WhileStatement::class => true,
        Node\LabeledStatement::class => true,
    ];

    /** @var array<class-string, array{0: string, 1: string}> construct name and advice */
    private const REJECTED = [
        Node\ClassDeclaration::class => ['class', 'Use plain objects and functions.'],
        Node\ClassExpression::class => ['class', 'Use plain objects and functions.'],
        Node\ClassBody::class => ['class', 'Use plain objects and functions.'],
        Node\MethodDefinition::class => ['class', 'Use plain objects and functions.'],
        Node\PropertyDefinition::class => ['class', 'Use plain objects and functions.'],
        Node\StaticBlock::class => ['class', 'Use plain objects and functions.'],
        Node\PrivateIdentifier::class => ['A private #name', 'Use plain objects and functions.'],
        Node\Super::class => ['super', 'Use plain objects and functions.'],
        Node\YieldExpression::class => ['yield', 'Build an array and return it.'],
        Node\TaggedTemplateExpression::class => ['A tagged template', 'Call a function and pass it a template literal.'],
        Node\BigIntLiteral::class => ['BigInt', 'Use numbers.'],
        Node\MetaProperty::class => ['new.target', 'Pass values as function arguments.'],
    ];

    /** @var array<string, bool> the labels around the node in this function: name => labels a loop */
    private array $labels = [];

    /** @var \WeakMap<Node\Node, true> the bodies of functions: checkFunctionScope checks them, not checkBlock */
    private \WeakMap $functionBodies;

    public function __construct(private readonly RegExpTranslator $regExps)
    {
        $this->functionBodies = new \WeakMap;
    }

    public function check(Node\Node $node, int $depth = 0): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw GuardedParser::tooDeep();
        }
        if ($depth === 0) {
            $this->labels = [];
        }
        $class = $node::class;
        if ($node instanceof Node\ImportExpression || $node instanceof Node\ImportDeclaration || $node instanceof Node\ExportAllDeclaration || $node instanceof Node\ExportDefaultDeclaration || $node instanceof Node\ExportNamedDeclaration) {
            // Rule 3.8.
            throw ProgramFault::fixed('module', ['what' => $node instanceof Node\ImportExpression ? 'import()' : ($node instanceof Node\ImportDeclaration ? 'import' : 'export')])->withLine(self::line($node));
        }
        if ($node instanceof Node\MetaProperty && $node->getMeta() === 'import') {
            throw ProgramFault::fixed('module', ['what' => 'import'])->withLine(self::line($node));
        }
        if ($node instanceof Node\WithStatement) {
            throw self::early('Strict mode code may not include a with statement', self::line($node));
        }
        if (isset(self::REJECTED[$class])) {
            [$construct, $advice] = self::REJECTED[$class];

            throw ProgramFault::unsupported($construct, self::line($node), $advice);
        }
        if (! isset(self::ALLOWED[$class])) {
            throw ProgramFault::unsupported("The construct {$node->getType()}", self::line($node));
        }
        $this->checkDetails($node);
        // Labels do not cross a function: a break in a nested function cannot reach them.
        $outerLabels = $this->labels;
        if ($node instanceof Node\Function_ || $node instanceof Node\ArrowFunctionExpression) {
            $this->labels = [];
        } elseif ($node instanceof Node\LabeledStatement) {
            $name = $node->getLabel()->getName();
            if (isset($this->labels[$name])) {
                throw self::early("Label '{$name}' has already been declared", self::line($node));
            }
            $body = $node->getBody();
            while ($body instanceof Node\LabeledStatement) {
                $body = $body->getBody();
            }
            $this->labels[$name] = $body instanceof Node\ForStatement || $body instanceof Node\ForInStatement || $body instanceof Node\ForOfStatement || $body instanceof Node\WhileStatement || $body instanceof Node\DoWhileStatement;
        }
        foreach (Utils::getExpandedNodeProperties($node) as $child) {
            if ($child instanceof Node\Node) {
                $this->check($child, $depth + 1);
            }
        }
        $this->labels = $outerLabels;
    }

    private function checkDetails(Node\Node $node): void
    {
        $line = self::line($node);
        if (($node instanceof Node\Function_) && $node->getGenerator()) {
            throw ProgramFault::unsupported('A generator function', $line, 'Build an array and return it.');
        }
        if ($node instanceof Node\ForOfStatement && $node->getAwait()) {
            throw ProgramFault::unsupported('for await', $line, 'Use for...of and await inside the loop, or Promise.all.');
        }
        if ($node instanceof Node\Property && $node->getKind() !== Node\Property::KIND_INIT) {
            throw ProgramFault::unsupported('A getter or setter', $line, 'Use a plain property or a function.');
        }
        if (($node instanceof Node\BreakStatement || $node instanceof Node\ContinueStatement) && $node->getLabel() !== null) {
            $name = $node->getLabel()->getName();
            if (! isset($this->labels[$name])) {
                throw self::early("Undefined label '{$name}'", $line);
            }
            if ($node instanceof Node\ContinueStatement && ! $this->labels[$name]) {
                throw self::early("Illegal continue statement: '{$name}' does not denote an iteration statement", $line);
            }
        }
        if ($node instanceof Node\RegExpLiteral) {
            $this->regExps->translate($node->getPattern(), $node->getFlags(), $line);
        }
        if ($node instanceof Node\BinaryExpression && $node->getOperator() === '**' && ($node->getLeft() instanceof Node\UnaryExpression || $node->getLeft() instanceof Node\AwaitExpression)) {
            throw self::early('Unary operator used immediately before exponentiation expression. Parenthesis must be used to disambiguate operator precedence', $line);
        }
        match (true) {
            $node instanceof Node\Function_ || $node instanceof Node\ArrowFunctionExpression => $this->checkFunctionScope($node),
            $node instanceof Node\BlockStatement && ! isset($this->functionBodies[$node]) => $this->checkBlock($node->getBody(), [], $line),
            $node instanceof Node\SwitchStatement => $this->checkBlock(array_merge(...array_map(static fn (Node\SwitchCase $case): array => $case->getConsequent(), $node->getCases())), [], $line),
            $node instanceof Node\CatchClause && $node->getParam() !== null => $this->checkBlock($node->getBody()->getBody(), self::patternNames($node->getParam()), $line),
            default => null,
        };
    }

    // ---- Early errors of declarations (strict mode) ----------------------

    /** A function: its parameters, and the top level of its body, where function declarations count as var. */
    private function checkFunctionScope(Node\Function_|Node\ArrowFunctionExpression $function): void
    {
        $body = $function->getBody();
        if (! $body instanceof Node\BlockStatement) {
            return;
        }
        // At the top of a function body, function declarations count as var (var f; function f() {} is valid).
        $this->functionBodies[$body] = true;
        $params = [];
        foreach ($function->getParams() as $param) {
            array_push($params, ...self::patternNames($param));
        }
        if (count($params) !== count(array_unique($params))) {
            // Rule 3.2: strict code.
            throw self::early('Duplicate parameter name not allowed in this context', self::line($function));
        }
        $lexical = self::lexicalNames($body->getBody(), false);
        $var = self::varNames($body->getBody(), true);
        $this->noDuplicates($lexical, self::line($function));
        foreach ($lexical as [$name, $line]) {
            if (in_array($name, $params, true) || isset($var[$name])) {
                throw self::early("Identifier '{$name}' has already been declared", $line);
            }
        }
    }

    /**
     * A block: lexical names must be unique and must not match a var
     * declared inside the block, nor (for a catch block) the catch parameter.
     *
     * @param  array<Node\Node>  $statements
     * @param  list<string>  $outer  names that the block may not declare lexically
     */
    private function checkBlock(array $statements, array $outer, int $line): void
    {
        $lexical = self::lexicalNames($statements, true);
        $functions = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Node\FunctionDeclaration && $statement->getId() !== null) {
                $name = $statement->getId()->getName();
                if (isset($functions[$name]) && count(array_filter($lexical, static fn (array $entry): bool => $entry[0] === $name)) === count(array_filter($statements, static fn (Node\Node $node): bool => $node instanceof Node\FunctionDeclaration && $node->getId()?->getName() === $name))) {
                    // Strict code (rule 3.2): a SyntaxError.
                    throw self::early("Identifier '{$name}' has already been declared", self::line($statement));
                }
                $functions[$name] = true;
            }
        }
        $this->noDuplicates($lexical, $line);
        $var = self::varNames($statements, false);
        foreach ($lexical as [$name, $at]) {
            if (isset($var[$name]) || in_array($name, $outer, true)) {
                throw self::early("Identifier '{$name}' has already been declared", $at);
            }
        }
    }

    /** @param  list<array{0: string, 1: int}>  $names */
    private function noDuplicates(array $names, int $line): void
    {
        $seen = [];
        foreach ($names as [$name, $at]) {
            if (isset($seen[$name])) {
                throw self::early("Identifier '{$name}' has already been declared", $at);
            }
            $seen[$name] = true;
        }
    }

    /**
     * let, const and (in a block) function declarations of a statement list.
     *
     * @param  array<Node\Node>  $statements
     * @return list<array{0: string, 1: int}>
     */
    private static function lexicalNames(array $statements, bool $functionsAreLexical): array
    {
        $names = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Node\VariableDeclaration && $statement->getKind() !== 'var') {
                foreach ($statement->getDeclarations() as $declarator) {
                    foreach (self::patternNames($declarator->getId()) as $name) {
                        $names[] = [$name, self::line($declarator)];
                    }
                }
            } elseif ($functionsAreLexical && $statement instanceof Node\FunctionDeclaration && $statement->getId() !== null) {
                $names[] = [$statement->getId()->getName(), self::line($statement)];
            }
        }

        return $names;
    }

    /**
     * var names declared in a statement list, through nested blocks and
     * loops but not nested functions. At a function's top level, function
     * declarations count as var.
     *
     * @param  array<Node\Node>  $statements
     * @return array<string, true>
     */
    private static function varNames(array $statements, bool $topLevel): array
    {
        $names = [];
        $visit = static function (?Node\Node $node) use (&$visit, &$names): void {
            if ($node === null || $node instanceof Node\Function_ || $node instanceof Node\ArrowFunctionExpression || $node instanceof Node\Expression) {
                return;
            }
            if ($node instanceof Node\VariableDeclaration) {
                if ($node->getKind() === 'var') {
                    foreach ($node->getDeclarations() as $declarator) {
                        foreach (self::patternNames($declarator->getId()) as $name) {
                            $names[$name] = true;
                        }
                    }
                }

                return;
            }
            foreach (Utils::getExpandedNodeProperties($node) as $child) {
                if ($child instanceof Node\Node) {
                    $visit($child);
                }
            }
        };
        foreach ($statements as $statement) {
            if ($topLevel && $statement instanceof Node\FunctionDeclaration && $statement->getId() !== null) {
                $names[$statement->getId()->getName()] = true;
            }
            $visit($statement);
        }

        return $names;
    }

    /** @return list<string> the names a binding pattern declares */
    private static function patternNames(Node\Node $pattern): array
    {
        return match (true) {
            $pattern instanceof Node\Identifier => [$pattern->getName()],
            $pattern instanceof Node\AssignmentPattern => self::patternNames($pattern->getLeft()),
            $pattern instanceof Node\RestElement => self::patternNames($pattern->getArgument()),
            $pattern instanceof Node\ArrayPattern => array_merge([], ...array_map(static fn (?Node\Node $element): array => $element === null ? [] : self::patternNames($element), $pattern->getElements())),
            $pattern instanceof Node\ObjectPattern => array_merge([], ...array_map(static fn (Node\Node $property): array => self::patternNames($property instanceof Node\Property ? $property->getValue() : $property), $pattern->getProperties())),
            default => [],
        };
    }

    private static function early(string $message, int $line): ProgramFault
    {
        return new ProgramFault(\CodeMode\ErrorType::Syntax, "SyntaxError: {$message}", $line);
    }

    public static function line(Node\Node $node): int
    {
        return $node->getLocation()->getStart()->getLine();
    }
}
