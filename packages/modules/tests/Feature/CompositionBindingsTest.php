<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Contracts\Lifecycle\RecordsRegistrar;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistryCache;
use Packman\Modules\Contracts\Registry\ModuleStateReader;
use Packman\Modules\Contracts\Registry\RegistryIntrospection;
use Packman\Modules\Internal\Discovery\ModuleDiscovery;
use Packman\Modules\Internal\Entities\InMemoryEntityRegistry;
use Packman\Modules\Internal\Gate\AllowAllActivationGate;
use Packman\Modules\Internal\Lifecycle\DatabaseModuleLifecycle;
use Packman\Modules\Internal\Lifecycle\DatabaseModuleStateReader;
use Packman\Modules\Internal\Lifecycle\DatabaseRecordsRegistrar;
use Packman\Modules\Internal\Registry\CompiledModuleRegistry;
use Packman\Modules\Internal\Registry\ReadRegistryIntrospection;
use Packman\Modules\Internal\Registry\RepositoryModuleRegistryCache;
use Packman\Modules\Internal\Settings\CompiledSettingDefaultsProvider;
use Packman\Modules\Internal\Support\ModulesOptions;
use Packman\Modules\Laravel\LifecycleRegistrar;
use Packman\Modules\Laravel\ModulesBootRegistrar;
use Packman\Modules\Laravel\RegistryRegistrar;
use Packman\Modules\Laravel\SettingsRegistrar;
use Packman\Modules\ModulesServiceProvider;
use Packman\Settings\Contracts\SettingDefaultsProviderInterface;

beforeEach(function (): void {
    $this->app->register(ModulesServiceProvider::class);
});

it('keeps Registry register bindings on the measured key, concrete and lifetime', function (): void {
    $app = $this->app;
    assertSingletonBinding($app, InMemoryEntityRegistry::class, InMemoryEntityRegistry::class);
    assertSingletonBinding($app, EntityRegistry::class, InMemoryEntityRegistry::class);
    assertSingletonBinding($app, ModuleDiscovery::class, ModuleDiscovery::class);
    assertSingletonBinding($app, ModuleActivationGate::class, ModuleActivationGate::class);
    assertSingletonBinding($app, ModuleRegistryCache::class, RepositoryModuleRegistryCache::class);
    assertSingletonBinding($app, ModuleRegistry::class, CompiledModuleRegistry::class);
    assertSingletonBinding($app, RegistryIntrospection::class, ReadRegistryIntrospection::class);
});

it('keeps Lifecycle register bindings on the measured key, concrete and lifetime', function (): void {
    $app = $this->app;
    assertSingletonBinding($app, ModuleStateReader::class, DatabaseModuleStateReader::class);
    assertSingletonBinding($app, RecordsRegistrar::class, DatabaseRecordsRegistrar::class);
    assertSingletonBinding($app, ModuleLifecycle::class, DatabaseModuleLifecycle::class);

    expect($app->getBindings())->toHaveKey('modules.wiring');
    expect($app->isShared('modules.wiring'))->toBeTrue();
    $first = $app->make('modules.wiring');
    expect($first)->toBeArray()
        ->and($first)->toHaveKeys(['codeVersions', 'migrationPaths']);
    expect($app->make('modules.wiring'))->toBe($first);
    $app->forgetScopedInstances();
    expect($app->make('modules.wiring'))->toBe($first);
});

it('keeps Settings register bindings on the measured key, concrete and lifetime', function (): void {
    assertSingletonBinding(
        $this->app,
        SettingDefaultsProviderInterface::class,
        CompiledSettingDefaultsProvider::class,
    );
});

it('resolves ModulesOptions from the composition instance', function (): void {
    $app = $this->app;
    expect($app->bound(ModulesOptions::class))->toBeTrue();
    $first = $app->make(ModulesOptions::class);
    expect($first)->toBeInstanceOf(ModulesOptions::class)
        ->and($app->make(ModulesOptions::class))->toBe($first);
});

it('reads module options from the nested kernel configuration', function (): void {
    config()->set('modules.connection', 'module-test');
    app()->forgetInstance(ModulesOptions::class);
    config()->set('modules.cache', ['store' => 'array', 'ttl' => 42, 'prefix' => 'module-test']);
    app()->forgetInstance(ModulesOptions::class);
    $this->app->register(ModulesServiceProvider::class, force: true);

    $options = $this->app->make(ModulesOptions::class);
    expect($options->connection)->toBe('module-test')
        ->and($options->cacheStore)->toBe('array')
        ->and($options->cacheTtl)->toBe(42)
        ->and($options->cachePrefix)->toBe('module-test');
});

