<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Packman\Foundation\Internal\SystemClock;
use Packman\Modules\Internal\Lifecycle\DatabaseRecordsRegistrar;
use Packman\Modules\Internal\Lifecycle\ModuleSchemaPurger;

beforeEach(function (): void {
    Schema::dropIfExists('mod_records');
    Schema::dropIfExists('aaa_shared');
    Schema::dropIfExists('aaa_owned');
    Schema::dropIfExists('sys_protected');

    Schema::create('mod_records', function (Blueprint $table): void {
        $table->increments('seq');
        $table->string('module_name');
        $table->string('record_type');
        $table->string('reference');
        $table->text('meta');
        $table->string('created_at');
        $table->string('updated_at');
    });

    Schema::create('sys_protected', function (Blueprint $table): void {
        $table->id();
        $table->string('secret')->nullable();
    });

    Schema::create('aaa_shared', function (Blueprint $table): void {
        $table->id();
        $table->string('ext_col')->nullable();
        $table->index('ext_col', 'aaa_shared_ext_idx');
    });

    Schema::create('aaa_owned', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->index('name', 'aaa_owned_name_idx');
    });
});

it('forbids claiming system tables, system columns/indexes, or malformed SQL identifiers', function (string $type, string $ref): void {
    $registrar = new DatabaseRecordsRegistrar(resolve(ConnectionResolverInterface::class), new SystemClock);

    expect(fn () => $registrar->claim('acme/evil', $type, $ref))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'sys table' => ['table', 'sys_settings'],
    'mod table' => ['table', 'mod_modules'],
    'migrations table' => ['table', 'migrations'],
    'bad table identifier' => ['table', 'aaa_items; DROP TABLE sys_protected'],
    'sys column' => ['column', 'sys_protected.secret'],
    'mod column' => ['column', 'mod_records.meta'],
    'malformed column' => ['column', 'no_dot_column'],
    'sys index' => ['index', 'sys_protected_idx'],
    'mod index' => ['index', 'mod_records_idx'],
    'bad index identifier' => ['index', 'idx; DROP TABLE sys_protected'],
]);

it('blocks purging system tables or objects shared with another module and purges exclusively owned objects', function (): void {
    $connections = resolve(ConnectionResolverInterface::class);
    $purger = new ModuleSchemaPurger($connections, null, 'mod_records');
    $now = '2026-01-01 00:00:00.000000';

    // Directly inserted malicious system table claim is still refused at purge time.
    DB::table('mod_records')->insert([
        'module_name' => 'acme/rogue',
        'record_type' => 'table',
        'reference' => 'sys_protected',
        'meta' => '{}',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    expect(fn () => $purger->purgeOwnedObjects('acme/rogue'))->toThrow(InvalidArgumentException::class, 'reserved system table')
        ->and(Schema::hasTable('sys_protected'))->toBeTrue();

    // Shared table, column, and index claimed by another module cannot be purged.
    foreach ([
        ['table', 'aaa_shared'],
        ['column', 'aaa_shared.ext_col'],
        ['index', 'aaa_shared_ext_idx'],
    ] as [$type, $ref]) {
        DB::table('mod_records')->truncate();
        DB::table('mod_records')->insert([
            ['module_name' => 'acme/alpha', 'record_type' => $type, 'reference' => $ref, 'meta' => '{}', 'created_at' => $now, 'updated_at' => $now],
            ['module_name' => 'acme/beta', 'record_type' => $type, 'reference' => $ref, 'meta' => '{}', 'created_at' => $now, 'updated_at' => $now],
        ]);

        expect(fn () => $purger->purgeOwnedObjects('acme/alpha'))->toThrow(LogicException::class, 'another module');
    }

    // Exclusively owned table/index purges cleanly.
    DB::table('mod_records')->truncate();
    $registrar = new DatabaseRecordsRegistrar($connections, new SystemClock);
    $registrar->claim('acme/clean', 'table', 'aaa_owned');
    $registrar->claim('acme/clean', 'index', 'aaa_owned_name_idx');

    expect($purger->purgeOwnedObjects('acme/clean'))->toBe(['aaa_owned'])
        ->and(Schema::hasTable('aaa_owned'))->toBeFalse()
        ->and(Schema::hasTable('sys_protected'))->toBeTrue();
});
