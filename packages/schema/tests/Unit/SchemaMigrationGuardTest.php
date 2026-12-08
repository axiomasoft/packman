<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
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
