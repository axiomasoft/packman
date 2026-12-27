<?php

declare(strict_types=1);

use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Packman\Filament\Exceptions\Binding\BindingAuthorizationException;
use Packman\Filament\Exceptions\Binding\InvalidBindingStateException;
use Packman\Filament\Forms\BindingContextExpectation;
use Packman\Filament\Forms\BindingEditor;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Builder\PanelProvider;
use Packman\Panels\Contracts\Admission\PanelPolicyResolver;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Contracts\Subjects\PanelSubjectResolver;
use Packman\Panels\Data\Panel\PanelFormData;
use Packman\Panels\Data\Panel\PanelSlot;
use Packman\Panels\Data\Subjects\SubjectChain;
use Packman\Panels\Data\Subjects\SubjectNode;
use Packman\Panels\Internal\Catalogue\PanelRegistryImpl;
use Packman\Panels\Internal\Subjects\PanelFormProjection;
use Packman\Panels\Internal\Subjects\PanelSubjects;

class BindingEditorTestPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'proxy';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->label('Proxy')
            ->slots([new PanelSlot(
                'read',
                ['timeout.ms', 'strategy', 'locked.flag'],
                ['timeout.ms' => 250, 'strategy' => 'fastest', 'locked.flag' => true],
            )]);
    }
}

/**
 * @return array{
 *     editor: BindingEditor,
 *     subject: SubjectNode,
 *     state: object,
 *     originalRegistry: PanelRegistry,
 * }
 */
function bindingEditorHarness(): array
{
    $originalRegistry = app()->make(PanelRegistry::class);
    $registry = new PanelRegistryImpl(app());
    $registry->register(BindingEditorTestPanelProvider::class);
    $registry->freeze();

    $tenant = new SubjectNode('tenant-a', 'tenant', 'tenant-a');
    $user = new SubjectNode('tenant-a', 'user', 'user-1', [$tenant]);

    $state = new class
    {
        public string $editVersion = 'v-1';

        public bool $parentTamper = false;

        public bool $lockedEditable = false;

        public int|float|null $timeoutMin = null;

        public int|float|null $timeoutMax = null;

        /** @var array<string, mixed>|null */
        public ?array $binding = [
            'revision' => 2,
            'retired' => false,
            'patch' => [
                'changes' => [
                    'timeout.ms' => ['operation' => 'set', 'value' => 400],
                ],
            ],
        ];
    };

    $subjectResolver = new readonly class($tenant, $user, $state) implements PanelSubjectResolver
    {
        public function __construct(
            private SubjectNode $tenant,
            private SubjectNode $user,
            private object $state,
        ) {}

        public function resolve(SubjectNode $subject): ?SubjectChain
        {
            if ($subject->key() === $this->tenant->key()) {
                return new SubjectChain($this->tenant);
            }

            if ($subject->key() === $this->user->withoutParents()->key()) {
                $parents = $this->state->parentTamper
                    ? [new SubjectNode('tenant-a', 'tenant', 'tenant-other')]
                    : [$this->tenant];

                return new SubjectChain($this->user->withoutParents(), $parents);
            }

            return null;
        }
    };

    $policyResolver = new readonly class($state) implements PanelPolicyResolver
    {
        public function __construct(private object $state) {}

        public function canView(SubjectChain $chain, string $panelKey, string $slotKey): bool
        {
            return true;
        }

        public function canUpdate(SubjectChain $chain, string $panelKey, string $slotKey): bool
        {
            return true;
        }

        public function editVersion(string $tenantId): string
        {
            return $this->state->editVersion;
        }

        public function findBinding(SubjectChain $chain, string $panelKey, string $slotKey): ?array
        {
            return $this->state->binding;
        }

        public function resolveFields(SubjectChain $chain, PanelSlot $slot, string $panelKey): array
        {
            return [
                'timeout.ms' => [
                    'value' => 400,
                    'inherited' => false,
                    'source' => 'binding@r2',
                    'revision' => 2,
                    'minimum' => $this->state->timeoutMin,
                    'maximum' => $this->state->timeoutMax,
                    'editable' => true,
                ],
                'strategy' => ['value' => 'fastest', 'inherited' => true, 'source' => 'slot_defaults', 'revision' => 1, 'editable' => true],
                'locked.flag' => ['value' => true, 'inherited' => true, 'source' => 'slot_defaults', 'revision' => 1, 'editable' => $this->state->lockedEditable],
            ];
        }
    };

    $subjects = new PanelSubjects($subjectResolver);
    $projector = new PanelFormProjection($subjects, $policyResolver);
    $editor = new BindingEditor($registry, $projector, $subjects);

    return [
        'editor' => $editor,
        'subject' => $user,
        'state' => $state,
        'originalRegistry' => $originalRegistry,
    ];
}

