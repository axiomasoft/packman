<?php

declare(strict_types=1);

namespace Packman\Plugins\Laravel;

use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\PluginActivationGate;
use Packman\Plugins\Internal\Errors\PluginsProblemDefinitions;

#[Api(since: '1.0')]
final class PluginsServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars {
        register as protected registerRegistrars;
        boot as protected bootRegistrars;
    }

    /** @var list<class-string> */
    protected const array REGISTRARS = [
        ExtensionRegistrar::class,
    ];

    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/packman-plugins.php', 'packman.plugins');

        ProblemDefinitions::register(
            app: $this->app,
            composerManifest: __DIR__.'/../../composer.json',
            provider: PluginsProblemDefinitions::class,
        );

        $this->registerTaggedPluginsAndGates();
        $this->registerRegistrars();
    }

    public function boot(): void
    {
        $this->registerTaggedPluginsAndGates();
        $this->bootRegistrars();
    }

    private function registerTaggedPluginsAndGates(): void
    {
        foreach ($this->app->tagged(ExtensionPlugin::class) as $plugin) {
            if ($plugin instanceof ExtensionPlugin) {
                ExtensionRegistrar::builtInFor($this->app, $plugin::class);
            }
        }

        foreach ($this->app->tagged(PluginActivationGate::class) as $gate) {
            if ($gate instanceof PluginActivationGate) {
                ExtensionRegistrar::addActivationGate($this->app, $gate::class);
            }
        }
    }
}
