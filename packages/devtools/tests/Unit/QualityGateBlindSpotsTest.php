<?php

declare(strict_types=1);

use Packman\DevTools\Gates\Runner\GateRunner;
use Packman\DevTools\Generators\Config\ConfigSchemaGenerator;
use Packman\DevTools\Generators\Errors\ErrorCodeSchemaGenerator;
use Packman\DevTools\Split\CompatibilityMatrixChecker;
use Packman\DevTools\Tests\Support\TempWorkspace;

it('fails ErrorRegistryGate when a runtime package defines an unwired ProblemDefinitionProvider and passes when wired', function (): void {
    $ws = new TempWorkspace('packman-unwired-error-provider-');

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $pkg = $ws->seedCleanMonorepoPackage('acme/billing', 'packages/billing', 'Acme\\Billing\\');
        $ws->writePackmanJson([$pkg]);
        $ws->writeJson('composer.json', ['config' => ['vendor-dir' => 'vendor']]);
        $ws->write('vendor/composer/autoload_psr4.php', '<?php return '.var_export([
            'Acme\\Billing\\' => [$ws->path('packages/billing/src')],
        ], true).';');

        $ws->write('packages/billing/src/Enums/BillingErrorCode.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Billing\Enums;

use Packman\Attributes\Api;
use Packman\Errors\Contracts\ErrorCode;

#[Api(since: '1.0')]
enum BillingErrorCode: string implements ErrorCode
{
    case Declined = 'billing.declined';

    public function value(): string
    {
        return $this->value;
    }
}

PHP);
        $ws->write('packages/billing/src/Internal/Errors/BillingProblemDefinitions.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Billing\Internal\Errors;

use Acme\Billing\Enums\BillingErrorCode;
use Packman\Attributes\Internal;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Data\ProblemDefinition;
use Packman\Errors\Enums\ErrorCategory;

#[Internal]
final readonly class BillingProblemDefinitions implements ProblemDefinitionProvider
{
    public function __construct(private string $urnPrefix = 'urn:packman:problem:') {}

    public function definitions(): iterable
    {
        yield new ProblemDefinition(
            code: BillingErrorCode::Declined,
            type: $this->urnPrefix.'billing.declined',
            defaultStatus: 422,
            title: 'Payment declined.',
            retryable: false,
            category: ErrorCategory::Validation,
        );
    }
}

PHP);

        $unwired = GateRunner::default()->run($ws->root, ['error-registry'])[0];
        expect($unwired->passed)->toBeFalse()
            ->and(implode("\n", $unwired->violations))->toContain('BillingProblemDefinitions', 'is not wired');

        // Wire via ProblemDefinitions::register() -> passes
        $ws->write('packages/billing/src/Laravel/BillingServiceProvider.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Billing\Laravel;

use Acme\Billing\Internal\Errors\BillingProblemDefinitions;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Laravel\ProblemDefinitions;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        ProblemDefinitions::register(
            app: $this->app,
            composerManifest: __DIR__.'/../../composer.json',
            provider: BillingProblemDefinitions::class,
        );
    }
}

PHP);

        $wiredByProvider = GateRunner::default()->run($ws->root, ['error-registry'])[0];
        expect($wiredByProvider->passed)->toBeTrue();

        // Replace service provider wiring with WithDiagnostics::problemProviders() -> passes
        unlink($ws->path('packages/billing/src/Laravel/BillingServiceProvider.php'));
        $ws->write('packages/billing/src/BillingExtension.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Billing;

use Acme\Billing\Internal\Errors\BillingProblemDefinitions;
use Packman\Attributes\Api;
use Packman\Extensions\Concerns\Runtime\ProvidesDiagnostics;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;

#[Api(since: '1.0')]
final class BillingExtension implements WithDiagnostics
{
    use ProvidesDiagnostics;

    public function problemProviders(): array
    {
        return [BillingProblemDefinitions::class];
    }
}

PHP);

        $wiredByDiagnostics = GateRunner::default()->run($ws->root, ['error-registry'])[0];
        expect($wiredByDiagnostics->passed)->toBeTrue();
    } finally {
        $ws->cleanup();
    }
});