it('seals AES context on open, accepts valid changes while skipping omitted disabled fields, and builds Filament components', function (): void {
    $harness = bindingEditorHarness();
    $editor = $harness['editor'];
    $subject = $harness['subject'];

    expect(BindingEditor::decodeFieldId(BindingEditor::fieldId('timeout.ms')))->toBe('timeout.ms')
        ->and(BindingEditor::decodeFieldId('zzzz'))->toBeNull();

    $projection = $editor->project('tenant-a', 'proxy', $subject, 'read');
    $components = BindingEditor::schemaComponents($projection);

    expect($components)->toHaveCount(3)
        ->and($components[1])->toBeInstanceOf(Section::class);

    $opened = $editor->open('tenant-a', 'proxy', $subject, 'read', 'target-1', 7, $projection);
    $timeoutId = BindingEditor::fieldId('timeout.ms');
    $strategyId = BindingEditor::fieldId('strategy');
    $lockedId = BindingEditor::fieldId('locked.flag');

    expect($opened['context'])->not->toBe('')
        ->and($opened['fields'][$timeoutId]['mode'])->toBe('set')
        ->and($opened['fields'][$timeoutId]['value'])->toBe(400)
        ->and($opened['fields'][$strategyId]['mode'])->toBe('inherit');

    // Simulate Filament omitting non-editable disabled fields from dehydrated payload.
    unset($opened['fields'][$lockedId]);
    $opened['fields'][$strategyId] = ['mode' => 'set', 'value' => 'round_robin'];
    $opened['fields'][$timeoutId] = ['mode' => 'null', 'value' => null];
    $opened['reason'] = 'Tuned routing strategy';

    $captured = null;
    $editor->save(
        $opened,
        'tenant-a',
        function (array $prepared) use (&$captured): void {
            $captured = $prepared;
        },
        ['timeout.ms' => ['nullable' => true]],
    );

    expect($captured)->not->toBeNull()
        ->and($captured['reason'])->toBe('Tuned routing strategy')
        ->and($captured['authority_version'])->toBe(7)
        ->and($captured['changes'])->toBe([
            'timeout.ms' => ['operation' => 'set', 'value' => null],
            'strategy' => ['operation' => 'set', 'value' => 'round_robin'],
        ]);
});

it('refuses cross-tenant, tampered ciphertext, and non-editable field modifications', function (): void {
    $harness = bindingEditorHarness();
    $editor = $harness['editor'];
    $subject = $harness['subject'];

    expect(fn () => $editor->project('tenant-other', 'proxy', $subject, 'read'))
        ->toThrow(BindingAuthorizationException::class);

    $opened = $editor->open('tenant-a', 'proxy', $subject, 'read', 'target-1');
    $opened['reason'] = 'Attempt tamper';

    expect(fn () => $editor->save(['context' => 'corrupted', 'fields' => []], 'tenant-a', static function (): void {}))
        ->toThrow(BindingAuthorizationException::class);

    expect(fn () => $editor->save($opened, 'tenant-other', static function (): void {}))
        ->toThrow(BindingAuthorizationException::class);

    $tamperedNonEditable = $opened;
    $tamperedNonEditable['fields'][BindingEditor::fieldId('locked.flag')] = ['mode' => 'set', 'value' => false];

    expect(fn () => $editor->save($tamperedNonEditable, 'tenant-a', static function (): void {}))
        ->toThrow(BindingAuthorizationException::class, 'not editable');
});

