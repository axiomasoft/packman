<?php

declare(strict_types=1);

use Filament\Panel as FilamentPanel;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Livewire\LivewireManager;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Packman\Filament\Concerns\Authorization\AuthorizesResource;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Filament\Exceptions\Binding\InvalidBindingStateException;
use Packman\Filament\Internal\Configuration\FilamentOptions;
use Packman\Filament\Internal\Http\DispatchPanelMiddleware;
use Packman\Filament\Internal\Surface\DefaultFilamentSurfaceGate;
use Packman\Filament\PackmanFilamentPlugin;
use Packman\Filament\Tests\Support\FilamentTestOrderResource;
use Packman\Filament\Tests\Support\FilamentTestOverriddenResource;
use Packman\Filament\Tests\Support\FilamentTestProduct;
use Packman\Filament\Tests\Support\FilamentTestUnprotectedResource;
use Packman\Filament\Tests\Support\FilamentTestUser;
use Packman\Panels\Builder\Panel;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider;
use Packman\Panels\Contracts\Admission\PanelAdmissionGate;
use Packman\Panels\Contracts\Admission\PanelAdmitter;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Data\Admission\AdmissionResult;
use Packman\Panels\Enums\Admission\TenantMode;
use Packman\Panels\Internal\Catalogue\PanelRegistryImpl;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PluginTestPanelUserModel extends Model {}

class PluginTestActivityResource extends Filament\Resources\Resource
{
    protected static ?string $model = FilamentTestProduct::class;

    protected static ?string $slug = 'activities';

    public static function getPages(): array
    {
        return [];
    }
}

beforeEach(function (): void {
    $this->createFilamentTables();
});

it('registers enabled resources gated by both config toggle and optional subsystem feature flag', function (): void {
    $activityFeature = true;

    $plugin = PackmanFilamentPlugin::make()
        ->resource('orders', FilamentTestOrderResource::class)
        ->resource('activity', PluginTestActivityResource::class, static function () use (&$activityFeature): bool {
            return $activityFeature;
        });

    $panelA = FilamentPanel::make()->id('probe-on')->path('probe-on')->plugin($plugin);
    expect($panelA->getResources())->toContain(FilamentTestOrderResource::class)
        ->toContain(PluginTestActivityResource::class);

    // Config toggle disables resource.
    config()->set('packman-filament.resources.activity', false);
    app()->forgetInstance(FilamentOptions::class);

    $pluginConfigOff = PackmanFilamentPlugin::make()
        ->resource('orders', FilamentTestOrderResource::class)
        ->resource('activity', PluginTestActivityResource::class, static fn (): bool => true);
    $panelB = FilamentPanel::make()->id('probe-cfg-off')->path('probe-cfg-off')->plugin($pluginConfigOff);
    expect($panelB->getResources())->not->toContain(PluginTestActivityResource::class)
        ->toContain(FilamentTestOrderResource::class);

    // Feature flag false hides resource even when config toggle is enabled.
    config()->set('packman-filament.resources.activity', true);
    app()->forgetInstance(FilamentOptions::class);
    $activityFeature = false;

    $pluginFeatureOff = PackmanFilamentPlugin::make()
        ->resource('orders', FilamentTestOrderResource::class)
        ->resource('activity', PluginTestActivityResource::class, static function () use (&$activityFeature): bool {
            return $activityFeature;
        });
    $panelC = FilamentPanel::make()->id('probe-feat-off')->path('probe-feat-off')->plugin($pluginFeatureOff);
    expect($panelC->getResources())->not->toContain(PluginTestActivityResource::class)
        ->toContain(FilamentTestOrderResource::class);

    // Malformed non-bool resource toggle throws InvalidBindingStateException.
    config()->set('packman-filament.resources.activity', 'not-a-bool');
    app()->forgetInstance(FilamentOptions::class);
    expect(static fn (): FilamentOptions => app()->make(FilamentOptions::class))
        ->toThrow(InvalidBindingStateException::class, 'boolean');
    config()->set('packman-filament.resources.activity', true);
    app()->forgetInstance(FilamentOptions::class);
});

