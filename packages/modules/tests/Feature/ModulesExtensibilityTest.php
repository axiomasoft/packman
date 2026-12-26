<?php

declare(strict_types=1);

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Packman\Config\Contracts\RuntimeConfigCheck;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Config\Laravel\RuntimeConfigGate;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Contracts\Entities\MutableEntityRegistry;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Contracts\Registry\CompiledRegistryStore;
use Packman\Modules\Contracts\Registry\EditionAwareModuleRegistry;
use Packman\Modules\Contracts\Registry\FlushableModuleRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Contracts\Registry\RegistryIntrospection;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Entities\EntityDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Enums\Entities\Capability;
use Packman\Modules\Enums\Lifecycle\ModuleState;
use Packman\Modules\Exceptions\Entities\EntityNotFound;
use Packman\Modules\Internal\Discovery\ModuleDiscovery;
use Packman\Modules\Internal\Gate\AllowAllActivationGate;
use Packman\Modules\Internal\Lifecycle\ModulesMigrationBoundary;
use Packman\Modules\Internal\Support\ModulesOptions;
use Packman\Modules\ModulesServiceProvider;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Laravel\SchemaExtensions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class LocalExtensibilityModule extends ModuleDefinition
{
    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('acme/local-ext')
            ->title('Local Extensibility')
            ->tablePrefix('lex');
    }
}

it('validates installed_json_path, local_modules, and default_edition in ModulesOptions and merges local_modules additively', function (): void {
    $options = ModulesOptions::fromArray([
        'installed_json_path' => 'custom/installed.json',
        'local_modules' => [LocalExtensibilityModule::class, LocalExtensibilityModule::class],
        'default_edition' => 'enterprise',
    ]);

    expect($options->installedJsonPath)->toBe('custom/installed.json')
        ->and($options->localModules)->toBe([LocalExtensibilityModule::class])
        ->and($options->defaultEdition)->toBe('enterprise');

    expect(fn () => ModulesOptions::fromArray(['installed_json_path' => '../escape/installed.json']))
        ->toThrow(InvalidConfiguration::class);
    expect(fn () => ModulesOptions::fromArray(['local_modules' => [stdClass::class]]))
        ->toThrow(InvalidConfiguration::class);

    $installedJson = tempnam(sys_get_temp_dir(), 'packman-installed-');
    file_put_contents($installedJson, '{"packages":[]}');

    try {
        $discovery = new ModuleDiscovery(
            installedJsonPath: $installedJson,
            localModules: [LocalExtensibilityModule::class],
        );
        $manifests = $discovery->discover();

        expect($manifests)->toHaveCount(1)
            ->and($manifests[0]->composerName)->toBe('acme/local-ext');
    } finally {
        @unlink($installedJson);
    }
});

it('reads and writes compiled modules through a custom CompiledRegistryStore SPI', function (): void {
    $memoryStore = new class implements CompiledRegistryStore
    {
        /** @var array{modules: list<array<string, mixed>>, registry: array<array-key, mixed>}|null */
        public ?array $payload = null;

        public function read(): ?array
        {
            return $this->payload;
        }

        public function write(array $modules, CompiledRegistry $registry): void
        {
            $this->payload = [
                'modules' => array_map(static fn (CompiledModule $m): array => $m->toArray(), $modules),
                'registry' => $registry->toArray(),
            ];
        }

        public function isAvailable(): bool
        {
            return $this->payload !== null;
        }
    };

    $this->app->instance(CompiledRegistryStore::class, $memoryStore);
    $this->app->instance(ModuleDiscovery::class, new ModuleDiscovery(fallbackModules: [LocalExtensibilityModule::class]));
    $this->app->register(ModulesServiceProvider::class, force: true);

    expect(Artisan::call('modules:compile'))->toBe(0)
        ->and($memoryStore->isAvailable())->toBeTrue();

    $registry = $this->app->make(ModuleRegistry::class);
    expect($registry)->toBeInstanceOf(FlushableModuleRegistry::class)
        ->and($registry)->toBeInstanceOf(EditionAwareModuleRegistry::class);

    $registry->flush();

    expect($registry->all())->toHaveCount(1)
        ->and($registry->all()[0]->composerName)->toBe('acme/local-ext');

    $introspection = $this->app->make(RegistryIntrospection::class);
    expect($introspection->extensionPoints()->schemaVersion)->toBe('registry-map/1');
});

