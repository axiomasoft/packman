<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Context\Data\ScopeRef;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Foundation\Internal\SystemClock;
use Packman\Panels\Internal\Configuration\PanelsOptions;
use Packman\Panels\SavedViews\Contracts\ViewAccessPolicy;
use Packman\Panels\SavedViews\Contracts\ViewSchemaProvider;
use Packman\Panels\SavedViews\Data\SaveViewInput;
use Packman\Panels\SavedViews\Data\ViewAction;
use Packman\Panels\SavedViews\Data\ViewContext;
use Packman\Panels\SavedViews\Data\ViewField;
use Packman\Panels\SavedViews\Data\ViewSchema;
use Packman\Panels\SavedViews\Data\ViewScope;
use Packman\Panels\SavedViews\Data\ViewSubject;
use Packman\Panels\SavedViews\Internal\SqlSavedViewRepository;
use Packman\Panels\SavedViews\Internal\ViewConfigValidator;

beforeEach(function (): void {
    $this->migrateSchemaSets(['axiomasoft/packman-panels:tenant']);
});

it('preserves composite scope_key strings across legacy rows, global views, and multiple owners sharing a UUID workspace', function (): void {
    $policy = new class implements ViewAccessPolicy
    {
        public function allows(ViewContext $context, ViewAction $action, ViewSubject $subject): bool
        {
            return true;
        }
    };
    $schema = new ViewSchema('neutral/1', 'lab.sample', [
        new ViewField('name', 'string', ['eq', 'ne', 'in', 'is_null'], true, true, true, true, 'name'),
    ]);
    $schemas = new readonly class($schema) implements ViewSchemaProvider
    {
        public function __construct(private ViewSchema $schema) {}

        public function schema(ViewContext $context, string $entityHandle): ViewSchema
        {
            return $this->schema;
        }
    };

    $repository = new SqlSavedViewRepository(
        schemas: $schemas,
        policy: $policy,
        validator: new ViewConfigValidator,
        options: PanelsOptions::fromArray([]),
        database: resolve('db'),
        clock: new SystemClock,
    );

    $config = JsonDocuments::capture([
        'version' => 'saved-view/1',
        'filters' => null,
        'sorts' => [],
        'columns' => ['name'],
        'groupBy' => null,
        'presentation' => [],
    ]);

    // 1) Legacy integer-string workspace row inserted prior to UUID workspaces.
    $legacyCtx = new ViewContext(new ScopeRef('account'), 'user', 'legacy-user');
    $legacyScope = new ViewScope('lab.sample', '42', 'user', 'legacy-user');
    $legacyView = $repository->save($legacyCtx, new SaveViewInput(null, '', $legacyScope, 'table', ['en' => 'Legacy'], $config));

    // 2) Global view (null workspace, null ownerKind, null ownerId).
    $globalScope = new ViewScope('lab.sample', null, null, null);
    $globalView = $repository->save($legacyCtx, new SaveViewInput(null, '', $globalScope, 'table', ['en' => 'Global'], $config));

    // 3) Two distinct owners sharing the exact same UUID workspace.
    $workspaceUuid = (string) Str::uuid7();
    $ownerACtx = new ViewContext(new ScopeRef('account'), 'user', 'owner-a');
    $ownerAScope = new ViewScope('lab.sample', $workspaceUuid, 'user', 'owner-a');
    $ownerAView = $repository->save($ownerACtx, new SaveViewInput(null, '', $ownerAScope, 'table', ['en' => 'Owner A'], $config));

    $ownerBCtx = new ViewContext(new ScopeRef('account'), 'user', 'owner-b');
    $ownerBScope = new ViewScope('lab.sample', $workspaceUuid, 'user', 'owner-b');
    $ownerBView = $repository->save($ownerBCtx, new SaveViewInput(null, '', $ownerBScope, 'table', ['en' => 'Owner B'], $config));

    $rows = DB::table('sys_saved_views')->get()->keyBy('id');

    expect($rows[$legacyView->id]->scope_key)->toBe('10:lab.sample;2:42;4:user;11:legacy-user;')
        ->and($rows[$globalView->id]->scope_key)->toBe('10:lab.sample;N;N;N;')
        ->and($rows[$ownerAView->id]->scope_key)->toBe('10:lab.sample;'.strlen($workspaceUuid).':'.$workspaceUuid.';4:user;7:owner-a;')
        ->and($rows[$ownerBView->id]->scope_key)->toBe('10:lab.sample;'.strlen($workspaceUuid).':'.$workspaceUuid.';4:user;7:owner-b;')
        ->and($ownerAView->isDefault)->toBeTrue()
        ->and($ownerBView->isDefault)->toBeTrue()
        ->and($repository->viewsFor($ownerACtx, $ownerAScope))->toHaveCount(1)
        ->and($repository->viewsFor($ownerBCtx, $ownerBScope))->toHaveCount(1)
        ->and($repository->viewsFor($legacyCtx, $globalScope))->toHaveCount(1)
        ->and($repository->viewsFor($legacyCtx, $legacyScope))->toHaveCount(1);
});
