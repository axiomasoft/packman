<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistryCache;
use Packman\Modules\Contracts\Registry\ModuleStateReader;
use Packman\Modules\Contracts\Registry\ModuleStorage;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Compiler\CompiledSettingDefault;
use Packman\Modules\Data\Entities\Entity;
use Packman\Modules\Data\Entities\EntityDefinition;
use Packman\Modules\Data\Entities\FieldDefinition;
use Packman\Modules\Data\Extenders\Menu;
use Packman\Modules\Data\Extenders\Permissions;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Modules\Data\Settings\DefaultSettingDefinition;
use Packman\Modules\Enums\Entities\Capability;
use Packman\Modules\Exceptions\Compiler\CompilationException;
use Packman\Modules\Exceptions\Registry\ModuleNotFound;
use Packman\Modules\Internal\Compiler\RegistryCompiler;
use Packman\Modules\Internal\Discovery\ModuleDiscovery;
use Packman\Modules\Internal\Entities\InMemoryEntityRegistry;
use Packman\Modules\Internal\Gate\AllowAllActivationGate;
use Packman\Modules\Internal\Lifecycle\DatabaseModuleStateReader;
use Packman\Modules\Internal\Registry\ArrayModuleStateReader;
use Packman\Modules\Internal\Registry\CompiledModuleRegistry;
use Packman\Modules\Internal\Registry\RepositoryModuleRegistryCache;
use Packman\Modules\Internal\Support\ModulesOptions;
use Packman\Modules\ModulesServiceProvider;
use Packman\Modules\Tests\Stubs\StubModuleDefinition;
use Packman\Modules\Tests\Stubs\Widget;

/**
 * Stub module declaring three different extender slices (Entity, Permissions,
 * Menu) — exercises A10's exact gap: a manifest whose declarations must reach
 * the persisted registry and the runtime.
 */
final class P15CompiledStubModule extends ModuleDefinition
{
    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('packman/p15-stub')
            ->title('P15 Stub')
            ->tablePrefix('pft')
            ->extends([
                Entity::make(Widget::class)
                    ->handle('pft.thing')
                    ->table('pft_things')
                    ->label('Thing', 'Things')
                    ->capabilities(Capability::WorkspaceScoped, Capability::Auditable)
                    ->auditable()
                    ->capabilities(Capability::Ownable, Capability::WorkspaceScoped)
                    ->fields([new FieldDefinition('name', 'string')]),
                Permissions::group('thing', ['view', 'create'], 'app'),
                Menu::item('app', 'pft.things')->label('Things')->icon('cube'),
            ]);
    }
}

beforeEach(function (): void {
    $this->app->register(ModulesServiceProvider::class);
});

function moduleRegistryCtx(string $accountId): ContextScopeInterface
{
    return new ScopeRef(id: $accountId, attributes: ['slug' => $accountId, 'status' => 'active']);
}

function moduleRegistryCachePath(): string
{
    return sys_get_temp_dir().'/packman_modules_test_'.bin2hex(random_bytes(4)).'.php';
}

/**
 * Build a CompiledModuleRegistry with the P1.16 collaborators: a
 * tag-free {@see ModuleRegistryCache} (default store unless one is injected)
 * and a constant epoch resolver (0) — tests that exercise real epoch bumping
 * live in the pg-lane ModuleLifecycleTest.
 */
function newModuleRegistry(
    string $path,
    ModuleStateReader $reader,
    ?ModuleRegistryCache $cache = null,
    ?Closure $versionResolver = null,
    bool $failIfMissing = false,
): CompiledModuleRegistry {
    return new CompiledModuleRegistry(
        cachePath: $path,
        stateReader: $reader,
        cache: $cache ?? new RepositoryModuleRegistryCache(
            Cache::store(),
            ModulesOptions::fromArray(['cache' => ['ttl' => 3600, 'prefix' => 'modules']]),
        ),
        versionResolver: $versionResolver ?? static fn (ContextScopeInterface $ctx): int => 0,
        failIfMissing: $failIfMissing,
    );
}

