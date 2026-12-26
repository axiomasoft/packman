<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Database\Schema\Grammars\MariaDbGrammar;
use Illuminate\Foundation\Application;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Schema\Contracts\Compiler\SchemaComponent;
use Packman\Schema\Contracts\Compiler\SchemaDdlWriter;
use Packman\Schema\Contracts\Compiler\SchemaOwnership;
use Packman\Schema\Contracts\Compiler\SchemaStep;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Compiler\SchemaSpace;
use Packman\Schema\Data\Compiler\TableNames;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\IdStrategy;
use Packman\Schema\Enums\SchemaScope;
use Packman\Schema\Internal\Configuration\SchemaOptions;
use Packman\Schema\Internal\Migration\DefaultSchemaMigrator;
use Packman\Schema\Laravel\DatabaseRegistrar;
use Packman\Schema\Laravel\PackmanMigration;
use Packman\Schema\Laravel\SchemaExtensions;
use Packman\Schema\SchemaPlanner;
use Packman\Schema\SpaceSchema;

final readonly class PlannerStepFixture implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('items', static function (Blueprint $table) use ($schema): void {
            $table->string('name');
            $schema->check($table, 'name_present', 'name <> ""');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('items');
    }
}

it('compiles spaces via public SchemaPlanner and writes DDL through custom SchemaDdlWriter', function (): void {
    $component = new readonly class implements SchemaComponent
    {
        public function id(): string
        {
            return 'catalog';
        }

        public function tables(): array
        {
            return ['items'];
        }

        public function dependsOn(): array
        {
            return [];
        }

        public function steps(): array
        {
            return ['2026_11_01_000001_create_items' => PlannerStepFixture::class];
        }

        public function appliesTo(SchemaSpace $space): bool
        {
            return true;
        }
    };

    $space = new SchemaSpace(
        id: 'default',
        isDefault: true,
        connection: 'mariadb_main',
        connectionPrefix: '',
        idStrategy: IdStrategy::Uuid7,
        tablePrefix: 'cat',
    );

    $identity = SchemaPlanner::connectionIdentity('mariadb_main', [
        'driver' => 'mariadb',
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'app',
    ]);
    expect($identity)->toBe('mariadb://127.0.0.1:3306/app');

    $planner = new SchemaPlanner;
    $plan = $planner->compile([$component], [$space], ['mariadb_main' => $identity]);
    $planned = $plan->plan('default', 'acme');

    expect($planned)->toHaveCount(1)
        ->and($planned[0]->migration)->toBe('2026_11_01_000001_acme_default_catalog_create_items');

    $recorded = (object) ['created' => [], 'checks' => []];
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('mariadb');
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getSchemaGrammar')->andReturn(new MariaDbGrammar($connection));
    $writer = new readonly class($connection, $recorded) implements SchemaDdlWriter
    {
        public function __construct(
            private Connection $conn,
            private object $recorded,
        ) {}

        public function connection(): Connection
        {
            return $this->conn;
        }

        public function create(string $table, Closure $define): void
        {
            $this->recorded->created[] = $table;
            $define(new Blueprint($this->conn, $table));
        }

        public function alter(string $table, Closure $define): void {}

        public function drop(string $table): void {}

        public function createCheck(string $table, string $name, string $expression): void
        {
            $this->recorded->checks[] = [$table, $name, $expression];
        }

        public function dropCheck(string $table, string $name): void {}

        public function createRawObject(string $kind, string $name, string $table, string $up, string $down): void {}

        public function dropRawObject(string $kind, string $name, string $table, string $down): void {}

        public function backfill(Closure $work): void {}
    };

    $spaceSchema = $planner->spaceSchema($plan, 'default', 'catalog', $writer, '2026_11_01_000001_create_items');
    new PlannerStepFixture()->up($spaceSchema);

    expect($recorded->created)->toBe(['cat_items'])
        ->and($recorded->checks)->toHaveCount(1)
        ->and($recorded->checks[0][0])->toBe('cat_items');
});

it('isolates PackmanMigration container resolution via setContainer and useContainer', function (): void {
    $isolated = new Container;
    $ownership = Mockery::mock(SchemaOwnership::class);
    $ownership->shouldReceive('ownerOf')->with('orders')->andReturn('acme/orders');
    $ownership->shouldReceive('check')->andReturnNull();
    $connections = Mockery::mock(ConnectionResolverInterface::class);
    $conn = Mockery::mock(Connection::class);
    $conn->shouldReceive('getDriverName')->andReturn('sqlite');
    $conn->shouldReceive('getSchemaBuilder')->andReturn(Mockery::mock(Builder::class));
    $connections->shouldReceive('connection')->with('custom_conn')->andReturn($conn);
    $isolated->instance(TableNames::class, new TableNames(prefix: 'iso_', ownership: $ownership, connections: $connections, connection: 'custom_conn'));

    $migration = new class extends PackmanMigration
    {
        public function resolvedTable(string $logical): string
        {
            return $this->table($logical);
        }
    };

    $migration->setContainer($isolated);
    expect($migration->getConnection())->toBe('custom_conn')
        ->and($migration->resolvedTable('orders'))->toBe('iso_orders');

    $migration->setContainer(null);
    $previous = PackmanMigration::useContainer($isolated);

    try {
        expect($migration->resolvedTable('orders'))->toBe('iso_orders');
    } finally {
        PackmanMigration::useContainer($previous);
    }
});

