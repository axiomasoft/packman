<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Schema\SchemaMigrationGuard;

it('preserves auto_load_migrations default true in packman-schema config for BC', function (): void {
    /** @var array<string, mixed> $config */
    $config = require dirname(__DIR__, 2).'/config/packman-schema.php';

    expect($config)->toHaveKey('auto_load_migrations')
        ->and($config['auto_load_migrations'])->toBeTrue();
});

it('evaluates SchemaMigrationGuard with true default and false opt-out', function (): void {
    $defaultRepo = new Repository([]);
    expect(SchemaMigrationGuard::isEnabled($defaultRepo))->toBeTrue();

    $enabledRepo = new Repository(['packman' => ['schema' => ['auto_load_migrations' => true]]]);
    expect(SchemaMigrationGuard::isEnabled($enabledRepo))->toBeTrue();

    $disabledRepo = new Repository(['packman' => ['schema' => ['auto_load_migrations' => false]]]);
    expect(SchemaMigrationGuard::isEnabled($disabledRepo))->toBeFalse();

    $container = new Container;
    expect(SchemaMigrationGuard::shouldAutoLoad($container))->toBeTrue();

    $container->instance('config', $disabledRepo);
    expect(SchemaMigrationGuard::shouldAutoLoad($container))->toBeFalse();
});

it('merges legacy defaults without overriding a host migration opt-out', function (bool $optOut): void {
    $previous = Container::getInstance();
    $app = new Application(dirname(__DIR__, 4));

    try {
        $config = new Repository([]);

        if ($optOut) {
            $config->set(SchemaMigrationGuard::CONFIG_KEY, false);
        }
        $app->instance('config', $config);
        $app->register(SchemaServiceProvider::class);

        expect($config->get(SchemaMigrationGuard::CONFIG_KEY))->toBe(! $optOut)
            ->and(SchemaMigrationGuard::shouldAutoLoad($app))->toBe(! $optOut)
            ->and($app->resolved('migrator'))->toBeFalse()
            ->and($app->resolved('db'))->toBeFalse();
    } finally {
        Container::setInstance($previous);
    }
})->with(['legacy application' => false, 'S21 managed application' => true]);
