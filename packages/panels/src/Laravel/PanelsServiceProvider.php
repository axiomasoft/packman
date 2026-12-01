<?php

declare(strict_types=1);

namespace Packman\Panels\Laravel;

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
        $this->app->singletonIf(PanelAdmissionGate::class, static function (Application $app): PanelAdmissionGate {
            $gates = [];

            foreach ($app->tagged(PanelAdmissionGate::class) as $gate) {
                if ($gate instanceof PanelAdmissionGate) {
                    $gates[] = $gate;
                }
            }

            return new readonly class($gates) implements PanelAdmissionGate
            {
                /** @param list<PanelAdmissionGate> $gates */
                public function __construct(private array $gates) {}

                public function isMember(
                    Panel $panel,
                    object $subject,
                    ContextScopeInterface $tenant,
                    ?string $scopeType = null,
                    ?string $scopeId = null,
                ): bool {
                    if ($this->gates === []) {
                        return false;
                    }

                    foreach ($this->gates as $gate) {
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
                    if ($this->gates === []) {
                        return false;
                    }

                    foreach ($this->gates as $gate) {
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
                    if ($this->gates === []) {
                        return [];
                    }

                    $intersection = null;

                    foreach ($this->gates as $gate) {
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
                    if ($this->gates === []) {
                        return false;
                    }

                    foreach ($this->gates as $gate) {
                        if (! $gate->allowsEntry($panel, $subject, $tenant, $permission, $scopeType, $scopeId)) {
                            return false;
                        }
                    }

                    return true;
                }
            };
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

        $existing = [];

        foreach ($this->app->tagged($providerTag) as $provider) {
            if (is_object($provider)) {
                $existing[spl_object_id($provider)] = true;
            }
        }

        $index = 0;

        foreach ($this->app->tagged(PanelProvider::class) as $provider) {
            if (! $provider instanceof PanelProvider || isset($existing[spl_object_id($provider)])) {
                continue;
            }

            $abstract = 'packman.panels.bridged_provider.'.(++$index).'.'.spl_object_id($provider);
            $this->app->instance($abstract, $provider);
            $this->app->tag([$abstract], $providerTag);
        }
    }

    /**
     * @param  list<class-string>  $contracts
     * @return array<class-string, array{instance: ?object, binding: ?array{concrete: \Closure, shared: bool}}>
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

        foreach ($contracts as $contract) {
            if ($this->app->resolved($contract)) {
                $captured[$contract] = ['instance' => $this->app->make($contract), 'binding' => null];
            } elseif (isset($bindings[$contract])) {
                $captured[$contract] = ['instance' => null, 'binding' => $bindings[$contract]];
            }
        }

        return $captured;
    }

    /**
     * @param  array<class-string, array{instance: ?object, binding: ?array{concrete: \Closure, shared: bool}}>  $captured
     */
    private function restoreHostBindings(array $captured): void
    {
        foreach ($captured as $contract => $entry) {
            if ($entry['instance'] !== null) {
                $this->app->instance($contract, $entry['instance']);
            } elseif ($entry['binding'] !== null) {
                $this->app->bind($contract, $entry['binding']['concrete'], $entry['binding']['shared']);
            }
        }
    }
}