it('shares the selected storage with lifecycle consumers without re-reading configuration', function (): void {
    $this->app->forgetInstance(ModulesOptions::class);
    config(['modules.connection' => 'primary', 'packman.modules.connection' => 'tenant']);

    $storage = resolve(ModuleStorage::class);
    config(['packman.modules.connection' => 'other']);

    expect($storage)->toBe(resolve(ModulesOptions::class))
        ->and($storage->connection)->toBe('tenant');
});

it('reads all() and get() from the compiled file', function (): void {
    $path = moduleRegistryCachePath();
    $alpha = new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], []);
    $beta = new CompiledModule('packman/beta', 'Beta', 'bet', [], [], []);
    CompiledModuleRegistry::writeAtomic($path, [$alpha, $beta]);

    $registry = newModuleRegistry($path, new ArrayModuleStateReader);

    expect($registry->all())->toHaveCount(2)
        ->and($registry->get('packman/alpha')->title)->toBe('Alpha')
        ->and($registry->get('packman/beta')->tablePrefix)->toBe('bet');

    unlink($path);
});

it('throws ModuleNotFound for an unknown module', function (): void {
    $path = moduleRegistryCachePath();
    CompiledModuleRegistry::writeAtomic($path, []);

    $registry = newModuleRegistry($path, new ArrayModuleStateReader);

    expect(fn () => $registry->get('packman/missing'))
        ->toThrow(ModuleNotFound::class);

    unlink($path);
});

it('active() intersects the compiled registry with the enabled set from the reader', function (): void {
    $path = moduleRegistryCachePath();
    CompiledModuleRegistry::writeAtomic($path, [
        new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], []),
        new CompiledModule('packman/beta', 'Beta', 'bet', [], [], []),
    ]);

    $reader = new ArrayModuleStateReader([
        'acc-1' => ['packman/alpha' => ['state' => 'enabled', 'edition' => 'standard']],
    ]);
    $registry = newModuleRegistry($path, $reader);

    $active = $registry->active(moduleRegistryCtx('acc-1'));

    expect($active)->toHaveCount(1)
        ->and($active[0]->composerName)->toBe('packman/alpha')
        ->and($registry->isActive('packman/alpha', moduleRegistryCtx('acc-1')))->toBeTrue()
        ->and($registry->isActive('packman/beta', moduleRegistryCtx('acc-1')))->toBeFalse();

    unlink($path);
});

it('isolates active() per tenant context — no state leaks across accounts', function (): void {
    $path = moduleRegistryCachePath();
    CompiledModuleRegistry::writeAtomic($path, [
        new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], []),
        new CompiledModule('packman/beta', 'Beta', 'bet', [], [], []),
    ]);

    $reader = new ArrayModuleStateReader([
        'acc-1' => ['packman/alpha' => ['state' => 'enabled', 'edition' => 'standard']],
        'acc-2' => ['packman/beta' => ['state' => 'enabled', 'edition' => 'standard']],
    ]);
    $registry = newModuleRegistry($path, $reader);

    $namesFor = static fn (array $modules): array => array_map(static fn (CompiledModule $m): string => $m->composerName, $modules);

    expect($namesFor($registry->active(moduleRegistryCtx('acc-1'))))->toBe(['packman/alpha'])
        ->and($namesFor($registry->active(moduleRegistryCtx('acc-2'))))->toBe(['packman/beta']);

    unlink($path);
});

it('does not call the reader again on a warm cache', function (): void {
    $path = moduleRegistryCachePath();
    CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], [])]);

    $reader = new class implements ModuleStateReader
    {
        public int $calls = 0;

        public function enabledFor(ContextScopeInterface $ctx): array
        {
            $this->calls++;

            return ['packman/alpha' => ['state' => 'enabled', 'edition' => 'standard']];
        }
    };

    $registry = newModuleRegistry($path, $reader);
    $ctx = moduleRegistryCtx('acc-1');

    $registry->active($ctx);
    $registry->active($ctx);
    $registry->isActive('packman/alpha', $ctx);

    expect($reader->calls)->toBe(1);

    unlink($path);
});