it('resolves current() safely, attaches middleware respecting tenancy order, and validates enforced resources', function (): void {
    $panel = FilamentPanel::make()
        ->id('admin')
        ->default()
        ->path('admin')
        ->tenant(PluginTestPanelUserModel::class)
        ->resources([FilamentTestOrderResource::class])
        ->plugin(
            PackmanFilamentPlugin::make()
                ->enforce()
                ->persistentMiddleware(['web']),
        );

    $this->activatePanel($panel);

    $resolved = PackmanFilamentPlugin::current($panel);
    expect($resolved->getId())->toBe('packman')
        ->and($resolved->isEnforced())->toBeTrue()
        ->and(PackmanFilamentPlugin::get('admin'))->toBe($resolved)
        ->and($panel->getTenantMiddleware())->toContain('web');

    // Enforcing an unprotected resource must fail boot.
    $badPlugin = PackmanFilamentPlugin::make()->enforce();
    $badPanel = FilamentPanel::make()
        ->id('bad-unprotected')
        ->path('bad-unprotected')
        ->resources([FilamentTestUnprotectedResource::class])
        ->plugin($badPlugin);

    expect(fn () => $badPlugin->boot($badPanel))->toThrow(InvalidBindingStateException::class, 'AuthorizesResource');

    // Enforcing a resource that overrides trait methods must fail boot.
    $overriddenPanel = FilamentPanel::make()
        ->id('bad-overridden')
        ->path('bad-overridden')
        ->resources([FilamentTestOverriddenResource::class])
        ->plugin($badPlugin);

    expect(fn () => $badPlugin->boot($overriddenPanel))->toThrow(InvalidBindingStateException::class, 'overriding');

    // Declaring ->tenant() AFTER ->plugin() must fail boot.
    $lateTenantPlugin = PackmanFilamentPlugin::make();
    $latePanel = FilamentPanel::make()->id('late-tenant')->path('late-tenant')->plugin($lateTenantPlugin);
    $latePanel->tenant(PluginTestPanelUserModel::class);

    expect(fn () => $lateTenantPlugin->boot($latePanel))->toThrow(InvalidBindingStateException::class, 'tenant(...) before');
});

it('fails boot when enforced panel names an unregistered guardPanel', function (): void {
    expect(app()->make(PanelRegistry::class)->isFrozen())->toBeTrue();

    $plugin = PackmanFilamentPlugin::make()->guardPanel('nonexistent')->enforce();
    $panel = FilamentPanel::make()->id('unknown-guard')->path('unknown-guard')->plugin($plugin);

    expect(fn () => $plugin->boot($panel))->toThrow(InvalidBindingStateException::class, 'unknown guard panel');
});

class TenantRequiredGuardPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'tenant-guard';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->for(FilamentTestUser::class)
            ->tenantMode(TenantMode::Required);
    }
}