it('detects nested migration filename and timestamp collisions in SchemaGate', function (): void {
    $ws = new TempWorkspace('packman-schema-nested-migrations-');

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $pkg = $ws->seedCleanMonorepoPackage('acme/ledger', 'packages/ledger', 'Acme\\Ledger\\');
        $ws->writePackmanJson([$pkg]);

        $ws->write('packages/ledger/database/migrations/tenant/2026_11_01_000010_create_a.php', "<?php\n");
        $ws->write('packages/ledger/database/migrations/tenant/2026_11_01_000010_create_b.php', "<?php\n");
        $ws->write('packages/ledger/database/migrations/tenant/bad_name.php', "<?php\n");

        $result = GateRunner::default()->run($ws->root, ['schema-gate'])[0];
        expect($result->passed)->toBeFalse()
            ->and(implode("\n", $result->violations))
            ->toContain('Duplicate migration timestamp prefix 2026_11_01_000010')
            ->toContain('bad_name.php');
    } finally {
        $ws->cleanup();
    }
});

it('catches inline FQN references and Internal namespace aliases in OwnershipGate and PackageGraphGate', function (): void {
    $ws = new TempWorkspace('packman-inline-fqn-gates-');

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $core = $ws->seedCleanMonorepoPackage('acme/core', 'packages/core', 'Acme\\Core\\', 'php-library', 'L1');
        $addon = $ws->seedCleanMonorepoPackage('acme/addon', 'packages/addon', 'Acme\\Addon\\', 'laravel-package', 'L2');
        $dev = $ws->seedCleanMonorepoPackage('acme/dev', 'packages/dev', 'Acme\\Dev\\', 'laravel-package', 'L4', devOnly: true);
        $ws->writePackmanJson([$core, $addon, $dev]);

        $ws->write('packages/core/src/Internal/Secret.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Core\Internal;

use Packman\Attributes\Internal;

#[Internal]
final class Secret
{
    public static function ping(): string
    {
        return 'secret';
    }
}

PHP);
        $ws->write('packages/core/src/Support/Hidden.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Core\Support;

use Packman\Attributes\Internal;

#[Internal]
final class Hidden {}

PHP);

        // 1) Inline FQN bypassing use-import checks in OwnershipGate & PackageGraphGate
        $ws->write('packages/addon/src/InlineBypass.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Addon;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class InlineBypass
{
    public function run(): string
    {
        $_ = \Acme\Core\Support\Hidden::class;
        $_dev = \Acme\Dev\Contracts\SampleService::class;

        return \Acme\Core\Internal\Secret::ping();
    }
}

PHP);

        $ownership = GateRunner::default()->run($ws->root, ['ownership'])[0];
        $graph = GateRunner::default()->run($ws->root, ['package-graph'])[0];

        expect($ownership->passed)->toBeFalse()
            ->and(implode("\n", $ownership->violations))
            ->toContain('Acme\Core\Internal\Secret')
            ->toContain('Acme\Core\Support\Hidden')
            ->and($graph->passed)->toBeFalse()
            ->and(implode("\n", $graph->violations))
            ->toContain('Acme\Dev\Contracts\SampleService')
            ->toContain('without a declared dependency');

        // 2) `use Acme\Core\Internal as I;` namespace alias without referencing a child class
        $ws->write('packages/addon/src/InlineBypass.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Addon;

use Acme\Core\Internal as I;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class InlineBypass {}

PHP);

        $aliasOwnership = GateRunner::default()->run($ws->root, ['ownership'])[0];
        expect($aliasOwnership->passed)->toBeFalse()
            ->and(implode("\n", $aliasOwnership->violations))->toContain('Acme\Core\Internal');
    } finally {
        $ws->cleanup();
    }
});