it('applies numeric bounds while still accepting a nullable value', function (): void {
    $harness = bindingEditorHarness();
    $editor = $harness['editor'];
    $opened = $editor->open('tenant-a', 'proxy', $harness['subject'], 'read', 'target-1');
    $opened['reason'] = 'Update timeout';
    $key = BindingEditor::fieldId('timeout.ms');
    $rules = ['timeout.ms' => ['nullable' => true, 'minimum' => 100, 'maximum' => 500]];

    $opened['fields'][$key] = ['mode' => 'set', 'value' => 501];
    expect(fn () => $editor->prepareSave($opened, 'tenant-a', $rules))
        ->toThrow(InvalidBindingStateException::class, 'above the maximum');

    $opened['fields'][$key]['value'] = null;
    expect($editor->prepareSave($opened, 'tenant-a', $rules)['changes']['timeout.ms'])
        ->toBe(['operation' => 'set', 'value' => null]);
});

it('converts stale editVersion and unexpected fields into ValidationException', function (): void {
    $harness = bindingEditorHarness();
    $editor = $harness['editor'];
    $subject = $harness['subject'];

    $opened = $editor->open('tenant-a', 'proxy', $subject, 'read', 'target-1');
    $opened['reason'] = 'Stale attempt';

    $badKey = $opened;
    $badKey['fields'][BindingEditor::fieldId('unknown.setting')] = ['mode' => 'set', 'value' => 1];
    expect(fn () => $editor->save($badKey, 'tenant-a', static function (): void {}))
        ->toThrow(ValidationException::class);

    $harness['state']->editVersion = 'v-2';
    expect(fn () => $editor->save($opened, 'tenant-a', static function (): void {}))
        ->toThrow(ValidationException::class);
});

it('rejects pre-projected tenant mismatch, mismatched projection panel/slot, and empty editVersion', function (): void {
    $harness = bindingEditorHarness();
    $editor = $harness['editor'];
    $subject = $harness['subject'];
    $projection = $editor->project('tenant-a', 'proxy', $subject, 'read');

    // Passing pre-computed $projection must still enforce tenant check in open().
    expect(fn () => $editor->open('tenant-other', 'proxy', $subject, 'read', 'target-1', 0, $projection))
        ->toThrow(BindingAuthorizationException::class, 'another tenant');

    // Pre-computed projection with mismatched panel or slot is rejected.
    $wrongPanelProjection = new PanelFormData('other-panel', 'read', $projection->binding, $projection->fields, null, 'v-1');
    expect(fn () => $editor->open('tenant-a', 'proxy', $subject, 'read', 'target-1', 0, $wrongPanelProjection))
        ->toThrow(BindingAuthorizationException::class, 'panel or slot');

    $wrongSlotProjection = new PanelFormData('proxy', 'write', $projection->binding, $projection->fields, null, 'v-1');
    expect(fn () => $editor->open('tenant-a', 'proxy', $subject, 'read', 'target-1', 0, $wrongSlotProjection))
        ->toThrow(BindingAuthorizationException::class, 'panel or slot');

    // Null or empty editVersion fails closed in open() and prepareSave().
    $nullVersionProjection = new PanelFormData('proxy', 'read', $projection->binding, $projection->fields, null, null);
    expect(fn () => $editor->open('tenant-a', 'proxy', $subject, 'read', 'target-1', 0, $nullVersionProjection))
        ->toThrow(InvalidBindingStateException::class, 'edit version');

    $opened = $editor->open('tenant-a', 'proxy', $subject, 'read', 'target-1');
    $opened['reason'] = 'Empty live edit version';
    $harness['state']->editVersion = '';

    expect(fn () => $editor->prepareSave($opened, 'tenant-a'))
        ->toThrow(InvalidBindingStateException::class, 'edit version');
});

