<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PHPStan;

use MarkupCarve\Carve\Ast\Node as AstNode;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\Cast\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Foreach_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Writer and import code reads a node's fields through `Writer\NodeRead`, which maps an enum field to its schema
 * string. A generic read elsewhere (`$node->{$field}`, `(array)$node`, `is_string($node->field)`) sees the enum
 * case and silently reads null.
 *
 * @implements \PHPStan\Rules\Rule<\PhpParser\Node>
 */
final class NodeFieldReadRule implements Rule
{
    /**
     * @var array<string>
     */
    private const SCOPES = ['/src/Writer/', '/src/Import/'];

    /**
     * Calls that read the type or the fields of their argument.
     *
     * @var array<string, true>
     */
    private const SCALAR_CHECKS = [
        'is_string' => true,
        'is_int' => true,
        'is_bool' => true,
        'is_float' => true,
        'is_scalar' => true,
        'get_object_vars' => true,
    ];

    /**
     * Classes that walk node fields for a reason other than reading them: the read layer itself, the encoder that turns
     * a readonly node into its array form, and the fingerprint that spells fields through that encoder.
     *
     * @var array<string, true>
     */
    private const OWNERS = [
        'MarkupCarve\Carve\Writer\NodeRead' => true,
        'MarkupCarve\Carve\Writer\ReadonlyInput' => true,
        'MarkupCarve\Carve\Writer\ReadbackPrint' => true,
    ];

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->inScope($scope)) {
            return [];
        }
        $error = match (true) {
            $node instanceof PropertyFetch => $this->dynamicFetch($node, $scope),
            $node instanceof Array_ => $this->mayBeNode($node->expr, $scope) ? 'casts a node to an array' : null,
            $node instanceof FuncCall => $this->scalarCheck($node, $scope),
            $node instanceof Foreach_ => $this->mayBeNode($node->expr, $scope) ? 'iterates the fields of a node' : null,
            default => null,
        };

        return $error === null ? [] : [$this->error($error, $node)];
    }

    private function inScope(Scope $scope): bool
    {
        $file = str_replace('\\', '/', $scope->getFile());
        $inScope = false;
        foreach (self::SCOPES as $dir) {
            $inScope = $inScope || str_contains($file, $dir);
        }
        if (!$inScope) {
            return false;
        }
        $class = $scope->getClassReflection();
        if ($class === null) {
            return true;
        }
        if (isset(self::OWNERS[$class->getName()])) {
            return false;
        }
        $trait = $scope->getTraitReflection();

        return $trait === null || !str_starts_with($trait->getName(), 'MarkupCarve\Carve\Writer\NodeRead');
    }

    private function dynamicFetch(PropertyFetch $node, Scope $scope): ?string
    {
        if ($node->name instanceof Identifier || $scope->isInExpressionAssign($node)) {
            return null;
        }

        return $this->mayBeNode($node->var, $scope) ? 'reads a node field by a computed name' : null;
    }

    private function scalarCheck(FuncCall $node, Scope $scope): ?string
    {
        if (!$node->name instanceof Name || !isset(self::SCALAR_CHECKS[$node->name->toLowerString()])) {
            return null;
        }
        $arg = $node->getArgs()[0]->value ?? null;
        while ($arg instanceof Coalesce) {
            $arg = $arg->left;
        }
        if ($node->name->toLowerString() === 'get_object_vars') {
            return $arg !== null && $this->mayBeNode($arg, $scope) ? 'lists the fields of a node' : null;
        }
        if (!$arg instanceof PropertyFetch || !$this->mayBeNode($arg->var, $scope)) {
            return null;
        }

        return 'checks the type of a node field';
    }

    /**
     * Whether `$expr` is typed to hold a Carve node; an untyped value is left to the code that narrows it.
     */
    private function mayBeNode(Expr $expr, Scope $scope): bool
    {
        foreach ($scope->getType($expr)->getObjectClassReflections() as $class) {
            if ($class->getName() === AstNode::class || $class->isSubclassOf(AstNode::class)) {
                return true;
            }
        }

        return false;
    }

    private function error(string $what, Node $node): IdentifierRuleError
    {
        $message = 'Writer and import code %s; read it through Writer\NodeRead, which maps enum fields to their schema strings.';

        return RuleErrorBuilder::message(sprintf($message, $what))
            ->identifier('carve.nodeFieldRead')
            ->line($node->getStartLine())
            ->build();
    }
}
