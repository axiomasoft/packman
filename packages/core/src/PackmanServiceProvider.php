<?php

declare(strict_types=1);

namespace Packman;

use Illuminate\Console\Events\ArtisanStarting;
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