it('AllowAllActivationGate::check() always allows', function (): void {
    $decision = (new AllowAllActivationGate)->check(moduleRegistryCtx('acc-1'), 'packman/alpha', 'standard');

    expect($decision)->toBeInstanceOf(ModuleActivationDecision::class)
        ->and($decision->allowed)->toBeTrue()
        ->and($decision->reason)->toBeNull();
});

it('writes the compiled registry atomically, leaving no stray tmp file', function (): void {
    $path = moduleRegistryCachePath();
    CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], [])]);

    // Glob only THIS write's own tmp siblings ($path.'.<rand>.tmp'), not the
    // whole system temp dir — otherwise the assertion depends on unrelated
    // machine state (A47/A48).
    expect(is_file($path))->toBeTrue()
        ->and(glob($path.'.*.tmp'))->toBe([]);

    $data = require $path;
    expect($data['modules'][0]['composerName'])->toBe('packman/alpha');

    unlink($path);
});

it('modules:compile writes the compiled registry file for the discovered modules', function (): void {
    $this->app->instance(
        ModuleDiscovery::class,
        new ModuleDiscovery(fallbackModules: [StubModuleDefinition::class]),
    );

    $exitCode = Artisan::call('modules:compile');

    expect($exitCode)->toBe(0);

    $cachePath = base_path(resolve(ModulesOptions::class)->cachePath);
    $data = require $cachePath;

    expect($data['modules'])->toHaveCount(1)
        ->and($data['modules'][0]['composerName'])->toBe('packman/stub-module')
        ->and($data['modules'][0]['tablePrefix'])->toBe('stb');

    unlink($cachePath);
});

it('modules:compile persists the entity, permissions and menu slices, not just a counter (A10)', function (): void {
    $this->app->instance(
        ModuleDiscovery::class,
        new ModuleDiscovery(fallbackModules: [P15CompiledStubModule::class]),
    );

    expect(Artisan::call('modules:compile'))->toBe(0);

    $cachePath = base_path(resolve(ModulesOptions::class)->cachePath);

    // File is a plain-array payload — no object was var_export'd into it.
    expect(file_get_contents($cachePath))->not->toContain('::__set_state');

    $registry = require $cachePath;

    expect($registry['registry']['entities'])->toHaveKey('pft.thing')
        ->and($registry['registry']['entities']['pft.thing']['model'])->toBe(Widget::class)
        ->and($registry['registry']['permissions'])->toHaveCount(1)
        ->and($registry['registry']['permissions'][0]['entity'])->toBe('thing')
        ->and($registry['registry']['menu'])->toHaveCount(1)
        ->and($registry['registry']['menu'][0]['handle'])->toBe('pft.things');

    unlink($cachePath);
});

it('projects the compiled entities into EntityRegistry at boot — runtime path, no explicit register()', function (): void {
    $this->app->instance(
        ModuleDiscovery::class,
        new ModuleDiscovery(fallbackModules: [P15CompiledStubModule::class]),
    );
    expect(Artisan::call('modules:compile'))->toBe(0);

    // Re-boot the provider so its app.booted projection reads the file we just
    // wrote (force re-register drops the stale singletons bound before it).
    $this->app->register(new ModulesServiceProvider($this->app), force: true);

    $registry = $this->app->make(EntityRegistry::class);

    expect($registry->has('pft.thing'))->toBeTrue()
        ->and($registry->get('pft.thing')->model)->toBe(Widget::class)
        ->and($registry->get('pft.thing')->labelPlural)->toBe('Things');
});

it('adds the compiled entity handle to the morph map at boot, spanning the whole registry', function (): void {
    $this->app->instance(
        ModuleDiscovery::class,
        new ModuleDiscovery(fallbackModules: [P15CompiledStubModule::class]),
    );
    expect(Artisan::call('modules:compile'))->toBe(0);

    $this->app->register(new ModulesServiceProvider($this->app), force: true);

    expect(Relation::getMorphedModel('pft.thing'))->toBe(Widget::class);
});

