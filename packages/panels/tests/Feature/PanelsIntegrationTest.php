<?php

declare(strict_types=1);

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Packman\Context\Data\ScopeRef;
use Packman\Errors\Internal\CompiledProblemRegistry;
use Packman\Errors\Internal\ProblemContribution;
use Packman\Extensions\Concerns\Composition\ProvidesPanels;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\ExtensionInspector;
use Packman\Modules\Contracts\Definition\ModuleClassSource;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Contracts\Definition\ModuleDiscovery as ModuleDiscoveryContract;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Internal\Discovery\ModuleDiscovery;
use Packman\Modules\Internal\Registry\CompiledModuleRegistry;
use Packman\Modules\ModulesServiceProvider;
use Packman\PackmanServiceProvider;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider as BuilderPanelProvider;
use Packman\Panels\Contracts\Admission\PanelAdmissionGate;
use Packman\Panels\Contracts\Admission\PanelAdmitter;
use Packman\Panels\Contracts\Admission\PanelPolicyResolver;
use Packman\Panels\Contracts\Registry\PanelCatalogue;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Data\Admission\PanelAccess;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelDescriptor;
use Packman\Panels\Data\Panel\PanelReference;
use Packman\Panels\Data\Subjects\EntityReference;
use Packman\Panels\Data\Subjects\SubjectChain;
use Packman\Panels\Data\Subjects\SubjectNode;
use Packman\Panels\Enums\PanelErrorCode;
use Packman\Panels\Internal\Catalogue\InMemoryPanelCatalogue;
use Packman\Panels\Internal\Catalogue\ModulePanelCatalogue;
use Packman\Panels\Internal\Catalogue\PanelCompiler;
use Packman\Panels\Internal\Catalogue\PanelRecipe;
use Packman\Panels\Internal\Catalogue\PanelRegistryImpl;
use Packman\Panels\Internal\Errors\PanelsProblemDefinitions;
use Packman\Panels\Laravel\PanelExtensionBridge;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Concerns\RegistersNothing;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginsServiceProvider;

class ExtensionBridgeBuilderProvider extends BuilderPanelProvider
{
    public static function getId(): string
    {
        return 'ext-builder';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel->label('From Extension');
    }
}

class ExtensionBridgeCatalogueProvider implements PanelProvider
{
    public function descriptor(): PanelDescriptor
    {
        return new PanelDescriptor('panel/1', 'ext.panel', 'acme/ext', null, ['open'], 'Extension Panel');
    }

    public function access(PanelContext $context, PanelReference $panel): PanelAccess
    {
        return new PanelAccess(true, ['open'], null);
    }
}

class WithPanelsConsumer implements WithPanels
{
    use ProvidesPanels;

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [
            ExtensionBridgeBuilderProvider::class,
            ExtensionBridgeCatalogueProvider::class,
        ];
    }
}

it('resolves PanelCatalogue standalone with InMemoryPanelCatalogue when ModuleRegistry is unbound', function (): void {
    $app = app();
    $app->offsetUnset(ModuleRegistry::class);
    $app->offsetUnset(EntityRegistry::class);

    $provider = new ExtensionBridgeCatalogueProvider;
    $app->instance('test.standalone.panel', $provider);
    $app->tag(['test.standalone.panel'], 'packman.panels.providers');

    $app->forgetInstance(PanelCatalogue::class);

    $catalogue = $app->make(PanelCatalogue::class);

    expect($catalogue)->toBeInstanceOf(InMemoryPanelCatalogue::class)
        ->and($catalogue)->not->toBeInstanceOf(ModulePanelCatalogue::class)
        ->and($catalogue->forEntity(new PanelContext(new ScopeRef('t-1'), 'guest', null), new EntityReference('order', '1')))
        ->toHaveCount(1);
});

it('registers WithPanels consumers into PanelRegistry and tagged PanelCatalogue', function (): void {
    $originalRegistry = app()->make(PanelRegistry::class);
    $registry = new PanelRegistryImpl(app());
    app()->instance(PanelRegistry::class, $registry);

    try {
        $consumer = new WithPanelsConsumer;
        $profile = ExtensionInspector::inspect($consumer);

        expect($profile->panelProviders)->toBe([
            ExtensionBridgeBuilderProvider::class,
            ExtensionBridgeCatalogueProvider::class,
        ]);

        PanelExtensionBridge::registerExtension(app(), $consumer);
        $registry->freeze();

        $tagged = iterator_to_array(app()->tagged('packman.panels.providers'));

        expect($registry->get('ext-builder')->label())->toBe('From Extension')
            ->and(array_filter($tagged, static fn (mixed $p): bool => $p instanceof ExtensionBridgeCatalogueProvider))
            ->not->toBeEmpty();
    } finally {
        app()->instance(PanelRegistry::class, $originalRegistry);
    }
});