it('enforces ancestor policy clamping intersection and rejects non-scalar or non-finite values', function (): void {
    $harness = bindingEditorHarness();
    $harness['state']->timeoutMin = 200;
    $harness['state']->timeoutMax = 450;

    $editor = $harness['editor'];
    $opened = $editor->open('tenant-a', 'proxy', $harness['subject'], 'read', 'target-1');
    $opened['reason'] = 'Bounds check';
    $key = BindingEditor::fieldId('timeout.ms');
    $strategyKey = BindingEditor::fieldId('strategy');

    // Omitting $descriptorRules must NOT bypass ancestor policy clamping (200..450).
    $aboveAncestorMax = $opened;
    $aboveAncestorMax['fields'][$key] = ['mode' => 'set', 'value' => 500];
    expect(fn () => $editor->prepareSave($aboveAncestorMax, 'tenant-a'))
        ->toThrow(InvalidBindingStateException::class, 'above the maximum');

    $belowAncestorMin = $opened;
    $belowAncestorMin['fields'][$key] = ['mode' => 'set', 'value' => 150];
    expect(fn () => $editor->prepareSave($belowAncestorMin, 'tenant-a'))
        ->toThrow(InvalidBindingStateException::class, 'below the minimum');

    // Wider $descriptorRules (50..1000) still intersects with ancestor bounds (200..450).
    expect(fn () => $editor->prepareSave($aboveAncestorMax, 'tenant-a', ['timeout.ms' => ['minimum' => 50, 'maximum' => 1000]]))
        ->toThrow(InvalidBindingStateException::class, 'above the maximum');

    // Narrower $descriptorRules (250..420) tightens further.
    $belowDescriptorMin = $opened;
    $belowDescriptorMin['fields'][$key] = ['mode' => 'set', 'value' => 220];
    expect(fn () => $editor->prepareSave($belowDescriptorMin, 'tenant-a', ['timeout.ms' => ['minimum' => 250, 'maximum' => 420]]))
        ->toThrow(InvalidBindingStateException::class, 'below the minimum');

    // Reject nested arrays, objects, INF, and NAN.
    foreach ([['nested' => 1], new stdClass, INF, -INF, NAN] as $badValue) {
        $badPayload = $opened;
        $badPayload['fields'][$strategyKey] = ['mode' => 'set', 'value' => $badValue];

        expect(fn () => $editor->prepareSave($badPayload, 'tenant-a'))
            ->toThrow(InvalidBindingStateException::class);
    }
});

it('verifies context purpose, expiry TTL, and caller BindingContextExpectation constraints', function (): void {
    $harness = bindingEditorHarness();
    $editor = $harness['editor'];
    $subject = $harness['subject'];

    // Wrong-purpose ciphertext is refused.
    $wrongPurpose = Crypt::encryptString(json_encode([
        'purpose' => 'other.subsystem.v1',
        'issued_at' => time(),
        'tenant' => 'tenant-a',
        'type' => 'user',
        'id' => 'user-1',
        'target' => 'target-1',
        'panel' => 'proxy',
        'slot' => 'read',
        'revision' => 2,
        'edit_version' => 'v-1',
        'chain' => ['tenant:tenant-a', 'user:user-1'],
        'authority_version' => 0,
    ], JSON_THROW_ON_ERROR));

    expect(fn () => $editor->prepareSave(['context' => $wrongPurpose, 'fields' => [], 'reason' => 'ok'], 'tenant-a'))
        ->toThrow(BindingAuthorizationException::class);

    // Expired context is refused.
    $expired = Crypt::encryptString(json_encode([
        'purpose' => 'packman.filament.binding_editor.v1',
        'issued_at' => time() - 90_000,
        'tenant' => 'tenant-a',
        'type' => 'user',
        'id' => 'user-1',
        'target' => 'target-1',
        'panel' => 'proxy',
        'slot' => 'read',
        'revision' => 2,
        'edit_version' => 'v-1',
        'chain' => ['tenant:tenant-a', 'user:user-1'],
        'authority_version' => 0,
    ], JSON_THROW_ON_ERROR));

    expect(fn () => $editor->prepareSave(['context' => $expired, 'fields' => [], 'reason' => 'ok'], 'tenant-a'))
        ->toThrow(BindingAuthorizationException::class, 'expired');

    // Valid context with actorId satisfies matching expectation and rejects mismatches.
    $opened = $editor->open('tenant-a', 'proxy', $subject, 'read', 'target-1', 7, actorId: 'actor-9');
    $opened['reason'] = 'Bound expectation check';

    $prepared = $editor->prepareSave(
        $opened,
        'tenant-a',
        expectation: new BindingContextExpectation(
            panelId: 'proxy',
            slotKey: 'read',
            targetId: 'target-1',
            subjectId: 'user-1',
            subjectType: 'user',
            actorId: 'actor-9',
            authorityVersion: 7,
            maxAgeSeconds: 300,
        ),
    );
    expect($prepared['actor_id'])->toBe('actor-9');

    $mismatches = [
        new BindingContextExpectation(panelId: 'other'),
        new BindingContextExpectation(slotKey: 'write'),
        new BindingContextExpectation(targetId: 'target-2'),
        new BindingContextExpectation(subjectId: 'user-2'),
        new BindingContextExpectation(actorId: 'actor-other'),
        new BindingContextExpectation(authorityVersion: 8),
    ];

    foreach ($mismatches as $expectation) {
        expect(fn () => $editor->prepareSave($opened, 'tenant-a', expectation: $expectation))
            ->toThrow(BindingAuthorizationException::class);
    }
});

