<?php

declare(strict_types=1);

namespace Packman\Panels\Laravel;

use Closure;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Panels\Builder\Panel;
use Packman\Panels\Contracts\Admission\PanelAdmissionGate;
use Packman\Panels\Contracts\Admission\PanelAdmitter;
use Packman\Panels\Contracts\Admission\PanelPolicyResolver;
use Packman\Panels\Contracts\Registry\PanelCatalogue;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Panels\Contracts\Subjects\PanelFormProjector;
use Packman\Panels\Contracts\Subjects\SubjectChainResolver;
use Packman\Panels\Data\Panel\PanelSlot;
use Packman\Panels\Data\Subjects\SubjectChain;
use Packman\Panels\Internal\Configuration\PanelsOptions;
use Packman\Panels\Internal\Configuration\PanelsSchemaSets;
use Packman\Panels\SavedViews\Laravel\SavedViewsBindingsRegistrar;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use UnitEnum;
use WeakMap;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PanelsServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        SavedViewsBindingsRegistrar::class,
        PanelsBindingsRegistrar::class,
    ];

    #[Override]
    public function register(): void
    {
        $prebound = $this->captureHostBindings([
            PanelAdmitter::class,
            PanelCatalogue::class,
            SubjectChainResolver::class,
            PanelFormProjector::class,
        ]);

        if (interface_exists(SchemaSetProvider::class)) {
            $this->app->tag([PanelsSchemaSets::class], SchemaSetProvider::class);
        }

        $this->mergeConfigFrom(__DIR__.'/../../config/packman-panels.php', 'packman-panels');
        $this->registerPackageRegistrars();
        $this->restoreHostBindings($prebound);

        $this->registerDefaultAdmissionGate();
        $this->registerDefaultPolicyResolver();
    }

    public function boot(): void
    {
        $this->bridgeTaggedPanelProviders();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/packman-panels.php' => $this->app->configPath('packman-panels.php'),
            ], 'packman-panels-config');
        }

        $this->bootPackageRegistrars();
    }

    private function registerDefaultAdmissionGate(): void
    {
        $this->app->singletonIf(PanelAdmissionGate::class, static fn (Application $app): PanelAdmissionGate => new readonly class($app) implements PanelAdmissionGate
        {
            public function __construct(private Application $app) {}

            /** @return list<PanelAdmissionGate> */
            private function gates(): array
            {
                $gates = [];

                foreach ($this->app->tagged(PanelAdmissionGate::class) as $gate) {
                    if ($gate instanceof PanelAdmissionGate) {
                        $gates[] = $gate;
                    }
                }

                return $gates;
            }

            public function isMember(
                Panel $panel,
                object $subject,
                ContextScopeInterface $tenant,
                ?string $scopeType = null,
                ?string $scopeId = null,
            ): bool {
                $gates = $this->gates();

                if ($gates === []) {
                    return false;
                }

                foreach ($gates as $gate) {
                    if (! $gate->isMember($panel, $subject, $tenant, $scopeType, $scopeId)) {
                        return false;
                    }
                }

                return true;
            }

            public function hasRole(
                Panel $panel,
                object $subject,
                ContextScopeInterface $tenant,
                ?string $scopeType = null,
                ?string $scopeId = null,
            ): bool {
                $gates = $this->gates();

                if ($gates === []) {
                    return false;
                }

                foreach ($gates as $gate) {
                    if (! $gate->hasRole($panel, $subject, $tenant, $scopeType, $scopeId)) {
                        return false;
                    }
                }

                return true;
            }

            public function childScopesWithRole(
                Panel $panel,
                object $subject,
                ContextScopeInterface $tenant,
                string $scopeType,
            ): array {
                $gates = $this->gates();

                if ($gates === []) {
                    return [];
                }

                $intersection = null;

                foreach ($gates as $gate) {
                    $scopes = $gate->childScopesWithRole($panel, $subject, $tenant, $scopeType);
                    $intersection = $intersection === null
                        ? $scopes
                        : array_values(array_intersect($intersection, $scopes));
                }

                return $intersection ?? [];
            }

            public function allowsEntry(
                Panel $panel,
                object $subject,
                ContextScopeInterface $tenant,
                string|UnitEnum $permission,
                ?string $scopeType = null,
                ?string $scopeId = null,
            ): bool {
                $gates = $this->gates();

                if ($gates === []) {
                    return false;
                }

                foreach ($gates as $gate) {
                    if (! $gate->allowsEntry($panel, $subject, $tenant, $permission, $scopeType, $scopeId)) {
                        return false;
                    }
                }

                return true;
            }
        });
    }

    private function registerDefaultPolicyResolver(): void
    {
        $this->app->singletonIf(PanelPolicyResolver::class, static fn (): PanelPolicyResolver => new class implements PanelPolicyResolver
        {
            public function canView(SubjectChain $chain, string $panelKey, string $slotKey): bool
            {
                return false;
            }

            public function canUpdate(SubjectChain $chain, string $panelKey, string $slotKey): bool
            {
                return false;
            }

            public function editVersion(string $tenantId): string
            {
                return '0';
            }

            public function findBinding(SubjectChain $chain, string $panelKey, string $slotKey): ?array
            {
                return null;
            }

            public function resolveFields(SubjectChain $chain, PanelSlot $slot, string $panelKey): array
            {
                return [];
            }
        });
    }

    private function bridgeTaggedPanelProviders(): void
    {
        $providerTag = $this->app->make(PanelsOptions::class)->providerTag;

        if ($providerTag === PanelProvider::class) {
            return;
        }

        $readTags = Closure::bind(
            fn (string $tag): array => $this->tags[$tag] ?? [],
            $this->app,
            LaravelContainer::class,
        );

        $existing = array_fill_keys($readTags($providerTag), true);

        foreach ($readTags(PanelProvider::class) as $abstract) {
            if (! is_string($abstract) || isset($existing[$abstract])) {
                continue;
            }

            $this->app->tag([$abstract], $providerTag);
            $existing[$abstract] = true;
        }
    }

    /**
     * @param  list<class-string>  $contracts
     * @return array<class-string, array<string, mixed>>
     */
    private function captureHostBindings(array $contracts): array
    {
        /** @var WeakMap<object, true>|null $seenApps */
        static $seenApps = null;
        $seenApps ??= new WeakMap;

        if (isset($seenApps[$this->app])) {
            return [];
        }

        $seenApps[$this->app] = true;
        $captured = [];
        $bindings = $this->app->getBindings();
        $hasInstance = Closure::bind(
            fn (string $abstract): bool => array_key_exists($abstract, $this->instances),
            $this->app,
            LaravelContainer::class,
        );
        $readInstance = Closure::bind(
            fn (string $abstract): mixed => $this->instances[$abstract] ?? null,
            $this->app,
            LaravelContainer::class,
        );
        $isScoped = Closure::bind(
            fn (string $abstract): bool => ($this->bindings[$abstract]['shared'] ?? false) === true
                && in_array($abstract, $this->scopedInstances, true),
            $this->app,
            LaravelContainer::class,
        );

        foreach ($contracts as $contract) {
            if ($this->app->isAlias($contract)) {
                $captured[$contract] = [
                    'kind' => 'alias',
                    'aliasTarget' => $this->app->getAlias($contract),
                ];
            } elseif (isset($bindings[$contract])) {
                $cached = $hasInstance($contract);
                $captured[$contract] = [
                    'kind' => 'binding',
                    'concrete' => $bindings[$contract]['concrete'],
                    'shared' => $bindings[$contract]['shared'],
                    'scoped' => $isScoped($contract),
                    'hasCachedInstance' => $cached,
                    'cachedInstance' => $cached ? $readInstance($contract) : null,
                ];
            } elseif ($hasInstance($contract)) {
                $captured[$contract] = [
                    'kind' => 'instance',
                    'instance' => $readInstance($contract),
                ];
            }
        }

        return $captured;
    }

    /**
     * @param  array<class-string, array<string, mixed>>  $captured
     */
    private function restoreHostBindings(array $captured): void
    {
        $writeCachedInstance = Closure::bind(
            function (string $abstract, mixed $value): void {
                $this->instances[$abstract] = $value;
            },
            $this->app,
            LaravelContainer::class,
        );
        $removeFromScopedInstances = Closure::bind(
            function (string $abstract): void {
                $this->scopedInstances = array_values(array_filter(
                    $this->scopedInstances,
                    static fn (mixed $item): bool => $item !== $abstract,
                ));
            },
            $this->app,
            LaravelContainer::class,
        );
        $clearVendorBindingState = Closure::bind(
            function (string $abstract): void {
                unset($this->bindings[$abstract], $this->instances[$abstract]);
                $this->scopedInstances = array_values(array_filter(
                    $this->scopedInstances,
                    static fn (mixed $item): bool => $item !== $abstract,
                ));
            },
            $this->app,
            LaravelContainer::class,
        );

        foreach ($captured as $contract => $entry) {
            $kind = $entry['kind'] ?? null;

            if ($kind === 'binding' && ($entry['concrete'] ?? null) instanceof Closure) {
                if (($entry['scoped'] ?? false) === true) {
                    $this->app->scoped($contract, $entry['concrete']);
                } else {
                    $this->app->bind($contract, $entry['concrete'], ($entry['shared'] ?? false) === true);
                    $removeFromScopedInstances($contract);
                }

                if (($entry['hasCachedInstance'] ?? false) === true) {
                    $writeCachedInstance($contract, $entry['cachedInstance'] ?? null);
                }
            } elseif ($kind === 'instance') {
                $clearVendorBindingState($contract);
                $this->app->instance($contract, $entry['instance'] ?? null);
            } elseif ($kind === 'alias' && is_string($entry['aliasTarget'] ?? null)) {
                $clearVendorBindingState($contract);
                $this->app->alias($entry['aliasTarget'], $contract);
            }
        }
    }
}
