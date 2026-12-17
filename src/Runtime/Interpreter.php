<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Builtins\IntlBuiltins;
use CodeMode\Interpreter\Builtins\NodeSurface;
use CodeMode\Interpreter\Parser\SourceParser;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsClosure;
use CodeMode\Interpreter\Values\JsDate;
use CodeMode\Interpreter\Values\JsError;
use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsIterator;
use CodeMode\Interpreter\Values\JsMap;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsPromise;
use CodeMode\Interpreter\Values\JsUndefined;
use CodeMode\Interpreter\Values\NativeFunction;
use Generator;
use Peast\Syntax\Node;
use WeakMap;

/**
 * The tree-walking evaluator. Statements return a Completion or null;
 * expressions return a JavaScript value. Each node evaluated is one step.
 */
final class Interpreter
{
    /** @var list<string> */
    public array $logs = [];

    /** @var array<int, JsPromise> rejected promises that nothing has handled yet, in the order of rejection */
    public array $unhandled = [];

    /**
     * True when the run has ended (SPEC.md rule 6.1): the result is being
     * serialized or the run failed. A console call keeps no line and a tool
     * call is not sent.
     */
    public bool $ended = false;

    /** True while the runner serializes the result (rule 6.3): a tool call is not sent and its promise never settles. */
    public bool $serializing = false;

    private Node\Node $current;

    /** @var WeakMap<Node\Node, mixed> per-node facts: hoisted names, block declarations */
    private WeakMap $facts;

    /** @var WeakMap<JsObject, array{0: string, 1: array<string, true>, 2: bool}>|null see surface() */
    private ?WeakMap $surface = null;

    private ShortCircuit $shortCircuit;

    /** @var \SplQueue<\Closure(): void> promise jobs, run in order */
    private \SplQueue $jobs;

    /** @var array<int, array{0: \Fiber<mixed, mixed, mixed, mixed>, 1: int}> async calls that wait in an await: fiber and its own call depth */
    private array $tasks = [];

    /** The call depth at the last suspension, read by switchTo(). */
    private int $suspendedDepth = 0;

    /** At most this many async calls can wait in an await at the same time. */
    public const MAX_WAITING = 4096;

    public function __construct(
        public readonly Realm $realm,
        public readonly Meter $meter,
        private readonly ToolGateway $gateway,
        public readonly string $sourceText = '',
    ) {
        $this->facts = new WeakMap;
        $this->shortCircuit = new ShortCircuit;
        $this->jobs = new \SplQueue;
        $meter->onOverflow = fn (): JsThrow => $this->error('RangeError', 'Maximum call stack size exceeded');
    }

    /**
     * Run the program to the end of the run (SPEC.md rule 6.1) and give
     * its top-level promise. The loop is node's: all promise jobs run, then
     * the bridge runs the next tool call that the program made, and its
     * result settles the call's promise. The run ends when no job and no
     * call is left. A ProgramFault or a host fault from the bridge leaves
     * at once.
     */
    public function runMain(Node\FunctionExpression|Node\ArrowFunctionExpression $function): JsPromise
    {
        $this->current = $function;
        $scope = new Scope;
        $scope->vars['this'] = JsUndefined::Value;
        $result = $this->call($this->makeClosure($function, $scope), JsUndefined::Value, []);
        $promise = $result instanceof JsPromise ? $result : $this->fulfilled($result);
        $this->handled($promise);
        while (true) {
            while (! $this->jobs->isEmpty()) {
                $this->runJob();
            }
            if (! $this->gateway->hasQueued()) {
                return $promise;
            }
            $this->gateway->runNext($this);
        }
    }

    /** Send the calls that are queued and within the cap, after the tool-call limit (rule 8.4). */
    public function flushCalls(): void
    {
        $this->ended = true;
        $this->gateway->flush($this);
    }

    /** Drop the queued calls: the run ended with limit or unsupported (rule 7.3). */
    public function dropCalls(): void
    {
        $this->ended = true;
        $this->gateway->drop();
    }

    /**
     * A program gave an object its prototype. When the chain holds an
     * Unavailable marker (globalThis), a write through the object must
     * check the chain (rules 13.4, 13.5). O(1): each object keeps whether
     * its chain has a marker. A marker that the program adds later
     * (defineProperty with get or set) sets the flag of the realm itself.
     */
    public function notePrototype(JsObject $object): void
    {
        $proto = $object->proto;
        if ($proto !== null && ($proto->guarded || $proto->inheritsGuard)) {
            $object->inheritsGuard = true;
            $this->realm->accessors = true;
        }
    }

    /** new X(...): an error that X makes has the position of this expression, as in V8. */
    private function newExpression(Node\NewExpression $node, Scope $scope): mixed
    {
        $callee = $this->evaluate($node->getCallee(), $scope);
        $arguments = $this->arguments($node->getArguments(), $scope);
        $this->current = $node;

        return $this->construct($callee, $arguments);
    }

    public function line(): int
    {
        return $this->current->getLocation()->getStart()->getLine();
    }

    /** Characters before the source on line 1 of the parsed text (the form 1 wrapper). */
    public int $columnShift = 0;

    /** The 1-based column of the current node in the source. */
    public function column(): int
    {
        $start = $this->current->getLocation()->getStart();

        return max(1, $start->getColumn() + 1 - ($start->getLine() === 1 ? $this->columnShift : 0));
    }

    // ---- Calls ----------------------------------------------------------

    /** @param  list<mixed>  $args */
    public function call(mixed $function, mixed $thisArg, array $args): mixed
    {
        if ($function instanceof NativeFunction) {
            $this->meter->enter();
            $this->chargeText($thisArg, $args);
            try {
                return ($function->impl)($this, $thisArg, $args);
            } finally {
                $this->meter->leave();
            }
        }
        if ($function instanceof JsClosure) {
            return $this->callClosure($function, $thisArg, $args);
        }

        throw $this->error('TypeError', $this->describeValue($function).' is not a function');
    }

    /**
     * A built-in can read all of a string argument in one step. The Meter
     * counts the bytes of string arguments as work, so the time limit
     * holds when each step is a costly string built-in.
     *
     * @param  list<mixed>  $args
     */
    private function chargeText(mixed $thisArg, array $args): void
    {
        $bytes = is_string($thisArg) ? strlen($thisArg) : 0;
        foreach ($args as $arg) {
            if (is_string($arg)) {
                $bytes += strlen($arg);
            }
        }
        if ($bytes > 64) {
            $this->meter->work($bytes);
        }
    }

    /** @param  list<mixed>  $args */
    public function construct(mixed $function, array $args): JsObject
    {
        if ($function instanceof NativeFunction && $function->construct !== null) {
            $this->meter->enter();
            $this->chargeText(null, $args);
            try {
                return ($function->construct)($this, $args);
            } finally {
                $this->meter->leave();
            }
        }
        if ($function instanceof JsClosure && ! $function->arrow && ! $function->async) {
            $prototype = $function->get('prototype');
            $object = new JsObject($prototype instanceof JsObject ? $prototype : $this->realm->objectProto);
            $this->notePrototype($object);
            $result = $this->callClosure($function, $object, $args);

            return $result instanceof JsObject ? $result : $object;
        }

        throw $this->error('TypeError', $this->describeValue($function).' is not a constructor');
    }

    /** @param  list<mixed>  $args */
    private function callClosure(JsClosure $function, mixed $thisArg, array $args): mixed
    {
        $this->meter->enter();
        try {
            $scope = new Scope($function->scope);
            $scope->function = true;
            if (! $function->arrow) {
                $scope->vars['this'] = $thisArg;
            }
            if (! $function->async) {
                return $this->runBody($function->node, $scope, $args);
            }

            return $this->startAsync($function, $scope, $args);
        } finally {
            $this->meter->leave();
        }
    }

    /** @param  list<mixed>  $args */
    private function runBody(Node\Function_|Node\ArrowFunctionExpression $node, Scope $scope, array $args): mixed
    {
        if ($this->hasParamDefaults($node)) {
            foreach ($node->getParams() as $param) {
                foreach ($this->patternNames($param) as $name) {
                    $scope->vars[$name] = Tdz::Value;
                }
            }
        }
        foreach ($node->getParams() as $index => $param) {
            if ($param instanceof Node\RestElement) {
                $this->bind($param->getArgument(), $this->realm->newArray(array_slice($args, $index)), $scope, 'let');
                break;
            }
            $this->bind($param, array_key_exists($index, $args) ? $args[$index] : JsUndefined::Value, $scope, 'let');
        }
        $body = $node->getBody();
        if (! $body instanceof Node\BlockStatement) {
            return $this->evaluate($body, $scope);
        }
        foreach ($this->varNames($body) as $name) {
            if (! array_key_exists($name, $scope->vars)) {
                $scope->vars[$name] = JsUndefined::Value;
            }
        }
        $this->declareBlock($body->getBody(), $scope);
        $completion = $this->executeList($body->getBody(), $scope);

        return $completion !== null && $completion->type === Completion::RETURN ? $completion->value : JsUndefined::Value;
    }

    /** True when a parameter has a default value or a pattern: then later parameters are in their TDZ while earlier defaults run. */
    private function hasParamDefaults(Node\Function_|Node\ArrowFunctionExpression $node): bool
    {
        foreach ($node->getParams() as $param) {
            if (! $param instanceof Node\Identifier) {
                return true;
            }
        }

        return false;
    }

    public function makeClosure(Node\Function_|Node\ArrowFunctionExpression $node, Scope $scope, string $name = ''): JsClosure
    {
        $arity = 0;
        foreach ($node->getParams() as $param) {
            if ($param instanceof Node\AssignmentPattern || $param instanceof Node\RestElement) {
                break;
            }
            $arity++;
        }
        $arrow = $node instanceof Node\ArrowFunctionExpression;
        $id = $arrow ? null : $node->getId();
        if ($id !== null && $node instanceof Node\FunctionExpression) {
            $scope = new Scope($scope);
        }
        $async = (bool) $node->getAsync();
        $closure = new JsClosure($async ? $this->realm->asyncFunctionProto : $this->realm->functionProto, $id?->getName() ?? $name, $arity, $node, $scope, $arrow, $async, $arrow || $async ? null : $this->realm->objectProto);
        if ($id !== null && $node instanceof Node\FunctionExpression) {
            $scope->declare($id->getName(), $closure, true);
        }

        return $closure;
    }

    private function thisValue(Scope $scope): mixed
    {
        return $this->lookup('this', $scope);
    }

    // ---- Statements -----------------------------------------------------

    /** @param  array<Node\Node>  $statements */
    private function executeList(array $statements, Scope $scope): ?Completion
    {
        foreach ($statements as $statement) {
            $completion = $this->execute($statement, $scope);
            if ($completion !== null) {
                return $completion;
            }
        }

        return null;
    }

