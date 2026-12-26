<?php

declare(strict_types=1);

use Packman\Errors\Contracts\ProblemRegistry;
use Packman\Errors\Data\ProblemDefinition;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Filament\Enums\FilamentErrorCode;
use Packman\Testkit\Concerns\Assertions\AssertsRegisteredErrors;

uses(AssertsRegisteredErrors::class);

it('registers all FilamentErrorCode cases in the booted ProblemRegistry', function (): void {
    $registry = $this->app->make(ProblemRegistry::class);

    $this->assertAllErrorCodesRegistered($registry, FilamentErrorCode::class);

    $denied = $registry->fromWire('filament.authorization_denied');

    expect($denied)->toBeInstanceOf(ProblemDefinition::class)
        ->and($denied->code)->toBe(FilamentErrorCode::AuthorizationDenied)
        ->and($denied->type)->toBe('urn:packman:problem:filament.authorization_denied')
        ->and($denied->defaultStatus)->toBe(403)
        ->and($denied->category)->toBe(ErrorCategory::Authorization)
        ->and($registry->owner(FilamentErrorCode::AuthorizationDenied))->toBe('axiomasoft/packman-filament');
});