it('reads the persisted registry back through compiled()', function (): void {
    $path = moduleRegistryCachePath();
    $compiled = (new RegistryCompiler)->compile([(new P15CompiledStubModule)->manifest()]);
    CompiledModuleRegistry::writeAtomic($path, [], $compiled);

    $registry = newModuleRegistry($path, new ArrayModuleStateReader);
    $read = $registry->compiled();

    expect($read->entities)->toHaveKey('pft.thing')
        ->and($read->entities['pft.thing']->model)->toBe(Widget::class)
        ->and($read->entities['pft.thing']->capabilities)->toBe([Capability::Auditable, Capability::WorkspaceScoped, Capability::Ownable])
        ->and($read->permissions)->toHaveCount(1);

    unlink($path);
});

it('writeAtomic throws and leaves the destination intact when the atomic move fails', function (): void {
    // Destination is an existing directory — rename(tmpFile, dir) fails with
    // EISDIR, so the failed-rename branch is the one exercised.
    $destination = sys_get_temp_dir().'/packman_modules_reg_'.bin2hex(random_bytes(4));
    mkdir($destination);

    expect(fn () => CompiledModuleRegistry::writeAtomic(
        $destination,
        [new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], [])],
    ))->toThrow(RuntimeException::class);

    // The directory is untouched and no orphaned tmp file was left behind.
    expect(is_dir($destination))->toBeTrue()
        ->and(glob($destination.'.*.tmp'))->toBe([]);

    rmdir($destination);
});

it('throws in production-style strict mode when the compiled registry file is absent (fail-loud)', function (): void {
    $registry = newModuleRegistry(moduleRegistryCachePath(), new ArrayModuleStateReader, failIfMissing: true);

    expect(fn () => $registry->all())->toThrow(RuntimeException::class, 'modules:compile')
        ->and(fn () => $registry->compiled())->toThrow(RuntimeException::class, 'modules:compile');
});

it('returns an empty registry outside production when the compiled file is absent', function (): void {
    $registry = newModuleRegistry(moduleRegistryCachePath(), new ArrayModuleStateReader, failIfMissing: false);

    expect($registry->all())->toBe([])
        ->and($registry->compiled()->entities)->toBe([]);
});

it('reads active()/isActive() on a non-taggable file store without BadMethodCallException (A1/A2)', function (): void {
    // The Blocker: file/database stores are not taggable, so any tags() call
    // in the hot path throws. Pin the cache to the file store — the very store
    // the boxed profile (B-10 §6.1) uses and testbench's array default hid.
    $path = moduleRegistryCachePath();
    CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], [])]);

    $reader = new ArrayModuleStateReader([
        'acc-1' => ['packman/alpha' => ['state' => 'enabled', 'edition' => 'standard']],
    ]);
    $fileCache = new RepositoryModuleRegistryCache(
        Cache::store('file'),
        ModulesOptions::fromArray(['cache' => ['ttl' => 3600, 'prefix' => 'modules-a1']]),
    );
    $registry = newModuleRegistry($path, $reader, cache: $fileCache);
    $ctx = moduleRegistryCtx('acc-1');

    expect($registry->isActive('packman/alpha', $ctx))->toBeTrue()
        ->and(array_map(static fn (CompiledModule $m): string => $m->composerName, $registry->active($ctx)))->toBe(['packman/alpha']);

    Cache::store('file')->flush();
    unlink($path);
});

it('reports isActive()=false for a module enabled in the reader but absent from the compiled registry (A45/A46)', function (): void {
    // A ghost row: mod_modules still lists a module whose code was removed
    // (composer remove / rename). isActive() must intersect with the compiled
    // registry, or the EntityRegistry predicate would pass a module get()
    // cannot resolve.
    $path = moduleRegistryCachePath();
    CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], [])]);

    $reader = new ArrayModuleStateReader([
        'acc-1' => [
            'packman/alpha' => ['state' => 'enabled', 'edition' => 'standard'],
            'packman/ghost' => ['state' => 'enabled', 'edition' => 'standard'],
        ],
    ]);
    $registry = newModuleRegistry($path, $reader);
    $ctx = moduleRegistryCtx('acc-1');

    expect($registry->isActive('packman/alpha', $ctx))->toBeTrue()
        ->and($registry->isActive('packman/ghost', $ctx))->toBeFalse()
        ->and(array_map(static fn (CompiledModule $m): string => $m->composerName, $registry->active($ctx)))->toBe(['packman/alpha']);

    unlink($path);
});

