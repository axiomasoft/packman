<?php

declare(strict_types=1);

use Packman\DevTools\Commands\Gates\GateRunnerCommand;
use Packman\DevTools\Commands\Make\MakeCommand;
use Packman\DevTools\Console\ApplicationFactory;
use Packman\DevTools\Contracts\Gates\QualityGate;
use Packman\DevTools\Contracts\Scaffold\ScaffoldProfile;
use Packman\DevTools\Data\Gates\GateContext;
use Packman\DevTools\Data\Gates\GateResult;
use Packman\DevTools\Gates\Boundaries\ConfigCompositionGate;
use Packman\DevTools\Gates\Boundaries\TableWriteOwnershipGate;
use Packman\DevTools\Gates\Runner\GateRunner;
use Packman\DevTools\Gates\Runner\PackmanManifestReader;
use Packman\DevTools\Internal\ProjectAutoload;
use Packman\DevTools\Scaffold\GeneratedFile;
use Packman\DevTools\Scaffold\Layout;
use Packman\DevTools\Scaffold\Place;
use Packman\DevTools\Scaffold\ProfileDescriptor;
use Packman\DevTools\Scaffold\ProviderRegistration;
use Packman\DevTools\Scaffold\StubStore;
use Packman\DevTools\Tests\Support\TempWorkspace;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class FixtureCustomQualityGate implements QualityGate
{
    public function id(): string
    {
        return 'acme-custom-gate';
    }

    public function category(): string
    {
        return 'custom';
    }

    public function description(): string
    {
        return 'Custom workspace gate fixture.';
    }

    public function run(GateContext $context): GateResult
    {
        return GateResult::pass($this->id(), $this->category(), ['Custom gate ran.']);
    }
}

final class FixtureCustomScaffoldProfile implements ScaffoldProfile
{
    public function descriptor(): ProfileDescriptor
    {
        return new ProfileDescriptor('acme-domain', 'Custom domain package profile.', ['Domain', 'Internal']);
    }

    public function files(Place $place, StubStore $stubs, array $variables, bool $overwrite = false, bool $minimal = false): array
    {
        return [
            new GeneratedFile(
                $place->relativeDirectory.'/DOMAIN.md',
                "# {$variables['composer_name']} ({$variables['namespace']} / {$variables['table_prefix']})\n",
                $overwrite,
            ),
        ];
    }
}