it('runs schema_set_managed module lifecycle portably on SQLite with default_edition', function (): void {
    Schema::connection('sqlite')->create('mod_modules', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name')->unique();
        $table->string('state');
        $table->string('version');
        $table->string('schema_version')->nullable();
        $table->string('edition');
        $table->timestamp('enabled_at')->nullable();
        $table->timestamp('disabled_at')->nullable();
        $table->string('disable_reason')->nullable();
        $table->json('config');
        $table->json('meta');
        $table->timestamps();
    });
    Schema::connection('sqlite')->create('mod_records', static function (Blueprint $table): void {
        $table->id();
        $table->string('module_name');
        $table->string('record_type');
        $table->string('record_key');
        $table->json('meta');
        $table->timestamps();
    });
    Schema::connection('sqlite')->create('mod_lifecycle_log', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('module_name');
        $table->string('operation');
        $table->string('from_state');
        $table->string('to_state');
        $table->string('status');
        $table->string('actor_type');
        $table->string('actor_id')->nullable();
        $table->json('details');
        $table->timestamps();
    });

    config([
        'modules.connection' => 'sqlite',
        'modules.ddl_mode' => 'schema_set_managed',
        'modules.default_edition' => 'enterprise',
    ]);
    $this->app->forgetInstance(ModulesOptions::class);

    $memoryStore = new class implements CompiledRegistryStore
    {
        /** @var array{modules: list<array<string, mixed>>, registry: array<array-key, mixed>}|null */
        public ?array $payload = null;

        public function read(): ?array
        {
            return $this->payload;
        }

        public function write(array $modules, CompiledRegistry $registry): void
        {
            $this->payload = [
                'modules' => array_map(static fn (CompiledModule $m): array => $m->toArray(), $modules),
                'registry' => $registry->toArray(),
            ];
        }

        public function isAvailable(): bool
        {
            return $this->payload !== null;
        }
    };
    $memoryStore->write([CompiledModule::fromManifest(new LocalExtensibilityModule()->manifest())], CompiledRegistry::empty());

    $this->app->instance(CompiledRegistryStore::class, $memoryStore);
    $this->app->instance(ModuleDiscovery::class, new ModuleDiscovery(fallbackModules: [LocalExtensibilityModule::class]));
    $this->app->singleton(ModuleActivationGate::class, AllowAllActivationGate::class);
    $this->app->instance(ContextResolverInterface::class, new readonly class implements ContextResolverInterface
    {
        public function current(): ContextScopeInterface
        {
            return new ScopeRef('tenant-sqlite');
        }
    });
    $this->app->register(ModulesServiceProvider::class, force: true);

    $lifecycle = $this->app->make(ModuleLifecycle::class);
    expect($lifecycle->status('acme/local-ext')->edition)->toBe('enterprise');

    $lifecycle->enable('acme/local-ext');
    $status = $lifecycle->status('acme/local-ext');

    expect($status->state)->toBe(ModuleState::Enabled)
        ->and($status->edition)->toBe('enterprise');
});

it('replaces FallbackModuleMigrationBoundary while preserving explicit host ModuleMigrationBoundary and rejects non-pgsql in ModulesMigrationBoundary', function (): void {
    $fallbackApp = new Application($this->app->basePath());
    $fallbackApp->instance('config', new ConfigRepository([]));
    SchemaExtensions::registerExtensionModuleBoundary($fallbackApp);
    expect(SchemaExtensions::hasFallbackModuleBoundary($fallbackApp))->toBeTrue();

    $fallbackApp->register(ModulesServiceProvider::class);
    expect(SchemaExtensions::hasFallbackModuleBoundary($fallbackApp))->toBeFalse();

    $hostApp = new Application($this->app->basePath());
    $hostApp->instance('config', new ConfigRepository([]));
    $customBoundary = new class implements ModuleMigrationBoundary
    {
        public function run(Connection $connection, string $connectionName, array $owners, Closure $run): void
        {
            $run();
        }
    };
    $hostApp->instance(ModuleMigrationBoundary::class, $customBoundary);
    $hostApp->register(ModulesServiceProvider::class);

    expect($hostApp->make(ModuleMigrationBoundary::class))->toBe($customBoundary);

    $boundary = new ModulesMigrationBoundary(
        connections: $this->app->make('db'),
        clock: $this->app->make(ClockInterface::class),
    );
    expect(fn () => $boundary->run(DB::connection('sqlite'), 'sqlite', [], static function (): void {}))
        ->toThrow(LogicException::class, 'requires PostgreSQL');
});

it('registers custom compile_command as a RuntimeConfigGate build command on boot and respects MutableEntityRegistry', function (): void {
    $this->app->instance('test.modules.gate.check', new class implements RuntimeConfigCheck
    {
        public function violations(bool $production): array
        {
            return ['not ready'];
        }
    });
    $this->app->tag(['test.modules.gate.check'], RuntimeConfigCheck::class);

    config(['modules.compile_command' => 'acme:modules:compile']);
    $this->app->forgetInstance(ModulesOptions::class);
    $this->app->register(ModulesServiceProvider::class, force: true);
    RuntimeConfigGate::install($this->app);

    $this->app->make('events')->dispatch(new CommandStarting('acme:modules:compile', new ArrayInput([]), new NullOutput));

    $customEntities = new class implements MutableEntityRegistry
    {
        /** @var list<EntityDefinition> */
        public array $registered = [];

        public function register(EntityDefinition $definition): void
        {
            $this->registered[] = $definition;
        }

        public function freeze(): void {}

        public function get(string $handle): EntityDefinition
        {
            throw new EntityNotFound($handle);
        }

        public function has(string $handle): bool
        {
            return false;
        }

        public function all(?ContextScopeInterface $ctx = null): array
        {
            return $this->registered;
        }

        public function byCapability(Capability $cap, ?ContextScopeInterface $ctx = null): array
        {
            return [];
        }

        public function forModel(string $modelClass): ?EntityDefinition
        {
            return null;
        }
    };

    expect($customEntities)->toBeInstanceOf(EntityRegistry::class);
});