it('pins compiled() for one job and reloads only after flush', function (): void {
    $path = moduleRegistryCachePath();
    $first = (new RegistryCompiler)->compile([
        ModuleManifest::make('packman/alpha')->title('Alpha')->tablePrefix('alp'),
    ], []);
    CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], [])], $first);

    $registry = newModuleRegistry($path, new ArrayModuleStateReader);
    $pinned = $registry->compiled();
    $second = (new RegistryCompiler)->compile([
        ModuleManifest::make('packman/beta')->title('Beta')->tablePrefix('bet'),
    ], []);
    CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/beta', 'Beta', 'bet', [], [], [])], $second);

    expect($registry->compiled())->not->toBe($pinned)
        ->and($registry->compiled()->toArray())->toBe($pinned->toArray())
        ->and($registry->compiled()->fingerprint)->toBe($first->fingerprint)
        ->and($registry->get('packman/alpha')->title)->toBe('Alpha');

    $registry->flush();

    expect($registry->compiled()->fingerprint)->toBe($second->fingerprint)
        ->and($registry->compiled()->fingerprint)->not->toBe($first->fingerprint)
        ->and($registry->get('packman/beta')->title)->toBe('Beta');

    unlink($path);
});

it('rejects a corrupt compiled artifact and keeps activation off the fingerprint', function (): void {
    $path = moduleRegistryCachePath();
    $compiled = (new RegistryCompiler)->compile([
        ModuleManifest::make('packman/alpha')->title('Alpha')->tablePrefix('alp'),
    ], []);
    CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], [])], $compiled);

    $reader = new ArrayModuleStateReader([
        'acc-1' => ['packman/alpha' => ['state' => 'enabled', 'edition' => 'standard']],
    ]);
    $epoch = 0;
    $registry = newModuleRegistry($path, $reader, versionResolver: static function () use (&$epoch): int {
        return $epoch;
    });
    $fingerprint = $registry->compiled()->fingerprint;

    expect($registry->isActive('packman/alpha', moduleRegistryCtx('acc-1')))->toBeTrue();
    $epoch = 4;
    expect($registry->compiled()->fingerprint)->toBe($fingerprint);

    file_put_contents($path, "<?php\nreturn ['modules' => [], 'registry' => ['entities' => []]];\n");
    $registry->flush();

    expect(fn () => $registry->compiled())->toThrow(CompilationException::class, 'missing schema');

    unlink($path);
});

it('fails closed on an invalid compiled registry payload', function (bool $failIfMissing, mixed $payload): void {
    $path = moduleRegistryCachePath();
    file_put_contents($path, '<?php return '.var_export($payload, true).';');

    try {
        $registry = newModuleRegistry($path, new ArrayModuleStateReader, failIfMissing: $failIfMissing);

        expect(fn () => $registry->all())->toThrow(RuntimeException::class, 'corrupt')
            ->and(fn () => $registry->all())->toThrow(RuntimeException::class, $path)
            ->and(fn () => $registry->compiled())->toThrow(RuntimeException::class, 'corrupt');
    } finally {
        unlink($path);
    }
})->with([
    'strict missing mode' => true,
    'lenient missing mode' => false,
])->with([
    'non-array' => ['not-an-array'],
    'missing sections' => [[]],
    'invalid module list' => [['modules' => 'invalid', 'registry' => []]],
    'invalid module row' => [['modules' => [[]], 'registry' => []]],
    'invalid extension sections' => [['modules' => [], 'registry' => 'invalid']],
]);