it('registers composition modules through PackageRegistrar', function (): void {
    $registrars = [
        new RegistryRegistrar,
        new LifecycleRegistrar,
        new SettingsRegistrar,
        new ModulesBootRegistrar,
    ];

    foreach ($registrars as $registrar) {
        expect($registrar)->toBeInstanceOf(PackageRegistrar::class);
        $registrar->boot($this->app);
    }
});

function assertSingletonBinding(
    Application $app,
    string $abstract,
    string $expectedConcrete,
): void {
    expect($app->getBindings())->toHaveKey($abstract);
    expect($app->isShared($abstract))->toBeTrue();
    $first = $app->make($abstract);
    $second = $app->make($abstract);
    expect($first)->toBeInstanceOf($expectedConcrete);
    expect($first)->toBe($second);
    $app->forgetScopedInstances();
    expect($app->make($abstract))->toBe($first);
}

it('reads module code versions from installed.json and fails closed on a corrupt manifest', function (): void {
    $root = sys_get_temp_dir().'/packman-wiring-'.bin2hex(random_bytes(4));
    mkdir($root.'/vendor/composer', recursive: true);
    $manifest = $root.'/vendor/composer/installed.json';
    $original = $this->app->basePath();
    $this->app->setBasePath($root);

    try {
        file_put_contents($manifest, json_encode(['packages' => [['name' => 'acme/mod', 'type' => 'packman-module', 'version' => '1.2.3']]]));
        expect($this->app->make('modules.wiring')['codeVersions'])->toBe(['acme/mod' => '1.2.3']);

        $this->app->forgetInstance('modules.wiring');
        file_put_contents($manifest, '{corrupt');
        expect(fn () => $this->app->make('modules.wiring'))->toThrow(JsonException::class);
    } finally {
        $this->app->setBasePath($original);
        $this->app->forgetInstance('modules.wiring');
        unlink($manifest);
        rmdir($root.'/vendor/composer');
        rmdir($root.'/vendor');
        rmdir($root);
    }
});