it('rejects strict_types=0 and supports Composer array PSR-4 paths in NamingGate', function (): void {
    $ws = new TempWorkspace('packman-naming-blindspots-');

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $pkg = $ws->seedCleanMonorepoPackage('acme/multi', 'packages/multi', 'Acme\\Multi\\');
        $ws->writeJson('packages/multi/composer.json', [
            'name' => 'acme/multi',
            'description' => 'Multi PSR-4 roots.',
            'type' => 'library',
            'license' => 'MIT',
            'require' => ['php' => '>=8.5 <8.7'],
            'autoload' => [
                'psr-4' => [
                    'Acme\\Multi\\' => ['src/', 'src/Alt/'],
                ],
            ],
        ]);
        $ws->writePackmanJson([$pkg]);

        $ws->write('packages/multi/src/Alt/AltService.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Multi;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class AltService {}

PHP);

        expect(GateRunner::default()->run($ws->root, ['naming'])[0]->passed)->toBeTrue();

        $ws->write('packages/multi/src/Alt/AltService.php', <<<'PHP'
<?php

declare(strict_types=0);

namespace Acme\Multi;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class AltService {}

PHP);

        $zeroStrict = GateRunner::default()->run($ws->root, ['naming'])[0];
        expect($zeroStrict->passed)->toBeFalse()
            ->and(implode("\n", $zeroStrict->violations))->toContain('Missing declare(strict_types=1)');
    } finally {
        $ws->cleanup();
    }
});

it('does not exempt other $_SERVER accesses on the same line as $_SERVER[argv] in RuntimeGlobalsGate', function (): void {
    $ws = new TempWorkspace('packman-runtime-globals-argv-');

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $pkg = $ws->seedCleanMonorepoPackage('acme/cli', 'packages/cli', 'Acme\\Cli\\');
        $ws->writePackmanJson([$pkg]);

        $ws->write('packages/cli/src/Laravel/CliProbe.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Cli\Laravel;

use Packman\Attributes\Internal;

#[Internal]
final class CliProbe
{
    public function probe(): array
    {
        return [$_SERVER['argv'] ?? [], $_SERVER['HTTP_HOST'] ?? ''];
    }
}

PHP);

        $result = GateRunner::default()->run($ws->root, ['runtime-globals'])[0];
        expect($result->passed)->toBeFalse()
            ->and($result->violations)->toHaveCount(1)
            ->and($result->violations[0])->toContain('Direct superglobal $_SERVER access');
    } finally {
        $ws->cleanup();
    }
});

it('does not treat a named argument in position 0 as positional id in ExtensionContractGate', function (): void {
    $ws = new TempWorkspace('packman-ext-contract-named-arg-');

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $pkg = $ws->seedCleanMonorepoPackage('acme/plug', 'packages/plug', 'Acme\\Plug\\');
        $ws->writePackmanJson([$pkg]);

        $ws->write('packages/plug/src/PluginFactory.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Plug;

use Packman\Attributes\Api;
use Packman\Plugins\Data\Plugin\PluginManifest;

#[Api(since: '1.0')]
final class PluginFactory
{
    public function make(string $dynamicId): PluginManifest
    {
        return new PluginManifest(version: '1.0', id: $dynamicId);
    }
}

PHP);

        $result = GateRunner::default()->run($ws->root, ['extension-contract'])[0];
        expect($result->passed)->toBeTrue();
    } finally {
        $ws->cleanup();
    }
});

