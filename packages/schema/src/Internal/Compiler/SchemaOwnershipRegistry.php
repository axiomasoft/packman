<?php

declare(strict_types=1);

namespace Packman\Schema\Internal\Compiler;

use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Schema\Contracts\Compiler\SchemaOwnership;

#[Internal]
final class SchemaOwnershipRegistry implements SchemaOwnership
{
    /** @var array<string, string> noun => owner */
    private array $nouns = [];

    /** @var array<string, string|null> logical table => owner, memoized */
    private array $resolved = [];

    public function __construct(private readonly string $configPath = 'packman.schema.nouns', private readonly ?SchemaOwnership $fallback = null) {}

    public function declare(string $owner, array $nouns): void
    {
        if (trim($owner) === '') {
            throw new InvalidConfiguration(["{$this->configPath}: owner must be a non-empty string"]);
        }

        foreach ($nouns as $noun) {
            if (preg_match('/\A[a-z][a-z0-9]*(_[a-z0-9]+)*\z/', $noun) !== 1) {
                throw new InvalidConfiguration(["{$this->configPath}.{$owner}: '{$noun}' is not a lower-case snake noun"]);
            }

            $current = $this->nouns[$noun] ?? null;

            if ($current !== null && $current !== $owner) {
                throw new InvalidConfiguration(["{$this->configPath}.{$owner}: noun '{$noun}' is already owned by '{$current}'"]);
            }
        }

        foreach ($nouns as $noun) {
            $this->nouns[$noun] = $owner;
        }

        $this->resolved = [];
    }

    public function ownerOf(string $logical): ?string
    {
        if (array_key_exists($logical, $this->resolved)) {
            return $this->resolved[$logical] ?? $this->fallback?->ownerOf($logical);
        }

        $owner = null;
        $longest = 0;
        $exact = false;

        foreach ($this->nouns as $noun => $candidate) {
            $isExact = $logical === $noun;
            $covers = $isExact
                || $logical === Str::plural($noun)
                || str_starts_with($logical, "{$noun}_");

            if (! $covers) {
                continue;
            }

            $length = strlen($noun);

            // The longest noun wins, so `x_acme` beats a hypothetical `x`; on equal length an exact match wins.
            if ($length > $longest || ($length === $longest && $isExact && ! $exact)) {
                $owner = $candidate;
                $longest = $length;
                $exact = $isExact;
            }
        }

        $this->resolved[$logical] = $owner;

        return $owner ?? $this->fallback?->ownerOf($logical);
    }

    public function owners(): array
    {
        $owners = $this->fallback?->owners() ?? [];

        foreach ($this->nouns as $noun => $owner) {
            if (! in_array($noun, $owners[$owner] ?? [], true)) {
                $owners[$owner][] = $noun;
            }
        }

        return $owners;
    }
}