it('supports custom quality gates, gates.disabled, --skip, custom table/config exemptions, and ApplicationFactory extra commands', function (): void {
    $ws = new TempWorkspace;

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $pkg = $ws->seedCleanMonorepoPackage('acme/billing', 'packages/billing', 'Acme\\Billing\\', 'laravel-package', 'L2');

        $ws->write('packages/billing/src/CustomExempt/ReadsEnv.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Billing\CustomExempt;

use Packman\Attributes\Internal;

#[Internal]
final class ReadsEnv
{
    public function value(): mixed
    {
        return env('ACME_FLAG');
    }
}
PHP);

        $ws->write('packages/billing/src/Internal/WritesLedger.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Billing\Internal;

use Illuminate\Support\Facades\DB;
use Packman\Attributes\Internal;

#[Internal]
final class WritesLedger
{
    public function write(): void
    {
        DB::table('erp_ledger')->insert(['ok' => 1]);
    }
}
PHP);

        $ws->writeJson('packman.json', [
            '$schema' => './schemas/packman.schema.json',
            'schema_version' => 1,
            'name' => 'acme/monorepo',
            'profile' => 'modular-platform',
            'php' => '^8.5',
            'phpstan_level' => 'max',
            'provider_max_lines' => 80,
            'packages' => [$pkg],
            'gates' => [
                'custom' => [FixtureCustomQualityGate::class],
                'disabled' => ['php-api'],
                'system_owner_packages' => ['acme/kernel'],
                'protected_table_prefixes' => ['erp_'],
                'config_composition' => [
                    'exempt_segments' => ['CustomExempt'],
                ],
            ],
        ]);

        $results = GateRunner::default()->run($ws->root);
        $byId = [];

        foreach ($results as $result) {
            $byId[$result->gateId] = $result;
        }

        expect($byId)->toHaveKey('acme-custom-gate')
            ->and($byId['acme-custom-gate']->passed)->toBeTrue()
            ->and($byId)->not->toHaveKey('php-api')
            ->and($byId[(new ConfigCompositionGate)->id()]->passed)->toBeTrue()
            ->and($byId[(new TableWriteOwnershipGate)->id()]->passed)->toBeFalse();

        // --skip filters out table-write-ownership via GateRunnerCommand CLI.
        $cmd = new GateRunnerCommand($ws->root);
        $tester = new CommandTester($cmd);
        $exit = $tester->execute([
            '--only' => ['acme-custom-gate', 'table-write-ownership'],
            '--skip' => ['table-write-ownership'],
            '--json' => true,
        ]);
        $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);

        expect($exit)->toBe(Command::SUCCESS)
            ->and(array_column($report['gates'], 'id'))->toBe(['acme-custom-gate']);

        // ApplicationFactory accepts extra commands and custom GateRunner.
        $extra = new class extends Command
        {
            public function __construct()
            {
                parent::__construct('acme:hello');
            }
        };
        $app = ApplicationFactory::create($ws->root, [$extra], new GateRunner([new FixtureCustomQualityGate]));
        expect($app->has('acme:hello'))->toBeTrue();
    } finally {
        $ws->cleanup();
    }
});

it('accepts custom workspace profiles in PackmanManifestReader and rejects unknown profiles', function (): void {
    $ws = new TempWorkspace;

    try {
        $ws->seedSchemasFromRepo(dirname(__DIR__, 4));
        $ws->writeJson('schemas/profiles/acme-domain.profile.json', [
            'profile' => 'acme-domain',
            'composer_type' => 'library',
            'require_src' => true,
            'allow_laravel_required' => true,
            'allowed_directories' => ['Contracts', 'Data', 'Internal'],
        ]);

        $pkg = $ws->seedCleanMonorepoPackage('acme/orders', 'packages/orders', 'Acme\\Orders\\', 'acme-domain', 'L2');
        $ws->writePackmanJson([$pkg]);

        $config = new PackmanManifestReader()->read($ws->root);
        expect($config->profileConfig('acme-domain'))->not->toBeNull();

        $ws->writePackmanJson([[...$pkg, 'profile' => 'nonexistent-profile']]);
        expect(fn () => new PackmanManifestReader()->read($ws->root))
            ->toThrow(RuntimeException::class, 'Unknown package profile [nonexistent-profile]');
    } finally {
        $ws->cleanup();
    }
});