it('passes active ContextResolverInterface scope to PanelAdmitter for TenantMode::Required panels and denies an absent scope', function (): void {
    $observedScopes = [];
    $gate = new class($observedScopes) implements PanelAdmissionGate
    {
        /** @param list<string> $observedScopes */
        public function __construct(private array &$observedScopes) {}

        public function isMember(Panel $panel, object $subject, ContextScopeInterface $tenant, ?string $scopeType = null, ?string $scopeId = null): bool
        {
            $this->observedScopes[] = $tenant->id();

            return true;
        }

        public function hasRole(Panel $panel, object $subject, ContextScopeInterface $tenant, ?string $scopeType = null, ?string $scopeId = null): bool
        {
            return true;
        }

        public function childScopesWithRole(Panel $panel, object $subject, ContextScopeInterface $tenant, string $scopeType): array
        {
            return [];
        }

        public function allowsEntry(Panel $panel, object $subject, ContextScopeInterface $tenant, string|UnitEnum $permission, ?string $scopeType = null, ?string $scopeId = null): bool
        {
            return true;
        }
    };

    $originalRegistry = app()->make(PanelRegistry::class);
    $registry = new PanelRegistryImpl(app());
    $registry->register(TenantRequiredGuardPanelProvider::class);
    $registry->freeze();

    app()->instance(PanelRegistry::class, $registry);
    app()->instance(PanelAdmissionGate::class, $gate);
    app()->forgetInstance(FilamentSurfaceGate::class);

    $activeScope = new ScopeRef('tenant-42');
    $resolver = new class($activeScope) implements ContextResolverInterface
    {
        public function __construct(public ?ContextScopeInterface $scope) {}

        public function current(): ?ContextScopeInterface
        {
            return $this->scope;
        }
    };
    app()->instance(ContextResolverInterface::class, $resolver);

    try {
        $filamentPanel = FilamentPanel::make()
            ->id('tenant-admin')
            ->default()
            ->path('tenant-admin')
            ->resources([FilamentTestOrderResource::class])
            ->plugin(PackmanFilamentPlugin::make()->guardPanel('tenant-guard')->enforce());

        $this->activatePanel($filamentPanel);

        $user = FilamentTestUser::query()->create(['id' => 1, 'name' => 'Tenant User']);
        $this->actingAs($user);
        Gate::define('orders.view_any', static fn (): bool => true);

        expect(FilamentTestOrderResource::canViewAny())->toBeTrue()
            ->and($observedScopes)->toBe(['tenant-42']);

        $resolver->scope = null;

        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
    } finally {
        app()->instance(PanelRegistry::class, $originalRegistry);
        app()->forgetInstance(FilamentSurfaceGate::class);
    }
});

class NonRequiredGuardPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'non-required-guard';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Non-Required Panel')
            ->tenantMode(TenantMode::None);
    }
}

class SubjectOnlyGuardPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'subject-only-guard';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->for(FilamentTestUser::class)
            ->tenantMode(TenantMode::None);
    }
}

