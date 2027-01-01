<?php

declare(strict_types=1);

use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Modules\Internal\Support\ModulesOptions;

it('allows a null module connection and exposes universal defaults', function (): void {
    $options = ModulesOptions::fromArray(['connection' => null]);

    expect($options->connection)->toBeNull()
        ->and($options->cacheTtl)->toBe(3600)
        ->and($options->cachePrefix)->toBe('modules')
        ->and($options->packageTypes)->toBe(['packman-module', 'packman-plugin', 'module', 'plugin'])
        ->and($options->extraKeys)->toBe([['packman', 'module'], ['packman', 'plugin'], ['module'], ['plugin']])
        ->and($options->cachePath)->toBe('bootstrap/cache/modules.php')
        ->and($options->lockKey)->toBe('modules:lifecycle-graph')
        ->and($options->compilerPackage)->toBe('axiomasoft/packman-modules')
        ->and($options->modulesTable)->toBe('mod_modules')
        ->and($options->recordsTable)->toBe('mod_records')
        ->and($options->lifecycleLogTable)->toBe('mod_lifecycle_log')
        ->and($options->registrySchema)->toBe('packman-registry/1')
        ->and($options->compileCommand)->toBe('modules:compile')
        ->and($options->ddlMode)->toBe('runtime_ddl');
});

it('never silently redirects malformed connection names to the default database', function (mixed $connection): void {
    ModulesOptions::fromArray(['connection' => $connection]);
})->with([[false], [1], [[]], [''], ['   '], ['reporting ']])->throws(InvalidConfiguration::class);

it('rejects a zero or negative cache ttl', function (int $ttl): void {
    try {
        ModulesOptions::fromArray(['cache' => ['ttl' => $ttl]]);
        $this->fail('Invalid configuration was accepted.');
    } catch (InvalidConfiguration $exception) {
        expect($exception->violations)->toContain('cache.ttl: must be a positive integer');
    }
})->with([0, -1]);

it('accepts custom package types, extra keys, and storage options', function (): void {
    $options = ModulesOptions::fromArray([
        'package_types' => ['vendor-plugin'],
        'extra_keys' => ['vendor.plugin'],
        'cache_path' => 'bootstrap/cache/custom_modules.php',
        'lock_key' => 'custom:lock',
        'compiler_package' => 'vendor/host',
        'tables' => [
            'modules' => 'host_modules',
            'records' => 'host_records',
            'lifecycle_log' => 'host_lifecycle_log',
        ],
    ]);

    expect($options->packageTypes)->toBe(['vendor-plugin'])
        ->and($options->extraKeys)->toBe([['vendor', 'plugin']])
        ->and($options->cachePath)->toBe('bootstrap/cache/custom_modules.php')
        ->and($options->lockKey)->toBe('custom:lock')
        ->and($options->compilerPackage)->toBe('vendor/host')
        ->and($options->modulesTable)->toBe('host_modules')
        ->and($options->recordsTable)->toBe('host_records')
        ->and($options->lifecycleLogTable)->toBe('host_lifecycle_log');
});

it('accepts schema_set_managed ddl_mode and rejects invalid ddl_mode values', function (): void {
    $managed = ModulesOptions::fromArray(['ddl_mode' => 'schema_set_managed']);
    expect($managed->ddlMode)->toBe('schema_set_managed');

    try {
        ModulesOptions::fromArray(['ddl_mode' => 'no_ddl']);
        $this->fail('Invalid ddl_mode was accepted.');
    } catch (InvalidConfiguration $exception) {
        expect($exception->violations)->toContain('ddl_mode: must be "runtime_ddl" or "schema_set_managed"');
    }
});

it('rejects cache_path traversal, null bytes, and invalid SQL table names', function (array $config, string $expectedPath): void {
    try {
        ModulesOptions::fromArray($config);
        $this->fail('Invalid configuration was accepted.');
    } catch (InvalidConfiguration $exception) {
        expect(array_any($exception->violations, static fn (string $v): bool => str_starts_with($v, $expectedPath.':')))->toBeTrue();
    }
})->with([
    'relative traversal' => [['cache_path' => '../escape/modules.php'], 'cache_path'],
    'nested traversal' => [['cache_path' => 'bootstrap/../../etc/modules.php'], 'cache_path'],
    'null byte' => [['cache_path' => "bootstrap/cache/modules.php\0.txt"], 'cache_path'],
    'sql injection modules table' => [['tables' => ['modules' => 'mod_modules; DROP TABLE users']], 'tables.modules'],
    'tenant journal aliases central records' => [['tables' => ['records' => 'mod_central_records']], 'tables.records'],
    'uppercase records table' => [['tables' => ['records' => 'ModRecords']], 'tables.records'],
    'hyphenated lifecycle log table' => [['tables' => ['lifecycle_log' => 'mod-log']], 'tables.lifecycle_log'],
]);
