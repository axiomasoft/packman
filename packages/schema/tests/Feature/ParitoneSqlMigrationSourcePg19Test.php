<?php

declare(strict_types=1);

namespace Packman\Schema\Tests\Feature;

use Illuminate\Database\PostgresConnection;
use Packman\Errors\Enums\CoreErrorCode;
use Packman\Schema\Exceptions\InvalidSchemaException;
use Packman\Schema\ParitoneSqlMigrationSource;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Group('pg19')]
final class ParitoneSqlMigrationSourcePg19Test extends TestCase
{
    private static ?string $containerId = null;

    private static ?PDO $pg19 = null;

    private static string $databaseName = 'packman_paritone_test';

    /** @var list<string> */
    private array $tempDirs = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $configured = self::connectConfiguredPg19();

        if ($configured !== null) {
            self::$pg19 = $configured['pdo'];
            self::$databaseName = $configured['database'];

            return;
        }

        $env = getenv('PG_IMAGE');
        $image = is_string($env) && $env !== '' ? $env : 'postgres:19-alpine';
        $run = self::runProcess([
            'docker',
            'run',
            '--detach',
            '--rm',
            '--publish',
            '127.0.0.1::5432',
            '-e',
            'POSTGRES_DB=packman_paritone_test',
            '-e',
            'POSTGRES_USER=packman',
            '-e',
            'POSTGRES_PASSWORD=packman_test',
            $image,
        ]);
        $cid = $run['code'] === 0 ? self::extractContainerId($run['stdout']) : null;

        if ($cid === null) {
            throw new RuntimeException("Failed to start PG19 container (exit {$run['code']}): stdout={$run['stdout']} stderr={$run['stderr']}");
        }

        self::$containerId = $cid;
        self::$databaseName = 'packman_paritone_test';
        register_shutdown_function(static fn (): array => self::runProcess(['docker', 'rm', '-f', $cid]));
        $port = self::runProcess(['docker', 'port', $cid, '5432/tcp']);

        if ($port['code'] !== 0 || preg_match('/:(\d+)\b/', $port['stdout'], $m) !== 1) {
            throw new RuntimeException("Failed to resolve PG19 host port: stdout={$port['stdout']} stderr={$port['stderr']}");
        }

