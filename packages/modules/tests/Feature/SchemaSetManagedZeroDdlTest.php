<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Packman\Context\Contracts\ActorResolverInterface;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Contracts\Lifecycle\PurgeHook;
use Packman\Modules\Contracts\Lifecycle\RecordsRegistrar;
use Packman\Modules\Contracts\Lifecycle\UpgradeHook;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Data\Lifecycle\ModuleRuntimeContext;
use Packman\Modules\Enums\Lifecycle\DisableReason;
use Packman\Modules\Enums\Lifecycle\ModuleState;
use Packman\Modules\Exceptions\Lifecycle\ModuleUpgradeFailedException;
use Packman\Modules\Internal\Discovery\ModuleDiscovery;
use Packman\Modules\Internal\Gate\AllowAllActivationGate;
use Packman\Modules\Internal\Lifecycle\DatabaseModuleStateReader;
use Packman\Modules\Internal\Registry\CompiledModuleRegistry;
use Packman\Modules\Internal\Registry\RepositoryModuleRegistryCache;
use Packman\Modules\Internal\Support\ModulesOptions;
use Packman\Modules\ModulesServiceProvider;
use Packman\Modules\Tests\Stubs\Lifecycle\StubDisableHook;
use Packman\Modules\Tests\Stubs\Lifecycle\StubEnableHook;
use Packman\Modules\Tests\Stubs\StubActorResolver;

uses()->group('pg');

beforeEach(function (): void {
    $pg = DB::connection('pgsql');
    $pg->statement('DROP SCHEMA IF EXISTS public CASCADE');
    $pg->statement('CREATE SCHEMA public');
    DB::purge('pgsql');

    config([
        'modules.connection' => 'pgsql',
        'modules.ddl_mode' => 'schema_set_managed',
    ]);
    app()->forgetInstance(ModulesOptions::class);
    $this->app->singleton(ModuleActivationGate::class, AllowAllActivationGate::class);
    $this->app->register(ModulesServiceProvider::class);

    $this->purgeRecorder = new class implements PurgeHook
    {
        public int $invocations = 0;

        public function __invoke(ModuleRuntimeContext $ctx): void
        {
            $this->invocations++;
        }
    };
    $this->app->instance($this->purgeRecorder::class, $this->purgeRecorder);

    $this->upgradeRecorder = new class implements UpgradeHook
    {
        public int $invocations = 0;

        public bool $shouldFail = false;

        public function __invoke(ModuleRuntimeContext $ctx): void
        {
            $this->invocations++;
            $ctx->records->claim($ctx->module, 'setting', 'upgrade_step', ['version' => '1.1.0']);

            if ($this->shouldFail) {
                throw new RuntimeException('boom during upgrade hook');
            }
        }
    };
    $this->app->instance($this->upgradeRecorder::class, $this->upgradeRecorder);

    $purgeClass = $this->purgeRecorder::class;
    $upgradeClass = $this->upgradeRecorder::class;
    $managedModule = new class extends ModuleDefinition
    {
        public static string $purgeHookClass = '';

        public static string $upgradeHookClass = '';

        public function manifest(): ModuleManifest
        {
            return ModuleManifest::make('packman/stub-base')
                ->title('Stub Base')
                ->tablePrefix('sba')
                ->onEnable(StubEnableHook::class)
                ->onDisable(StubDisableHook::class)
                ->onPurge(self::$purgeHookClass)
                ->onUpgrade(self::$upgradeHookClass);
        }
    };
    $managedModule::$purgeHookClass = $purgeClass;
    $managedModule::$upgradeHookClass = $upgradeClass;
    $this->app->instance(ModuleDiscovery::class, new ModuleDiscovery(fallbackModules: [
        $managedModule::class,
    ]));

    $this->migrateSchemaSets(['axiomasoft/packman-modules:tenant'], 'pgsql');

    $this->managedRegistryPath = sys_get_temp_dir().'/packman_modules_schema_set_managed_'.bin2hex(random_bytes(4)).'.php';
    CompiledModuleRegistry::writeAtomic($this->managedRegistryPath, [
        new CompiledModule(
            composerName: 'packman/stub-base',
            title: 'Stub Base',
            tablePrefix: 'sba',
            requires: [],
            editions: [],
            components: [],
            onEnableHook: StubEnableHook::class,
            onDisableHook: StubDisableHook::class,
            onPurgeHook: $purgeClass,
            onUpgradeHook: $upgradeClass,
        ),
    ]);

    $this->app->instance(ModuleRegistry::class, new CompiledModuleRegistry(
        cachePath: $this->managedRegistryPath,
        stateReader: app()->make(DatabaseModuleStateReader::class, ['connection' => 'pgsql']),
        cache: new RepositoryModuleRegistryCache(
            new CacheRepository(new ArrayStore),
            ModulesOptions::fromArray(['cache' => ['ttl' => 3600, 'prefix' => 'modules']]),
        ),
        versionResolver: static fn (ContextScopeInterface $ctx): int => (int) DB::connection('pgsql')->table('mod_lifecycle_log')->count(),
    ));
});

