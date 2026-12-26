<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Packman\Plugins\Contracts\Capabilities\Capabilities;
use Packman\Plugins\Contracts\Contributions\Contributions;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\Extensions;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginRegistrar;
use Packman\Plugins\Testing\PluginGraph;

final readonly class DiDependencyFixture
{
    public function __construct(public string $label) {}
}

final readonly class DiAwarePluginFixture implements ExtensionPlugin
{
    public function __construct(private DiDependencyFixture $dependency) {}

    public function manifest(): PluginManifest
    {
        return new PluginManifest('acme.di-'.$this->dependency->label);
    }

    public function register(PluginRegistrar $registrar): void {}
}

it('resolves DI-aware ExtensionPlugin constructors through the container during graph discovery', function (): void {
    $container = new Container;
    $container->instance(DiDependencyFixture::class, new DiDependencyFixture('injected'));

    $compiled = PluginGraph::compile($container, [DiAwarePluginFixture::class]);

    expect($compiled->describe())->toHaveCount(1)
        ->and($compiled->describe()[0]->id)->toBe('acme.di-injected');
});

it('preserves pre-bound host plugin contracts in ExtensionRegistrar', function (): void {
    $app = new Application($this->app->basePath());
    $contributions = Mockery::mock(Contributions::class);
    $inspector = Mockery::mock(PluginInspector::class);
    $capabilities = Mockery::mock(Capabilities::class);
    $extensions = Mockery::mock(Extensions::class);

    $app->instance(Contributions::class, $contributions);
    $app->instance(PluginInspector::class, $inspector);
    $app->instance(Capabilities::class, $capabilities);
    $app->instance(Extensions::class, $extensions);

    new ExtensionRegistrar()->register($app);

    expect($app->make(Contributions::class))->toBe($contributions)
        ->and($app->make(PluginInspector::class))->toBe($inspector)
        ->and($app->make(Capabilities::class))->toBe($capabilities)
        ->and($app->make(Extensions::class))->toBe($extensions);
});