it('fails closed when guardPanel enforces admission without PanelAdmissionGate or PanelAdmitter, resolves direct PanelAdmitter, and permits explicit non-required panels', function (): void {
    $originalRegistry = app()->make(PanelRegistry::class);
    $registry = new PanelRegistryImpl(app());
    $registry->register(TenantRequiredGuardPanelProvider::class);
    $registry->register(SubjectOnlyGuardPanelProvider::class);
    $registry->register(NonRequiredGuardPanelProvider::class);
    $registry->freeze();

    app()->instance(PanelRegistry::class, $registry);
    app()->forgetInstance(PanelAdmissionGate::class);
    app()->forgetInstance(FilamentSurfaceGate::class);

    $user = FilamentTestUser::query()->create(['id' => 1, 'name' => 'Guarded User']);
    $this->actingAs($user);
    Gate::define('orders.view_any', static fn (): bool => true);

    try {
        // Missing PanelAdmissionGate -> PanelAdmitter resolves to null -> fails closed for TenantMode::Required.
        $tenantPanel = FilamentPanel::make()
            ->id('missing-gate-tenant')
            ->default()
            ->path('missing-gate-tenant')
            ->resources([FilamentTestOrderResource::class])
            ->plugin(PackmanFilamentPlugin::make()->guardPanel('tenant-guard')->enforce());
        $this->activatePanel($tenantPanel);
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();

        // Missing PanelAdmissionGate -> also fails closed when panel declares subject models (TenantMode::None).
        $subjectPanel = FilamentPanel::make()
            ->id('missing-gate-subject')
            ->path('missing-gate-subject')
            ->resources([FilamentTestOrderResource::class])
            ->plugin(PackmanFilamentPlugin::make()->guardPanel('subject-only-guard')->enforce());
        $this->activatePanel($subjectPanel);
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();

        // With default PanelAdmitter (TaggedPanelAdmissionGate with no gates), even non-required-guard invokes admission and fails closed.
        $openPanel = FilamentPanel::make()
            ->id('non-required')
            ->path('non-required')
            ->resources([FilamentTestOrderResource::class])
            ->plugin(PackmanFilamentPlugin::make()->guardPanel('non-required-guard')->enforce());
        $this->activatePanel($openPanel);
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();

        // Only when no PanelAdmitter is bound at all does an explicit non-required panel (no subject models, TenantMode::None) pass.
        app()->instance(FilamentSurfaceGate::class, new DefaultFilamentSurfaceGate(
            gate: app(GateContract::class),
            panels: $registry,
            admission: null,
            container: app(),
        ));
        expect(FilamentTestOrderResource::canViewAny())->toBeTrue();
        $this->activatePanel($tenantPanel);
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
        $this->activatePanel($subjectPanel);
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
        app()->forgetInstance(FilamentSurfaceGate::class);

        // Directly bound PanelAdmitter (even without PanelAdmissionGate) is resolved by FilamentBindingsRegistrar.
        $admitter = new class implements PanelAdmitter
        {
            public bool $allow = true;

            public bool $witness = false;

            public ?AdmissionResult $replacement = null;

            public ?Closure $duringAdmission = null;

            public function admit(Panel $panel, object $subject, ContextScopeInterface $tenant, ?string $scopeType = null, ?string $scopeId = null): ?AdmissionResult
            {
                $this->duringAdmission?->__invoke();

                return $this->replacement ?? ($this->allow ? new AdmissionResult($tenant, $scopeType, $scopeId, $this->witness) : null);
            }
        };
        app()->instance(PanelAdmitter::class, $admitter);
        app()->forgetInstance(FilamentSurfaceGate::class);

        $resolver = new class(new ScopeRef('tenant-99')) implements ContextResolverInterface
        {
            public bool $unavailable = false;

            public function __construct(public ?ContextScopeInterface $scope) {}

            public function current(): ?ContextScopeInterface
            {
                if ($this->unavailable) {
                    throw new ScopeUnavailableException;
                }

                return $this->scope;
            }
        };
        app()->instance(ContextResolverInterface::class, $resolver);

        $this->activatePanel($tenantPanel);
        expect(FilamentTestOrderResource::canViewAny())->toBeTrue();

        $admitter->duringAdmission = static function () use ($resolver): void {
            $resolver->scope = new ScopeRef('other');
        };
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
        $admitter->duringAdmission = null;
        $resolver->scope = new ScopeRef('tenant-99');

        $admitter->replacement = new AdmissionResult(new ScopeRef('other'));
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
        $admitter->replacement = new AdmissionResult(new ScopeRef('tenant-99'), 'team', '7');
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
        $admitter->replacement = null;

        $admitter->witness = true;
        app()->forgetInstance(FilamentSurfaceGate::class);
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
        $admitter->witness = false;
        app()->forgetInstance(FilamentSurfaceGate::class);

        // Even with a permissive custom PanelAdmitter, TenantMode::Required fails closed on global/absent scope.
        $resolver->scope = new ScopeRef('global');
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();

        $this->activatePanel($subjectPanel);
        expect(FilamentTestOrderResource::canViewAny())->toBeTrue();
        $resolver->unavailable = true;
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
        $resolver->unavailable = false;
        $resolver->scope = null;
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();

        // Mutable custom ContextScopeInterface is snapshotted before admission and rejected if it mutates.
        $this->activatePanel($tenantPanel);
        $mutable = new class implements ContextScopeInterface
        {
            private int $reads = 0;

            public function id(): string
            {
                return ++$this->reads === 1 ? 'tenant-99' : 'tenant-mutated';
            }
        };
        $resolver->scope = $mutable;
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();

        // ScopeUnavailableException raised inside a host admitter fails closed instead of escaping.
        $resolver->scope = new ScopeRef('tenant-99');
        $admitter->duringAdmission = static fn (): never => throw new ScopeUnavailableException;
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
        $admitter->duringAdmission = null;

        // Bound PanelAdmitter is still invoked for TenantMode::None panels without subjectModels.
        $this->activatePanel($openPanel);
        $admitter->allow = false;
        expect(FilamentTestOrderResource::canViewAny())->toBeFalse();
        $admitter->allow = true;
        expect(FilamentTestOrderResource::canViewAny())->toBeTrue();

        // Scoped FilamentSurfaceGate picks up a replaced PanelAdmitter after forgetScopedInstances().
        $before = app(FilamentSurfaceGate::class);
        app()->forgetScopedInstances();
        $after = app(FilamentSurfaceGate::class);
        expect($after)->not->toBe($before);
    } finally {
        app()->instance(PanelRegistry::class, $originalRegistry);
        app()->forgetInstance(PanelAdmitter::class);
        app()->forgetInstance(FilamentSurfaceGate::class);
    }
});

