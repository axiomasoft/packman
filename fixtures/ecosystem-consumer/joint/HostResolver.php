<?php

declare(strict_types=1);

namespace PackmanEcosystemFixture;

use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;

final class HostResolver implements ContextResolver
{
    public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
    {
        if ($selection->mode === IsolationMode::Central) {
            return new ResolvedIsolation(ContextState::central(), new FacetBindings([]));
        }

        return new ResolvedIsolation(
            ContextState::active(new IsolationContext(
                $selection->mode,
                $selection->identity,
                $selection->expectedProfile,
                new BindingExpectation($selection->identity->id, '1', '1'),
            )),
            new FacetBindings([]),
        );
    }
}
