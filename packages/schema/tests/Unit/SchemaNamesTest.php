<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Packman\Schema\Data\Compiler\SchemaSpace;
use Packman\Schema\Enums\IdStrategy;
use Packman\Schema\Internal\Contracts\SchemaWriter;
use Packman\Schema\Internal\Data\SchemaObject;
use Packman\Schema\Internal\Services\SchemaNames;
use Packman\Schema\Internal\Services\SpaceSchemaFactory;

it('builds index names from table and suffix and keeps them within 63 bytes', function (): void {
    expect(SchemaNames::identifier('pmn_messages', 'channel_position_unique'))->toBe('pmn_messages_channel_position_unique');

    $long = SchemaNames::identifier('tenant_acme_corporation_forum_category_tag_rules', 'tag_group_id_fk');
    expect($long)->toBe('tenant_acme_corporation_forum_category_tag_rules_tag_g_bf628246')
        ->and(strlen($long))->toBe(63)
        ->and(SchemaNames::identifier('x_'.str_repeat('a', 61), 'idx'))->toBe('x_'.str_repeat('a', 52).'_79af84f9');
});

it('normalises space ids to migration slugs', function (string $id, string $slug): void {
    expect(SchemaNames::spaceSlug($id))->toBe($slug);
})->with([
    ['default', 'default'],
    ['crm-alias', 'crm_alias'],
    ['Sales Team', 'sales_team'],
    ['__eu__', 'eu'],
    ['ÄÖ', ''],
]);

it('derives the migration name from step timestamp, space slug, component and step name', function (): void {
    expect(SchemaNames::migration('crm_alias', 'core', '2026_10_01_000002_create_channels'))
        ->toBe('2026_10_01_000002_packman_crm_alias_core_create_channels')
        ->and(SchemaNames::migration('crm_alias', 'core', '2026_10_01_000002_create_channels', 'app'))
        ->toBe('2026_10_01_000002_app_crm_alias_core_create_channels');
});

it('rejects a step id that is not YYYY_MM_DD_HHMMSS_<snake_name>', function (): void {
    expect(fn () => SchemaNames::parseStepId('v1_create_channels'))
        ->toThrow(InvalidArgumentException::class, 'Schema step id [v1_create_channels] must be YYYY_MM_DD_HHMMSS_<snake_name>.');
});

it('validates column identifiers and grammar-quotes columns in SpaceSchema::checkIn()', function (): void {
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $connection->useDefaultSchemaGrammar();
    $recorded = [];
    $writer = new class($connection, $recorded) implements SchemaWriter
    {
        /** @param list<SchemaObject> $recorded */
        public function __construct(private Connection $connection, private array &$recorded) {}

        public function connection(): Connection
        {
            return $this->connection;
        }

        public function create(string $table, Closure $define): void
        {
            $blueprint = new Blueprint($this->connection, $table);
            $define($blueprint);
        }

        public function alter(string $table, Closure $define): void {}

        public function drop(string $table): void {}

        public function createObject(SchemaObject $object): void
        {
            $this->recorded[] = $object;
        }

        public function dropObject(SchemaObject $object): void {}

        public function backfill(Closure $work): void {}
    };

    $space = new SchemaSpace('default', true, 'sqlite', '', IdStrategy::Bigint, 'pmn_');
    $schema = SpaceSchemaFactory::make($space, 'core', ['items'], ['items'], $writer);

    $schema->create('items', function (Blueprint $table) use ($schema): void {
        $schema->checkIn($table, 'status', ['open', 'closed']);
    });

    expect($recorded)->toHaveCount(1)
        ->and($recorded[0]->expression)->toBe("\"status\" IN ('open', 'closed')");

    foreach (['status) OR 1=1 --', 'bad-col', '1numeric', 'a.b', ''] as $malicious) {
        expect(fn () => $schema->create('items', function (Blueprint $table) use ($schema, $malicious): void {
            $schema->checkIn($table, $malicious, ['open']);
        }))->toThrow(LogicException::class, 'CHECK column');
    }

    expect(fn () => $schema->create('items', function (Blueprint $table) use ($schema): void {
        $schema->checkIn($table, 'status', []);
    }))->toThrow(LogicException::class, 'must not be empty');
});