it('resolves the subject chain only once during open() and once during prepareSave()', function (): void {
    $registry = new PanelRegistryImpl(app());
    $registry->register(BindingEditorTestPanelProvider::class);
    $registry->freeze();

    $tenant = new SubjectNode('tenant-a', 'tenant', 'tenant-a');
    $user = new SubjectNode('tenant-a', 'user', 'user-1', [$tenant]);
    $resolveCalls = 0;

    $subjectResolver = new class($tenant, $user, $resolveCalls) implements PanelSubjectResolver
    {
        public function __construct(
            private readonly SubjectNode $tenant,
            private readonly SubjectNode $user,
            private int &$calls,
        ) {}

        public function resolve(SubjectNode $subject): ?SubjectChain
        {
            $this->calls++;

            if ($subject->key() === $this->tenant->key()) {
                return new SubjectChain($this->tenant);
            }

            if ($subject->key() === $this->user->withoutParents()->key()) {
                return new SubjectChain($this->user->withoutParents(), [$this->tenant]);
            }

            return null;
        }
    };

    $policyResolver = new class implements PanelPolicyResolver
    {
        public function canView(SubjectChain $chain, string $panelKey, string $slotKey): bool
        {
            return true;
        }

        public function canUpdate(SubjectChain $chain, string $panelKey, string $slotKey): bool
        {
            return true;
        }

        public function editVersion(string $tenantId): string
        {
            return 'v-1';
        }

        public function findBinding(SubjectChain $chain, string $panelKey, string $slotKey): ?array
        {
            return null;
        }

        public function resolveFields(SubjectChain $chain, PanelSlot $slot, string $panelKey): array
        {
            return [
                'timeout.ms' => ['value' => 250, 'inherited' => true, 'source' => 'slot_defaults', 'revision' => 1, 'editable' => true],
                'strategy' => ['value' => 'fastest', 'inherited' => true, 'source' => 'slot_defaults', 'revision' => 1, 'editable' => true],
                'locked.flag' => ['value' => true, 'inherited' => true, 'source' => 'slot_defaults', 'revision' => 1, 'editable' => false],
            ];
        }
    };

    $subjects = new PanelSubjects($subjectResolver);
    $projector = new PanelFormProjection($subjects, $policyResolver);
    $editor = new BindingEditor($registry, $projector, $subjects);

    $opened = $editor->open('tenant-a', 'proxy', $user, 'read', 'target-1');
    // PanelSubjects resolves leaf + 1 ancestor = 2 resolver calls for 1 PanelSubjects::resolve() (previously 4 for 2 calls).
    expect($resolveCalls)->toBe(2);

    $opened['reason'] = 'Single chain resolve check';
    $editor->prepareSave($opened, 'tenant-a');
    expect($resolveCalls)->toBe(4);
});