it('exposes PanelErrorCode and PanelsProblemDefinitions cleanly for compiled problem registries', function (): void {
    $registry = new CompiledProblemRegistry([
        new ProblemContribution(
            provider: new PanelsProblemDefinitions,
            owner: 'panels',
        ),
    ]);

    foreach (PanelErrorCode::cases() as $case) {
        expect(str_starts_with($case->value(), 'panels.'))->toBeTrue()
            ->and($registry->get($case)->code)->toBe($case);
    }
});

class ConfiguredPluginBuilderProvider extends BuilderPanelProvider
{
    public static function getId(): string
    {
        return 'plugin-boot';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel->label('Plugin Boot Panel');
    }
}

class ConfiguredModuleBuilderProvider extends BuilderPanelProvider
{
    public static function getId(): string
    {
        return 'module-boot';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel->label('Module Boot Panel');
    }
}

class ConfiguredWithPanelsPlugin implements ExtensionPlugin, WithPanels
{
    use ProvidesPanels;
    use RegistersNothing;

    public function manifest(): PluginManifest
    {
        return new PluginManifest('acme.with-panels', '1.0.0');
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [
            ConfiguredPluginBuilderProvider::class,
            ExtensionBridgeCatalogueProvider::class,
        ];
    }
}

class DiscoveredWithPanelsModule extends ModuleDefinition implements WithPanels
{
    use ProvidesPanels;

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('acme/with-panels-module')
            ->title('With Panels Module')
            ->tablePrefix('wpm');
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [ConfiguredModuleBuilderProvider::class];
    }
}

it('registers configured WithPanels plugin and discovered module panels into PanelRegistry before freeze on normal boot', function (): void {
    $previousContainer = Container::getInstance();
    $previousFacadeApp = Facade::getFacadeApplication();

    $freshApp = new Application(basePath: $this->app->basePath());
    $freshApp->instance('env', 'testing');
    $freshApp->instance('config', new ConfigRepository([
        'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']]],
        'packman' => ['plugins' => [ConfiguredWithPanelsPlugin::class]],
    ]));
    $freshApp->register(EventServiceProvider::class);
    $freshApp->register(FilesystemServiceProvider::class);
    $freshApp->register(DatabaseServiceProvider::class);
    $freshApp->register(CacheServiceProvider::class);
    $freshApp->register(PackmanServiceProvider::class);
    $freshApp->register(PluginsServiceProvider::class);
    $freshApp->register(ModulesServiceProvider::class);
    $freshApp->register(PanelsServiceProvider::class);
    $freshApp->instance(ModuleClassSource::class, new class implements ModuleClassSource
    {
        public function moduleClasses(): array
        {
            return [DiscoveredWithPanelsModule::class, DiscoveredWithPanelsModule::class];
        }
    });

    try {
        $freshApp->boot();

        $registry = $freshApp->make(PanelRegistry::class);
        $tagged = iterator_to_array($freshApp->tagged('packman.panels.providers'));

        $manifests = $freshApp->make(ModuleDiscoveryContract::class)->discover();
        expect($manifests)->toHaveCount(1)
            ->and($manifests[0]->panelProviders)->toBe([ConfiguredModuleBuilderProvider::class])
            ->and($registry->isFrozen())->toBeTrue()
            ->and($registry->find('plugin-boot')?->label())->toBe('Plugin Boot Panel')
            ->and($registry->find('module-boot')?->label())->toBe('Module Boot Panel')
            ->and(array_filter($tagged, static fn (mixed $p): bool => $p instanceof ExtensionBridgeCatalogueProvider))
            ->toHaveCount(1);
    } finally {
        Container::setInstance($previousContainer);
        Facade::setFacadeApplication($previousFacadeApp);
    }
});

it('keeps the host admitter and bridges the two panel tags exactly once', function (): void {
    $previous = Container::getInstance();
    $app = new Application($this->app->basePath());

    try {
        $app->instance('config', new ConfigRepository(['packman-panels' => ['provider_tag' => 'host.panels']]));
        $host = Mockery::mock(PanelAdmitter::class);
        $app->instance(PanelAdmitter::class, $host);
        $app->instance('host.panel', new ExtensionBridgeCatalogueProvider);
        $app->tag(['host.panel'], PanelProvider::class);
        $app->tag(['host.panel'], 'host.panels');
        $app->instance('host.second', new ExtensionBridgeCatalogueProvider);
        $app->tag(['host.second'], PanelProvider::class);
        $provider = $app->register(PanelsServiceProvider::class);
        $provider->boot();

        expect($app->make(PanelAdmitter::class))->toBe($host)
            ->and(iterator_to_array($app->tagged('host.panels')))->toBe([
                $app->make('host.panel'), $app->make('host.second'),
            ]);
    } finally {
        Container::setInstance($previous);
    }
});

