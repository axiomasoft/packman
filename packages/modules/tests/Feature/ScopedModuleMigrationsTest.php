<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Internal\Schema\ModulesSchemaSets;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use Packman\Schema\Internal\Migration\TaggedSchemaSets;

uses()->group('pg');

beforeEach(function (): void {
    DB::connection('pgsql')->statement('DROP SCHEMA IF EXISTS public CASCADE');
    DB::connection('pgsql')->statement('CREATE SCHEMA public');

    $provider = new class implements SchemaSetProvider
    {
        public function sets(): array
        {
            $root = __DIR__.'/../Stubs/Lifecycle/migrations/';

            return [
                new SchemaSet('packman/stub-base', 'central', SchemaScope::Central, $root.'central', 1, lifecycle: SchemaLifecycle::Module),
                new SchemaSet('packman/stub-base', 'tenant', SchemaScope::Tenant, $root.'base', 1, lifecycle: SchemaLifecycle::Module),
            ];
        }
    };
    $this->app->instance(SchemaSets::class, new TaggedSchemaSets([new ModulesSchemaSets, $provider]));
    $this->app->forgetInstance(SchemaMigrator::class);
});

it('isolates module journals when central and tenant share a connection or use different databases', function (bool $separate): void {
    $tenantName = $separate ? 'tenant' : 'pgsql';
    $database = 'packman_module_tenant_'.bin2hex(random_bytes(6)).'_test';
    $central = DB::connection('pgsql');

    if ($separate) {
        $central->statement('CREATE DATABASE "'.$database.'"');
        config(['database.connections.tenant' => [...config('database.connections.pgsql'), 'database' => $database]]);
    }

    try {
        $migrator = resolve(SchemaMigrator::class);
        $centralIds = ['packman/stub-base:central'];
        expect($migrator->migrateSets($centralIds, 'pgsql'))->toBe([
            '2026_10_01_010040_create_mod_central_records',
            '2026_07_13_090000_create_sba_catalogue',
        ]);
        expect($central->getSchemaBuilder()->hasTable('mod_records'))->toBeFalse()
            ->and($central->getSchemaBuilder()->hasTable('mod_modules'))->toBeFalse()
            ->and($central->table('mod_central_records')->where('module_name', 'packman/stub-base')->pluck('reference')->all())
            ->toBe(['sba_catalogue'])
            ->and($migrator->migrate(SchemaScope::Central, 'pgsql', true))->toBe([]);

        $migrator->migrate(SchemaScope::Tenant, $tenantName, true);
        $tenant = DB::connection($tenantName);
        expect($tenant->table('mod_records')->where('module_name', 'packman/stub-base')->orderBy('seq')->pluck('reference')->all())
            ->toBe(['sba_widgets', 'sba_notes'])
            ->and($tenant->getSchemaBuilder()->hasTable('mod_central_records'))->toBe(! $separate)
            ->and($tenant->getSchemaBuilder()->hasTable('sba_catalogue'))->toBe(! $separate)
            ->and($central->getSchemaBuilder()->hasTable('sba_widgets'))->toBe(! $separate)
            ->and($central->table('mod_central_records')->count())->toBe(1)
            ->and($migrator->migrateSets($centralIds, 'pgsql'))->toBe([])
            ->and($migrator->migrate(SchemaScope::Tenant, $tenantName, true))->toBe([]);
    } finally {
        if ($separate) {
            DB::purge('tenant');
            $central->statement('DROP DATABASE "'.$database.'"');
        }
    }
})->with([false, true]);

it('rolls back central schema and ownership when a claim fails', function (): void {
    $db = DB::connection('pgsql');
    $db->listen(static function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'insert into "mod_central_records"')) {
            throw new RuntimeException('claim interrupted');
        }
    });

    expect(fn () => resolve(SchemaMigrator::class)->migrate(SchemaScope::Central, 'pgsql', true))
        ->toThrow(RuntimeException::class, 'claim interrupted');
    expect($db->getSchemaBuilder()->hasTable('sba_catalogue'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasTable('mod_central_records'))->toBeFalse()
        ->and($db->table('migrations')->count())->toBe(0);
});
