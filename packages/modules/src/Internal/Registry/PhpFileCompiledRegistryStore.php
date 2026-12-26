<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Registry;

use Closure;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Registry\CompiledRegistryStore;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Exceptions\Compiler\CompilationException;
use RuntimeException;

/**
 * Default PHP-file {@see CompiledRegistryStore} preserving atomic tmp+rename writes, 0750/0640 permissions,
 * symlink refusal, scalar-only validation, sensitive-default protection, SHA-256 integrity verification,
 * stat+digest memoization, and OPcache invalidation.
 */
#[Internal]
final class PhpFileCompiledRegistryStore implements CompiledRegistryStore
{
    /** @var array{modules: list<array<string, mixed>>, registry: array<array-key, mixed>}|null */
    private ?array $memoizedPayload = null;

    private ?string $memoizedStamp = null;

    /** @param  string|(Closure(): string)  $path */
    public function __construct(private readonly string|Closure $path) {}

    public function path(): string
    {
        return $this->path instanceof Closure ? ($this->path)() : $this->path;
    }

    public function isAvailable(): bool
    {
        $path = $this->path();
        clearstatcache(true, $path);

        return ! is_link($path) && is_file($path);
    }

    /**
     * @return array{modules: list<array<string, mixed>>, registry: array<array-key, mixed>}|null
     */
    public function read(): ?array
    {
        $path = $this->path();
        $stamp = $this->fileStamp($path);

        if ($stamp === null) {
            $this->memoizedPayload = null;
            $this->memoizedStamp = null;

            return null;
        }

        $cacheKey = $path.':'.$stamp;

        if ($this->memoizedPayload !== null && $this->memoizedStamp === $cacheKey) {
            return $this->memoizedPayload;
        }

        // Always drop the OPcache entry before require so a redeploy is visible even when validate_timestamps=0.
        self::invalidateOpcache($path);

        $data = require $path;

        if (! is_array($data) || ! is_array($data['registry'] ?? null) || ! is_array($data['modules'] ?? null)
            || ! array_is_list($data['modules']) || ! array_all($data['modules'], static fn (mixed $row): bool => is_array($row)
                && is_string($row['composerName'] ?? null))) {
            throw CompilationException::corruptArtifact($path.' has an invalid payload');
        }

        /** @var array{modules: list<array<string, mixed>>, registry: array<array-key, mixed>, integrity?: mixed} $data */
        if (isset($data['integrity']) || isset($data['registry']['schema'])) {
            $storedIntegrity = $data['integrity'] ?? null;

            if (! is_string($storedIntegrity) || ! hash_equals(self::computeIntegrity($data['modules'], $data['registry']), $storedIntegrity)) {
                throw CompilationException::corruptArtifact($path.' failed integrity verification');
            }
        }

        $payload = [
            'modules' => $data['modules'],
            'registry' => $data['registry'],
        ];

        $this->memoizedPayload = $payload;
        $this->memoizedStamp = $cacheKey;

        return $payload;
    }

    /** @param  list<CompiledModule>  $modules */
    public function write(array $modules, CompiledRegistry $registry): void
    {
        $path = $this->path();

        if (is_link($path)) {
            throw new RuntimeException(sprintf('Refusing to write compiled registry through symlink [%s].', $path));
        }

        foreach ($registry->settings as $setting) {
            if ($setting->definition->sensitive && $setting->definition->default !== null) {
                throw CompilationException::corruptArtifact(sprintf(
                    'sensitive setting [%s.%s] cannot persist a non-null plaintext default in compiled cache',
                    $setting->namespace,
                    $setting->definition->key,
                ));
            }
        }

        $serializedModules = array_map(static fn (CompiledModule $module): array => $module->toArray(), $modules);
        $serializedRegistry = $registry->toArray();
        $payload = [
            'modules' => $serializedModules,
            'registry' => $serializedRegistry,
            'integrity' => self::computeIntegrity($serializedModules, $serializedRegistry),
        ];

        self::assertExportSafe($payload);

        $directory = dirname($path);

        if (is_link($directory)) {
            throw new RuntimeException(sprintf('Refusing to write compiled registry inside symlinked directory [%s].', $directory));
        }

        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create compiled registry directory [%s].', $directory));
        }

        $tmpPath = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        $contents = "<?php\n\nreturn ".var_export($payload, true).";\n";

        if (@file_put_contents($tmpPath, $contents, LOCK_EX) !== strlen($contents) || ! @chmod($tmpPath, 0640)) {
            @unlink($tmpPath);

            throw new RuntimeException(sprintf('Unable to write temporary compiled registry [%s].', $tmpPath));
        }

        if (is_link($path) || ! @rename($tmpPath, $path)) {
            @unlink($tmpPath);

            throw new RuntimeException(sprintf('Unable to move compiled registry into place [%s].', $path));
        }

        $this->memoizedPayload = null;
        $this->memoizedStamp = null;
        self::invalidateOpcache($path);
    }

    private function fileStamp(string $path): ?string
    {
        clearstatcache(true, $path);

        if (! file_exists($path) && ! is_link($path)) {
            return null;
        }

        if (is_link($path) || ! is_file($path)) {
            throw CompilationException::corruptArtifact($path.' is not a regular file');
        }

        $stat = @stat($path);
        $digest = @hash_file('sha256', $path);

        if ($stat === false || $digest === false) {
            throw CompilationException::corruptArtifact($path.' cannot be read');
        }

        return $stat['dev'].':'.$stat['ino'].':'.$stat['mtime'].':'.$stat['size'].':'.$digest;
    }

    private static function invalidateOpcache(string $path): void
    {
        if (! function_exists('opcache_invalidate')) {
            return;
        }

        opcache_invalidate($path, true);
    }

    /**
     * @param  list<array<array-key, mixed>>  $modules
     * @param  array<array-key, mixed>  $registry
     */
    private static function computeIntegrity(array $modules, array $registry): string
    {
        return hash(
            'sha256',
            CompiledRegistry::SCHEMA."\0".json_encode(
                ['modules' => $modules, 'registry' => $registry],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
        );
    }

    private static function assertExportSafe(mixed $value, string $path = 'payload'): void
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw CompilationException::corruptArtifact($path.' contains a non-finite float');
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                self::assertExportSafe($item, $path.'.'.$key);
            }

            return;
        }

        throw CompilationException::corruptArtifact($path.' contains non-scalar value of type '.get_debug_type($value));
    }
}