it('denies access by default and intersects scopes from all valid tagged gates', function (): void {
    $app = $this->app;
    $recipe = new PanelRecipe('admin');
    (new PanelBuilder($recipe))->label('Admin');
    $recipe->seal();
    $panel = (new PanelCompiler)->compile($recipe);
    $subject = new stdClass;
    $tenant = new ScopeRef('tenant-1');
    $chain = new SubjectChain(new SubjectNode('tenant-1', 'user', 'u-1'));
    $policies = $app->make(PanelPolicyResolver::class);
    $gate = $app->make(PanelAdmissionGate::class);
    expect($gate->isMember($panel, $subject, $tenant))->toBeFalse()
        ->and($gate->hasRole($panel, $subject, $tenant))->toBeFalse()
        ->and($gate->childScopesWithRole($panel, $subject, $tenant, 'team'))->toBe([])
        ->and($gate->allowsEntry($panel, $subject, $tenant, 'open'))->toBeFalse()
        ->and($policies->canView($chain, 'admin', 'slot'))->toBeFalse()
        ->and($policies->canUpdate($chain, 'admin', 'slot'))->toBeFalse();

    foreach (['first' => ['one', 'two'], 'second' => ['two', 'three']] as $id => $scopes) {
        $rule = Mockery::mock(PanelAdmissionGate::class);
        $rule->shouldReceive('isMember')->once()->andReturn(true);
        $rule->shouldReceive('hasRole')->once()->andReturn(true);
        $rule->shouldReceive('childScopesWithRole')->once()->andReturn($scopes);
        $rule->shouldReceive('allowsEntry')->once()->andReturn($id === 'first');
        $app->instance('host.gate.'.$id, $rule);
        $app->tag(['host.gate.'.$id], PanelAdmissionGate::class);
    }
    expect($gate->isMember($panel, $subject, $tenant))->toBeTrue()
        ->and($gate->hasRole($panel, $subject, $tenant))->toBeTrue()
        ->and($gate->childScopesWithRole($panel, $subject, $tenant, 'team'))->toBe(['two'])
        ->and($gate->allowsEntry($panel, $subject, $tenant, 'open'))->toBeFalse();
});

it('registers module panels from compiled ModuleRegistry with zero ModuleDiscovery::discover() calls on boot', function (): void {
    $previousContainer = Container::getInstance();
    $previousFacadeApp = Facade::getFacadeApplication();

    $tempDir = sys_get_temp_dir().'/packman_panels_compiled_'.bin2hex(random_bytes(6));
    mkdir($tempDir.'/bootstrap/cache', 0775, true);
    $cachePath = $tempDir.'/bootstrap/cache/modules.php';

    $compiledModule = CompiledModule::fromManifest(
        (new ModuleDiscovery(fallbackModules: [DiscoveredWithPanelsModule::class]))->discover()[0],
    );
    expect($compiledModule->panelProviders)->toBe([ConfiguredModuleBuilderProvider::class]);

    CompiledModuleRegistry::writeAtomic($cachePath, [$compiledModule], CompiledRegistry::empty());

    $discoverCalls = 0;
    $spyDiscovery = new class($discoverCalls) implements ModuleDiscoveryContract
    {
        public function __construct(private int &$calls) {}

        public function discover(): array
        {
            $this->calls++;

            return [];
        }
    };

    $freshApp = new Application(basePath: $tempDir);
    $freshApp->instance('env', 'testing');
    $freshApp->instance('config', new ConfigRepository([
        'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']]],
    ]));
    $freshApp->register(EventServiceProvider::class);
    $freshApp->register(FilesystemServiceProvider::class);
    $freshApp->register(DatabaseServiceProvider::class);
    $freshApp->register(CacheServiceProvider::class);
    $freshApp->register(PackmanServiceProvider::class);
    $freshApp->register(ModulesServiceProvider::class);
    $freshApp->register(PanelsServiceProvider::class);
    $freshApp->instance(ModuleDiscoveryContract::class, $spyDiscovery);

    try {
        $freshApp->boot();

        $registry = $freshApp->make(PanelRegistry::class);

        expect($registry->isFrozen())->toBeTrue()
            ->and($registry->find('module-boot')?->label())->toBe('Module Boot Panel')
            ->and($discoverCalls)->toBe(0);
    } finally {
        Container::setInstance($previousContainer);
        Facade::setFacadeApplication($previousFacadeApp);
        @unlink($cachePath);
        @rmdir($tempDir.'/bootstrap/cache');
        @rmdir($tempDir.'/bootstrap');
        @rmdir($tempDir);
    }
});
