<?php

declare(strict_types=1);

use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Errors\Data\ProblemDefinition;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Panels\Enums\PanelErrorCode;
use Packman\Testkit\Concerns\Assertions\AssertsRegisteredErrors;

uses(AssertsRegisteredErrors::class);

it('registers all PanelErrorCode cases in the booted ProblemRegistry', function (): void {
    $registry = $this->app->make(ProblemRegistry::class);

    $this->assertAllErrorCodesRegistered($registry, PanelErrorCode::class);

    $unknown = $registry->fromWire('panels.unknown_panel');

    expect($unknown)->toBeInstanceOf(ProblemDefinition::class)
        ->and($unknown->code)->toBe(PanelErrorCode::UnknownPanel)
        ->and($unknown->type)->toBe('urn:packman:problem:panels.unknown_panel')
        ->and($unknown->defaultStatus)->toBe(404)
        ->and($unknown->category)->toBe(ErrorCategory::NotFound)
        ->and($registry->owner(PanelErrorCode::UnknownPanel))->toBe('axiomasoft/packman-panels');
});
