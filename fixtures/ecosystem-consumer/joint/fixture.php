<?php

declare(strict_types=1);

namespace PackmanEcosystemFixture;

use CoreX\Context\Data\AccountRef;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use CoreX\Tenancy\Runtime\Contracts\AccountIsolationMapper;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\Selection;
use Tenant\Enums\ContextKind;

require_once __DIR__.'/HostResolver.php';

final class DemoAccounts implements AccountIsolationMapper
{
    public function selection(AccountRef $account, ?WorkspaceRef $workspace = null): Selection
    {
        if (! in_array($account->id, ['demo-a', 'demo-b'], true) || $workspace !== null) {
            throw new LogicException('Unknown fixture account');
        }

        return Selection::single(new IsolationIdentity('org', $account->id));
    }

    public function context(ContextState $state): ?TenantContext
    {
        if ($state->kind !== ContextKind::Active) {
            return null;
        }
        $id = $state->context->identity->id;

        return new TenantContext(new AccountRef($id, $id, 'active', [], []));
    }
}

final class FixtureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app['config']->set('packman.schema.auto_load_migrations', false);
        $this->app['config']->set('cache.default', 'array');
        $this->app->singleton(ContextResolver::class, HostResolver::class);
        $this->app->singleton(AccountIsolationMapper::class, DemoAccounts::class);
    }
}
