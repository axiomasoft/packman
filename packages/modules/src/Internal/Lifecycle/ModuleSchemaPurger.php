<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use LogicException;
use Packman\Attributes\Internal;
use stdClass;

/**
 * Tears down schema objects owned by a module in reverse claim creation order
 * while verifying PostgreSQL partition descendants do not cross ownership boundaries.
 */
#[Internal]
final readonly class ModuleSchemaPurger
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ?string $connection,
        private string $recordsTable,
    ) {}

    /** @return list<string> */
    public function purgeOwnedObjects(string $module): array
    {
        // Tear every owned object down in REVERSE creation order (`seq`,
        // not the clock), across ALL claim types, so FK children drop
        // before parents and no schema object (table/column/index) is orphaned.
        $claims = $this->db()->table($this->recordsTable)
            ->where('module_name', $module)
            ->orderByDesc('seq')
            ->get(['record_type', 'reference']);

        /** @var array<string, true> $ownedTables */
        $ownedTables = [];

        foreach ($claims as $claim) {
            assert(is_string($claim->reference));

            if ($claim->record_type === 'table') {
                $ownedTables[$claim->reference] = true;
            }
        }

        /** @var list<string> $droppedTables */
        $droppedTables = [];

        foreach ($claims as $claim) {
            assert(is_string($claim->reference));
            match ($claim->record_type) {
                'table' => $this->dropOwnedTable(module: $module, table: $claim->reference, ownedTables: $ownedTables, droppedTables: $droppedTables),
                'column' => $this->dropOwnedColumn(module: $module, reference: $claim->reference),
                'index' => $this->dropOwnedIndex(module: $module, index: $claim->reference),
                // role/permission/menu/setting/seed/blueprint/feature_flag/other
                // are logical claims with no core-owned schema sink: their teardown is
                // the PurgeHook + ownership-row delete. They carry no information_schema
                // footprint, so the "0 orphans" AC still holds.
                default => null,
            };
        }

        return $droppedTables;
    }

    /**
     * @param  array<string, true>  $ownedTables
     * @param  list<string>  $droppedTables
     */
    private function dropOwnedTable(string $module, string $table, array $ownedTables, array &$droppedTables): void
    {
        OwnedSchemaGuard::assertValidClaim('table', $table);

        if ($this->isClaimedByAnotherModule($module, 'table', $table)) {
            throw new LogicException(sprintf(
                'Cannot purge module [%s]: table [%s] is also claimed by another module.',
                $module,
                $table,
            ));
        }

        if ($this->db()->getDriverName() === 'pgsql') {
            $relation = $this->db()->selectOne(
                'select current_schema() as schema_name, c.relkind::text as kind from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.relname = ? and n.nspname = current_schema()',
                [$table],
            );

            if ($relation instanceof stdClass && $relation->kind === 'p') {
                assert(is_string($relation->schema_name));
                $this->db()->statement(sprintf(
                    'LOCK TABLE %s.%s IN ACCESS EXCLUSIVE MODE',
                    $this->quoteIdentifier($relation->schema_name),
                    $this->quoteIdentifier($table),
                ));

                foreach ($this->partitionDescendants($table, 'p') as $descendant) {
                    if (
                        $descendant['schema_name'] !== $descendant['current_schema']
                        || ! isset($ownedTables[$descendant['name']])
                        || $this->isClaimedByAnotherModule($module, 'table', $descendant['name'])
                    ) {
                        throw new LogicException(sprintf(
                            'Cannot purge module [%s]: partitioned table [%s] has unowned partition [%s.%s].',
                            $module,
                            $table,
                            $descendant['schema_name'],
                            $descendant['name'],
                        ));
                    }
                }
            }

            $schema = $this->currentSchema();
            $this->db()->statement(sprintf(
                'DROP TABLE IF EXISTS %s.%s',
                $this->quoteIdentifier($schema),
                $this->quoteIdentifier($table),
            ));
            $droppedTables[] = $table;

            return;
        }

        $this->db()->getSchemaBuilder()->dropIfExists($table);
        $droppedTables[] = $table;
    }

    private function dropOwnedColumn(string $module, string $reference): void
    {
        OwnedSchemaGuard::assertValidClaim('column', $reference);

        if ($this->isClaimedByAnotherModule($module, 'column', $reference)) {
            throw new LogicException(sprintf(
                'Cannot purge module [%s]: column [%s] is also claimed by another module.',
                $module,
                $reference,
            ));
        }

        [$table, $column] = explode('.', $reference, 2);

        if ($this->db()->getDriverName() === 'pgsql') {
            $schema = $this->currentSchema();
            $this->db()->statement(sprintf(
                'ALTER TABLE %s.%s DROP COLUMN IF EXISTS %s',
                $this->quoteIdentifier($schema),
                $this->quoteIdentifier($table),
                $this->quoteIdentifier($column),
            ));

            return;
        }

        if ($this->db()->getSchemaBuilder()->hasColumn($table, $column)) {
            $this->db()->statement(sprintf(
                'ALTER TABLE %s DROP COLUMN %s',
                $this->quoteIdentifier($table),
                $this->quoteIdentifier($column),
            ));
        }
    }

    private function dropOwnedIndex(string $module, string $index): void
    {
        OwnedSchemaGuard::assertValidClaim('index', $index);

        if ($this->isClaimedByAnotherModule($module, 'index', $index)) {
            throw new LogicException(sprintf(
                'Cannot purge module [%s]: index [%s] is also claimed by another module.',
                $module,
                $index,
            ));
        }

        if ($this->db()->getDriverName() === 'pgsql') {
            $relation = $this->db()->selectOne(
                'select i.relkind::text as kind, tn.nspname as table_schema, t.relname as table_name
                from pg_class i
                join pg_index ix on ix.indexrelid = i.oid
                join pg_class t on t.oid = ix.indrelid
                join pg_namespace tn on tn.oid = t.relnamespace
                join pg_namespace n on n.oid = i.relnamespace
                where i.relname = ?
                  and n.nspname = current_schema()',
                [$index],
            );

            if ($relation instanceof stdClass) {
                assert(is_string($relation->table_schema) && is_string($relation->table_name));

                if (OwnedSchemaGuard::isSystemTable($relation->table_name)) {
                    throw new LogicException(sprintf(
                        'Cannot purge module [%s]: index [%s] belongs to reserved system table [%s].',
                        $module,
                        $index,
                        $relation->table_name,
                    ));
                }

                if ($relation->kind === 'I') {
                    $this->db()->statement(sprintf(
                        'LOCK TABLE %s.%s IN ACCESS EXCLUSIVE MODE',
                        $this->quoteIdentifier($relation->table_schema),
                        $this->quoteIdentifier($relation->table_name),
                    ));

                    foreach ($this->partitionDescendants($index, 'I') as $descendant) {
                        if (
                            $descendant['schema_name'] !== $descendant['current_schema']
                            || $this->isClaimedByAnotherModule($module, 'index', $descendant['name'])
                        ) {
                            throw new LogicException(sprintf(
                                'Cannot purge module [%s]: partitioned index [%s] has unowned partition index [%s.%s].',
                                $module,
                                $index,
                                $descendant['schema_name'],
                                $descendant['name'],
                            ));
                        }
                    }
                }
            }

            $schema = $this->currentSchema();
            $this->db()->statement(sprintf(
                'DROP INDEX IF EXISTS %s.%s',
                $this->quoteIdentifier($schema),
                $this->quoteIdentifier($index),
            ));

            return;
        }

        $this->db()->statement(sprintf('DROP INDEX IF EXISTS %s', $this->quoteIdentifier($index)));
    }

    private function currentSchema(): string
    {
        $row = $this->db()->selectOne('select current_schema() as schema_name');

        if (! $row instanceof stdClass || ! is_string($row->schema_name) || $row->schema_name === '') {
            throw new LogicException('Unable to resolve PostgreSQL current_schema() for module purge.');
        }

        OwnedSchemaGuard::assertIdentifier($row->schema_name, 'schema');

        return $row->schema_name;
    }

    /**
     * @param  'p'|'I'  $relkind
     * @return list<array{schema_name: string, name: string, current_schema: string}>
     */
    private function partitionDescendants(string $name, string $relkind): array
    {
        $rows = $this->db()->select(
            'with recursive descendants as (
                select i.inhrelid as oid
                from pg_inherits i
                join pg_class p on p.oid = i.inhparent
                join pg_namespace pn on pn.oid = p.relnamespace
                join pg_class c on c.oid = i.inhrelid
                where p.relname = ?
                  and p.relkind::text = ?
                  and pn.nspname = current_schema()
                  and c.relispartition
                union
                select i.inhrelid as oid
                from pg_inherits i
                join descendants d on d.oid = i.inhparent
                join pg_class c on c.oid = i.inhrelid
                where c.relispartition
            )
            select cn.nspname as schema_name, c.relname as name, current_schema() as current_schema
            from descendants d
            join pg_class c on c.oid = d.oid
            join pg_namespace cn on cn.oid = c.relnamespace',
            [$name, $relkind],
        );

        $descendants = [];

        foreach ($rows as $row) {
            assert($row instanceof stdClass && is_string($row->schema_name) && is_string($row->name) && is_string($row->current_schema));
            $descendants[] = [
                'schema_name' => $row->schema_name,
                'name' => $row->name,
                'current_schema' => $row->current_schema,
            ];
        }

        return $descendants;
    }

    private function isClaimedByAnotherModule(string $module, string $recordType, string $reference): bool
    {
        return $this->db()->table($this->recordsTable)
            ->where('record_type', $recordType)
            ->where('reference', $reference)
            ->where('module_name', '!=', $module)
            ->exists();
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function db(): Connection
    {
        /** @var Connection */
        $connection = $this->connections->connection($this->connection);

        return $connection;
    }
}
