<?php

declare(strict_types=1);

namespace Packman\Schema\Tests\Unit;

use Packman\Errors\Enums\CoreErrorCode;
use Packman\Schema\Exceptions\InvalidSchemaException;
use Packman\Schema\ParitoneSqlMigrationSource;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParitoneSqlMigrationSourceTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            array_map('unlink', glob($dir.'/pg19/*') ?: []);
            @rmdir($dir.'/pg19') && @unlink($dir.'/manifest.json') && @rmdir($dir);
        }

        $this->tempDirs = [];
        parent::tearDown();
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidManifestCases')]
    public function test_rejects_invalid_paritone_manifest_contracts(array $override, string $expectedFragment, ?string $sqlOverride = null): void
    {
        $sql = $sqlOverride ?? "CREATE TABLE __SCHEMA__.pmn_sample (id TEXT PRIMARY KEY);\n";
        $manifest = array_filter(
            array_replace(
                $this->baseManifest('public', [['version' => 1, 'file' => '001_init.sql', 'sha256' => hash('sha256', $sql)]]),
                $override,
            ),
            static fn (mixed $v): bool => $v !== '__UNSET__',
        );

        $this->assertRejected(
            fn () => ParitoneSqlMigrationSource::fromManifest($this->writeFixture($manifest, ['001_init.sql' => $sql])),
            $expectedFragment,
        );
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string, 2?: string}> */
    public static function invalidManifestCases(): iterable
    {
        yield 'wrong format' => [['format' => 'paritone-migrations.v2'], 'format must be "paritone-migrations.v1"'];
        yield 'missing required key' => [['owned_prefixes' => '__UNSET__'], 'missing required keys: owned_prefixes'];
        yield 'unknown top-level key' => [['extra_field' => true], 'contains unknown keys: extra_field'];
        yield 'sqlite3mc rejected in php' => [['dialect' => 'sqlite3mc'], 'dialect must be "pg19"'];
        yield 'reserved pg_ prefix' => [['owned_prefixes' => ['pg_items_']], 'invalid or reserved owned_prefix'];
        yield 'reserved ax_ prefix' => [['owned_prefixes' => ['ax_items_']], 'invalid or reserved owned_prefix'];
        yield 'overlapping prefixes' => [['owned_prefixes' => ['pmn_', 'pmn_ext_']], 'owned_prefixes collide'];
        yield 'invalid owner_runtime' => [['owner_runtime' => 'python'], 'owner_runtime must be one of'];
        yield 'non-monotonic versions' => [
            [
                'migrations' => [
                    ['version' => 2, 'file' => '001_init.sql', 'sha256' => '1cf0afd391cbba096ec30f27ee9590af7a0ce14076ad900a7fcef33a0bdc0cf0'],
                    ['version' => 1, 'file' => '002_next.sql', 'sha256' => str_repeat('b', 64)],
                ],
            ],
            'strictly increasing positive integers',
        ];
        yield 'path traversal filename' => [['migrations' => [['version' => 1, 'file' => '../evil.sql', 'sha256' => str_repeat('a', 64)]]], 'migrations[].file is invalid'];
        yield 'baseline and concurrently mutually exclusive' => [
            ['migrations' => [['version' => 1, 'file' => '001_init.sql', 'sha256' => str_repeat('a', 64), 'baseline' => str_repeat('b', 64), 'concurrently' => true]]],
            'cannot declare both baseline and concurrently',
        ];
        yield 'concurrently with non-index SQL' => [
            ['migrations' => [['version' => 1, 'file' => '001_init.sql', 'sha256' => hash('sha256', "CREATE TABLE __SCHEMA__.pmn_x (id INT);\n"), 'concurrently' => true]]],
            'single CREATE INDEX CONCURRENTLY statement',
            "CREATE TABLE __SCHEMA__.pmn_x (id INT);\n",
        ];
        yield 'empty sql file' => [[], 'SQL migration file is empty: 001_init.sql', "   \n"];
        yield 'reserved pg_catalog schema_namespace' => [['schema_namespace' => 'pg_catalog'], 'reserved PostgreSQL system schema'];
        yield 'reserved pg_temp schema_namespace' => [['schema_namespace' => 'pg_temp_1'], 'reserved PostgreSQL system schema'];
        yield 'reserved information_schema schema_namespace' => [['schema_namespace' => 'information_schema'], 'reserved PostgreSQL system schema'];
    }

    public function test_rejects_modified_sql_file_by_sha256_mismatch_on_load(): void
    {
        $expectedHash = 'f1ac9d3c94082b03c3c7fb5717d443031da8ccf0f433a63123c8cc9bf0c6012e';
        $dir = $this->writeFixture(
            $this->baseManifest('public', [['version' => 1, 'file' => '001_ledger.sql', 'sha256' => $expectedHash]]),
            ['001_ledger.sql' => "CREATE TABLE __SCHEMA__.pmn_ledger (id TEXT PRIMARY KEY);\n-- tampered\n"],
        );

        $this->assertRejected(
            static fn () => ParitoneSqlMigrationSource::fromManifest($dir.'/manifest.json'),
            "sha256 mismatch for 001_ledger.sql: expected {$expectedHash}",
        );
    }

    public function test_rejects_non_postgresql_connections_before_applying(): void
    {
        $sql = "CREATE TABLE __SCHEMA__.pmn_items (id TEXT PRIMARY KEY);\n";
        $dir = $this->writeFixture(
            $this->baseManifest('public', [['version' => 1, 'file' => '001_items.sql', 'sha256' => hash('sha256', $sql)]]),
            ['001_items.sql' => $sql],
        );
        $source = ParitoneSqlMigrationSource::fromManifest($dir);

        $this->assertRejected(
            static fn () => $source->apply(new PDO('sqlite::memory:')),
            'PostgreSQL 19+',
        );
    }

    public function test_rejects_symlinked_sql_migration_files(): void
    {
        $outside = sys_get_temp_dir().'/packman_outside_'.bin2hex(random_bytes(6)).'.sql';
        $sql = "CREATE TABLE __SCHEMA__.pmn_escape (id TEXT PRIMARY KEY);\n";
        file_put_contents($outside, $sql);

        try {
            $dir = $this->writeFixture(
                $this->baseManifest('public', [['version' => 1, 'file' => '001_escape.sql', 'sha256' => hash('sha256', $sql)]]),
                [],
            );
            symlink($outside, $dir.'/pg19/001_escape.sql');

            $this->assertRejected(
                static fn () => ParitoneSqlMigrationSource::fromManifest($dir.'/manifest.json'),
                'must not be a symlink',
            );
        } finally {
            @unlink($outside);
        }
    }

    /** @param callable(): mixed $callback */
    private function assertRejected(callable $callback, string $expectedFragment): void
    {
        try {
            $callback();
            self::fail("Expected InvalidSchemaException containing [{$expectedFragment}].");
        } catch (InvalidSchemaException $e) {
            self::assertSame(CoreErrorCode::SchemaInvalidSet->value, $e->errorDescriptor()->code);
            self::assertStringContainsString($expectedFragment, $e->getMessage());
        }
    }

    /** @param list<array<string, mixed>> $migrations @return array<string, mixed> */
    private function baseManifest(string $namespace, array $migrations): array
    {
        return [
            'format' => 'paritone-migrations.v1',
            'package_name' => 'axiomasoft/packman-pilot',
            'schema_namespace' => $namespace,
            'dialect' => 'pg19',
            'owned_prefixes' => ['pmn_'],
            'owner_runtime' => 'php',
            'min_reader_version' => '0.1.0',
            'min_writer_version' => '0.1.0',
            'migrations' => $migrations,
        ];
    }

    /** @param array<string, mixed> $manifest @param array<string, string> $sqlFiles */
    private function writeFixture(array $manifest, array $sqlFiles): string
    {
        $dir = sys_get_temp_dir().'/packman_paritone_'.bin2hex(random_bytes(6));
        mkdir($dir.'/pg19', 0777, true);
        file_put_contents($dir.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));

        foreach ($sqlFiles as $name => $content) {
            file_put_contents($dir.'/pg19/'.$name, $content);
        }

        return $this->tempDirs[] = $dir;
    }
}