it('reuses an unchanged compiled file after flush and reloads only after the file changes', function (): void {
    $path = moduleRegistryCachePath();
    CompiledModuleRegistry::writeAtomic($path, [
        new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], []),
    ]);

    $registry = newModuleRegistry($path, new ArrayModuleStateReader);
    $names = static fn (): array => array_map(
        static fn (CompiledModule $module): string => $module->composerName,
        $registry->all(),
    );

    expect($names())->toBe(['packman/alpha']);

    $registry->flush();

    // flush() drops the projection only. The file stamp is unchanged, so
    // this read is the memoized payload and does not require the file again.
    expect($names())->toBe(['packman/alpha']);

    CompiledModuleRegistry::writeAtomic($path, [
        new CompiledModule('packman/beta', 'Beta', 'bet', [], [], []),
    ]);

    expect($names())->toBe(['packman/alpha']);

    $registry->flush();

    expect($names())->toBe(['packman/beta']);

    unlink($path);
});

it('builds the registry cache from configured Options — store, ttl and prefix are read, not hardcoded (A45/A46)', function (): void {
    // Point the module cache at a named array store and a custom prefix, then
    // assert the resolved cache writes the epoch-stamped key THERE — proving
    // config('modules.cache.*') drives the binding (no hardcoded 3600).
    config()->set('modules.cache.store', 'array');
    app()->forgetInstance(ModulesOptions::class);
    config()->set('modules.cache.prefix', 'cfg-driven');
    app()->forgetInstance(ModulesOptions::class);
    config()->set('modules.cache.ttl', 3600);
    app()->forgetInstance(ModulesOptions::class);

    // Options is a provider-time snapshot. Replace it after changing test
    // config, then rebuild the already-resolved cache singleton.
    $this->app->instance(ModulesOptions::class, ModulesOptions::fromArray(config('modules')));
    $this->app->forgetInstance(ModuleRegistryCache::class);
    $cache = $this->app->make(ModuleRegistryCache::class);
    $cache->rememberEnabled('acc-9', 7, static fn (): array => ['packman/alpha' => ['state' => 'enabled', 'edition' => 'standard']]);

    expect(Cache::store('array')->get('cfg-driven:account:'.hash('sha256', 'acc-9').':v7:enabled'))
        ->toBe(['packman/alpha' => ['state' => 'enabled', 'edition' => 'standard']]);
});

it('isolates account cache keys via SHA-256 against delimiter collisions', function (): void {
    $cache = new RepositoryModuleRegistryCache(
        Cache::store('array'),
        ModulesOptions::fromArray(['cache' => ['ttl' => 3600, 'prefix' => 'collision']]),
    );

    $first = $cache->rememberEnabled('a:v2', 1, static fn (): array => ['packman/alpha' => ['state' => 'enabled', 'edition' => 'pro']]);
    $second = $cache->rememberEnabled('a', 2, static fn (): array => ['packman/beta' => ['state' => 'enabled', 'edition' => 'free']]);

    expect($first)->toHaveKey('packman/alpha')
        ->and($second)->toHaveKey('packman/beta')
        ->and($second)->not->toHaveKey('packman/alpha');
});