it('validates SchemaOptions custom baseline_pattern and module_prerequisite_table', function (): void {
    $options = SchemaOptions::fromArray([
        'table_prefix' => 'erp_',
        'module_prerequisite_table' => 'erp_records',
        'baseline_pattern' => '/^2027_01_01_(\d{2})\d{4}_/',
    ]);

    expect($options->tablePrefix)->toBe('erp_')
        ->and($options->modulePrerequisiteTable)->toBe('erp_records')
        ->and($options->baselinePattern)->toBe('/^2027_01_01_(\d{2})\d{4}_/');

    expect(fn () => SchemaOptions::fromArray(['module_prerequisite_table' => 'BAD-TABLE']))
        ->toThrow(InvalidConfiguration::class);
    expect(fn () => SchemaOptions::fromArray(['baseline_pattern' => '[unclosed']))
        ->toThrow(InvalidConfiguration::class);
});

it('uses configurable baselinePattern in DefaultSchemaMigrator::status()', function (): void {
    $set = new SchemaSet(
        package: 'acme/erp',
        name: 'tenant',
        scope: SchemaScope::Tenant,
        path: '/schema/erp',
        version: 1,
        drivers: ['sqlite'],
    );
    $sets = Mockery::mock(SchemaSets::class);
    $sets->shouldReceive('forScope')->once()->andReturn([$set]);
    $sets->shouldReceive('all')->once()->andReturn([$set]);

    $repo = Mockery::mock(MigrationRepositoryInterface::class);
    $repo->shouldReceive('repositoryExists')->once()->andReturn(true);
    $repo->shouldReceive('getRan')->once()->andReturn([
        '2027_05_01_070001_baseline',
        '2027_05_02_070002_extra_out_of_band',
    ]);

    $migrator = Mockery::mock(Migrator::class);
    $migrator->shouldReceive('getMigrationFiles')->twice()->andReturn(['2027_05_01_070001_baseline' => '/schema/erp/2027_05_01_070001_baseline.php']);
    $migrator->shouldReceive('usingConnection')->once()->andReturnUsing(static function (string $name, Closure $cb): void {
        $cb();
    });
    $migrator->shouldReceive('getRepository')->once()->andReturn($repo);

    $db = Mockery::mock(DatabaseManager::class);
    $conn = Mockery::mock(Connection::class);
    $conn->shouldReceive('getDriverName')->andReturn('sqlite');
    $db->shouldReceive('getDefaultConnection')->andReturn('sqlite');
    $db->shouldReceive('connection')->with('sqlite')->andReturn($conn);

    $schemaMigrator = new DefaultSchemaMigrator(
        sets: $sets,
        migrator: $migrator,
        db: $db,
        baselinePattern: '/^2027_05_01_(\d{2})\d{4}_/',
    );

    $statuses = $schemaMigrator->status(SchemaScope::Tenant);
    expect($statuses)->toHaveCount(1)
        ->and($statuses[0]->unknown)->toBe(['2027_05_02_070002_extra_out_of_band']);
});

it('preserves host-bound TableNames, SchemaSets, and SchemaMigrator via singletonIf and identifies fallback module boundary', function (): void {
    $app = new Application(sys_get_temp_dir());
    $ownership = Mockery::mock(SchemaOwnership::class);
    $connections = Mockery::mock(ConnectionResolverInterface::class);
    $customTables = new TableNames(prefix: 'host_', ownership: $ownership, connections: $connections);
    $customSets = Mockery::mock(SchemaSets::class);
    $customMigrator = Mockery::mock(SchemaMigrator::class);

    $app->instance(TableNames::class, $customTables);
    $app->instance(SchemaSets::class, $customSets);
    $app->instance(SchemaMigrator::class, $customMigrator);

    new DatabaseRegistrar()->register($app);

    expect($app->make(TableNames::class))->toBe($customTables)
        ->and($app->make(SchemaSets::class))->toBe($customSets)
        ->and($app->make(SchemaMigrator::class))->toBe($customMigrator);

    SchemaExtensions::registerExtensionModuleBoundary($app);
    expect(SchemaExtensions::hasFallbackModuleBoundary($app))->toBeTrue();

    $hostBoundary = new class implements ModuleMigrationBoundary
    {
        public function run(Connection $connection, string $connectionName, array $owners, Closure $run): void
        {
            $run();
        }
    };
    $app->instance(ModuleMigrationBoundary::class, $hostBoundary);
    expect(SchemaExtensions::hasFallbackModuleBoundary($app))->toBeFalse();
});
