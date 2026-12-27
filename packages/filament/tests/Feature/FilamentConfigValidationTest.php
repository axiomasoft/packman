<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Packman\Doctor\Checks\ConfigValidCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Enums\CheckStatus;

it('catches invalid packman-filament and packman.filament configuration in packman:config:validate and ConfigValidCheck', function (string $configKey, mixed $value): void {
    config()->set($configKey, $value);

    $check = $this->app->make(ConfigValidCheck::class);
    $findings = $check->run(new DoctorContext);

    expect(array_any($findings, static fn ($finding): bool => $finding->status === CheckStatus::Error && $finding->code === 'core.config.invalid'))
        ->toBeTrue();

    expect(Artisan::call('packman:config:validate'))->toBe(1);
})->with([
    'primary invalid ability' => ['packman-filament.abilities', ['viewAny']],
    'scoped empty navigation_group' => ['packman.filament.navigation_group', ''],
]);
