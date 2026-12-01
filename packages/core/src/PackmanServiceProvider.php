<?php

declare(strict_types=1);

namespace Packman;

use Closure;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Internal\Commands\ValidateConfigCommand;
use Packman\Config\Laravel\ConfigRegistrar;
use Packman\Doctor\Contracts\DoctorRegistryContract;
use Packman\Doctor\Laravel\Console\DoctorCommand;
use Packman\Doctor\Laravel\DoctorRegistrar;
use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Errors\Internal\PackageProblemDefinitions;
use Packman\Errors\Laravel\ErrorsRegistrar;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Features\Contracts\FeatureFlagsInterface;
use Packman\Features\Internal\NullFeatureFlags;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Foundation\Internal\SystemClock;
use Psr\Clock\ClockInterface;
use WeakMap;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PackmanServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        ErrorsRegistrar::class,
        ConfigRegistrar::class,
        DoctorRegistrar::class,
    ];

    #[Override]
    public function register(): void
    {
        $prebound = $this->captureHostBindings([
            ProblemRegistry::class,
            DoctorRegistryContract::class,
        ]);

        $this->app->singletonIf(ClockInterface::class, SystemClock::class);
        $this->app->singletonIf(FeatureFlagsInterface::class, NullFeatureFlags::class);

        ProblemDefinitions::register(
            app: $this->app,
            composerManifest: __DIR__.'/../composer.json',
            provider: PackageProblemDefinitions::class,
        );

        $this->mergeConfigFrom(__DIR__.'/../config/packman.php', 'packman');
        $this->registerPackageRegistrars();
        $this->restoreHostBindings($prebound);
    }

    public function boot(): void
    {
        $this->bootPackageRegistrars();

        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([ValidateConfigCommand::class, DoctorCommand::class]);
            });

            $this->publishes([
                __DIR__.'/../config/packman.php' => config_path('packman.php'),
            ], 'packman-config');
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