    private function execute(Node\Node $node, Scope $scope): ?Completion
    {
        $this->meter->step();
        $this->current = $node;

        return match ($node::class) {
            Node\ExpressionStatement::class => $this->expressionStatement($node, $scope),
            Node\VariableDeclaration::class => $this->variableDeclaration($node, $scope),
            Node\FunctionDeclaration::class => $this->blockFunction($node, $scope),
            Node\EmptyStatement::class, Node\DebuggerStatement::class => null,
            Node\ReturnStatement::class => Completion::return($node->getArgument() === null ? JsUndefined::Value : $this->evaluate($node->getArgument(), $scope)),
            Node\IfStatement::class => $this->ifStatement($node, $scope),
            Node\BlockStatement::class => $this->executeList($node->getBody(), $this->blockScope($node->getBody(), $scope)),
            Node\ForStatement::class, Node\ForOfStatement::class, Node\ForInStatement::class, Node\WhileStatement::class, Node\DoWhileStatement::class => $this->loop($node, $scope, []),
            Node\LabeledStatement::class => $this->labeledStatement($node, $scope),
            Node\BreakStatement::class => Completion::break($node->getLabel()?->getName()),
            Node\ContinueStatement::class => Completion::continue($node->getLabel()?->getName()),
            Node\ThrowStatement::class => throw new JsThrow($this->evaluate($node->getArgument(), $scope)),
            Node\TryStatement::class => $this->tryStatement($node, $scope),
            Node\SwitchStatement::class => $this->switchStatement($node, $scope),
            default => throw ProgramFault::unsupported('The statement '.$node->getType(), $this->line()),
        };
    }

    /** @param  list<string>  $labels  the labels of the loop */
    private function loop(Node\Node $node, Scope $scope, array $labels): ?Completion
    {
        return match ($node::class) {
            Node\ForStatement::class => $this->forStatement($node, $scope, $labels),
            Node\ForOfStatement::class => $this->forEachStatement($node, $scope, $this->iterateLive($this->iterableOf($node->getRight(), $scope)), $labels),
            Node\ForInStatement::class => $this->forEachStatement($node, $scope, $this->forInWalk($this->evaluate($node->getRight(), $scope)), $labels),
            Node\WhileStatement::class => $this->whileStatement($node, $scope, $labels),
            Node\DoWhileStatement::class => $this->doWhileStatement($node, $scope, $labels),
        };
    }

    /**
     * label: statement. A loop gets its labels, so that continue label goes
     * on with it; break label ends the labeled statement.
     */
    private function labeledStatement(Node\LabeledStatement $node, Scope $scope): ?Completion
    {
        $labels = [];
        $body = $node;
        while ($body instanceof Node\LabeledStatement) {
            $labels[] = $body->getLabel()->getName();
            $body = $body->getBody();
        }
        $this->current = $body;
        $completion = match ($body::class) {
            Node\ForStatement::class, Node\ForOfStatement::class, Node\ForInStatement::class, Node\WhileStatement::class, Node\DoWhileStatement::class => $this->loop($body, $scope, $labels),
            default => $this->execute($body, $scope),
        };
        if ($completion !== null && $completion->type === Completion::BREAK && $completion->label !== null && in_array($completion->label, $labels, true)) {
            return null;
        }

        return $completion;
    }

    /**
     * What a loop does after its body: null to go on, false to end, or the
     * completion to end with (a return, or a break or continue for an
     * outer label).
     *
     * @param  list<string>  $labels
     */
    private function afterBody(?Completion $completion, array $labels): Completion|false|null
    {
        if ($completion === null) {
            return null;
        }
        $mine = $completion->label === null || in_array($completion->label, $labels, true);
        if ($completion->type === Completion::CONTINUE && $mine) {
            return null;
        }
        if ($completion->type === Completion::BREAK && $mine) {
            return false;
        }

        return $completion;
    }

    private function expressionStatement(Node\ExpressionStatement $node, Scope $scope): null
    {
        $this->evaluate($node->getExpression(), $scope);

        return null;
    }

    private function variableDeclaration(Node\VariableDeclaration $node, Scope $scope): null
    {
        $kind = $node->getKind();
        foreach ($node->getDeclarations() as $declarator) {
            $init = $declarator->getInit();
            if ($init === null) {
                if ($kind !== 'var') {
                    $this->bind($declarator->getId(), JsUndefined::Value, $scope, $kind);
                }

                continue;
            }
            $value = $this->evaluateNamed($init, $declarator->getId(), $scope);
            if ($declarator->getId() instanceof Node\ArrayPattern && $value instanceof JsObject && ! $value instanceof JsArray && ! $value instanceof JsMap && ! $value instanceof JsIterator) {
                throw $this->error('TypeError', $this->nodeText($init).' is not iterable');
            }
            $this->bind($declarator->getId(), $value, $scope, $kind);
        }

        return null;
    }

    private function ifStatement(Node\IfStatement $node, Scope $scope): ?Completion
    {
        if (Conv::truthy($this->evaluate($node->getTest(), $scope))) {
            return $this->execute($node->getConsequent(), $scope);
        }
        $alternate = $node->getAlternate();

        return $alternate === null ? null : $this->execute($alternate, $scope);
    }

    /** @param  list<string>  $labels */
    private function forStatement(Node\ForStatement $node, Scope $scope, array $labels): ?Completion
    {
        $init = $node->getInit();
        $loopScope = $scope;
        $perIteration = [];
        if ($init instanceof Node\VariableDeclaration && $init->getKind() !== 'var') {
            $loopScope = new Scope($scope);
            $this->declareBlock([$init], $loopScope);
            $this->variableDeclaration($init, $loopScope);
            if ($init->getKind() === 'let') {
                $perIteration = array_keys($loopScope->vars);
            }
        } elseif ($init instanceof Node\VariableDeclaration) {
            $this->variableDeclaration($init, $scope);
        } elseif ($init !== null) {
            $this->evaluate($init, $scope);
        }
        $test = $node->getTest();
        $update = $node->getUpdate();
        $body = $node->getBody();
        while (true) {
            if ($perIteration !== []) {
                $loopScope = $this->copyScope($loopScope, $perIteration);
            }
            if ($test !== null && ! Conv::truthy($this->evaluate($test, $loopScope))) {
                return null;
            }
            $after = $this->afterBody($this->execute($body, $loopScope), $labels);
            if ($after !== null) {
                return $after ?: null;
            }
            if ($perIteration !== []) {
                $loopScope = $this->copyScope($loopScope, $perIteration);
            }
            if ($update !== null) {
                $this->evaluate($update, $loopScope);
            }
            $this->meter->step();
        }
    }

    /** @param  list<string>  $names */
    private function copyScope(Scope $from, array $names): Scope
    {
        $copy = new Scope($from->parent);
        foreach ($names as $name) {
            $copy->vars[$name] = $from->vars[$name];
        }

        return $copy;
    }

    /**
     * @param  iterable<mixed>  $values
     * @param  list<string>  $labels
     */
    private function forEachStatement(Node\ForOfStatement|Node\ForInStatement $node, Scope $scope, iterable $values, array $labels): ?Completion
    {
        $left = $node->getLeft();
        $body = $node->getBody();
        foreach ($values as $value) {
            $iterationScope = $scope;
            if ($left instanceof Node\VariableDeclaration) {
                $kind = $left->getKind();
                if ($kind !== 'var') {
                    $iterationScope = new Scope($scope);
                }
                $this->bind($left->getDeclarations()[0]->getId(), $value, $iterationScope, $kind);
            } else {
                $this->bind($left, $value, $scope, null);
            }
            $after = $this->afterBody($this->execute($body, $iterationScope), $labels);
            if ($after !== null) {
                return $after ?: null;
            }
        }

        return null;
    }

    /** @param  list<string>  $labels */
    private function whileStatement(Node\WhileStatement $node, Scope $scope, array $labels): ?Completion
    {
        while (Conv::truthy($this->evaluate($node->getTest(), $scope))) {
            $after = $this->afterBody($this->execute($node->getBody(), $scope), $labels);
            if ($after !== null) {
                return $after ?: null;
            }
        }

        return null;
    }

    /** @param  list<string>  $labels */
    private function doWhileStatement(Node\DoWhileStatement $node, Scope $scope, array $labels): ?Completion
    {
        do {
            $after = $this->afterBody($this->execute($node->getBody(), $scope), $labels);
            if ($after !== null) {
                return $after ?: null;
            }
        } while (Conv::truthy($this->evaluate($node->getTest(), $scope)));

        return null;
    }

    private function tryStatement(Node\TryStatement $node, Scope $scope): ?Completion
    {
        $completion = null;
        $thrown = null;
        try {
            $completion = $this->execute($node->getBlock(), $scope);
        } catch (JsThrow $caught) {
            $handler = $node->getHandler();
            if ($handler === null) {
                $thrown = $caught;
            } else {
                try {
                    $catchScope = new Scope($scope);
                    if ($handler->getParam() !== null) {
                        $this->bind($handler->getParam(), $caught->value, $catchScope, 'let');
                    }
                    $completion = $this->execute($handler->getBody(), $catchScope);
                } catch (JsThrow $again) {
                    $thrown = $again;
                }
            }
        }
        $finalizer = $node->getFinalizer();
        if ($finalizer !== null) {
            $finalCompletion = $this->execute($finalizer, $scope);
            if ($finalCompletion !== null) {
                return $finalCompletion;
            }
        }
        if ($thrown !== null) {
            throw $thrown;
        }

        return $completion;
    }

    private function switchStatement(Node\SwitchStatement $node, Scope $scope): ?Completion
    {
        $value = $this->evaluate($node->getDiscriminant(), $scope);
        $cases = $node->getCases();
        $statements = [];
        foreach ($cases as $case) {
            array_push($statements, ...$case->getConsequent());
        }
        $switchScope = $this->blockScope($statements, $scope);
        $start = null;
        foreach ($cases as $index => $case) {
            if ($case->getTest() !== null && Conv::strictEquals($value, $this->evaluate($case->getTest(), $switchScope))) {
                $start = $index;
                break;
            }
        }
        if ($start === null) {
            foreach ($cases as $index => $case) {
                if ($case->getTest() === null) {
                    $start = $index;
                }
            }
        }
        if ($start === null) {
            return null;
        }
        for ($i = $start, $count = count($cases); $i < $count; $i++) {
            $completion = $this->executeList($cases[$i]->getConsequent(), $switchScope);
            if ($completion !== null) {
                return $completion->type === Completion::BREAK && $completion->label === null ? null : $completion;
            }
        }

        return null;
    }

    // ---- Declarations and bindings -------------------------------------