it('fails closed when no valid ModuleActivationGate is tagged, composes tagged gates, preserves transient host bindings, and executes EntityRegistryHook and ManifestSectionCompiler', function (): void {
    $app = $this->app;
    $ctx = $app->make(\Packman\Context\Contracts\ContextResolverInterface::class)->current();

    // 1. Empty collection fails closed (deny activation).
    $emptyDecision = $app->make(ModuleActivationGate::class)->check($ctx, 'acme/mod', 'pro');
    expect($emptyDecision->allowed)->toBeFalse()
        ->and($emptyDecision->reason)->toBe('activation_gate_unconfigured');

    // Non-ModuleActivationGate tagged entry still yields empty valid collection and fails closed.
    $app->instance('test.gate.invalid', new stdClass);
    $app->tag(['test.gate.invalid'], ModuleActivationGate::class);
    $invalidOnlyDecision = $app->make(ModuleActivationGate::class)->check($ctx, 'acme/mod', 'pro');
    expect($invalidOnlyDecision->allowed)->toBeFalse()
        ->and($invalidOnlyDecision->reason)->toBe('activation_gate_unconfigured');

    // 2. Multiple valid tagged gates compose with logical AND.
    $allowGate = new class implements ModuleActivationGate
    {
        public function check(\Packman\Context\Contracts\ContextScopeInterface $ctx, string $module, string $edition): \Packman\Modules\Data\Lifecycle\ModuleActivationDecision
        {
            return \Packman\Modules\Data\Lifecycle\ModuleActivationDecision::allow();
        }
    };
    $app->instance('test.gate.allow', $allowGate);
    $app->tag(['test.gate.allow'], ModuleActivationGate::class);
    expect($app->make(ModuleActivationGate::class)->check($ctx, 'acme/mod', 'pro')->allowed)->toBeTrue();

    $denyGate = new class implements ModuleActivationGate
    {
        public function check(\Packman\Context\Contracts\ContextScopeInterface $ctx, string $module, string $edition): \Packman\Modules\Data\Lifecycle\ModuleActivationDecision
        {
            return \Packman\Modules\Data\Lifecycle\ModuleActivationDecision::deny('quota_exceeded');
        }
    };
    $app->instance('test.gate.deny', $denyGate);
    $app->tag(['test.gate.deny'], ModuleActivationGate::class);
    $deniedDecision = $app->make(ModuleActivationGate::class)->check($ctx, 'acme/mod', 'pro');
    expect($deniedDecision->allowed)->toBeFalse()
        ->and($deniedDecision->reason)->toBe('quota_exceeded');

    // 3. EntityRegistryHook actually wires against EntityRegistry during boot callbacks.
    $hookState = (object) ['wired' => null];
    $entityHook = new class($hookState) implements \Packman\Modules\Contracts\Entities\EntityRegistryHook
    {
        public function __construct(private readonly object $state) {}

        public function wire(EntityRegistry $entities): void
        {
            $this->state->wired = $entities;
        }
    };
    $app->instance('test.entity.hook', $entityHook);
    $app->tag(['test.entity.hook'], \Packman\Modules\Contracts\Entities\EntityRegistryHook::class);

    $freshBootApp = new Application($app->basePath());
    $freshBootApp->instance('env', 'testing');
    $freshBootApp->instance('config', clone $app->make('config'));
    $freshBootApp->register(\Illuminate\Events\EventServiceProvider::class);
    $freshBootApp->register(\Illuminate\Cache\CacheServiceProvider::class);
    // Pre-bind a transient FieldCastRegistry and resolve it once BEFORE ModulesServiceProvider registers.
    $freshBootApp->bind(
        \Packman\Modules\Contracts\Compiler\FieldCastRegistry::class,
        static fn (): \Packman\Modules\Contracts\Compiler\FieldCastRegistry => new \Packman\Modules\Internal\Compiler\FieldCastMap,
    );
    $preResolvedTransient = $freshBootApp->make(\Packman\Modules\Contracts\Compiler\FieldCastRegistry::class);

    $freshBootApp->instance('test.entity.hook', $entityHook);
    $freshBootApp->tag(['test.entity.hook'], \Packman\Modules\Contracts\Entities\EntityRegistryHook::class);

    // 4. Register and tag a real ManifestSectionCompiler and verify compile() + normalize() run via ModuleCompilation.
    $sectionState = (object) ['compiled' => 0, 'normalized' => 0];
    $sectionCompiler = new class($sectionState) implements \Packman\Modules\Contracts\Compiler\ManifestSectionCompiler
    {
        public function __construct(private readonly object $state) {}

        public function mode(): string
        {
            return 'operation';
        }

        public function phase(): int
        {
            return 10;
        }

        public function compile(array $declarations, array $all): void
        {
            $this->state->compiled += count($declarations);
        }

        public function normalize(\Packman\Modules\Data\Lifecycle\ModuleManifest $manifest, \Packman\Modules\Data\Extenders\Api $api, string $ownerVersion): array
        {
            $this->state->normalized++;

            return [
                new \Packman\Modules\Data\Compiler\NormalizedExtension(
                    point: 'api.operation',
                    id: $api->version.':'.$api->operationId,
                    owner: $manifest->composerName,
                    ownerVersion: $ownerVersion,
                    payload: ['path' => $api->path, 'method' => $api->method],
                ),
            ];
        }
    };
    $freshBootApp->instance('test.section.compiler', $sectionCompiler);
    $freshBootApp->tag(['test.section.compiler'], \Packman\Modules\Contracts\Compiler\ManifestSectionCompiler::class);

    $freshBootApp->register(\Packman\PackmanServiceProvider::class);
    $freshBootApp->register(ModulesServiceProvider::class);
    $freshBootApp->boot();

    expect($hookState->wired)->toBe($freshBootApp->make(EntityRegistry::class))
        ->and($freshBootApp->isShared(\Packman\Modules\Contracts\Compiler\FieldCastRegistry::class))->toBeFalse()
        ->and($freshBootApp->make(\Packman\Modules\Contracts\Compiler\FieldCastRegistry::class))->not->toBe($preResolvedTransient)
        ->and($freshBootApp->make(\Packman\Modules\Contracts\Compiler\FieldCastRegistry::class))
        ->not->toBe($freshBootApp->make(\Packman\Modules\Contracts\Compiler\FieldCastRegistry::class));

    $manifest = \Packman\Modules\Data\Lifecycle\ModuleManifest::make('acme/orders')
        ->title('Orders')
        ->tablePrefix('ord')
        ->extends([
            \Packman\Modules\Data\Extenders\Api::operation(
                id: 'orders.list',
                method: 'GET',
                path: '/orders',
                handler: stdClass::class,
                ability: 'orders.view',
                requestSchema: ['type' => 'object'],
                responseSchema: ['type' => 'object'],
            ),
        ]);

    $compiledRegistry = $freshBootApp->make(\Packman\Modules\Contracts\Compiler\ModuleCompilation::class)
        ->compile([$manifest], ['acme/orders']);

    expect($sectionState->compiled)->toBe(1)
        ->and($sectionState->normalized)->toBe(1)
        ->and(array_column($compiledRegistry->extensions, 'id'))->toContain('v1:orders.list');
});
