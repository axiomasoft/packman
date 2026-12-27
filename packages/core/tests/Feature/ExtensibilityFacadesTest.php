<?php

declare(strict_types=1);

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Foundation\Application;
use Packman\Config\ConfigCompiler;
use Packman\Config\ConfigDefinitionsCache;
use Packman\Config\Contracts\CompileContextContributor;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Contracts\RuntimeConfigCheck;
use Packman\Config\Contracts\SettingsLookup;
use Packman\Config\Data\CompileContext;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Config\Laravel\ConfigSectionRegistration;
use Packman\Config\Laravel\RuntimeConfigGate;
use Packman\Errors\Contracts\ErrorCode;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Data\ProblemDefinition;
use Packman\Errors\Data\ProblemSource;
use Packman\Errors\Enums\CoreErrorCode;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\ProblemCatalog;
use Packman\PackmanServiceProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

enum ExtFixtureErrorCode: string implements ErrorCode
{
    case Rejected = 'ext.rejected';

    public function value(): string
    {
        return $this->value;
    }
}

final readonly class ExtCompiledSettings
{
    public function __construct(
        public string $env,
        public bool $allowUnsafe,
        public string $endpoint,
    ) {}
}

final readonly class ExtConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'ext';
    }

    public function settingsClass(): string
    {
        return ExtCompiledSettings::class;
    }

    public function compile(ConfigReader $reader): object
    {
        return new ExtCompiledSettings(
            env: $reader->context()->environment,
            allowUnsafe: $reader->context()->allowUnsafe,
            endpoint: $reader->string('endpoint', 'https://default.test'),
        );
    }
}

it('compiles configuration and caches definitions via pure-PHP ConfigCompiler and ConfigDefinitionsCache', function (): void {
    $compiler = new ConfigCompiler;
    $context = new CompileContext('testing', 'sqlite', ['sqlite'], null, false);
    $lookup = $compiler->compile(
        [new ExtConfigSection],
        ['ext' => ['endpoint' => 'https://api.acme.test']],
        $context,
    );

    /** @var ExtCompiledSettings $settings */
    $settings = $lookup->get(ExtCompiledSettings::class);
    expect($settings->endpoint)->toBe('https://api.acme.test')
        ->and($settings->env)->toBe('testing');

    $cacheFile = sys_get_temp_dir().'/packman-core-cache-'.bin2hex(random_bytes(6)).'.php';

    try {
        $cache = new ConfigDefinitionsCache($cacheFile, packagePrefixes: ['axiomasoft/packman', 'acme/']);
        $fingerprint = $cache->computeFingerprint(
            ['ext' => ['endpoint' => 'https://api.acme.test']],
            [ExtConfigSection::class],
            $context,
        );
        $cache->write($settings, $fingerprint);

        $restored = $cache->read($fingerprint);
        expect($restored)->toBeInstanceOf(ExtCompiledSettings::class)
            ->and($restored->endpoint)->toBe('https://api.acme.test');
    } finally {
        @unlink($cacheFile);
    }
});

it('compiles ProblemRegistry via ProblemCatalog without hardcoded axiomasoft vendor fallback', function (): void {
    $provider = new readonly class implements ProblemDefinitionProvider
    {
        public function definitions(): iterable
        {
            yield new ProblemDefinition(
                code: ExtFixtureErrorCode::Rejected,
                type: 'urn:acme:problem:ext.rejected',
                defaultStatus: 422,
                title: 'Rejected.',
                retryable: false,
                category: ErrorCategory::Validation,
            );
        }
    };

    $explicit = ProblemCatalog::compile([
        ProblemCatalog::coreSource('urn:acme:problem:'),
        new ProblemSource(owner: 'ext', provider: $provider, package: 'acme/billing'),
    ], urnPrefix: 'urn:acme:problem:');

    expect($explicit->owner(CoreErrorCode::InternalError))->toBe('axiomasoft/packman')
        ->and($explicit->owner(ExtFixtureErrorCode::Rejected))->toBe('acme/billing');

    $withoutPackage = ProblemCatalog::compile([
        new ProblemSource(owner: 'ext', provider: $provider),
    ], urnPrefix: 'urn:acme:problem:');

    expect($withoutPackage->owner(ExtFixtureErrorCode::Rejected))->toBe('ext');
});

it('applies tagged CompileContextContributor instances before compiling configuration sections', function (): void {
    $app = new Application($this->app->basePath());
    $app->instance('env', 'production');
    $app->instance('config', new ConfigRepository([
        'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite']]],
        'ext' => ['endpoint' => 'https://contributed.test'],
    ]));
    $app->register(EventServiceProvider::class);
    $app->register(PackmanServiceProvider::class);

    ConfigSectionRegistration::register($app, ExtConfigSection::class);

    $app->instance('test.context.contributor', new class implements CompileContextContributor
    {
        public function contribute(CompileContext $context): CompileContext
        {
            return new CompileContext(
                environment: 'staging-contributed',
                defaultConnection: $context->defaultConnection,
                connections: $context->connections,
                userModelFallback: $context->userModelFallback,
                allowUnsafe: true,
            );
        }
    });
    $app->tag(['test.context.contributor'], CompileContextContributor::class);

    $app->boot();

    /** @var ExtCompiledSettings $settings */
    $settings = $app->make(SettingsLookup::class)->get(ExtCompiledSettings::class);
    expect($settings->env)->toBe('staging-contributed')
        ->and($settings->allowUnsafe)->toBeTrue()
        ->and($settings->endpoint)->toBe('https://contributed.test');
});

it('honors RuntimeConfigGate::allowBuildCommand and packman.runtime_gate.build_commands', function (): void {
    $app = new Application($this->app->basePath());
    $app->instance('env', 'production');
    $app->instance('config', new ConfigRepository([
        'packman' => [
            'runtime_gate' => [
                'build_commands' => ['acme:assets:build'],
            ],
        ],
    ]));
    $app->register(EventServiceProvider::class);
    $app->instance('test.runtime.check', new class implements RuntimeConfigCheck
    {
        public function violations(bool $production): array
        {
            return ['runtime secret missing'];
        }
    });
    $app->tag(['test.runtime.check'], RuntimeConfigCheck::class);

    RuntimeConfigGate::allowBuildCommand($app, 'acme:compile');
    RuntimeConfigGate::install($app);

    $events = $app->make('events');
    $events->dispatch(new CommandStarting('acme:compile', new ArrayInput([]), new NullOutput));
    $events->dispatch(new CommandStarting('acme:assets:build', new ArrayInput([]), new NullOutput));

    expect(fn () => $events->dispatch(new CommandStarting('acme:serve', new ArrayInput([]), new NullOutput)))
        ->toThrow(InvalidConfiguration::class, 'runtime secret missing');
});

it('keeps packages/core/src/Doctor/Internal free of Illuminate imports', function (): void {
    $dir = dirname(__DIR__, 2).'/src/Doctor/Internal';
    $files = glob($dir.'/*.php');
    expect($files)->toBeArray()->not->toBeEmpty();

    foreach ($files as $file) {
        $contents = (string) file_get_contents($file);
        expect($contents)->not->toContain('Illuminate\\');
    }
});