it('enforces restrictive permissions, rejects symlinks, rejects sensitive plaintext defaults, and detects cache tampering', function (): void {
    $dir = sys_get_temp_dir().'/packman_mod_sec_'.bin2hex(random_bytes(6));
    $path = $dir.'/modules.php';
    $compiled = (new RegistryCompiler)->compile([(new P15CompiledStubModule)->manifest()]);

    try {
        CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/p15-stub', 'P15 Stub', 'pft', [], [], [])], $compiled);

        expect(fileperms($path) & 0777)->toBe(0640)
            ->and(fileperms($dir) & 0777)->toBe(0750);

        // Tampering with a runtime slice in the cache file breaks integrity verification.
        $raw = require $path;
        $raw['modules'][0]['title'] = 'Tampered';
        file_put_contents($path, "<?php\n\nreturn ".var_export($raw, true).";\n");

        $registry = newModuleRegistry($path, new ArrayModuleStateReader);
        expect(fn () => $registry->all())->toThrow(CompilationException::class, 'integrity');

        // Symlinked cache file is rejected on both read and write.
        $link = $dir.'/link.php';
        symlink($path, $link);
        expect(fn () => CompiledModuleRegistry::writeAtomic($link, []))->toThrow(RuntimeException::class, 'symlink')
            ->and(fn () => newModuleRegistry($link, new ArrayModuleStateReader)->all())->toThrow(CompilationException::class, 'not a regular file');
        unlink($link);

        // Non-null plaintext default for a sensitive setting is refused before writing compiled cache.
        $sensitiveRegistry = new CompiledRegistry(
            [], [], [], [], [], [], [], [],
            settings: [new CompiledSettingDefault('sec', DefaultSettingDefinition::make('api_key', 'plain-secret')->sensitive())],
        );
        expect(fn () => CompiledModuleRegistry::writeAtomic($path, [], $sensitiveRegistry))
            ->toThrow(CompilationException::class, 'sensitive setting');

        // Null default for a sensitive setting is permitted.
        $safeSensitiveRegistry = new CompiledRegistry(
            [], [], [], [], [], [], [], [],
            settings: [new CompiledSettingDefault('sec', DefaultSettingDefinition::make('api_key', null)->sensitive())],
        );
        CompiledModuleRegistry::writeAtomic($path, [], $safeSensitiveRegistry);
        expect(newModuleRegistry($path, new ArrayModuleStateReader)->compiled()->settings)->toHaveCount(1);
    } finally {
        @unlink($dir.'/link.php');
        @unlink($path);
        @rmdir($dir);
    }
});

it('resolves the enabled-set cache inside the current host scope', function (): void {
    $app = $this->app;
    $app->instance(ModulesOptions::class, ModulesOptions::fromArray(['cache' => ['store' => 'scoped']]));
    $app->forgetInstance(ModuleRegistryCache::class);
    $cache = $app->make(ModuleRegistryCache::class);
    config()->set('cache.stores.scoped', ['driver' => 'array']);

    $read = static fn (string $edition): array => $cache->rememberEnabled('account', 1,
        static fn (): array => ['acme/module' => ['state' => 'enabled', 'edition' => $edition]]);

    expect($read('first')['acme/module']['edition'])->toBe('first')
        ->and($read('cached')['acme/module']['edition'])->toBe('first');
    Cache::forgetDriver('scoped');
    expect($read('second')['acme/module']['edition'])->toBe('second');
});

it('returns detached compiled copies without mutating cached extenders and resolves listeners in O(1)', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'packman_detach_');
    assert(is_string($path));

    try {
        $compiled = new CompiledRegistry(
            entities: [],
            entityFields: [],
            permissions: [Permissions::group('deal', ['view'])],
            api: [],
            filament: [],
            menu: [Menu::item('app', 'crm.deals')->label('Deals')],
            routes: [],
            workflow: [],
            listeners: [
                'packman/alpha' => [
                    stdClass::class => [Widget::class],
                ],
            ],
        );

        CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], [])], $compiled);
        $registry = newModuleRegistry($path, new ArrayModuleStateReader);

        $first = $registry->compiled();
        $firstMenu = $first->menu[0];
        $firstMenu->label = 'Mutated First';
        $firstPermissions = $first->permissions[0];
        $firstPermissions->actions = ['hacked'];

        $second = $registry->compiled();
        expect($second)->not->toBe($first)
            ->and($second->menu[0]->label)->toBe('Deals')
            ->and($second->permissions[0]->actions)->toBe(['view'])
            ->and($registry->hasListener('packman/alpha', stdClass::class, Widget::class))->toBeTrue()
            ->and($registry->hasListener('packman/alpha', stdClass::class, stdClass::class))->toBeFalse()
            ->and($registry->hasListener('packman/beta', stdClass::class, Widget::class))->toBeFalse();

        // Recompiling + flush() drops the cached listener index and picks up changes.
        CompiledModuleRegistry::writeAtomic($path, [new CompiledModule('packman/alpha', 'Alpha', 'alp', [], [], [])], CompiledRegistry::empty());
        $registry->flush();

        expect($registry->hasListener('packman/alpha', stdClass::class, Widget::class))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