it('registers fluent persistentMiddleware with Livewire stripped of parameters and fails closed in DispatchPanelMiddleware on enforced panels', function (): void {
    $plugin = PackmanFilamentPlugin::make()
        ->enforce()
        ->persistentMiddleware(['custom.mw:arg1,arg2']);

    $panel = FilamentPanel::make()
        ->id('mw-enforced')
        ->default()
        ->path('mw-enforced')
        ->plugin($plugin);

    $this->activatePanel($panel);

    expect(app(LivewireManager::class)->getPersistentMiddleware())
        ->toContain('custom.mw')
        ->not->toContain('custom.mw:arg1,arg2');

    // Missing packman.panel alias on an enforced panel with non-empty guardPanel aborts 403.
    $router = new Router(app('events'), app());
    $middleware = new DispatchPanelMiddleware($router, app());

    expect(static fn () => $middleware->handle(Request::create('/mw-enforced', 'GET'), static fn (): string => 'ok', 'admin'))
        ->toThrow(HttpException::class);

    // Invalid empty/param-only alias also aborts 403 on enforced panel.
    $router->aliasMiddleware(DispatchPanelMiddleware::ALIAS, ':invalid');
    expect(static fn () => $middleware->handle(Request::create('/mw-enforced', 'GET'), static fn (): string => 'ok', 'admin'))
        ->toThrow(HttpException::class);

    // Non-enforced panel passes through without aborting when alias is missing.
    $openPanel = FilamentPanel::make()
        ->id('mw-open')
        ->path('mw-open')
        ->plugin(PackmanFilamentPlugin::make()->enforce(false));
    $this->activatePanel($openPanel);

    $emptyRouter = new Router(app('events'), app());
    $openMiddleware = new DispatchPanelMiddleware($emptyRouter, app());
    expect($openMiddleware->handle(Request::create('/mw-open', 'GET'), static fn (): string => 'passed', 'admin'))
        ->toBe('passed');
});

class OverriddenCanAccessResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $model = FilamentTestProduct::class;

    public static function canAccess(): bool
    {
        return true;
    }
}

class OverriddenGlobalSearchQueryResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $model = FilamentTestProduct::class;

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery();
    }
}

class OverriddenViewAuthResponseResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $model = FilamentTestProduct::class;

    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return Response::allow();
    }
}

it('rejects enforced resources that override protected Filament Resource authorization or query methods', function (string $resourceClass): void {
    $plugin = PackmanFilamentPlugin::make()->enforce();
    $panel = FilamentPanel::make()
        ->id('bad-protected-method')
        ->path('bad-protected-method')
        ->resources([$resourceClass])
        ->plugin($plugin);

    expect(static fn () => $plugin->boot($panel))
        ->toThrow(InvalidBindingStateException::class, 'overriding');
})->with([
    'canAccess' => [OverriddenCanAccessResource::class],
    'getGlobalSearchEloquentQuery' => [OverriddenGlobalSearchQueryResource::class],
    'getViewAuthorizationResponse' => [OverriddenViewAuthResponseResource::class],
]);
