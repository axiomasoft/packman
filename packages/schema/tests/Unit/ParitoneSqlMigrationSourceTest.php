<?php

declare(strict_types=1);

namespace Packman\Schema\Tests\Unit;

use Illuminate\Database\PostgresConnection;
use Packman\Errors\Enums\CoreErrorCode;
use Packman\Schema\Exceptions\InvalidSchemaException;
use Packman\Schema\ParitoneSqlMigrationSource;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ParitoneSqlMigrationSourceTest extends TestCase
{
    private static ?string $containerId = null;

    private static ?PDO $pg19 = null;

    /** @var list<string> */
    private array $tempDirs = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $env = getenv('PG_IMAGE');
        exec(sprintf('docker run --detach --rm --publish 127.0.0.1::5432 -e POSTGRES_DB=packman_paritone_test -e POSTGRES_USER=packman -e POSTGRES_PASSWORD=packman_test %s 2>&1', escapeshellarg(is_string($env) && $env !== '' ? $env : 'postgres:19-alpine')), $out, $code);

        if ($code !== 0 || ($out[0] ?? '') === '') {
            throw new RuntimeException('Failed to start PG19 container: '.implode("\n", $out));
        }
        $cid = self::$containerId = trim($out[0]);
        register_shutdown_function(static fn (): mixed => exec('docker rm -f '.escapeshellarg($cid).' >/dev/null 2>&1'));
        exec('docker port '.escapeshellarg($cid).' 5432/tcp 2>&1', $portOut, $portCode);

        if ($portCode !== 0 || preg_match('/:(\d+)\z/', trim($portOut[0] ?? ''), $m) !== 1) {
            throw new RuntimeException('Failed to resolve PG19 host port: '.implode("\n", $portOut));
        }
        for ($i = 0; $i < 150; $i++) {
            try {
                self::$pg19 = new PDO("pgsql:host=127.0.0.1;port={$m[1]};dbname=packman_paritone_test", 'packman', 'packman_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

                return;
            } catch (PDOException) {
                usleep(200_000);
            }
        }

        throw new RuntimeException('Timed out waiting for PG19 container readiness.');
    }

    public static function tearDownAfterClass(): void
    {
        self::$pg19 = null;

        if (self::$containerId !== null) {
            exec('docker rm -f '.escapeshellarg(self::$containerId).' >/dev/null 2>&1');
            self::$containerId = null;
        }

        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            foreach (glob($dir.'/pg19/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($dir.'/pg19');
            @unlink($dir.'/manifest.json');
            @rmdir($dir);
        }
        $this->tempDirs = [];
        parent::tearDown();
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidManifestCases')]
    public function test_rejects_invalid_paritone_manifest_contracts(array $override, string $expectedFragment, ?string $sqlOverride = null): void
    {
        $sql = $sqlOverride ?? "CREATE TABLE __SCHEMA__.pmn_sample (id TEXT PRIMARY KEY);\n";
        $manifest = array_replace($this->baseManifest('public', [
            ['version' => 1, 'file' => '001_init.sql', 'sha256' => hash('sha256', $sql)],
        ]), $override);

        foreach ($manifest as $k => $v) {
            if ($v === '__UNSET__') {
                unset($manifest[$k]);
            }
        }

        $dir = $this->writeFixture($manifest, ['001_init.sql' => $sql]);
        $this->assertRejected(static fn () => ParitoneSqlMigrationSource::fromManifest($dir), $expectedFragment);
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
        yield 'non-monotonic versions' => [['migrations' => [
            ['version' => 2, 'file' => '001_init.sql', 'sha256' => '1cf0afd391cbba096ec30f27ee9590af7a0ce14076ad900a7fcef33a0bdc0cf0'],
            ['version' => 1, 'file' => '002_next.sql', 'sha256' => str_repeat('b', 64)],
        ]], 'strictly increasing positive integers'];
        yield 'path traversal filename' => [['migrations' => [['version' => 1, 'file' => '../evil.sql', 'sha256' => str_repeat('a', 64)]]], 'migrations[].file is invalid'];
        yield 'baseline and concurrently mutually exclusive' => [['migrations' => [['version' => 1, 'file' => '001_init.sql', 'sha256' => str_repeat('a', 64), 'baseline' => str_repeat('b', 64), 'concurrently' => true]]], 'cannot declare both baseline and concurrently'];
        yield 'concurrently with non-index SQL' => [['migrations' => [['version' => 1, 'file' => '001_init.sql', 'sha256' => hash('sha256', "CREATE TABLE __SCHEMA__.pmn_x (id INT);\n"), 'concurrently' => true]]], 'single CREATE INDEX CONCURRENTLY statement', "CREATE TABLE __SCHEMA__.pmn_x (id INT);\n"];
        yield 'empty sql file' => [[], 'SQL migration file is empty: 001_init.sql', "   \n"];
    }

    public function test_rejects_modified_sql_file_by_sha256_mismatch_on_load(): void
    {
        $originalSql = "CREATE TABLE __SCHEMA__.pmn_ledger (id TEXT PRIMARY KEY);\n";
        $expectedHash = 'f1ac9d3c94082b03c3c7fb5717d443031da8ccf0f433a63123c8cc9bf0c6012e';
        $dir = $this->writeFixture(
            $this->baseManifest('public', [['version' => 1, 'file' => '001_ledger.sql', 'sha256' => $expectedHash]]),
            ['001_ledger.sql' => $originalSql."-- tampered\n"],
        );
        $this->assertRejected(static fn () => ParitoneSqlMigrationSource::fromManifest($dir.'/manifest.json'), "sha256 mismatch for 001_ledger.sql: expected {$expectedHash}");
    }

    public function test_applies_verified_manifest_on_pg19_and_rejects_tampered_sql_before_execution(): void
    {
        $pdo = self::$pg19;
        self::assertInstanceOf(PDO::class, $pdo);
        self::assertGreaterThanOrEqual(190000, (int) $pdo->query("SELECT current_setting('server_version_num')::int")->fetchColumn());

        $pdo->exec('DROP SCHEMA IF EXISTS paritone_pilot CASCADE; CREATE SCHEMA paritone_pilot;');
        $sql1 = "CREATE TABLE __SCHEMA__.pmn_items (id TEXT PRIMARY KEY, code TEXT NOT NULL);\n";
        $sql2 = "CREATE UNIQUE INDEX CONCURRENTLY pmn_items_code_idx ON __SCHEMA__.pmn_items (code);\n";
        $dir = $this->writeFixture(
            $this->baseManifest('paritone_pilot', [
                ['version' => 1, 'file' => '001_items.sql', 'sha256' => hash('sha256', $sql1)],
                ['version' => 2, 'file' => '002_items_idx.sql', 'sha256' => hash('sha256', $sql2), 'concurrently' => true],
            ]),
            ['001_items.sql' => $sql1, '002_items_idx.sql' => $sql2],
        );

        $source = ParitoneSqlMigrationSource::fromManifest($dir);
        $connection = new PostgresConnection($pdo, 'packman_paritone_test');
        self::assertSame([1, 2], $source->apply($connection));
        self::assertSame([], $source->apply($connection));

        $rows = $pdo->query("SELECT version, sha256, rendered_sha256, owner_runtime, adoption_source FROM ax_schema_migrations WHERE schema_namespace = 'paritone_pilot' AND package_name = 'axiomasoft/packman-pilot' ORDER BY version")->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $rows);
        self::assertSame('1', $rows[0]['version']);
        self::assertSame('executed', $rows[0]['adoption_source']);
        self::assertSame('php', $rows[0]['owner_runtime']);
        self::assertSame(hash('sha256', str_replace('__SCHEMA__', 'paritone_pilot', $sql1)), $rows[0]['rendered_sha256']);
        self::assertSame('2', $rows[1]['version']);

        // Post-load tampering on step 2 must abort before executing step 1 on PG19.
        $pdo->exec('DROP SCHEMA IF EXISTS paritone_tamper CASCADE; CREATE SCHEMA paritone_tamper;');
        $tamperDir = $this->writeFixture(
            $this->baseManifest('paritone_tamper', [
                ['version' => 1, 'file' => '001_items.sql', 'sha256' => hash('sha256', $sql1)],
                ['version' => 2, 'file' => '002_items_idx.sql', 'sha256' => hash('sha256', $sql2), 'concurrently' => true],
            ]),
            ['001_items.sql' => $sql1, '002_items_idx.sql' => $sql2],
        );
        $tamperSource = ParitoneSqlMigrationSource::fromManifest($tamperDir);
        file_put_contents($tamperDir.'/pg19/002_items_idx.sql', $sql2."-- tampered\n");

        $this->assertRejected(static fn () => $tamperSource->apply($pdo), 'sha256 mismatch for 002_items_idx.sql');
        self::assertNull($pdo->query("SELECT to_regclass('paritone_tamper.pmn_items')")->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT count(*) FROM ax_schema_migrations WHERE schema_namespace = 'paritone_tamper'")->fetchColumn());

        // Post-apply drift must trigger RECONCILIATION_REQUIRED on PG19, and non-PG19 must fail closed.
        $driftedSql = "CREATE TABLE __SCHEMA__.pmn_items (id TEXT PRIMARY KEY, code TEXT NOT NULL, extra INT);\n";
        $driftDir = $this->writeFixture(
            $this->baseManifest('paritone_pilot', [['version' => 1, 'file' => '001_items.sql', 'sha256' => hash('sha256', $driftedSql)]]),
            ['001_items.sql' => $driftedSql],
        );
        $this->assertRejected(static fn () => ParitoneSqlMigrationSource::fromManifest($driftDir)->apply($pdo), 'RECONCILIATION_REQUIRED');
        $this->assertRejected(static fn () => $source->apply(new PDO('sqlite::memory:')), 'PostgreSQL 19+');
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

    /**
     * @param  list<array<string, mixed>>  $migrations
     * @return array<string, mixed>
     */
    private function baseManifest(string $namespace, array $migrations): array
    {
        return [
            'format' => 'paritone-migrations.v1', 'package_name' => 'axiomasoft/packman-pilot',
            'schema_namespace' => $namespace, 'dialect' => 'pg19', 'owned_prefixes' => ['pmn_'],
            'owner_runtime' => 'php', 'min_reader_version' => '0.1.0', 'min_writer_version' => '0.1.0', 'migrations' => $migrations,
        ];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, string>  $sqlFiles
     */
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
