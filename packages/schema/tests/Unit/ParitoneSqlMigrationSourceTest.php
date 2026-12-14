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
        $run = self::runProcess(['docker', 'run', '--detach', '--rm', '--publish', '127.0.0.1::5432', '-e', 'POSTGRES_DB=packman_paritone_test', '-e', 'POSTGRES_USER=packman', '-e', 'POSTGRES_PASSWORD=packman_test', is_string($env) && $env !== '' ? $env : 'postgres:19-alpine']);
        $cid = $run['code'] === 0 ? self::extractContainerId($run['stdout']) : null;

        if ($cid === null) {
            throw new RuntimeException("Failed to start PG19 container (exit {$run['code']}): stdout={$run['stdout']} stderr={$run['stderr']}");
        }
        self::$containerId = $cid;
        register_shutdown_function(static fn (): array => self::runProcess(['docker', 'rm', '-f', $cid]));
        $port = self::runProcess(['docker', 'port', $cid, '5432/tcp']);

        if ($port['code'] !== 0 || preg_match('/:(\d+)\b/', $port['stdout'], $m) !== 1) {
            throw new RuntimeException("Failed to resolve PG19 host port: stdout={$port['stdout']} stderr={$port['stderr']}");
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
            self::runProcess(['docker', 'rm', '-f', self::$containerId]);
            self::$containerId = null;
        }
        parent::tearDownAfterClass();
    }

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
        $manifest = array_filter(array_replace($this->baseManifest('public', [['version' => 1, 'file' => '001_init.sql', 'sha256' => hash('sha256', $sql)]]), $override), static fn (mixed $v): bool => $v !== '__UNSET__');
        $this->assertRejected(fn () => ParitoneSqlMigrationSource::fromManifest($this->writeFixture($manifest, ['001_init.sql' => $sql])), $expectedFragment);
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
        yield 'non-monotonic versions' => [['migrations' => [['version' => 2, 'file' => '001_init.sql', 'sha256' => '1cf0afd391cbba096ec30f27ee9590af7a0ce14076ad900a7fcef33a0bdc0cf0'], ['version' => 1, 'file' => '002_next.sql', 'sha256' => str_repeat('b', 64)]]], 'strictly increasing positive integers'];
        yield 'path traversal filename' => [['migrations' => [['version' => 1, 'file' => '../evil.sql', 'sha256' => str_repeat('a', 64)]]], 'migrations[].file is invalid'];
        yield 'baseline and concurrently mutually exclusive' => [['migrations' => [['version' => 1, 'file' => '001_init.sql', 'sha256' => str_repeat('a', 64), 'baseline' => str_repeat('b', 64), 'concurrently' => true]]], 'cannot declare both baseline and concurrently'];
        yield 'concurrently with non-index SQL' => [['migrations' => [['version' => 1, 'file' => '001_init.sql', 'sha256' => hash('sha256', "CREATE TABLE __SCHEMA__.pmn_x (id INT);\n"), 'concurrently' => true]]], 'single CREATE INDEX CONCURRENTLY statement', "CREATE TABLE __SCHEMA__.pmn_x (id INT);\n"];
        yield 'empty sql file' => [[], 'SQL migration file is empty: 001_init.sql', "   \n"];
    }

    public function test_rejects_modified_sql_file_by_sha256_mismatch_on_load(): void
    {
        $expectedHash = 'f1ac9d3c94082b03c3c7fb5717d443031da8ccf0f433a63123c8cc9bf0c6012e';
        $dir = $this->writeFixture($this->baseManifest('public', [['version' => 1, 'file' => '001_ledger.sql', 'sha256' => $expectedHash]]), ['001_ledger.sql' => "CREATE TABLE __SCHEMA__.pmn_ledger (id TEXT PRIMARY KEY);\n-- tampered\n"]);
        $this->assertRejected(static fn () => ParitoneSqlMigrationSource::fromManifest($dir.'/manifest.json'), "sha256 mismatch for 001_ledger.sql: expected {$expectedHash}");
    }

    public function test_applies_verified_manifest_on_pg19_and_rejects_tampered_sql_before_execution(): void
    {
        $pdo = self::$pg19;
        self::assertInstanceOf(PDO::class, $pdo);
        self::assertGreaterThanOrEqual(190000, (int) $pdo->query("SELECT current_setting('server_version_num')::int")->fetchColumn());
        $pdo->exec('DROP SCHEMA IF EXISTS paritone_pilot, paritone_tamper CASCADE; CREATE SCHEMA paritone_pilot; CREATE SCHEMA paritone_tamper;');
        $sql1 = "CREATE TABLE __SCHEMA__.pmn_items (id TEXT PRIMARY KEY, code TEXT NOT NULL);\n";
        $sql2 = "CREATE UNIQUE INDEX CONCURRENTLY pmn_items_code_idx ON __SCHEMA__.pmn_items (code);\n";

        $source = ParitoneSqlMigrationSource::fromManifest($this->writeStepsFixture('paritone_pilot', ['001_items.sql' => $sql1, '002_items_idx.sql' => $sql2], ['002_items_idx.sql']));
        $connection = new PostgresConnection($pdo, 'packman_paritone_test');
        self::assertSame([1, 2], $source->apply($connection));
        self::assertSame([], $source->apply($connection));
        $rows = $pdo->query("SELECT version, rendered_sha256, owner_runtime, adoption_source FROM ax_schema_migrations WHERE schema_namespace = 'paritone_pilot' AND package_name = 'axiomasoft/packman-pilot' ORDER BY version")->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([['version' => '1', 'rendered_sha256' => '6e64d6e4de9dca2cc4b7c4ab229006759bd62bf8d609d554e7c55e528f5e6a37', 'owner_runtime' => 'php', 'adoption_source' => 'executed'], ['version' => '2', 'rendered_sha256' => '67e498c032e394b1dff1a44c6e32eefb4331880b9e7e1252b1114c8ee1037cb9', 'owner_runtime' => 'php', 'adoption_source' => 'executed']], $rows);

        $tamperDir = $this->writeStepsFixture('paritone_tamper', ['001_items.sql' => $sql1, '002_items_idx.sql' => $sql2], ['002_items_idx.sql']);
        $tamperSource = ParitoneSqlMigrationSource::fromManifest($tamperDir);
        file_put_contents($tamperDir.'/pg19/002_items_idx.sql', $sql2."-- tampered\n");
        $this->assertRejected(static fn () => $tamperSource->apply($pdo), 'sha256 mismatch for 002_items_idx.sql');
        self::assertNull($pdo->query("SELECT to_regclass('paritone_tamper.pmn_items')")->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT count(*) FROM ax_schema_migrations WHERE schema_namespace = 'paritone_tamper'")->fetchColumn());

        $driftDir = $this->writeStepsFixture('paritone_pilot', ['001_items.sql' => "CREATE TABLE __SCHEMA__.pmn_items (id TEXT PRIMARY KEY, code TEXT NOT NULL, extra INT);\n"]);
        $this->assertRejected(static fn () => ParitoneSqlMigrationSource::fromManifest($driftDir)->apply($pdo), 'RECONCILIATION_REQUIRED');
        $this->assertRejected(static fn () => $source->apply(new PDO('sqlite::memory:')), 'PostgreSQL 19+');
    }

    public function test_preserves_non_default_search_path_across_success_and_failed_concurrent_migrations_on_pg19(): void
    {
        $pdo = self::$pg19;
        self::assertInstanceOf(PDO::class, $pdo);
        $pdo->exec('DROP SCHEMA IF EXISTS tenant_meta, paritone_sp, paritone_fail CASCADE; CREATE SCHEMA tenant_meta; CREATE SCHEMA paritone_sp; CREATE SCHEMA paritone_fail;');

        try {
            $pdo->exec('SET search_path TO tenant_meta, public');
            $source = ParitoneSqlMigrationSource::fromManifest($this->writeStepsFixture('paritone_sp', ['001_entries.sql' => "CREATE TABLE __SCHEMA__.pmn_entries (id TEXT PRIMARY KEY, code TEXT NOT NULL);\nSET search_path TO pg_catalog;\n", '002_entries_idx.sql' => "CREATE UNIQUE INDEX CONCURRENTLY pmn_entries_code_idx ON __SCHEMA__.pmn_entries (code);\n"], ['002_entries_idx.sql']));
            self::assertSame([1, 2], $source->apply($pdo));
            self::assertSame('tenant_meta, public', $pdo->query("SELECT current_setting('search_path')")->fetchColumn());
            self::assertSame(['1', '2'], $pdo->query("SELECT version FROM tenant_meta.ax_schema_migrations WHERE schema_namespace = 'paritone_sp' ORDER BY version")->fetchAll(PDO::FETCH_COLUMN));
            self::assertSame(0, $pdo->query("SELECT to_regclass('public.ax_schema_migrations')")->fetchColumn() === null ? 0 : (int) $pdo->query("SELECT count(*) FROM public.ax_schema_migrations WHERE schema_namespace = 'paritone_sp'")->fetchColumn());
            self::assertSame([], $source->apply($pdo));
            self::assertSame('tenant_meta, public', $pdo->query("SELECT current_setting('search_path')")->fetchColumn());

            $failDir = $this->writeStepsFixture('paritone_fail', ['001_dups.sql' => "CREATE TABLE __SCHEMA__.pmn_dups (code TEXT NOT NULL); INSERT INTO __SCHEMA__.pmn_dups VALUES ('dup'), ('dup');\n", '002_dups_idx.sql' => "CREATE UNIQUE INDEX CONCURRENTLY pmn_dups_code_idx ON __SCHEMA__.pmn_dups (code);\n"], ['002_dups_idx.sql']);

            try {
                ParitoneSqlMigrationSource::fromManifest($failDir)->apply($pdo);
                self::fail('Expected PDOException (SQLSTATE 23505) on duplicate unique concurrent index.');
            } catch (PDOException $e) {
                self::assertSame('23505', $e->getCode());
            }
            self::assertSame('tenant_meta, public', $pdo->query("SELECT current_setting('search_path')")->fetchColumn());
            self::assertSame(['1'], $pdo->query("SELECT version FROM tenant_meta.ax_schema_migrations WHERE schema_namespace = 'paritone_fail' ORDER BY version")->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $pdo->exec('RESET search_path');
        }
    }

    public function test_docker_process_runner_separates_pull_diagnostics_from_container_id(): void
    {
        $hexId = str_repeat('a1', 32);
        $result = self::runProcess([PHP_BINARY, '-r', 'fwrite(STDERR, "Unable to find image locally\nPulling...\n"); echo "'.$hexId.'\n";']);
        self::assertSame(0, $result['code']);
        self::assertStringContainsString('Unable to find image locally', $result['stderr']);
        self::assertSame($hexId, self::extractContainerId($result['stdout']));
        self::assertNull(self::extractContainerId("Unable to find image 'postgres:19-alpine' locally\n"));
    }

    /** @param list<string> $command @return array{code: int, stdout: string, stderr: string} */
    private static function runProcess(array $command): array
    {
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($proc)) {
            throw new RuntimeException('Failed to spawn process: '.implode(' ', $command));
        }
        $out = ['stdout' => (string) stream_get_contents($pipes[1]), 'stderr' => (string) stream_get_contents($pipes[2])];
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($proc), ...$out];
    }

    private static function extractContainerId(string $stdout): ?string
    {
        foreach (array_reverse(preg_split('/\R/', trim($stdout)) ?: []) as $line) {
            if (preg_match('/\A[a-f0-9]{12,64}\z/', trim($line)) === 1) {
                return trim($line);
            }
        }

        return null;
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

    /** @param array<string, string> $sqlFiles @param list<string> $concurrent */
    private function writeStepsFixture(string $namespace, array $sqlFiles, array $concurrent = []): string
    {
        $steps = array_map(static fn (int $idx, string $file, string $sql): array => ['version' => $idx + 1, 'file' => $file, 'sha256' => hash('sha256', $sql), ...(in_array($file, $concurrent, true) ? ['concurrently' => true] : [])], array_keys(array_keys($sqlFiles)), array_keys($sqlFiles), $sqlFiles);

        return $this->writeFixture($this->baseManifest($namespace, $steps), $sqlFiles);
    }

    /** @param list<array<string, mixed>> $migrations @return array<string, mixed> */
    private function baseManifest(string $namespace, array $migrations): array
    {
        return ['format' => 'paritone-migrations.v1', 'package_name' => 'axiomasoft/packman-pilot', 'schema_namespace' => $namespace, 'dialect' => 'pg19', 'owned_prefixes' => ['pmn_'], 'owner_runtime' => 'php', 'min_reader_version' => '0.1.0', 'min_writer_version' => '0.1.0', 'migrations' => $migrations];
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