    /**
     * A scope for a block: a new one when the block declares let, const or
     * functions, else the outer scope.
     *
     * @param  array<Node\Node>  $statements
     */
    private function blockScope(array $statements, Scope $scope): Scope
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Node\FunctionDeclaration || ($statement instanceof Node\VariableDeclaration && $statement->getKind() !== 'var')) {
                $inner = new Scope($scope);
                $this->declareBlock($statements, $inner);

                return $inner;
            }
        }

        return $scope;
    }

    /**
     * Put let and const names in their dead zone and create function
     * declarations, so that both are visible in the whole block.
     *
     * @param  array<Node\Node>  $statements
     */
    private function declareBlock(array $statements, Scope $scope): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Node\VariableDeclaration && $statement->getKind() !== 'var') {
                foreach ($statement->getDeclarations() as $declarator) {
                    foreach ($this->patternNames($declarator->getId()) as $name) {
                        $scope->vars[$name] = Tdz::Value;
                    }
                }
            } elseif ($statement instanceof Node\FunctionDeclaration) {
                $scope->vars[$statement->getId()->getName()] = $this->makeClosure($statement, $scope);
            }
        }
    }

    /** A function declaration runs: it was created when its block started (strict code, no Annex B.3.3). */
    private function blockFunction(Node\FunctionDeclaration $node, Scope $scope): null
    {
        return null;
    }

    /**
     * The var names of a function body, without nested functions.
     *
     * @return list<string>
     */
    private function varNames(Node\BlockStatement $body): array
    {
        if (! isset($this->facts[$body])) {
            $names = [];
            $this->collectVarNames($body, $names);
            $this->facts[$body] = array_keys($names);
        }

        return $this->facts[$body];
    }

    /** @param  array<string, true>  $names */
    private function collectVarNames(?Node\Node $node, array &$names): void
    {
        if ($node === null || $node instanceof Node\Function_ || $node instanceof Node\ArrowFunctionExpression || $node instanceof Node\Expression) {
            return;
        }
        if ($node instanceof Node\VariableDeclaration) {
            if ($node->getKind() === 'var') {
                foreach ($node->getDeclarations() as $declarator) {
                    foreach ($this->patternNames($declarator->getId()) as $name) {
                        $names[$name] = true;
                    }
                }
            }

            return;
        }
        $children = match ($node::class) {
            Node\BlockStatement::class => $node->getBody(),
            Node\IfStatement::class => [$node->getConsequent(), $node->getAlternate()],
            Node\ForStatement::class => [$node->getInit(), $node->getBody()],
            Node\ForInStatement::class, Node\ForOfStatement::class => [$node->getLeft(), $node->getBody()],
            Node\WhileStatement::class, Node\DoWhileStatement::class => [$node->getBody()],
            Node\TryStatement::class => [$node->getBlock(), $node->getHandler()?->getBody(), $node->getFinalizer()],
            Node\SwitchStatement::class => array_merge(...array_map(static fn (Node\SwitchCase $case): array => $case->getConsequent(), $node->getCases())),
            default => [],
        };
        foreach ($children as $child) {
            $this->collectVarNames($child, $names);
        }
    }

    /** @return list<string> */
    private function patternNames(Node\Node $pattern): array
    {
        return match (true) {
            $pattern instanceof Node\Identifier => [$pattern->getName()],
            $pattern instanceof Node\AssignmentPattern => $this->patternNames($pattern->getLeft()),
            $pattern instanceof Node\RestElement => $this->patternNames($pattern->getArgument()),
            $pattern instanceof Node\ArrayPattern => array_merge([], ...array_map(fn (?Node\Node $element): array => $element === null ? [] : $this->patternNames($element), $pattern->getElements())),
            $pattern instanceof Node\ObjectPattern => array_merge([], ...array_map(fn (Node\Node $property): array => $this->patternNames($property instanceof Node\Property ? $property->getValue() : $property), $pattern->getProperties())),
            default => [],
        };
    }

    /**
     * Bind a value to a pattern. Kind is let, const, var for a declaration,
     * or null for an assignment.
     */
    private function bind(Node\Node $target, mixed $value, Scope $scope, ?string $kind): void
    {
        switch ($target::class) {
            case Node\Identifier::class:
                $name = $target->getName();
                if ($kind === null) {
                    $this->assignName($name, $value, $scope);
                } elseif ($kind === 'var') {
                    $owner = $scope->find($name) ?? $scope;
                    $owner->vars[$name] = $value;
                } else {
                    $scope->declare($name, $value, $kind === 'const');
                }

                return;
            case Node\MemberExpression::class:
                [$object, $key] = $this->memberReference($target, $scope);
                $this->assignProperty($object, $key, $value, $scope);

                return;
            case Node\ParenthesizedExpression::class:
                $this->bind($target->getExpression(), $value, $scope, $kind);

                return;
            case Node\AssignmentPattern::class:
                if ($value === JsUndefined::Value) {
                    $value = $this->evaluateNamed($target->getRight(), $target->getLeft(), $scope);
                }
                $this->bind($target->getLeft(), $value, $scope, $kind);

                return;
            case Node\ArrayPattern::class:
                if ($value === null || $value === JsUndefined::Value) {
                    throw $this->error('TypeError', $this->describeValue($value).' is not iterable (cannot read property Symbol(Symbol.iterator))');
                }
                $items = $this->iterate($value);
                foreach ($target->getElements() as $index => $element) {
                    if ($element instanceof Node\RestElement) {
                        $this->bind($element->getArgument(), $this->realm->newArray(array_slice($items, $index)), $scope, $kind);
                        break;
                    }
                    if ($element !== null) {
                        $this->bind($element, array_key_exists($index, $items) ? $items[$index] : JsUndefined::Value, $scope, $kind);
                    }
                }

                return;
            case Node\ObjectPattern::class:
                if ($value === null || $value === JsUndefined::Value) {
                    $shown = $this->describeValue($value);
                    $first = $target->getProperties()[0] ?? null;
                    if ($first instanceof Node\Property && ! $first->getComputed()) {
                        $key = $first->getKey();
                        $name = $key instanceof Node\Identifier ? $key->getName() : ($key instanceof Node\StringLiteral ? $key->getValue() : null);
                        if ($name !== null) {
                            throw $this->error('TypeError', "Cannot destructure property '{$name}' of '{$shown}' as it is {$shown}.");
                        }
                    }

                    throw $this->error('TypeError', "Cannot destructure '{$shown}' as it is {$shown}.");
                }
                $used = [];
                foreach ($target->getProperties() as $property) {
                    if ($property instanceof Node\RestElement) {
                        $rest = $this->realm->newObject();
                        if ($value instanceof JsObject) {
                            foreach ($this->ownEntries($value) as [$key, $item]) {
                                if (! isset($used[$key])) {
                                    $rest->set(Conv::key($key), $item);
                                }
                            }
                        }
                        $this->bind($property->getArgument(), $rest, $scope, $kind);
                        break;
                    }
                    $key = $this->propertyKey($property, $scope);
                    $used[(string) $key] = true;
                    $this->bind($property->getValue(), $this->getProperty($value, $key), $scope, $kind);
                }

                return;
        }

        throw ProgramFault::unsupported('This assignment target', $this->line(), 'Assign to a variable, a property or a destructuring pattern.');
    }

    private function assignName(string $name, mixed $value, Scope $scope): void
    {
        $owner = $scope->find($name);
        if ($owner === null) {
            if ($this->realm->global->hasOwn($name)) {
                if (isset($this->realm->global->readonly[$name])) {
                    throw $this->error('TypeError', "Cannot assign to read only property '{$name}' of object '#<Object>'");
                }
                $this->realm->global->set($name, $value);

                return;
            }
            if ($name === 'arguments') {
                throw ProgramFault::unsupported('arguments', $this->line());
            }

            // Strict mode (SPEC.md rule 3.2): an assignment to an undeclared name is a ReferenceError.
            throw $this->error('ReferenceError', "{$name} is not defined");
        }
        if (isset($owner->consts[$name])) {
            throw $this->error('TypeError', 'Assignment to constant variable.');
        }
        if ($owner->vars[$name] === Tdz::Value) {
            throw $this->error('ReferenceError', "Cannot access '{$name}' before initialization");
        }
        $owner->vars[$name] = $value;
    }

    private function lookup(string $name, Scope $scope): mixed
    {
        $owner = $scope->find($name);
        if ($owner !== null) {
            $value = $owner->vars[$name];
            if ($value === Tdz::Value) {
                throw $this->error('ReferenceError', "Cannot access '{$name}' before initialization");
            }

            return $value;
        }
        if ($this->realm->global->hasOwn($name)) {
            return $this->realm->global->getOwn($name);
        }
        if ($name === 'arguments') {
            // Every program runs inside a function, so node has an arguments object here.
            throw ProgramFault::unsupported('arguments', $this->line());
        }

        throw $this->error('ReferenceError', "{$name} is not defined");
    }

    // ---- Expressions ----------------------------------------------------

    public function evaluate(Node\Node $node, Scope $scope): mixed
    {
        $this->meter->step();

        return match ($node::class) {
            Node\Identifier::class => $this->lookup($node->getName(), $scope),
            Node\NumericLiteral::class => Conv::num($node->getValue()),
            Node\StringLiteral::class => Conv::cookIfNeeded($node->getValue(), substr($node->getRaw(), 1, -1)),
            Node\BooleanLiteral::class => (bool) $node->getValue(),
            Node\NullLiteral::class => null,
            Node\TemplateLiteral::class => $this->templateLiteral($node, $scope),
            Node\RegExpLiteral::class => $this->realm->newRegExp($node->getPattern(), $node->getFlags()),
            Node\ArrayExpression::class => $this->arrayLiteral($node, $scope),
            Node\ObjectExpression::class => $this->objectLiteral($node, $scope),
            Node\FunctionExpression::class, Node\ArrowFunctionExpression::class => $this->makeClosure($node, $scope),
            Node\UnaryExpression::class => $this->unary($node, $scope),
            Node\BinaryExpression::class => $this->binary($node->getOperator(), $this->evaluate($node->getLeft(), $scope), $this->evaluate($node->getRight(), $scope)),
            Node\LogicalExpression::class => $this->logical($node, $scope),
            Node\AssignmentExpression::class => $this->assignment($node, $scope),
            Node\UpdateExpression::class => $this->update($node, $scope),
            Node\ConditionalExpression::class => $this->evaluate(Conv::truthy($this->evaluate($node->getTest(), $scope)) ? $node->getConsequent() : $node->getAlternate(), $scope),
            Node\CallExpression::class => $this->callExpression($node, $scope),
            Node\NewExpression::class => $this->newExpression($node, $scope),
            Node\MemberExpression::class => $this->memberExpression($node, $scope),
            Node\ChainExpression::class => $this->chain($node, $scope),
            Node\SequenceExpression::class => $this->sequence($node, $scope),
            Node\AwaitExpression::class => $this->await($this->evaluate($node->getArgument(), $scope)),
            Node\ParenthesizedExpression::class => $this->evaluate($node->getExpression(), $scope),
            Node\ThisExpression::class => $this->thisValue($scope),
            default => throw ProgramFault::unsupported('The expression '.$node->getType(), $node->getLocation()->getStart()->getLine()),
        };
    }

    /** Evaluate an initializer; an anonymous function takes the name of its target. */
    private function evaluateNamed(Node\Node $init, Node\Node $target, Scope $scope): mixed
    {
        while ($init instanceof Node\ParenthesizedExpression) {
            $init = $init->getExpression();
        }
        if ($target instanceof Node\Identifier && ($init instanceof Node\ArrowFunctionExpression || ($init instanceof Node\FunctionExpression && $init->getId() === null))) {
            $this->meter->step();

            return $this->makeClosure($init, $scope, $target->getName());
        }

        return $this->evaluate($init, $scope);
    }

    private function templateLiteral(Node\TemplateLiteral $node, Scope $scope): string
    {
        $quasis = $node->getQuasis();
        $text = '';
        foreach ($node->getExpressions() as $index => $expression) {
            $text = Utf16::concat(Utf16::concat($text, Conv::cookIfNeeded($quasis[$index]->getValue(), $quasis[$index]->getRawValue())), $this->toStr($this->evaluate($expression, $scope)));
            if (strlen($text) > 65536) {
                $this->meter->reserve(strlen($text));
            }
        }

        $last = $quasis[count($quasis) - 1];

        return Utf16::concat($text, Conv::cookIfNeeded($last->getValue(), $last->getRawValue()));
    }

    private function arrayLiteral(Node\ArrayExpression $node, Scope $scope): JsArray
    {
        $items = [];
        $index = 0;
        foreach ($node->getElements() as $element) {
            if ($element === null) {
                $index++;

                continue;
            }
            if ($element instanceof Node\SpreadElement) {
                $spread = $this->iterate($this->evaluate($element->getArgument(), $scope));
                $this->meter->reserve(count($spread) * Meter::LIST_ITEM_BYTES);
                foreach ($spread as $item) {
                    $items[$index++] = $item;
                }

                continue;
            }
            $items[$index++] = $this->evaluate($element, $scope);
        }

        return new JsArray($this->realm->arrayProto, $items, $index);
    }

    private function objectLiteral(Node\ObjectExpression $node, Scope $scope): JsObject
    {
        $object = $this->realm->newObject();
        foreach ($node->getProperties() as $property) {
            if ($property instanceof Node\SpreadElement) {
                $source = $this->evaluate($property->getArgument(), $scope);
                foreach ($this->ownEntries($source) as [$key, $value]) {
                    $this->meter->step();
                    $object->set(Conv::key($key), $value);
                }

                continue;
            }
            $key = $this->propertyKey($property, $scope);
            $valueNode = $property->getValue();
            if ($key === '__proto__' && ! $property->getComputed() && ! $property->getShorthand() && ! $property->getMethod() && $property->getKind() === 'init') {
                $proto = $this->evaluate($valueNode, $scope);
                if ($proto instanceof JsObject || $proto === null) {
                    $object->proto = $proto;
                    $this->notePrototype($object);
                }

                continue;
            }
            $value = ($valueNode instanceof Node\FunctionExpression || $valueNode instanceof Node\ArrowFunctionExpression) && ! ($valueNode instanceof Node\FunctionExpression && $valueNode->getId() !== null)
                ? $this->makeClosure($valueNode, $scope, (string) $key)
                : $this->evaluate($valueNode, $scope);
            if ($property->getMethod() && $value instanceof JsClosure) {
                // The source text of a method is the whole definition: async, the name or [key], the parameters and the body.
                $value->textNode = $property;
            }
            $object->set($key, $value);
        }

        return $object;
    }

    private function propertyKey(Node\Property $property, Scope $scope): int|string
    {
        $key = $property->getKey();
        if ($property->getComputed()) {
            return $this->toKey($this->evaluate($key, $scope));
        }

        return match (true) {
            $key instanceof Node\Identifier => $key->getName(),
            $key instanceof Node\StringLiteral => Conv::key(Conv::cookIfNeeded($key->getValue(), substr($key->getRaw(), 1, -1))),
            $key instanceof Node\NumericLiteral => Conv::numberKey(Conv::num($key->getValue())),
            default => $this->toKey($this->evaluate($key, $scope)),
        };
    }

    private function unary(Node\UnaryExpression $node, Scope $scope): mixed
    {
        $operator = $node->getOperator();
        $argument = $node->getArgument();
        if ($operator === 'typeof' && $argument instanceof Node\Identifier && $scope->find($argument->getName()) === null && ! $this->realm->global->hasOwn($argument->getName())) {
            if ($argument->getName() === 'arguments') {
                throw ProgramFault::unsupported('arguments', $this->line());
            }

            return 'undefined';
        }
        if ($operator === 'delete') {
            while ($argument instanceof Node\ParenthesizedExpression || $argument instanceof Node\ChainExpression) {
                $argument = $argument->getExpression();
            }
            if ($argument instanceof Node\MemberExpression) {
                try {
                    [$object, $key] = $this->memberReference($argument, $scope);
                } catch (ShortCircuit) {
                    return true;
                }
                if ($object instanceof JsFunction && ($key === 'length' || $key === 'name')) {
                    throw ProgramFault::unsupported("delete of a function's {$key}", $this->line(), 'Keep the function as it is.');
                }
                $fixed = $object instanceof JsObject
                    ? $object->hasOwn($key) && ! $this->isConfigurable($object, $key)
                    : is_string($object) && ($key === 'length' || (is_int($key) && $key >= 0 && $key < Utf16::length($object)));
                if ($fixed) {
                    throw $this->error('TypeError', "Cannot delete property '".Text::cut((string) $key)."' of ".($object instanceof JsObject ? $this->objectLabel($object) : $this->describeValue($object)));
                }

                if (! $object instanceof JsObject) {
                    return true;
                }
                if (is_string($key) && isset($this->surface()[$object][1][$key])) {
                    // The program removed a member of a built-in: node does not have it now either.
                    $entry = $this->surface[$object];
                    unset($entry[1][$key]);
                    $this->surface[$object] = $entry;
                }

                return $object->delete($key);
            }
            $this->evaluate($argument, $scope);

            return true;
        }
        $value = $this->evaluate($argument, $scope);

        return match ($operator) {
            '!' => ! Conv::truthy($value),
            '-' => $this->negate($this->toNum($value)),
            '+' => $this->toNum($value),
            '~' => ~Conv::toInt32($this->toNum($value)),
            'typeof' => $value === $this->realm->functionProto ? 'function' : Conv::typeOf($value),
            'void' => JsUndefined::Value,
            default => throw ProgramFault::unsupported("The operator {$operator}", $this->line(), 'Use the common operators.'),
        };
    }

    private function negate(int|float $n): int|float
    {
        return $n === 0 ? -0.0 : -$n;
    }

    public function binary(string $operator, mixed $left, mixed $right): mixed
    {
        switch ($operator) {
            case '+':
                if (is_int($left) && is_int($right)) {
                    return Conv::num($left + $right);
                }
                $left = $this->toPrimitive($left);
                $right = $this->toPrimitive($right);
                if (is_string($left) || is_string($right)) {
                    $left = $this->toStr($left);
                    $right = $this->toStr($right);
                    if (strlen($left) + strlen($right) > 65536) {
                        $this->meter->reserve(strlen($left) + strlen($right));
                    }

                    return Utf16::concat($left, $right);
                }

                return $this->arithmetic('+', Conv::primitiveToNumber($left), Conv::primitiveToNumber($right));
            case '-':
            case '*':
            case '/':
            case '%':
            case '**':
                return $this->arithmetic($operator, $this->toNum($left), $this->toNum($right));
            case '===':
                return Conv::strictEquals($left, $right);
            case '!==':
                return ! Conv::strictEquals($left, $right);
            case '==':
                return $this->looseEquals($left, $right);
            case '!=':
                return ! $this->looseEquals($left, $right);
            case '<':
                return $this->lessThan($left, $right) === true;
            case '>':
                return $this->lessThan($right, $left) === true;
            case '<=':
                return $this->lessThan($right, $left) === false;
            case '>=':
                return $this->lessThan($left, $right) === false;
            case '&':
                return Conv::toInt32($this->toNum($left)) & Conv::toInt32($this->toNum($right));
            case '|':
                return Conv::toInt32($this->toNum($left)) | Conv::toInt32($this->toNum($right));
            case '^':
                return Conv::toInt32($this->toNum($left)) ^ Conv::toInt32($this->toNum($right));
            case '<<':
                return Conv::toInt32(Conv::toInt32($this->toNum($left)) << (Conv::toUint32($this->toNum($right)) & 31));
            case '>>':
                return Conv::toInt32($this->toNum($left)) >> (Conv::toUint32($this->toNum($right)) & 31);
            case '>>>':
                return Conv::toUint32($this->toNum($left)) >> (Conv::toUint32($this->toNum($right)) & 31);
            case 'in':
                if (! $right instanceof JsObject) {
                    throw $this->error('TypeError', "Cannot use 'in' operator to search for '".Text::cut($this->toStr($left))."' in ".(is_string($right) ? Text::cut($right) : $this->describeValue($right)));
                }

                $key = $this->toKey($left);
                $this->guardExistence($right, $key, 'in');

                return $right->has($key);
            case 'instanceof':
                return $this->instanceOf($left, $right);
        }

        throw ProgramFault::unsupported("The operator {$operator}", $this->line(), 'Use the common operators.');
    }

    public function arithmetic(string $operator, int|float $x, int|float $y): int|float
    {
        switch ($operator) {
            case '+':
                return is_int($x) && is_int($y) ? Conv::num($x + $y) : $x + $y;
            case '-':
                return is_int($x) && is_int($y) ? Conv::num($x - $y) : $x - $y;
            case '*':
                $result = $x * $y;
                if ($result === 0 && ($x < 0 || $y < 0)) {
                    return -0.0;
                }

                return is_int($result) ? Conv::num($result) : $result;
            case '/':
                return Conv::normalizeFloat(fdiv((float) $x, (float) $y));
            case '%':
                if (is_int($x) && is_int($y) && $y !== 0) {
                    $result = $x % $y;

                    return $result === 0 && $x < 0 ? -0.0 : $result;
                }

                return Conv::normalizeFloat(fmod((float) $x, (float) $y));
            default:
                if (is_nan((float) $y)) {
                    return NAN;
                }
                if ($y == 0) {
                    return 1;
                }
                if (is_infinite((float) $y) && abs($x) == 1) {
                    return NAN;
                }
                if ($y == 0.5) {
                    // V8 math::pow (rule 13.11): x ** 0.5 is sqrt(x + 0), and Infinity for -Infinity.
                    return is_infinite((float) $x) ? INF : Conv::normalizeFloat(sqrt(((float) $x) + 0.0));
                }
                if (is_int($x) && is_int($y) && $y > 0) {
                    $result = $x ** $y;
                    if (is_int($result) && $result <= 9007199254740992 && $result >= -9007199254740992) {
                        return Conv::num($result);
                    }
                    // Past 2^53 the exact power is not a double, and past PHP_INT_MAX PHP multiplies in
                    // floats; V8 calls pow(), which can round otherwise (rule 13.11).
                }

                if ($y == 2) {
                    return Conv::normalizeFloat(((float) $x) * ((float) $x));
                }

                return Conv::normalizeFloat(((float) $x) ** ((float) $y));
        }
    }

    /** Abstract relational comparison: null when a NaN is involved. */
    private function lessThan(mixed $left, mixed $right): ?bool
    {
        if (is_int($left) && is_int($right)) {
            return $left < $right;
        }
        $left = $this->toPrimitive($left, 'number');
        $right = $this->toPrimitive($right, 'number');
        if (is_string($left) && is_string($right)) {
            $this->meter->work(min(strlen($left), strlen($right)));

            return strcmp(Utf16::sortKey($left), Utf16::sortKey($right)) < 0;
        }
        $x = Conv::primitiveToNumber($left);
        $y = Conv::primitiveToNumber($right);
        if (is_nan((float) $x) || is_nan((float) $y)) {
            return null;
        }

        return $x < $y;
    }

    public function looseEquals(mixed $left, mixed $right): bool
    {
        $leftNullish = $left === null || $left === JsUndefined::Value;
        $rightNullish = $right === null || $right === JsUndefined::Value;
        if ($leftNullish || $rightNullish) {
            return $leftNullish && $rightNullish;
        }
        if (Conv::isNumber($left) && Conv::isNumber($right)) {
            return $left == $right;
        }
        if (gettype($left) === gettype($right)) {
            return $left === $right;
        }
        if (is_bool($left)) {
            return $this->looseEquals((int) $left, $right);
        }
        if (is_bool($right)) {
            return $this->looseEquals($left, (int) $right);
        }
        if (is_string($left) && Conv::isNumber($right)) {
            return Conv::stringToNumber($left) == $right;
        }
        if (Conv::isNumber($left) && is_string($right)) {
            return $left == Conv::stringToNumber($right);
        }
        if ($left instanceof JsObject && ! $right instanceof JsObject) {
            return $this->looseEquals($this->toPrimitive($left), $right);
        }
        if ($right instanceof JsObject && ! $left instanceof JsObject) {
            return $this->looseEquals($left, $this->toPrimitive($right));
        }

        return false;
    }

    private function instanceOf(mixed $value, mixed $constructor): bool
    {
        if (! $constructor instanceof JsFunction) {
            throw $this->error('TypeError', "Right-hand side of 'instanceof' is not callable");
        }
        $prototype = $constructor->get('prototype');
        if (! $value instanceof JsObject || ! $prototype instanceof JsObject) {
            return false;
        }
        for ($object = $value->proto; $object !== null; $object = $object->proto) {
            if ($object === $prototype) {
                return true;
            }
        }

        return false;
    }

    private function logical(Node\LogicalExpression $node, Scope $scope): mixed
    {
        $left = $this->evaluate($node->getLeft(), $scope);

        return match ($node->getOperator()) {
            '&&' => Conv::truthy($left) ? $this->evaluate($node->getRight(), $scope) : $left,
            '||' => Conv::truthy($left) ? $left : $this->evaluate($node->getRight(), $scope),
            default => $left === null || $left === JsUndefined::Value ? $this->evaluate($node->getRight(), $scope) : $left,
        };
    }

    private function assignment(Node\AssignmentExpression $node, Scope $scope): mixed
    {
        $operator = $node->getOperator();
        $target = $node->getLeft();
        while ($target instanceof Node\ParenthesizedExpression) {
            $target = $target->getExpression();
        }
        if ($operator === '=') {
            $value = $this->evaluateNamed($node->getRight(), $target, $scope);
            $this->bind($target, $value, $scope, null);

            return $value;
        }
        if ($target instanceof Node\MemberExpression) {
            [$object, $key] = $this->memberReference($target, $scope);
            $current = $this->getProperty($object, $key);
            $write = fn (mixed $value) => $this->assignProperty($object, $key, $value, $scope);
        } elseif ($target instanceof Node\Identifier) {
            $current = $this->lookup($target->getName(), $scope);
            $write = fn (mixed $value) => $this->assignName($target->getName(), $value, $scope);
        } else {
            throw ProgramFault::unsupported('This assignment target', $this->line(), 'Assign to a variable or a property.');
        }
        if ($operator === '&&=' || $operator === '||=' || $operator === '??=') {
            $assign = match ($operator) {
                '&&=' => Conv::truthy($current),
                '||=' => ! Conv::truthy($current),
                default => $current === null || $current === JsUndefined::Value,
            };
            if (! $assign) {
                return $current;
            }
            $value = $this->evaluateNamed($node->getRight(), $target, $scope);
            $write($value);

            return $value;
        }
        $value = $this->binary(substr($operator, 0, -1), $current, $this->evaluate($node->getRight(), $scope));
        $write($value);

        return $value;
    }

    private function update(Node\UpdateExpression $node, Scope $scope): int|float
    {
        $target = $node->getArgument();
        while ($target instanceof Node\ParenthesizedExpression) {
            $target = $target->getExpression();
        }
        $delta = $node->getOperator() === '++' ? 1 : -1;
        if ($target instanceof Node\MemberExpression) {
            [$object, $key] = $this->memberReference($target, $scope);
            $old = $this->toNum($this->getProperty($object, $key));
            $new = $this->arithmetic('+', $old, $delta);
            $this->assignProperty($object, $key, $new, $scope);
        } elseif ($target instanceof Node\Identifier) {
            $old = $this->toNum($this->lookup($target->getName(), $scope));
            $new = $this->arithmetic('+', $old, $delta);
            $this->assignName($target->getName(), $new, $scope);
        } else {
            throw ProgramFault::unsupported('This update target', $this->line(), 'Use ++ and -- on a variable or a property.');
        }

        return $node->getPrefix() ? $new : $old;
    }

    private function sequence(Node\SequenceExpression $node, Scope $scope): mixed
    {
        $value = JsUndefined::Value;
        foreach ($node->getExpressions() as $expression) {
            $value = $this->evaluate($expression, $scope);
        }

        return $value;
    }

    private function chain(Node\ChainExpression $node, Scope $scope): mixed
    {
        try {
            return $this->evaluate($node->getExpression(), $scope);
        } catch (ShortCircuit) {
            return JsUndefined::Value;
        }
    }

    /** @return array{0: mixed, 1: int|string} the object and the key of a member expression */
    private function memberReference(Node\MemberExpression $node, Scope $scope): array
    {
        $object = $this->evaluate($node->getObject(), $scope);
        if ($node->getOptional() && ($object === null || $object === JsUndefined::Value)) {
            throw $this->shortCircuit;
        }
        $property = $node->getProperty();
        $key = $node->getComputed() ? $this->toKey($this->evaluate($property, $scope)) : $property->getName();

        return [$object, $key];
    }

    private function memberExpression(Node\MemberExpression $node, Scope $scope): mixed
    {
        [$object, $key] = $this->memberReference($node, $scope);
        if ($object === null || $object === JsUndefined::Value) {
            $this->current = $node;

            throw $this->error('TypeError', 'Cannot read properties of '.$this->describeValue($object)." (reading '".Text::cut((string) $key)."')");
        }

        return $this->getProperty($object, $key);
    }

    private function callExpression(Node\CallExpression $node, Scope $scope): mixed
    {
        $callee = $node->getCallee();
        while ($callee instanceof Node\ParenthesizedExpression) {
            $callee = $callee->getExpression();
        }
        $chain = false;
        if ($callee instanceof Node\ChainExpression && $callee->getExpression() instanceof Node\MemberExpression) {
            $chain = true;
            $callee = $callee->getExpression();
        }
        if ($callee instanceof Node\MemberExpression) {
            try {
                [$thisArg, $key] = $this->memberReference($callee, $scope);
            } catch (ShortCircuit $short) {
                if (! $chain) {
                    throw $short;
                }
                $this->current = $node;

                throw $this->error('TypeError', $this->describeNode($callee).' is not a function');
            }
            if ($thisArg === null || $thisArg === JsUndefined::Value) {
                $this->current = $node;

                throw $this->error('TypeError', 'Cannot read properties of '.$this->describeValue($thisArg)." (reading '".Text::cut((string) $key)."')");
            }
            $function = $this->getProperty($thisArg, $key);
        } else {
            $thisArg = JsUndefined::Value;
            $function = $this->evaluate($callee, $scope);
        }
        if ($node->getOptional() && ($function === null || $function === JsUndefined::Value)) {
            throw $this->shortCircuit;
        }
        $args = $this->arguments($node->getArguments(), $scope);
        $this->current = $node;
        if (! $function instanceof JsFunction) {
            throw $this->error('TypeError', $this->describeNode($callee).' is not a function');
        }

        return $this->call($function, $thisArg, $args);
    }

    /**
     * @param  array<Node\Node>  $nodes
     * @return list<mixed>
     */
    private function arguments(array $nodes, Scope $scope): array
    {
        $args = [];
        foreach ($nodes as $node) {
            if ($node instanceof Node\SpreadElement) {
                array_push($args, ...$this->iterate($this->evaluate($node->getArgument(), $scope)));
            } else {
                $args[] = $this->evaluate($node, $scope);
            }
        }

        return $args;
    }

    // ---- Promises -------------------------------------------------------

    /**
     * await. In an async call that runs in a fiber, the fiber waits until
     * the promise settles; other code runs meanwhile, as in JavaScript.
     */
    public function await(mixed $value): mixed
    {
        $promise = $this->promiseResolve($value);
        $fiber = \Fiber::getCurrent();
        if ($fiber === null || ! isset($this->tasks[spl_object_id($fiber)])) {
            // An async body with await always runs in its own fiber (startAsync).
            throw ProgramFault::unsupported('await outside an async function', $this->line());
        }
        $this->subscribe($promise, function (string $state, mixed $result) use ($fiber): void {
            $this->switchTo($fiber, [$state, $result]);
        });
        $node = $this->current;
        $this->suspendedDepth = $this->meter->depth;
        [$state, $result] = \Fiber::suspend();
        $this->current = $node;
        if ($state === JsPromise::REJECTED) {
            throw new JsThrow($result);
        }

        return $result;
    }

    /**
     * Call an async function. A body without await runs as a plain call.
     * A body with await runs in a fiber, so that await can suspend it.
     *
     * @param  list<mixed>  $args
     */
    private function startAsync(JsClosure $function, Scope $scope, array $args): JsPromise
    {
        $promise = $this->newPromise();
        $run = function () use ($function, $scope, $args, $promise): void {
            try {
                $this->resolvePromise($promise, $this->runBody($function->node, $scope, $args));
            } catch (JsThrow $thrown) {
                $this->settle($promise, JsPromise::REJECTED, $thrown->value);
            }
        };
        if (! $this->hasAwait($function->node)) {
            $run();

            return $promise;
        }
        if (count($this->tasks) >= self::MAX_WAITING) {
            throw ProgramFault::limit('Async limit exceeded: at most '.self::MAX_WAITING.' async calls can wait in an await at the same time.');
        }
        $fiber = new \Fiber($run);
        $this->tasks[spl_object_id($fiber)] = [$fiber, 0];
        $this->switchTo($fiber, null);

        return $promise;
    }

    /**
     * Start or resume a fiber. The fiber keeps its own call depth; the
     * caller gets its depth and current node back when the fiber waits or ends.
     *
     * @param  \Fiber<mixed, mixed, mixed, mixed>  $fiber
     */
    private function switchTo(\Fiber $fiber, ?array $send): void
    {
        $id = spl_object_id($fiber);
        $base = $this->meter->depth;
        $node = $this->current;
        $this->meter->depth = $base + $this->tasks[$id][1];
        try {
            $send === null ? $fiber->start() : $fiber->resume($send);
        } finally {
            if ($fiber->isSuspended()) {
                $this->tasks[$id][1] = max(0, $this->suspendedDepth - $base);
            } else {
                unset($this->tasks[$id]);
            }
            $this->meter->depth = $base;
            $this->current = $node;
        }
    }

    /** True when the body of a function has an await of its own (not in a nested function). */
    private function hasAwait(Node\Node $function): bool
    {
        if (isset($this->facts[$function])) {
            return $this->facts[$function];
        }
        $found = false;
        $traverser = new \Peast\Traverser;
        $traverser->addFunction(static function (Node\Node $node) use ($function, &$found): ?int {
            if ($node !== $function && ($node instanceof Node\Function_ || $node instanceof Node\ArrowFunctionExpression)) {
                return \Peast\Traverser::DONT_TRAVERSE_CHILD_NODES;
            }
            if ($node instanceof Node\AwaitExpression || ($node instanceof Node\ForOfStatement && $node->getAwait())) {
                $found = true;

                return \Peast\Traverser::STOP_TRAVERSING;
            }

            return null;
        });
        $traverser->traverse($function);

        return $this->facts[$function] = $found;
    }

    public function enqueue(\Closure $job): void
    {
        $this->jobs->enqueue($job);
    }

    private function runJob(): void
    {
        $this->meter->step();
        ($this->jobs->dequeue())();
    }

    public function newPromise(): JsPromise
    {
        return new JsPromise($this->realm->promiseProto, JsPromise::PENDING, JsUndefined::Value);
    }

    /** A promise that is fulfilled with a value now. A promise stays itself. */
    public function fulfilled(mixed $value): JsPromise
    {
        return $value instanceof JsPromise ? $value : new JsPromise($this->realm->promiseProto, JsPromise::FULFILLED, $value);
    }

    public function rejected(mixed $reason): JsPromise
    {
        $promise = $this->newPromise();
        $this->settle($promise, JsPromise::REJECTED, $reason);

        return $promise;
    }

    /** Promise.resolve: a promise stays itself, a thenable is adopted, other values fulfill. */
    public function promiseResolve(mixed $value): JsPromise
    {
        if ($value instanceof JsPromise) {
            return $value;
        }
        if (! $value instanceof JsObject) {
            return new JsPromise($this->realm->promiseProto, JsPromise::FULFILLED, $value);
        }
        $promise = $this->newPromise();
        $this->resolvePromise($promise, $value);

        return $promise;
    }

    public function settle(JsPromise $promise, string $state, mixed $value): void
    {
        if ($promise->state !== JsPromise::PENDING) {
            return;
        }
        $promise->state = $state;
        $promise->value = $value;
        $reactions = $promise->reactions;
        $promise->reactions = [];
        foreach ($reactions as $reaction) {
            $this->enqueue(static fn () => $reaction($state, $value));
        }
        if ($state === JsPromise::REJECTED && ! $promise->handled) {
            $this->unhandled[spl_object_id($promise)] = $promise;
        }
    }

    /** The resolve function of a promise: adopts promises and thenables in a job, as JavaScript does. */
    public function resolvePromise(JsPromise $promise, mixed $value): void
    {
        if ($promise->state !== JsPromise::PENDING) {
            return;
        }
        if ($value === $promise) {
            $this->settle($promise, JsPromise::REJECTED, $this->makeError('TypeError', 'Chaining cycle detected for promise #<Promise>'));

            return;
        }
        if (! $value instanceof JsObject) {
            $this->settle($promise, JsPromise::FULFILLED, $value);

            return;
        }
        try {
            $then = $value->get('then');
        } catch (JsThrow $thrown) {
            $this->settle($promise, JsPromise::REJECTED, $thrown->value);

            return;
        }
        if (! $then instanceof JsFunction) {
            $this->settle($promise, JsPromise::FULFILLED, $value);

            return;
        }
        $this->enqueue(function () use ($promise, $value, $then): void {
            [$resolve, $reject] = $this->resolvingFunctions($promise);
            try {
                $this->call($then, $value, [$resolve, $reject]);
            } catch (JsThrow $thrown) {
                $this->call($reject, JsUndefined::Value, [$thrown->value]);
            }
        });
    }

    /** @return array{0: NativeFunction, 1: NativeFunction} resolve and reject; only the first call counts */
    public function resolvingFunctions(JsPromise $promise): array
    {
        $done = false;
        $resolve = $this->realm->function('', 1, function (Interpreter $in, mixed $self, array $args) use ($promise, &$done): JsUndefined {
            if (! $done) {
                $done = true;
                $this->resolvePromise($promise, Args::at($args, 0));
            }

            return JsUndefined::Value;
        });
        $reject = $this->realm->function('', 1, function (Interpreter $in, mixed $self, array $args) use ($promise, &$done): JsUndefined {
            if (! $done) {
                $done = true;
                $this->settle($promise, JsPromise::REJECTED, Args::at($args, 0));
            }

            return JsUndefined::Value;
        });

        return [$resolve, $reject];
    }

    /**
     * Run $reaction(state, value) in a job when the promise settles. The
     * promise counts as handled.
     *
     * @param  \Closure(string, mixed): void  $reaction
     */
    public function subscribe(JsPromise $promise, \Closure $reaction): void
    {
        $this->handled($promise);
        if ($promise->state === JsPromise::PENDING) {
            $promise->reactions[] = $reaction;

            return;
        }
        $state = $promise->state;
        $value = $promise->value;
        $this->enqueue(static fn () => $reaction($state, $value));
    }

    /** promise.then(onFulfilled, onRejected) */
    public function then(JsPromise $promise, mixed $onFulfilled, mixed $onRejected): JsPromise
    {
        $derived = $this->newPromise();
        $this->subscribe($promise, function (string $state, mixed $value) use ($derived, $onFulfilled, $onRejected): void {
            $handler = $state === JsPromise::FULFILLED ? $onFulfilled : $onRejected;
            if (! $handler instanceof JsFunction) {
                $state === JsPromise::FULFILLED ? $this->resolvePromise($derived, $value) : $this->settle($derived, JsPromise::REJECTED, $value);

                return;
            }
            try {
                $this->resolvePromise($derived, $this->call($handler, JsUndefined::Value, [$value]));
            } catch (JsThrow $thrown) {
                $this->settle($derived, JsPromise::REJECTED, $thrown->value);
            }
        });

        return $derived;
    }

    public function handled(JsPromise $promise): void
    {
        $promise->handled = true;
        unset($this->unhandled[spl_object_id($promise)]);
    }

    /** @param  list<mixed>  $args */
    /**
     * Rule 9.5: the record of this run. Objects and arrays are frozen.
     * Call this after the realm exists and before the program starts.
     */
    public function bindInput(string $json): void
    {
        $value = $json === 'null' ? null : JsonCodec::decodeText($this, $json, false);
        $this->freezeInput($value);
        $this->realm->global->set('input', $value);
    }

    private function freezeInput(mixed $value): void
    {
        if (! $value instanceof JsObject) {
            return;
        }
        if ($value instanceof JsArray) {
            foreach ($value->items as $item) {
                $this->freezeInput($item);
            }
        }
        foreach ($value->props as $item) {
            $this->freezeInput($item);
        }
        $value->integrity = JsObject::FROZEN;
    }

    public function callTool(string $name, array $args): JsPromise
    {
        return $this->gateway->call($this, $name, $args);
    }

    // ---- Properties -----------------------------------------------------

    /**
     * A read or existence check of a member that node has on Intl or on the
     * global object and this runtime does not ("NumberFormat" in Intl,
     * globalThis.Symbol, Object.hasOwn(globalThis, 'WeakMap')) would let a
     * program take another branch than in node: an unsupported fault. A null
     * key is a check of all keys.
     */
    public function guardExistence(mixed $object, int|string|null $key, string $what): void
    {
        if ($object === $this->realm->intl) {
            if (is_string($key) && isset(IntlBuiltins::ABSENT[$key]) && ! $object->hasOwn($key)) {
                throw ProgramFault::unsupported("Intl.{$key}", $this->line(), IntlBuiltins::ABSENT[$key]);
            }
        } elseif ($object === $this->realm->global) {
            return;
        }
        if (! $object instanceof JsObject || is_int($key)) {
            return;
        }
        if ($what === 'in') {
            if (! $object->has($key)) {
                $this->absentMember($object, $key);
            }

            return;
        }
        $entry = $this->surface()[$object] ?? null;
        if ($entry === null) {
            return;
        }
        if ($key !== null && $what === 'hasOwn' && $object->hasOwn($key) !== isset($entry[1][$key]) && (isset($entry[1][$key]) || isset($object->hidden[$key]))) {
            throw ProgramFault::unsupported("{$entry[0]}.{$key}", $this->line(), 'node has another set of members here. Use another built-in.');
        }
    }

    /**
     * Object.getOwnPropertyNames of a built-in object: the names of this
     * runtime must be node's names in node's order, else an unsupported
     * fault.
     *
     * @param  list<int|string>  $keys
     */
    public function guardOwnNames(mixed $object, array $keys): void
    {
        $entry = $object instanceof JsObject ? $this->surface()[$object] ?? null : null;
        if ($entry !== null && ($entry[2] || array_map('strval', $keys) !== array_map('strval', array_keys($entry[1])))) {
            throw ProgramFault::unsupported("Object.getOwnPropertyNames({$entry[0]})", $this->line(), 'The built-in has other members in node. Name the members that the program needs.');
        }
    }

    /**
     * A read that finds no member on a built-in object, or on an object that
     * inherits from one, where node finds one (Object.getOwnPropertyDescriptor,
     * Promise.try, ''.anchor, f.caller): an unsupported fault. A check such as
     * typeof Promise.try === 'function' would otherwise take another branch
     * than in node.
     */
    private function absentMember(JsObject $start, string $key): void
    {
        $surface = $this->surface();
        for ($object = $start; $object !== null; $object = $object->proto) {
            if (isset($surface[$object][1][$key])) {
                throw ProgramFault::unsupported("{$surface[$object][0]}.{$key}", $this->line(), 'Use another built-in.');
            }
        }
    }

    /**
     * The built-in objects of this run with their node path and members
     * (NodeSurface): [path, node member names in node's order, stands for
     * more than one object of node (one prototype for all iterators: the
     * union of their members)].
     *
     * @return WeakMap<JsObject, array{0: string, 1: array<string, true>, 2: bool}>
     */
    private function surface(): WeakMap
    {
        if ($this->surface !== null) {
            return $this->surface;
        }
        $map = new WeakMap;
        foreach (NodeSurface::MEMBERS as $path => $names) {
            // This runtime has one prototype for all iterators.
            $object = match (true) {
                $path === 'Iterator.prototype' => $this->realm->iteratorHelpersProto,
                $path === 'AsyncFunction.prototype' => $this->realm->asyncFunctionProto,
                str_ends_with($path, 'Iterator.prototype'), $path === 'IteratorHelper.prototype' => $this->realm->iteratorProto,
                default => $this->realm->global,
            };
            if ($object === $this->realm->global) {
                foreach (explode('.', $path) as $part) {
                    $object = $object instanceof JsObject && $object->hasOwn($part) && ! ($object->props[$part] ?? null) instanceof \CodeMode\Interpreter\Values\Unavailable ? $object->getOwn($part) : null;
                }
            }
            if (! $object instanceof JsObject) {
                continue;
            }
            $set = array_fill_keys($names, true);
            $map[$object] = isset($map[$object]) ? [$map[$object][0], $map[$object][1] + $set, true] : [$path, $set, false];
        }

        return $this->surface = $map;
    }

    /**
     * The property lookup along the prototype chain. A built-in object on
     * the way where node has the key and this runtime does not is an
     * unsupported fault (see absentMember): node would find the key there,
     * absent or earlier than this runtime ([].values().constructor).
     */
    private function getFrom(JsObject $object, int|string $key): mixed
    {
        if ($object->hasOwn($key)) {
            return $object->getOwn($key);
        }
        if (is_int($key)) {
            return $object->get($key);
        }
        $surface = $this->surface ?? $this->surface();
        do {
            if ($object->hasOwn($key)) {
                return $object->getOwn($key);
            }
            if (isset($surface[$object][1][$key])) {
                throw ProgramFault::unsupported("{$surface[$object][0]}.{$key}", $this->line(), 'Use another built-in.');
            }
            $object = $object->proto;
        } while ($object !== null);

        return JsUndefined::Value;
    }

    public function getProperty(mixed $base, int|string $key): mixed
    {
        if ($base instanceof JsObject) {
            if ($base === $this->realm->intl && is_string($key)) {
                $this->guardExistence($base, $key, 'A read of');
            }

            return $this->getFrom($base, $key);
        }
        if (is_string($base)) {
            if ($key === 'length') {
                return Utf16::length($base);
            }
            if (is_int($key)) {
                $char = Utf16::charAt($base, $key);

                return $char === '' ? JsUndefined::Value : $char;
            }
            $proto = $this->realm->stringProto;
        } elseif (is_int($base) || is_float($base)) {
            $proto = $this->realm->numberProto;
        } elseif (is_bool($base)) {
            $proto = $this->realm->booleanProto;
        } else {
            $proto = null;
        }
        if ($proto !== null) {
            return $this->getFrom($proto, $key);
        }

        throw $this->error('TypeError', 'Cannot read properties of '.$this->describeValue($base)." (reading '".Text::cut((string) $key)."')");
    }

    /**
     * o.__proto__ = v and Object.assign with a __proto__ key set the
     * prototype in node. This runtime does not change a prototype that way
     * (no prototype pollution), and a plain key would give another answer.
     */
    private function protoWrite(): ProgramFault
    {
        return ProgramFault::unsupported('A write to __proto__', $this->line(), 'Use Object.create(proto) to make an object with a prototype.');
    }

    /**
     * A write by the program: an assignment, a compound assignment, ++ or
     * --, or a destructuring or for...of target. A write that cannot happen
     * (a read-only or frozen property, a non-extensible object, a property
     * of a string, number or boolean, the length or name of a function) does
     * nothing in sloppy mode (the node reference) and is a TypeError in
     * strict mode.
     */
    private function assignProperty(mixed $base, int|string $key, mixed $value, Scope $scope): void
    {
        if ($key === '__proto__' && ! $base instanceof JsObject && $base !== null && $base !== JsUndefined::Value) {
            throw $this->protoWrite();
        }
        if ($base instanceof JsObject && $base->integrity === 0 && $base->readonly === [] && ! $base instanceof JsFunction && ! $base instanceof \CodeMode\Interpreter\Values\JsPrimitiveWrapper) {
            $this->setProperty($base, $key, $value);

            return;
        }
        if ($base === null || $base === JsUndefined::Value) {
            $this->setProperty($base, $key, $value);

            return;
        }
        $shownKey = Text::cut((string) $key);
        if (! $base instanceof JsObject) {
            $failure = "Cannot create property '{$shownKey}' on ".$this->describeValue($base);
        } elseif ($base instanceof JsFunction && ($key === 'length' || $key === 'name') && ! isset($base->props[$key])) {
            $failure = "Cannot assign to read only property '{$key}' of function '{$base->name}'";
        } elseif ($base instanceof \CodeMode\Interpreter\Values\JsPrimitiveWrapper && $base->isFixed($key)) {
            $failure = "Cannot assign to read only property '{$shownKey}' of object '[object String]'";
        } elseif ($base->hasOwn($key)) {
            $failure = $base->integrity === JsObject::FROZEN || isset($base->readonly[$key]) ? "Cannot assign to read only property '{$shownKey}' of object '".$this->objectLabel($base)."'" : null;
        } else {
            $failure = $base->integrity >= JsObject::NON_EXTENSIBLE ? "Cannot add property {$shownKey}, object is not extensible" : null;
        }
        if ($failure === null) {
            $this->setProperty($base, $key, $value);

            return;
        }

        throw $this->error('TypeError', $failure);
    }

    public function setProperty(mixed $base, int|string $key, mixed $value): void
    {
        if (! $base instanceof JsObject) {
            throw $this->error('TypeError', 'Cannot set properties of '.$this->describeValue($base)." (setting '".Text::cut((string) $key)."')");
        }
        if ($key === '__proto__' && ! $base->hasOwn('__proto__')) {
            throw $this->protoWrite();
        }
        if ($this->realm->accessors) {
            // An accessor on the prototype chain would run its setter: outside the profile.
            for ($object = $base; $object !== null; $object = $object->proto) {
                if ($object->guarded && ($object->props[$key] ?? null) instanceof \CodeMode\Interpreter\Values\Unavailable) {
                    throw $object->props[$key]->fault();
                }
            }
        }
        if ($base->integrity !== 0 || $base->readonly !== []) {
            $this->checkWritable($base, $key);
        }
        if ($base instanceof JsArray && $key === 'length') {
            $length = $this->toNum($value);
            if (! is_int($length) || $length < 0 || $length >= JsArray::MAX_LENGTH) {
                throw $this->error('RangeError', 'Invalid array length');
            }
        }
        $base->set($key, $value);
    }

    /** [[Writable]] of an own data property. */
    public function isWritable(JsObject $object, int|string $key): bool
    {
        if ($object->integrity === JsObject::FROZEN || isset($object->readonly[$key])) {
            return false;
        }

        return ! ($object instanceof JsFunction && ($key === 'name' || $key === 'length') && ! array_key_exists($key, $object->props));
    }

    /** [[Configurable]] of an own property. */
    public function isConfigurable(JsObject $object, int|string $key): bool
    {
        if ($object->integrity >= JsObject::SEALED || isset($object->fixed[$key]) || (isset($object->readonly[$key]) && ! isset($object->loose[$key]))) {
            return false;
        }
        if ($object instanceof JsFunction && ($key === 'name' || $key === 'length')) {
            return true;
        }
        if ($object instanceof \CodeMode\Interpreter\Values\JsPrimitiveWrapper && $object->isFixed($key)) {
            return false;
        }

        return ! (($object instanceof JsArray && $key === 'length') || ($object instanceof JsClosure && $key === 'prototype'));
    }

    /** Strict mode: a write to a frozen or read-only property, or a new property on a non-extensible object, is a TypeError. */
    public function checkWritable(JsObject $object, int|string $key): void
    {
        $shownKey = Text::cut((string) $key);
        if ($object->hasOwn($key)) {
            if ($object->integrity === JsObject::FROZEN || isset($object->readonly[$key])) {
                throw $this->error('TypeError', "Cannot assign to read only property '{$shownKey}' of object '".$this->objectLabel($object)."'");
            }

            return;
        }
        if ($object->integrity >= JsObject::NON_EXTENSIBLE) {
            throw $this->error('TypeError', "Cannot add property {$shownKey}, object is not extensible");
        }
    }

    /** How V8 names an object in a message: #<Object>, or [object Array] for an array. */
    public function objectLabel(JsObject $object): string
    {
        return match (true) {
            $object instanceof JsArray => '[object Array]',
            $object->tag !== null => '[object '.$object->tag.']',
            default => '#<'.($object instanceof JsFunction ? 'Function' : $object->className()).'>',
        };
    }

    /**
     * Own enumerable entries of any value, as spread and Object.entries see them.
     *
     * @return list<array{0: string, 1: mixed}>
     */
    public function ownEntries(mixed $value): array
    {
        if (is_string($value)) {
            $units = $this->units($value);
            $this->meter->reserve(count($units) * (Meter::KEY_BYTES + Meter::ENTRY_BYTES));
            $entries = [];
            foreach ($units as $index => $char) {
                $entries[] = [(string) $index, $char];
            }

            return $entries;
        }
        if (! $value instanceof JsObject) {
            return [];
        }
        // Rule 8.6: the pairs are paid before they exist. An array or a String object
        // of 1 M items has no key strings until now.
        $this->meter->reserve($value->ownKeyCount() * (Meter::KEY_BYTES + Meter::ENTRY_BYTES));
        $entries = [];
        foreach ($value->ownKeys() as $key) {
            $entries[] = [$key, $value->getOwn(Conv::key($key))];
        }
        $this->meter->steps(count($entries));

        return $entries;
    }

    /**
     * Own enumerable keys (or all own keys) of an object. The Meter pays
     * the memory of the list before the list exists (rule 8.6): the keys of
     * an array or a String object are new strings that no count holds yet.
     *
     * @return list<string>
     */
    public function ownKeysOf(JsObject $object, bool $all = false): array
    {
        $this->meter->reserve($object->ownKeyCount() * Meter::KEY_BYTES);

        return $all ? $object->allOwnKeys() : $object->ownKeys();
    }

    /** @return list<string> keys for for...in: own and inherited enumerable keys */
    private function forInKeys(mixed $value): array
    {
        if (is_string($value)) {
            $length = Utf16::length($value);
            $this->meter->reserve($length * Meter::KEY_BYTES);
            $keys = [];
            for ($index = 0; $index < $length; $index++) {
                $keys[] = (string) $index;
            }

            return $keys;
        }
        $lists = [];
        $total = 0;
        for ($object = $value instanceof JsObject ? $value : null; $object !== null; $object = $object->proto) {
            $keys = $this->ownKeysOf($object);
            if ($keys !== []) {
                $lists[] = $keys;
                $total += count($keys);
            }
        }
        if (count($lists) < 2) {
            // One object with keys, as for nearly every value: its list has no duplicates.
            return $lists[0] ?? [];
        }
        $this->meter->reserve($total * (Meter::ITEM_BYTES + Meter::KEY_BYTES));
        $seen = [];
        foreach ($lists as $keys) {
            foreach ($keys as $key) {
                $seen[$key] ??= true;
            }
        }

        return array_map(static fn (int|string $key): string => (string) $key, array_keys($seen));
    }

    /**
     * All values of an iterable: arrays, strings, Map, Set and iterators.
     *
     * @return list<mixed>
     */
    public function iterate(mixed $value): array
    {
        if ($value instanceof JsArray) {
            return $value->toList($this->meter);
        }
        if (is_string($value)) {
            $values = $this->chars($value);
            $this->meter->steps(count($values));

            return $values;
        }
        if (! $value instanceof JsMap && ! $value instanceof JsIterator) {
            throw $this->notIterable($value);
        }
        $values = [];
        foreach ($this->iterateLive($value) as $item) {
            $this->meter->step();
            $values[] = $item;
            $this->meter->grow(count($values));
        }

        return $values;
    }

    /** Evaluate the right side of for...of. A value that is not iterable gets a TypeError that shows the source text, as V8 does. */
    private function iterableOf(Node\Node $node, Scope $scope): mixed
    {
        $value = $this->evaluate($node, $scope);
        if (! is_string($value) && ! $value instanceof JsArray && ! $value instanceof JsMap && ! $value instanceof JsIterator) {
            throw $this->error('TypeError', $this->nodeText($node).' is not iterable');
        }

        return $value;
    }

    private function notIterable(mixed $value): JsThrow
    {
        $shown = match (true) {
            $value instanceof JsFunction => $this->describeValue($value),
            $value instanceof JsObject => 'object',
            Conv::isNumber($value) => 'number '.$this->toStr($value),
            is_bool($value) => 'boolean '.($value ? 'true' : 'false'),
            default => $this->describeValue($value),
        };

        return $this->error('TypeError', $shown.' is not iterable (cannot read property Symbol(Symbol.iterator))');
    }

    /** The items of an array as a list, paid for before it exists. Same as iterate() for other values. */
    public function listOf(mixed $value): array
    {
        return $value instanceof JsArray ? $value->toList($this->meter) : $this->iterate($value);
    }

    /**
     * The characters of a string. A list of characters costs about 56 bytes
     * per character; the Meter pays for it before it exists.
     *
     * @return list<string>
     */
    public function chars(string $value): array
    {
        $bytes = strlen($value);
        if ($bytes > 256) {
            $this->meter->reserve($bytes * 56);
            $this->meter->steps($bytes >> 3);
        }

        return Utf16::codePoints($value);
    }

    /**
     * The code units of a string, each as a string (index keys, split('')).
     *
     * @return list<string>
     */
    public function units(string $value): array
    {
        $bytes = strlen($value);
        if ($bytes > 256) {
            $this->meter->reserve($bytes * 56);
            $this->meter->steps($bytes >> 3);
        }

        return Utf16::unitStrings($value);
    }

    /**
     * Values for for...of, one at a time. Arrays, Maps and Sets are read
     * live, so that items added in the loop are visited, as in JavaScript.
     *
     * @return iterable<mixed>
     */
    private function iterateLive(mixed $value): iterable
    {
        return match (true) {
            $value instanceof JsArray => $this->arrayValues($value),
            $value instanceof JsMap => \CodeMode\Interpreter\Builtins\MapBuiltins::walk($value, $value->isSet ? 0 : 2, $this),
            $value instanceof JsIterator => $this->iteratorValues($value),
            default => $this->iterate($value),
        };
    }

    /** @return Generator<int, mixed> */
    private function iteratorValues(JsIterator $iterator): Generator
    {
        while (true) {
            [$done, $value] = $this->iteratorStep($iterator);
            if ($done) {
                return;
            }
            yield $value;
        }
    }

    /**
     * One step of an iterator, counted as one call (Meter::enter()).
     *
     * The source of an iterator helper is a PHP generator, and PHP resumes
     * a generator recursively in C. A chain of helpers (it.map().map()...)
     * or a flatMap whose callback gives a helper again is thus a C recursion
     * that the program makes as deep as it likes, without a JavaScript call
     * per level. The count makes a deep chain end with the RangeError of
     * rule 8.7. Without it PHP 8.2, which has no stack limit
     * (zend.max_allowed_stack_size), crashes with SIGSEGV, and PHP 8.3 and
     * later can end in a fatal error. Each call of JsIterator::step() goes
     * through here.
     *
     * @return array{0: bool, 1: mixed} done, value
     */
    public function iteratorStep(JsIterator $iterator): array
    {
        $this->meter->enter();
        try {
            return $iterator->step();
        } finally {
            $this->meter->leave();
        }
    }

    /**
     * Keys for for...in. A key that is deleted before its turn is skipped.
     *
     * @return Generator<int, string>
     */
    private function forInWalk(mixed $value): Generator
    {
        $keys = $this->forInKeys($value);
        $this->meter->steps(count($keys));
        foreach ($keys as $key) {
            if (! $value instanceof JsObject || $value->has(Conv::key($key))) {
                yield $key;
            }
        }
    }

    /** @return Generator<int, mixed> */
    private function arrayValues(JsArray $array): Generator
    {
        for ($i = 0; $i < $array->length; $i++) {
            yield array_key_exists($i, $array->items) ? $array->items[$i] : JsUndefined::Value;
        }
    }

    // ---- Conversions that can run program code --------------------------

    public function toPrimitive(mixed $value, string $hint = 'default'): mixed
    {
        if (! $value instanceof JsObject) {
            return $value;
        }
        if ($value instanceof JsDate && $hint === 'default') {
            $hint = 'string';
        }
        foreach ($hint === 'string' ? ['toString', 'valueOf'] : ['valueOf', 'toString'] as $method) {
            $function = $value->get($method);
            if ($function instanceof JsFunction) {
                $result = $this->call($function, $value, []);
                if (! $result instanceof JsObject) {
                    return $result;
                }
            }
        }

        throw $this->error('TypeError', 'Cannot convert object to primitive value');
    }

    public function toStr(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => Conv::numberToString($value),
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            $value === JsUndefined::Value => 'undefined',
            default => $this->toStr($this->toPrimitive($value, 'string')),
        };
    }

    public function toNum(mixed $value): int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        return Conv::primitiveToNumber($value instanceof JsObject ? $this->toPrimitive($value, 'number') : $value);
    }

    public function toKey(mixed $value): int|string
    {
        return match (true) {
            is_string($value) => Conv::key($value),
            is_int($value) => $value >= 0 ? $value : (string) $value,
            is_float($value) => Conv::numberKey($value),
            default => Conv::key($this->toStr($value)),
        };
    }

    // ---- Errors ---------------------------------------------------------

    public function makeError(string $name, string $message): JsError
    {
        $error = $this->realm->newError($name, $message, $this->line());
        $error->column = $this->column();

        return $error;
    }

    /** A JavaScript error to throw: throw $in->error('TypeError', '...'). */
    public function error(string $name, string $message, ?string $hint = null): JsThrow
    {
        return new JsThrow($this->makeError($name, $message));
    }

    public function describeValue(mixed $value): string
    {
        return match (true) {
            $value === JsUndefined::Value => 'undefined',
            $value === null => 'null',
            is_string($value) => '"'.(mb_strlen($value) > 40 ? mb_substr($value, 0, 40).'...' : $value).'"',
            $value instanceof JsFunction => 'function '.$value->name,
            $value instanceof JsArray => 'an array',
            $value instanceof JsObject => 'an object',
            default => $this->toStr($value),
        };
    }

    /**
     * The program text of an expression, as V8 prints it in a message:
     * o['foo'] is o.foo; other code as written, cut to 60 characters.
     */
    private function describeNode(Node\Node $node): string
    {
        while ($node instanceof Node\ParenthesizedExpression || $node instanceof Node\ChainExpression) {
            $node = $node->getExpression();
        }
        if ($node instanceof Node\MemberExpression) {
            $property = $node->getProperty();
            if (! $node->getComputed()) {
                return $this->describeNode($node->getObject()).'.'.$property->getName();
            }
            if ($property instanceof Node\StringLiteral && preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $property->getValue()) === 1) {
                return $this->describeNode($node->getObject()).'.'.$property->getValue();
            }
        }
        if ($node instanceof Node\CallExpression || $node instanceof Node\NewExpression) {
            // V8 hides the arguments of a call: get(...).run
            return ($node instanceof Node\NewExpression ? 'new ' : '').$this->describeNode($node->getCallee()).'(...)';
        }

        return $this->nodeText($node);
    }

    /** Function.prototype.toString: the source text of a closure; [native code] for a built-in. */
    public function functionText(JsFunction $function): string
    {
        if ($function instanceof JsClosure && $this->sourceText !== '') {
            $location = ($function->textNode ?? $function->node)->getLocation();
            $start = $location->getStart()->getIndex();
            $length = $location->getEnd()->getIndex() - $start;
            $this->meter->work($length);

            return mb_substr($this->sourceText, $start, $length);
        }

        return 'function '.$function->name.'() { [native code] }';
    }

    /** The source text of a node, cut to $chars characters. */
    public function nodeText(Node\Node $node, int $chars = 60): string
    {
        $location = $node->getLocation();
        $start = $location->getStart()->getIndex();
        $length = $location->getEnd()->getIndex() - $start;
        if ($this->sourceText === '' || $length <= 0) {
            return $node instanceof Node\Identifier ? $node->getName() : 'expression';
        }

        return Text::cut(mb_substr($this->sourceText, $start, min($length, $chars * 2)), $chars);
    }

}
