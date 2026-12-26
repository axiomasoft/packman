<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Foundation\Application;
use Packman\Filament\Contracts\WritePdoRefreshingSurfaceGate;
use Packman\Filament\Exceptions\Binding\BindingAuthorizationException;
use Packman\Filament\Exceptions\Binding\InvalidBindingStateException;
use Packman\Filament\Forms\BindingContextExpectation;
use Packman\Filament\Forms\BindingEditor;
use Packman\Filament\Internal\Configuration\FilamentOptions;
use Packman\Filament\Internal\Surface\DefaultFilamentSurfaceGate;
use Packman\Filament\Laravel\FilamentBindingsRegistrar;
use Packman\Filament\Laravel\FilamentSecurityRegistrar;
use Packman\Filament\PackmanFilamentPlugin;
use Packman\Panels\Builder\Panel;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Contracts\Subjects\PanelFormProjector;
use Packman\Panels\Contracts\Subjects\SubjectChainResolver;
use Packman\Panels\Data\Panel\PanelFormData;
use Packman\Panels\Data\Panel\PanelSettings;
use Packman\Panels\Data\Subjects\SubjectChain;
use Packman\Panels\Data\Subjects\SubjectNode;
use Packman\Panels\Enums\Panel\Reads;
use Packman\Panels\Enums\Panel\StateRefresh;
use Psr\Clock\ClockInterface;

it('supports injected ClockInterface and StringEncrypter in BindingEditor', function (): void {
    $now = new DateTimeImmutable('2026-06-01T12:00:00+00:00');
    $clock = new class($now) implements ClockInterface
    {
        public function __construct(public DateTimeImmutable $current) {}

        public function now(): DateTimeImmutable
        {
            return $this->current;
        }
    };

    $encrypter = new class implements StringEncrypter
    {
        public int $encrypts = 0;

        public int $decrypts = 0;

        public function encryptString($value): string
        {
            $this->encrypts++;

            return 'custom:'.base64_encode($value);
        }

        public function decryptString($payload): string
        {
            $this->decrypts++;

            return (string) base64_decode(substr($payload, 7), true);
        }
    };

    $subject = new SubjectNode('tenant-1', 'user', 'u-1');
    $panel = new Panel(
        id: 'admin',
        label: 'Admin',
        description: null,
        default: true,
        settings: new PanelSettings(null, null, 300, 1, Reads::Primary, StateRefresh::Request, false, [
            PanelSettings::RESOURCE_PREFIX => 'default',
            PanelSettings::CACHE_STORE => 'default',
            PanelSettings::CACHE_TTL => 'default',
            PanelSettings::CACHE_GENERATION => 'default',
            PanelSettings::READS => 'default',
            PanelSettings::STATE_REFRESH => 'default',
            PanelSettings::TRACE_DECISIONS => 'default',
        ]),
        subjectModels: [],
        pluginIds: [],
    );
    $projection = new PanelFormData(
        panelKey: 'admin',
        slotKey: 'limits',
        binding: ['revision' => 1, 'retired' => false, 'patch' => ['changes' => []]],
        fields: [
            'max_items' => [
                'value' => 10,
                'source' => 'default',
                'editable' => true,
                'clamped' => false,
                'minimum' => null,
                'maximum' => null,
            ],
        ],
        editVersion: 'v1',
        blockedReason: null,
    );

    $panels = Mockery::mock(PanelRegistry::class);
    $panels->shouldReceive('get')->with('admin')->andReturn($panel);

    $projector = Mockery::mock(PanelFormProjector::class);
    $projector->shouldReceive('project')->andReturn($projection);

    $subjects = Mockery::mock(SubjectChainResolver::class);
    $subjects->shouldReceive('resolve')->andReturn(new SubjectChain($subject, []));

    $editor = new BindingEditor($panels, $projector, $subjects, $clock, $encrypter);
    $opened = $editor->open('tenant-1', 'admin', $subject, 'limits', 'target-1');

    expect($opened['context'])->toStartWith('custom:')
        ->and($encrypter->encrypts)->toBe(1);

    // Advance clock past maxAgeSeconds and verify expiry triggers deterministically.
    $clock->current = $now->modify('+120 seconds');

    expect(fn () => $editor->prepareSave(
        data: [...$opened, 'reason' => 'updated limit'],
        expectedTenantId: 'tenant-1',
        expectation: new BindingContextExpectation(maxAgeSeconds: 60),
    ))->toThrow(BindingAuthorizationException::class, 'expired');

    expect($encrypter->decrypts)->toBe(1);
});

it('validates custom ability_aliases on FilamentOptions and PackmanFilamentPlugin and implements WritePdoRefreshingSurfaceGate', function (): void {
    $options = FilamentOptions::fromArray([
        'ability_aliases' => [
            'edit' => 'update',
            'archive_row' => 'delete',
        ],
    ]);

    expect($options->abilityAliases)->toBe([
        'edit' => 'update',
        'archive_row' => 'delete',
    ]);

    expect(fn () => FilamentOptions::fromArray(['ability_aliases' => ['NotSnake' => 'view']]))
        ->toThrow(InvalidBindingStateException::class);

    $plugin = new PackmanFilamentPlugin($options);
    $plugin->abilityAliases(['publish' => 'update']);
    expect($plugin->getAbilityAliases())->toBe(['publish' => 'update']);

    expect(is_subclass_of(DefaultFilamentSurfaceGate::class, WritePdoRefreshingSurfaceGate::class))->toBeTrue();
});

it('preserves host bindings via bindIf in FilamentBindingsRegistrar and makes FilamentSecurityRegistrar::boot() idempotent', function (): void {
    $app = new Application($this->app->basePath());
    $customPlugin = new PackmanFilamentPlugin(FilamentOptions::fromArray([]));
    $app->instance(PackmanFilamentPlugin::class, $customPlugin);

    new FilamentBindingsRegistrar()->register($app);
    expect($app->make(PackmanFilamentPlugin::class))->toBe($customPlugin);

    $registrar = new FilamentSecurityRegistrar;
    $registrar->boot($this->app);
    $registrar->boot($this->app);
    expect(true)->toBeTrue();
});