        for ($i = 0; $i < 150; $i++) {
            try {
                self::$pg19 = new PDO(
                    "pgsql:host=127.0.0.1;port={$m[1]};dbname=packman_paritone_test",
                    'packman',
                    'packman_test',
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
                );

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

    public function test_applies_verified_manifest_on_pg19_and_rejects_tampered_sql_before_execution(): void
    {
        $pdo = self::$pg19;
        self::assertInstanceOf(PDO::class, $pdo);
        self::assertGreaterThanOrEqual(190000, (int) $pdo->query("SELECT current_setting('server_version_num')::int")->fetchColumn());
        $pdo->exec('DROP TABLE IF EXISTS public.ax_schema_migrations; DROP SCHEMA IF EXISTS paritone_pilot, paritone_tamper CASCADE; CREATE SCHEMA paritone_pilot; CREATE SCHEMA paritone_tamper;');
        $sql1 = "CREATE TABLE __SCHEMA__.pmn_items (id TEXT PRIMARY KEY, code TEXT NOT NULL);\n";
        $sql2 = "CREATE UNIQUE INDEX CONCURRENTLY pmn_items_code_idx ON __SCHEMA__.pmn_items (code);\n";

        $source = ParitoneSqlMigrationSource::fromManifest($this->writeStepsFixture('paritone_pilot', ['001_items.sql' => $sql1, '002_items_idx.sql' => $sql2], ['002_items_idx.sql']));
        $connection = new PostgresConnection($pdo, self::$databaseName);
        self::assertSame([1, 2], $source->apply($connection));
        self::assertSame([], $source->apply($connection));
        $rows = $pdo->query("SELECT version, rendered_sha256, owner_runtime, adoption_source FROM ax_schema_migrations WHERE schema_namespace = 'paritone_pilot' AND package_name = 'axiomasoft/packman-pilot' ORDER BY version")->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([
            ['version' => '1', 'rendered_sha256' => '6e64d6e4de9dca2cc4b7c4ab229006759bd62bf8d609d554e7c55e528f5e6a37', 'owner_runtime' => 'php', 'adoption_source' => 'executed'],
            ['version' => '2', 'rendered_sha256' => '67e498c032e394b1dff1a44c6e32eefb4331880b9e7e1252b1114c8ee1037cb9', 'owner_runtime' => 'php', 'adoption_source' => 'executed'],
        ], $rows);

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
            $source = ParitoneSqlMigrationSource::fromManifest($this->writeStepsFixture('paritone_sp', [
                '001_entries.sql' => "CREATE TABLE __SCHEMA__.pmn_entries (id TEXT PRIMARY KEY, code TEXT NOT NULL);\nSET search_path TO pg_catalog;\n",
                '002_entries_idx.sql' => "CREATE UNIQUE INDEX CONCURRENTLY pmn_entries_code_idx ON __SCHEMA__.pmn_entries (code);\n",
            ], ['002_entries_idx.sql']));
            self::assertSame([1, 2], $source->apply($pdo));
            self::assertSame('tenant_meta, public', $pdo->query("SELECT current_setting('search_path')")->fetchColumn());
            self::assertSame(['1', '2'], $pdo->query("SELECT version FROM tenant_meta.ax_schema_migrations WHERE schema_namespace = 'paritone_sp' ORDER BY version")->fetchAll(PDO::FETCH_COLUMN));
            self::assertSame(0, $pdo->query("SELECT to_regclass('public.ax_schema_migrations')")->fetchColumn() === null ? 0 : (int) $pdo->query("SELECT count(*) FROM public.ax_schema_migrations WHERE schema_namespace = 'paritone_sp'")->fetchColumn());
            self::assertSame([], $source->apply($pdo));
            self::assertSame('tenant_meta, public', $pdo->query("SELECT current_setting('search_path')")->fetchColumn());

            $failDir = $this->writeStepsFixture('paritone_fail', [
                '001_dups.sql' => "CREATE TABLE __SCHEMA__.pmn_dups (code TEXT NOT NULL); INSERT INTO __SCHEMA__.pmn_dups VALUES ('dup'), ('dup');\n",
                '002_dups_idx.sql' => "CREATE UNIQUE INDEX CONCURRENTLY pmn_dups_code_idx ON __SCHEMA__.pmn_dups (code);\n",
            ], ['002_dups_idx.sql']);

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

    /** @return array{pdo: PDO, database: string}|null */
    private static function connectConfiguredPg19(): ?array
    {
        $host = self::envString('PG19_HOST', 'PGSQL_HOST');
        $port = self::envString('PG19_PORT', 'PGSQL_PORT');
        $database = self::envString('PG19_DATABASE', 'PGSQL_DATABASE');
        $username = self::envString('PG19_USERNAME', 'PGSQL_USERNAME');
        $password = self::envString('PG19_PASSWORD', 'PGSQL_PASSWORD');

        if ($host === null || $port === null || $database === null || $username === null) {
            return null;
        }

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Unsafe PG19 test database [{$database}]: database name must end in _test.");
        }

        try {
            $pdo = new PDO(
                "pgsql:host={$host};port={$port};dbname={$database};connect_timeout=3",
                $username,
                $password ?? '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $versionNum = $pdo->query("SELECT current_setting('server_version_num')::int")->fetchColumn();

            if (! is_numeric($versionNum) || (int) $versionNum < ParitoneSqlMigrationSource::MIN_PG19_VERSION_NUM) {
                return null;
            }

            return ['pdo' => $pdo, 'database' => $database];
        } catch (PDOException) {
            return null;
        }
    }

    private static function envString(string ...$names): ?string
    {
        foreach ($names as $name) {
            $value = getenv($name);

            if (is_string($value) && $value !== '') {
                return $value;
            }

            $envValue = $_ENV[$name] ?? $_SERVER[$name] ?? null;

            if (is_string($envValue) && $envValue !== '') {
                return $envValue;
            }
        }

        return null;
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
        $steps = array_map(
            static fn (int $idx, string $file, string $sql): array => [
                'version' => $idx + 1,
                'file' => $file,
                'sha256' => hash('sha256', $sql),
                ...(in_array($file, $concurrent, true) ? ['concurrently' => true] : []),
            ],
            array_keys(array_keys($sqlFiles)),
            array_keys($sqlFiles),
            $sqlFiles,
        );

        return $this->writeFixture($this->baseManifest($namespace, $steps), $sqlFiles);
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