it('defaults CompiledModule panelProviders to an empty list when loading legacy compiled payloads', function (): void {
    $legacy = CompiledModule::fromArray([
        'composerName' => 'packman/legacy',
        'title' => 'Legacy',
        'tablePrefix' => 'leg',
        'requires' => [],
        'editions' => [],
        'components' => [],
    ]);

    expect($legacy->panelProviders)->toBe([]);
});

it('executes O(1) queries for EntityRegistry::all($ctx) across 15 modules and skips hasTable() in DatabaseModuleStateReader::versionFor()', function (): void {
    Schema::dropIfExists('mod_modules');
    Schema::dropIfExists('mod_lifecycle_log');

    $reader = new DatabaseModuleStateReader(resolve(ConnectionResolverInterface::class));
    $ctx = new ScopeRef('tenant-perf');

    // Missing lifecycle_log table returns 0 cleanly without aborting.
    expect($reader->versionFor($ctx))->toBe(0);

    Schema::create('mod_modules', function (Blueprint $table): void {
        $table->string('name')->primary();
        $table->string('state');
        $table->string('edition')->default('standard');
    });
    Schema::create('mod_lifecycle_log', function (Blueprint $table): void {
        $table->increments('id');
        $table->string('module_name');
    });

    $path = tempnam(sys_get_temp_dir(), 'packman_entity_perf_');
    assert(is_string($path));

    try {
        $compiledModules = [];
        for ($i = 1; $i <= 15; $i++) {
            $name = sprintf('acme/mod-%02d', $i);
            $compiledModules[] = new CompiledModule($name, 'Mod '.$i, sprintf('m%02d', $i), [], [], []);
            DB::table('mod_modules')->insert([
                'name' => $name,
                'state' => $i <= 12 ? 'enabled' : 'disabled',
                'edition' => 'standard',
            ]);
        }
        DB::table('mod_lifecycle_log')->insert(['module_name' => 'acme/mod-01']);

        CompiledModuleRegistry::writeAtomic($path, $compiledModules, CompiledRegistry::empty());
        $moduleRegistry = newModuleRegistry($path, $reader);

        $this->app->instance(ModuleRegistry::class, $moduleRegistry);
        $this->app->forgetInstance(InMemoryEntityRegistry::class);
        $this->app->forgetInstance(EntityRegistry::class);

        $entities = $this->app->make(InMemoryEntityRegistry::class);
        for ($i = 1; $i <= 15; $i++) {
            $entities->register(new EntityDefinition(
                handle: sprintf('m%02d.item', $i),
                model: $i === 1 ? Widget::class : stdClass::class,
                table: sprintf('m%02d_items', $i),
                module: sprintf('acme/mod-%02d', $i),
                labelSingular: 'Item '.$i,
                labelPlural: 'Items '.$i,
                capabilities: [],
                fields: [],
                titleAttribute: null,
            ));
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $active = $entities->all($ctx);
        $queries = DB::getQueryLog();

        DB::disableQueryLog();

        expect($active)->toHaveCount(12)
            ->and(count($queries))->toBeLessThanOrEqual(3)
            ->and($entities->forModel(Widget::class)?->handle)->toBe('m01.item')
            ->and($entities->isEntityActive('m01.item', $ctx))->toBeTrue()
            ->and($entities->isEntityActive('m15.item', $ctx))->toBeFalse();

        // Verify multi-process freshness (D39): a new lifecycle log row advances versionFor() immediately in 1 query (zero hasTable catalog probes).
        DB::flushQueryLog();
        DB::enableQueryLog();
        $before = $reader->versionFor($ctx);
        $versionQueries = DB::getQueryLog();
        DB::disableQueryLog();

        expect($before)->toBe(1)
            ->and($versionQueries)->toHaveCount(1);

        DB::table('mod_lifecycle_log')->insert(['module_name' => 'acme/mod-02']);
        expect($reader->versionFor($ctx))->toBe(2);
    } finally {
        @unlink($path);
    }
});
