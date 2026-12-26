<?php

declare(strict_types=1);

namespace Packman\Modules\PHPStan\Rules\Boundaries;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\MagicConst\File;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Module filesystem operations must stay inside the module's own directory —
 * writing to external paths breaks isolation and fails across container deploys.
 *
 * Only constant paths are checked statically: absolute paths or `..` traversal
 * are rejected; dynamic paths (`storage_path(...)`, variable concatenations)
 * are ignored to avoid false positives. Scoped to module namespaces configured
 * in `parameters.packmanModules.moduleNamespaces` (core and app code are skipped).
 *
 * @implements Rule<FuncCall>
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class NoFsOutsideModuleRule implements Rule
{
    private const array FS_FUNCTIONS = [
        'file_put_contents', 'file_get_contents', 'fopen', 'unlink', 'mkdir', 'rmdir',
        'rename', 'copy', 'touch', 'scandir', 'opendir', 'file',
    ];

    /**
     * @param  list<string>  $moduleNamespaces
     */
    public function __construct(private array $moduleNamespaces) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    /**
     * @param  FuncCall  $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->name instanceof Name || ! $this->insideModule($scope)) {
            return [];
        }

        if (! in_array(strtolower($node->name->toString()), self::FS_FUNCTIONS, true)) {
            return [];
        }

        $args = $node->getArgs();

        if ($args === [] || $this->anchoredToOwnFile($args[0]->value)) {
            return [];
        }

        $errors = [];

        foreach ($scope->getType($args[0]->value)->getConstantStrings() as $constantString) {
            $path = $constantString->getValue();

            if (! str_starts_with($path, '/') && ! str_contains($path, '..')) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(sprintf(
                'Filesystem access outside the module directory is forbidden (B-10 §7.3 enforcement): "%s".',
                $path,
            ))
                ->identifier('modules.fsOutsideModule')
                ->build();
        }

        return $errors;
    }

    /**
     * Paths anchored to `__DIR__`/`__FILE__` stay inside the module itself;
     * PHPStan evaluates them to absolute strings, so without this guard
     * legitimate `file_get_contents(__DIR__.'/stub.php')` calls would be flagged.
     */
    private function anchoredToOwnFile(Expr $expr): bool
    {
        if ($expr instanceof Dir || $expr instanceof File) {
            return true;
        }

        if ($expr instanceof Concat) {
            return $this->anchoredToOwnFile($expr->left) || $this->anchoredToOwnFile($expr->right);
        }

        return false;
    }

    private function insideModule(Scope $scope): bool
    {
        $namespace = $scope->getClassReflection()?->getName() ?? $scope->getNamespace();

        if ($namespace === null) {
            return false;
        }

        return array_any($this->moduleNamespaces, fn (string $moduleNamespace): bool => str_starts_with($namespace, rtrim($moduleNamespace, '\\').'\\'));
    }
}
