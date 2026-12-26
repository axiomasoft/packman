<?php

declare(strict_types=1);

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application;
use Packman\Panels\Builder\Panel;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider;
use Packman\Panels\Contracts\Registry\FreezablePanelRegistry;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Internal\Catalogue\PanelRegistryImpl;
use Packman\Panels\Internal\Configuration\PanelsOptions;
use Packman\Panels\Laravel\PanelsBindingsRegistrar;
use Packman\Panels\SavedViews\Contracts\SavedViewRepository;
use Packman\Panels\SavedViews\Data\ViewField;
use Packman\Panels\SavedViews\Data\ViewSchema;
use Packman\Panels\SavedViews\Internal\ViewConfigValidator;
use Packman\Panels\SavedViews\Laravel\SavedViewsBindingsRegistrar;

final class TraceablePanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'traced';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel->label('Traced')->traceDecisions();
    }
}

it('compiles PanelBuilder::traceDecisions() and freezes custom FreezablePanelRegistry on boot', function (): void {
    $app = new Application($this->app->basePath());
    $registry = new PanelRegistryImpl($app);
    $registry->register(TraceablePanelProvider::class);
    $registry->freeze();

    expect($registry->get('traced')->settings()->traceDecisions())->toBeTrue();

    $customApp = new Application($this->app->basePath());
    $customRegistry = new class implements FreezablePanelRegistry, PanelRegistry
    {
        public bool $frozen = false;

        public function freeze(): void
        {
            $this->frozen = true;
        }

        public function get(string $id): Panel
        {
            throw new BadMethodCallException;
        }

        public function find(string $id): ?Panel
        {
            return null;
        }

        public function all(): array
        {
            return [];
        }

        public function forModel(string $modelClass): array
        {
            return [];
        }

        public function defaultFor(string $modelClass): ?Panel
        {
            return null;
        }

        public function register(string $providerClass): void {}

        public function replace(string $providerClass): void {}

        public function configure(string $id, Closure $callback): void {}

        public function configureAll(Closure $callback): void {}

        public function isFrozen(): bool
        {
            return $this->frozen;
        }
    };

    $customApp->instance('config', new ConfigRepository([]));
    $customApp->instance(PanelRegistry::class, $customRegistry);
    $registrar = new PanelsBindingsRegistrar;
    $registrar->register($customApp);
    $registrar->boot($customApp);
    $customApp->boot();

    expect($customApp->make(PanelRegistry::class))->toBe($customRegistry)
        ->and($customRegistry->isFrozen())->toBeTrue();
});

it('honors configurable views.limits in PanelsOptions and ViewConfigValidator and preserves host SavedViewRepository', function (): void {
    $options = PanelsOptions::fromArray([
        'views' => [
            'limits' => [
                'max_columns' => 2,
                'max_sorts' => 1,
                'max_in_values' => 2,
                'max_presentation_keys' => 1,
            ],
        ],
    ]);

    expect($options->viewLimits['max_columns'])->toBe(2)
        ->and($options->viewLimits['max_sorts'])->toBe(1)
        ->and($options->viewLimits['max_in_values'])->toBe(2);

    $schema = new ViewSchema(
        entityHandle: 'acme.widget',
        version: '1',
        fields: [
            new ViewField(key: 'a', type: 'string', operators: ['eq', 'in'], visible: true, filterable: true, sortable: true, projectable: true, mappingKey: 'a'),
            new ViewField(key: 'b', type: 'string', operators: ['eq'], visible: true, filterable: true, sortable: true, projectable: true, mappingKey: 'b'),
            new ViewField(key: 'c', type: 'string', operators: ['eq'], visible: true, filterable: true, sortable: true, projectable: true, mappingKey: 'c'),
        ],
    );

    $validator = new ViewConfigValidator(
        maxPresentationKeys: $options->viewLimits['max_presentation_keys'],
        maxColumns: $options->viewLimits['max_columns'],
        maxSorts: $options->viewLimits['max_sorts'],
        maxInValues: $options->viewLimits['max_in_values'],
    );

    expect(fn () => $validator->validate(['version' => 'saved-view/1', 'columns' => ['a', 'b', 'c']], $schema))
        ->toThrow(InvalidArgumentException::class, 'Invalid view projection.');
    expect(fn () => $validator->validate(['version' => 'saved-view/1', 'filters' => ['field' => 'a', 'op' => 'in', 'value' => [1, 2, 3]]], $schema))
        ->toThrow(InvalidArgumentException::class, 'View filter list is invalid.');

    $app = new Application($this->app->basePath());
    $customRepo = Mockery::mock(SavedViewRepository::class);
    $app->instance(SavedViewRepository::class, $customRepo);
    new SavedViewsBindingsRegistrar()->register($app);

    expect($app->make(SavedViewRepository::class))->toBe($customRepo);
});