it('autoloads workspace ConfigSection classes during ConfigSchemaGenerator::sync()', function (): void {
    $ws = new TempWorkspace('packman-config-autoload-');

    try {
        $pkg = $ws->seedCleanMonorepoPackage('acme/sec', 'packages/sec', 'Acme\\Sec\\');
        $ws->writeJson('composer.json', ['config' => ['vendor-dir' => 'vendor']]);
        $ws->write('vendor/composer/autoload_psr4.php', '<?php return '.var_export([
            'Acme\\Sec\\' => [$ws->path('packages/sec/src')],
        ], true).';');

        $ws->write('packages/sec/src/Config/SampleSection.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Sec\Config;

use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;
use stdClass;

#[Internal]
final class SampleSection implements ConfigSection
{
    public function key(): string
    {
        return 'sec';
    }

    public function settingsClass(): string
    {
        return stdClass::class;
    }

    public function compile(ConfigReader $reader): object
    {
        $enabled = $reader->bool('enabled', true);

        return (object) ['enabled' => $enabled];
    }
}

PHP);

        $sync = (new ConfigSchemaGenerator)->sync($ws->root, [$pkg], write: true);
        expect($sync['ok'])->toBeTrue()
            ->and($sync['changed'])->toBe(['packages/sec/resources/schemas/config.schema.json']);

        $decoded = json_decode((string) file_get_contents($ws->path('packages/sec/resources/schemas/config.schema.json')), true, 512, JSON_THROW_ON_ERROR);
        expect($decoded['properties']['sections']['properties']['sec.enabled']['type'] ?? null)->toBe('boolean');
    } finally {
        $ws->cleanup();
    }
});

it('deletes stale error-codes.json when ErrorCodeSchemaGenerator runs with write=true', function (): void {
    $ws = new TempWorkspace('packman-stale-error-codes-');

    try {
        $pkg = $ws->seedCleanMonorepoPackage('acme/empty', 'packages/empty', 'Acme\\Empty\\');
        $stalePath = $ws->write('packages/empty/resources/contracts/error-codes.json', "{\"codes\":[]}\n");

        $check = (new ErrorCodeSchemaGenerator)->sync($ws->root, [$pkg], 'urn:packman:problem:', write: false);
        expect($check['ok'])->toBeFalse()
            ->and(implode("\n", $check['diagnostics']))->toContain('Stale error-codes.json')
            ->and(is_file($stalePath))->toBeTrue();

        $write = (new ErrorCodeSchemaGenerator)->sync($ws->root, [$pkg], 'urn:packman:problem:', write: true);
        expect($write['ok'])->toBeTrue()
            ->and($write['changed'])->toBe(['packages/empty/resources/contracts/error-codes.json'])
            ->and(is_file($stalePath))->toBeFalse();
    } finally {
        $ws->cleanup();
    }
});

it('validates package require.php constraints against compatibility matrix in CompatibilityMatrixChecker', function (string $expected, string $pkgConstraint, bool $shouldPass): void {
    $ws = new TempWorkspace('packman-compat-php-');

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $pkg = $ws->seedCleanMonorepoPackage('acme/core', 'packages/core', 'Acme\\Core\\', 'php-library', 'L1');
        $ws->writeJson('packages/core/composer.json', [
            'name' => 'acme/core',
            'description' => 'Core.',
            'type' => 'library',
            'require' => ['php' => $pkgConstraint],
            'autoload' => ['psr-4' => ['Acme\\Core\\' => 'src/']],
        ]);
        $ws->writePackmanJson([$pkg]);
        $ws->writeJson('compatibility.json', ['php' => $expected]);

        $report = (new CompatibilityMatrixChecker)->check($ws->root);
        expect($report['ok'])->toBe($shouldPass);
    } finally {
        $ws->cleanup();
    }
})->with([
    'exact range match' => ['>=8.5 <8.7', '>=8.5 <8.7', true],
    'wider caret covers range' => ['>=8.5 <8.7', '^8.5', true],
    'or wildcards cover range' => ['>=8.5 <8.7', '8.5.*|8.6.*', true],
    'narrow wildcard misses 8.6' => ['>=8.5 <8.7', '8.5.*', false],
    'higher floor misses 8.5' => ['>=8.5 <8.7', '>=8.6', false],
    'old major incompatible' => ['>=8.5 <8.7', '^7.4', false],
    'narrower package fails caret matrix' => ['^8.4', '^8.5', false],
    'unparseable constraint fails' => ['>=8.5 <8.7', 'not-a-version', false],
]);