afterEach(function (): void {
    if (isset($this->managedRegistryPath) && file_exists($this->managedRegistryPath)) {
        unlink($this->managedRegistryPath);
    }
});

it('executes zero runtime DDL across enable, upgrade, and uninstall with data removal under ddl_mode schema_set_managed', function (): void {
    $scope = new ScopeRef(id: 'acc-managed', attributes: ['slug' => 'acc-managed', 'status' => 'active']);
    $this->app->instance(ContextResolverInterface::class, new readonly class($scope) implements ContextResolverInterface
    {
        public function __construct(private ContextScopeInterface $scope) {}

        public function current(): ?ContextScopeInterface
        {
            return $this->scope;
        }
    });
    app()->instance(ActorResolverInterface::class, new StubActorResolver);

    $migrationsPath = realpath(__DIR__.'/../Stubs/Lifecycle/migrations/base');
    expect($migrationsPath)->toBeString();

    // Seed a pre-existing table claim in mod_records to prove purge in schema_set_managed does NOT drop tables.
    $preexistingTable = 'sba_preexisting_schema_set_table';
    Schema::connection('pgsql')->create($preexistingTable, static function ($table): void {
        $table->id();
    });

    app()->instance('modules.wiring', [
        'codeVersions' => ['packman/stub-base' => '1.0.0'],
        'migrationPaths' => ['packman/stub-base' => $migrationsPath],
    ]);
    app()->forgetInstance(RecordsRegistrar::class);
    app()->forgetInstance(ModuleLifecycle::class);

    /** @var ModuleLifecycle $lifecycle */
    $lifecycle = resolve(ModuleLifecycle::class);

    /** @var Connection $pg */
    $pg = DB::connection('pgsql');
    $pg->enableQueryLog();
    $pg->flushQueryLog();

    $lifecycle->enable('packman/stub-base');
    expect($lifecycle->status('packman/stub-base')->state)->toBe(ModuleState::Enabled)
        ->and(Schema::connection('pgsql')->hasTable('sba_widgets'))->toBeFalse()
        ->and($pg->table('mod_records')->where('module_name', 'packman/stub-base')->where('record_type', 'setting')->where('reference', 'greeting')->exists())->toBeTrue();

    // Record a schema claim as if migrated earlier, then verify upgrade and uninstall(keepData: false) emit 0 DDL.
    resolve(RecordsRegistrar::class)->claim('packman/stub-base', 'table', $preexistingTable);

    app()->instance('modules.wiring', [
        'codeVersions' => ['packman/stub-base' => '1.0.5'],
        'migrationPaths' => ['packman/stub-base' => $migrationsPath],
    ]);
    app()->forgetInstance(ModuleLifecycle::class);
    $lifecycle = resolve(ModuleLifecycle::class);

    // Failing onUpgradeHook rolls back hook records and version bump atomically.
    $this->upgradeRecorder->shouldFail = true;
    expect(fn () => $lifecycle->upgrade('packman/stub-base'))->toThrow(ModuleUpgradeFailedException::class);
    expect($lifecycle->status('packman/stub-base')->dbVersion)->toBe('1.0.0')
        ->and($pg->table('mod_records')->where('module_name', 'packman/stub-base')->where('record_type', 'setting')->where('reference', 'upgrade_step')->exists())->toBeFalse();

    $this->upgradeRecorder->shouldFail = false;

    app()->instance('modules.wiring', [
        'codeVersions' => ['packman/stub-base' => '1.1.0'],
        'migrationPaths' => ['packman/stub-base' => $migrationsPath],
    ]);
    app()->forgetInstance(ModuleLifecycle::class);
    $lifecycle = resolve(ModuleLifecycle::class);

    $lifecycle->upgrade('packman/stub-base');
    expect($lifecycle->status('packman/stub-base')->dbVersion)->toBe('1.1.0')
        ->and($this->upgradeRecorder->invocations)->toBe(2)
        ->and($pg->table('mod_records')->where('module_name', 'packman/stub-base')->where('record_type', 'setting')->where('reference', 'upgrade_step')->exists())->toBeTrue();

    $lifecycle->disable('packman/stub-base', DisableReason::Manual);
    $lifecycle->uninstall('packman/stub-base', keepData: false);

    expect($lifecycle->status('packman/stub-base')->state)->toBe(ModuleState::Purged)
        ->and($this->purgeRecorder->invocations)->toBe(1)
        ->and(Schema::connection('pgsql')->hasTable($preexistingTable))->toBeTrue();

    $queries = array_map(
        static fn (array $entry): string => strtoupper(ltrim((string) $entry['query'])),
        $pg->getQueryLog(),
    );

    $ddlQueries = array_values(array_filter(
        $queries,
        static fn (string $sql): bool => preg_match('/^\s*(CREATE|ALTER|DROP)\s+(TABLE|INDEX|SCHEMA)\b/', $sql) === 1,
    ));

    expect($ddlQueries)->toBe([]);
});
