<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Packman\Context\Data\ScopeRef;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Foundation\Internal\SystemClock;
use Packman\Panels\Exceptions\SavedViews\SavedViewException;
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

it('executes ViewAccessPolicy outside DB transaction for delete and setDefault and revalidates scope under lock', function (): void {
    $recordedLevels = [];

    // Models strict AzGuard authority_transaction invariant: throws if invoked with DB::transactionLevel() > 0.
    $strictPreTxPolicy = new class($recordedLevels) implements ViewAccessPolicy
    {
        /** @param list<array{action: string, level: int}> $recordedLevels */
        public function __construct(private array &$recordedLevels) {}

        public function allows(ViewContext $context, ViewAction $action, ViewSubject $subject): bool
        {
            $level = DB::transactionLevel();
            $this->recordedLevels[] = ['action' => $action->value, 'level' => $level];

            if ($level !== 0) {
                throw new RuntimeException('authority_transaction: authorization must run before opening DB transaction');
            }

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
        policy: $strictPreTxPolicy,
        validator: new ViewConfigValidator,
        options: PanelsOptions::fromArray([]),
        database: resolve('db'),
        clock: new SystemClock,
    );

    $context = new ViewContext(new ScopeRef('account'), 'user', 'actor-1');
    $scope = new ViewScope('lab.sample', 'ws-1', 'user', 'actor-1');
    $config = JsonDocuments::capture([
        'version' => 'saved-view/1',
        'filters' => null,
        'sorts' => [],
        'columns' => ['name'],
        'groupBy' => null,
        'presentation' => [],
    ]);

    $first = $repository->save($context, new SaveViewInput(null, '', $scope, 'table', ['en' => 'First'], $config));
    $second = $repository->save($context, new SaveViewInput(null, '', $scope, 'table', ['en' => 'Second'], $config));

    $promoted = $repository->setDefault($context, $second->id);
    expect($promoted->isDefault)->toBeTrue();

    $repository->delete($context, $second->id);
    expect($repository->viewsFor($context, $scope))->toHaveCount(1);

    // Mutate scope_key between pre-TX authorize() and locked row read to verify scope revalidation under lock.
    $scopeDriftPolicy = new class($first->id) implements ViewAccessPolicy
    {
        private int $driftCount = 0;

        public function __construct(private readonly string $viewId) {}

        public function allows(ViewContext $context, ViewAction $action, ViewSubject $subject): bool
        {
            expect(DB::transactionLevel())->toBe(0);

            if (in_array($action, [ViewAction::SetDefault, ViewAction::Delete], true)) {
                $this->driftCount++;
                $driftedKey = 'drifted-scope-key-'.$this->driftCount;
                DB::table('sys_saved_view_scopes')->insertOrIgnore([
                    'entity_code' => 'lab.sample',
                    'scope_key' => $driftedKey,
                ]);
                DB::table('sys_saved_views')->where('id', $this->viewId)->update([
                    'scope_key' => $driftedKey,
                    'default_scope_key' => $driftedKey,
                    'owner_id' => 'actor-'.$this->driftCount,
                ]);
            }

            return true;
        }
    };

    $driftingRepo = new SqlSavedViewRepository(
        schemas: $schemas,
        policy: $scopeDriftPolicy,
        validator: new ViewConfigValidator,
        options: PanelsOptions::fromArray([]),
        database: resolve('db'),
        clock: new SystemClock,
    );

    expect(fn (): mixed => $driftingRepo->setDefault($context, $first->id))
        ->toThrow(SavedViewException::class, 'conflict')
        ->and(fn (): mixed => $driftingRepo->delete($context, $first->id))
        ->toThrow(SavedViewException::class, 'conflict')
        ->and($recordedLevels)->toBe([
            ['action' => 'create', 'level' => 0],
            ['action' => 'create', 'level' => 0],
            ['action' => 'setDefault', 'level' => 0],
            ['action' => 'delete', 'level' => 0],
            ['action' => 'read', 'level' => 0],
        ]);
});
