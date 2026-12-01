<?php

declare(strict_types=1);

namespace Packman\Modules;

use Closure;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReportSectionInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Modules\Contracts\Compiler\FieldCastRegistry;
use Packman\Modules\Contracts\Definition\ModuleRegistrar;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Contracts\Lifecycle\RecordsRegistrar;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Contracts\Registry\RegistryIntrospection;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;
use Packman\Modules\Internal\Errors\ModulesProblemDefinitions;
use Packman\Modules\Internal\Support\ModulesConfigSection;
use Packman\Modules\Internal\Support\ModulesOptions;
use Packman\Modules\Laravel\LifecycleRegistrar;
use Packman\Modules\Laravel\ModulesBootRegistrar;
use Packman\Modules\Laravel\ModulesRegistrar;
use Packman\Modules\Laravel\RegistryRegistrar;
use Packman\Modules\Laravel\SettingsRegistrar;
use WeakMap;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ModulesServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        RegistryRegistrar::class,
        LifecycleRegistrar::class,
        SettingsRegistrar::class,
        ModulesBootRegistrar::class,
        ModulesRegistrar::class,
    ];

    #[Override]
    public function register(): void
    {
        $hadHostGate = $this->app->bound(ModuleActivationGate::class);
        $prebound = $this->captureHostBindings([
            FieldCastRegistry::class,
            EntityRegistry::class,
            ModuleRegistry::class,
            RegistryIntrospection::class,
            RecordsRegistrar::class,
            ModuleLifecycle::class,
            ModuleRegistrar::class,
            ModuleActivationGate::class,
        ]);

        $this->mergeConfigFrom(__DIR__.'/../config/modules.php', 'modules');
        $this->app->tag([ModulesConfigSection::class], ConfigReportSectionInterface::class);

        ProblemDefinitions::register(
            app: $this->app,
            composerManifest: __DIR__.'/../composer.json',
            provider: ModulesProblemDefinitions::class,
        );

        $this->registerPackageRegistrars();
        $this->restoreHostBindings($prebound);

        if (! $hadHostGate && ! isset($prebound[ModuleActivationGate::class])) {
            $this->registerTaggedActivationGate();
        }
    }

    public function boot(): void
    {
        $options = $this->app->make(ModulesOptions::class);

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/modules.php' => $this->app->configPath('modules.php'),
            ], 'packman-modules-config');
        }

        // Deploy hook: `php artisan optimize` recompiles the registry.
        $this->optimizes(optimize: $options->compileCommand, key: $options->configRoot);

        $this->bootPackageRegistrars();
    }

    private function registerTaggedActivationGate(): void
    {
        $this->app->singleton(ModuleActivationGate::class, static fn (Application $app): ModuleActivationGate => new readonly class($app) implements ModuleActivationGate
        {
            public function __construct(private Application $app) {}

            public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
            {
                $gates = [];

                foreach ($this->app->tagged(ModuleActivationGate::class) as $gate) {
                    if ($gate instanceof ModuleActivationGate) {
                        $gates[] = $gate;
                    }
                }

                if ($gates === []) {
                    return ModuleActivationDecision::deny('activation_gate_unconfigured');
                }

                foreach ($gates as $gate) {
                    $decision = $gate->check($ctx, $module, $edition);

                    if (! $decision->allowed) {
                        return $decision;
                    }
                }

                return ModuleActivationDecision::allow();
            }
        });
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