it('supports layered StubStore, custom ScaffoldProfile, vendor namespaces, and CLI --stubs/--namespace/--table-prefix', function (): void {
    $ws = new TempWorkspace;

    try {
        $ws->write('custom-stubs/php-library/README.md.stub', "# OVERRIDDEN {{ composer_name }} ({{ namespace }})\n");
        $ws->writeJson('packman.json', [
            'schema_version' => 1,
            'name' => 'acme/monorepo',
            'profile' => 'modular-platform',
            'packages' => [],
            'scaffold' => [
                'default_vendor' => 'acme',
                'vendor_namespaces' => ['acme' => 'AcmeCorp'],
                'profiles' => [FixtureCustomScaffoldProfile::class],
            ],
        ]);

        // Layered StubStore falls back to bundled stubs for non-overridden files.
        $layered = StubStore::layered($ws->root.'/custom-stubs', StubStore::defaultRoot());
        expect($layered->render('php-library/README.md.stub', ['composer_name' => 'acme/x', 'namespace' => 'AcmeCorp\\X']))
            ->toBe("# OVERRIDDEN acme/x (AcmeCorp\\X)\n")
            ->and($layered->exists('php-library/CHANGELOG.md.stub'))->toBeTrue();

        // Symlink escape inside custom stub layer is refused.
        $outside = tempnam(sys_get_temp_dir(), 'packman-escape-');
        file_put_contents($outside, 'secret');
        symlink($outside, $ws->root.'/custom-stubs/escape.stub');

        try {
            expect(fn () => $layered->render('escape.stub', []))
                ->toThrow(RuntimeException::class, 'stay inside the stub root');
        } finally {
            @unlink($outside);
        }

        // MakeCommand with --stubs, --namespace, --table-prefix.
        $tester = new CommandTester(new MakeCommand($ws->root));
        $exit = $tester->execute([
            'profile' => 'php-library',
            'name' => 'ledger',
            '--stubs' => 'custom-stubs',
            '--namespace' => 'AcmeCorp\\Finance\\Ledger',
            '--table-prefix' => 'fin_',
            '--root' => $ws->root,
        ]);

        expect($exit)->toBe(Command::SUCCESS)
            ->and(file_get_contents($ws->root.'/packages/ledger/README.md'))
            ->toBe("# OVERRIDDEN acme/ledger (AcmeCorp\\Finance\\Ledger)\n");

        // MakeCommand with custom ScaffoldProfile loaded from packman.json scaffold.profiles.
        $customExit = $tester->execute([
            'profile' => 'acme-domain',
            'name' => 'billing',
            '--table-prefix' => 'bil',
            '--root' => $ws->root,
        ]);

        expect($customExit)->toBe(Command::SUCCESS)
            ->and(file_get_contents($ws->root.'/packages/billing/DOMAIN.md'))
            ->toBe("# acme/billing (AcmeCorp\\Billing / bil)\n");

        // Custom migration timestamp in Layout.
        $layout = new Layout(migrationTimestamp: '2027_03_15_000001');
        $files = $layout->filesFor('packman-module', Place::fromInput('acme/crm'));
        $paths = array_map(static fn (GeneratedFile $f): string => $f->relativePath, $files);
        expect($paths)->toContain('packages/crm/database/migrations/tenant/2027_03_15_000001_create_cr_records_table.php');
    } finally {
        $ws->cleanup();
    }
});

it('hardens ProjectAutoload vendor-dir containment and ProviderRegistration FQCN validation', function (): void {
    $ws = new TempWorkspace;
    $outsideDir = sys_get_temp_dir().'/packman-outside-vendor-'.bin2hex(random_bytes(4));
    mkdir($outsideDir.'/composer', 0755, true);
    $markerFile = $outsideDir.'/pwned.flag';
    file_put_contents($outsideDir.'/composer/autoload_classmap.php', '<?php file_put_contents('.var_export($markerFile, true).", 'ran'); return [];");

    try {
        $ws->writeJson('composer.json', [
            'name' => 'acme/escape',
            'config' => [
                'vendor-dir' => $outsideDir,
            ],
        ]);

        $ran = ProjectAutoload::run($ws->root, static fn (): bool => true);
        expect($ran)->toBeTrue()
            ->and(is_file($markerFile))->toBeFalse();
    } finally {
        @unlink($markerFile);
        @unlink($outsideDir.'/composer/autoload_classmap.php');
        @rmdir($outsideDir.'/composer');
        @rmdir($outsideDir);
        $ws->cleanup();
    }

    $phpConfig = "<?php\n\nreturn [\n    'providers' => [\n    ],\n];\n";

    expect(fn () => ProviderRegistration::registerInPhpArray($phpConfig, ['providers'], 'App\\Foo; system("id"); //'))
        ->toThrow(InvalidArgumentException::class, 'Invalid PHP provider class name');
    expect(fn () => ProviderRegistration::registerInPhpArray($phpConfig, ['providers'], ''))
        ->toThrow(InvalidArgumentException::class, 'Invalid PHP provider class name');
});
