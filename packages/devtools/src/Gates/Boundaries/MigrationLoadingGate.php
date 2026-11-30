<?php

declare(strict_types=1);

namespace Packman\DevTools\Gates\Boundaries;

use Packman\Attributes\Api;
use Packman\DevTools\Contracts\Gates\QualityGate;
use Packman\DevTools\Data\Gates\GateContext;
use Packman\DevTools\Data\Gates\GateResult;
use Packman\DevTools\Internal\Gates\GateFileWalker;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Requires ServiceProviders calling loadMigrationsFrom() to guard on packman.schema.auto_load_migrations or SchemaMigrationGuard.
 */
#[Api(since: '1.0')]
final readonly class MigrationLoadingGate implements QualityGate
{
    public const string CONFIG_KEY = 'packman.schema.auto_load_migrations';

    private GateFileWalker $walker;

    public function __construct()
    {
        $this->walker = new GateFileWalker;
    }

    public function id(): string
    {
        return 'migration-loading';
    }

    public function category(): string
    {
        return 'boundaries';
    }

    public function description(): string
    {
        return 'Requires ServiceProviders calling loadMigrationsFrom() to guard on packman.schema.auto_load_migrations or SchemaMigrationGuard.';
    }

    public function run(GateContext $context): GateResult
    {
        $violations = [];
        $finder = new NodeFinder;
        $checked = 0;

        foreach ($context->config->packages as $package) {
            if ($package->devOnly) {
                continue;
            }

            $srcDir = $context->packageDirectory($package).'/src';
            $phpFiles = $this->walker->phpFiles($srcDir);

            foreach ($phpFiles as $file) {
                $ast = $this->walker->resolvedAst($file);

                if ($ast === null) {
                    continue;
                }

                /** @var list<Class_> $classes */
                $classes = $finder->findInstanceOf($ast, Class_::class);

                foreach ($classes as $class) {
                    if (! $this->isServiceProvider($class, $file)) {
                        continue;
                    }

                    $checked++;
                    $rel = $this->walker->relativePath($context->rootPath, $file);

                    foreach ($class->getMethods() as $method) {
                        $this->inspectMethod(
                            method: $method,
                            packageName: $package->name,
                            relPath: $rel,
                            packagePhpFiles: $phpFiles,
                            violations: $violations,
                        );
                    }
                }
            }
        }

        return $violations === []
            ? GateResult::pass($this->id(), $this->category(), [sprintf('Verified migration loading discipline across %d service providers.', $checked)])
            : GateResult::fail($this->id(), $this->category(), $violations);
    }

    private function isServiceProvider(Class_ $class, string $file): bool
    {
        if ($class->name !== null && str_ends_with($class->name->toString(), 'ServiceProvider')) {
            return true;
        }

        if ($class->extends instanceof Name) {
            $parent = $class->extends->toString();

            if ($parent === 'Illuminate\\Support\\ServiceProvider' || $class->extends->getLast() === 'ServiceProvider') {
                return true;
            }
        }

        return str_ends_with($file, 'ServiceProvider.php');
    }

    /**
     * @param  list<string>  $packagePhpFiles
     * @param  list<string>  $violations
     */
    private function inspectMethod(
        ClassMethod $method,
        string $packageName,
        string $relPath,
        array $packagePhpFiles,
        array &$violations,
    ): void {
        if ($method->stmts === null) {
            return;
        }

        $unguardedLines = $this->findUnguardedCallLines($method->stmts, false, $packagePhpFiles);

        foreach ($unguardedLines as $line) {
            $violations[] = sprintf(
                '[%s] Unguarded loadMigrationsFrom() call in %s:%d; guard on %s or SchemaMigrationGuard.',
                $packageName,
                $relPath,
                $line,
                self::CONFIG_KEY,
            );
        }
    }

    /**
     * @param  array<Stmt>  $stmts
     * @param  list<string>  $packagePhpFiles
     * @return list<int>
     */
    private function findUnguardedCallLines(array $stmts, bool $guarded, array $packagePhpFiles): array
    {
        $lines = [];
        $effectiveGuard = $guarded;

        foreach ($stmts as $stmt) {
            if ($stmt instanceof If_) {
                $condGuards = self::conditionGuardsMigrations($stmt->cond);

                if ($condGuards && $stmt->else === null && $stmt->elseifs === [] && $this->alwaysTerminates($stmt->stmts)) {
                    $effectiveGuard = true;

                    continue;
                }

                $lines = array_merge($lines, $this->findUnguardedCallLines($stmt->stmts, $effectiveGuard || $condGuards, $packagePhpFiles));

                foreach ($stmt->elseifs as $elseif) {
                    $lines = array_merge(
                        $lines,
                        $this->findUnguardedCallLines($elseif->stmts, $effectiveGuard || self::conditionGuardsMigrations($elseif->cond), $packagePhpFiles),
                    );
                }

                if ($stmt->else !== null) {
                    $lines = array_merge($lines, $this->findUnguardedCallLines($stmt->else->stmts, $effectiveGuard, $packagePhpFiles));
                }

                continue;
            }

            if ($effectiveGuard) {
                continue;
            }

            $lines = array_merge($lines, $this->scanSubtreeForUnguardedCalls($stmt, $packagePhpFiles));
        }

        return $lines;
    }

    /**
     * @param  list<string>  $packagePhpFiles
     * @return list<int>
     */
    private function scanSubtreeForUnguardedCalls(Node $root, array $packagePhpFiles): array
    {
        $visitor = new class($packagePhpFiles) extends NodeVisitorAbstract
        {
            /** @var list<int> */
            public array $unguardedLines = [];

            /** @var list<Node> */
            private array $stack = [];

            /** @param list<string> $packagePhpFiles */
            public function __construct(private readonly array $packagePhpFiles) {}

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof MethodCall && $node->name instanceof Identifier && strtolower($node->name->toString()) === 'loadmigrationsfrom') {
                    if (! $this->isGuardedByAncestors()) {
                        $this->unguardedLines[] = $node->getStartLine();
                    }
                }

                $this->stack[] = $node;

                return null;
            }

            public function leaveNode(Node $node): ?int
            {
                array_pop($this->stack);

                return null;
            }

            private function isGuardedByAncestors(): bool
            {
                $count = count($this->stack);

                for ($i = $count - 1; $i >= 0; $i--) {
                    $ancestor = $this->stack[$i];
                    $child = $this->stack[$i + 1] ?? null;

                    if ($ancestor instanceof If_ && MigrationLoadingGate::conditionGuardsMigrations($ancestor->cond)) {
                        return true;
                    }

                    if ($ancestor instanceof BooleanAnd && $child === $ancestor->right && MigrationLoadingGate::conditionGuardsMigrations($ancestor->left)) {
                        return true;
                    }

                    if ($ancestor instanceof Ternary && $child === $ancestor->if && MigrationLoadingGate::conditionGuardsMigrations($ancestor->cond)) {
                        return true;
                    }

                    if (($ancestor instanceof StaticCall || $ancestor instanceof MethodCall) && $this->callDelegatesToGuardedTarget($ancestor)) {
                        return true;
                    }
                }

                return false;
            }

            private function callDelegatesToGuardedTarget(StaticCall|MethodCall $call): bool
            {
                $hasClosureArg = false;

                foreach ($call->getArgs() as $arg) {
                    if ($arg->value instanceof Closure || $arg->value instanceof ArrowFunction) {
                        $hasClosureArg = true;

                        break;
                    }
                }

                if (! $hasClosureArg || ! ($call instanceof StaticCall) || ! ($call->class instanceof Name)) {
                    return false;
                }

                $targetShort = $call->class->getLast();
                $targetFull = str_replace('\\', '/', $call->class->toString());

                foreach ($this->packagePhpFiles as $file) {
                    $normalized = str_replace('\\', '/', $file);

                    if (! str_ends_with($normalized, '/'.$targetShort.'.php') && ! str_contains($normalized, $targetFull.'.php')) {
                        continue;
                    }

                    $raw = file_get_contents($file);

                    if (is_string($raw) && (str_contains($raw, MigrationLoadingGate::CONFIG_KEY) || str_contains($raw, 'SchemaMigrationGuard'))) {
                        return true;
                    }
                }

                return false;
            }
        };

        $traverser = new NodeTraverser($visitor);
        $traverser->traverse([$root]);

        return $visitor->unguardedLines;
    }

    public static function conditionGuardsMigrations(Expr $expr): bool
    {
        $finder = new NodeFinder;

        /** @var list<String_> $strings */
        $strings = $finder->findInstanceOf($expr, String_::class);

        foreach ($strings as $string) {
            if ($string->value === self::CONFIG_KEY) {
                return true;
            }
        }

        /** @var list<Name> $names */
        $names = $finder->findInstanceOf($expr, Name::class);

        foreach ($names as $name) {
            if ($name->getLast() === 'SchemaMigrationGuard') {
                return true;
            }
        }

        return false;
    }

    /** @param array<Stmt> $stmts */
    private function alwaysTerminates(array $stmts): bool
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Return_) {
                return true;
            }

            if ($stmt instanceof Expression && $stmt->expr instanceof Throw_) {
                return true;
            }
        }

        return false;
    }
}
