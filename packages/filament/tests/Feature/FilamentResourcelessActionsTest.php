<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Filament\Auth\Pages\Login;
use Filament\Pages\SimplePage;
use Filament\Panel as FilamentPanel;
use Livewire\Livewire;
use Packman\Filament\PackmanFilamentPlugin;
use Packman\Filament\Security\Authorization\AuthorizesActions;
use Packman\Filament\Tests\Support\FilamentTestReportsPage;
use Packman\Filament\Tests\Support\FilamentTestState;

beforeEach(function (): void {
    FilamentTestState::reset();
    $this->createFilamentTables();

    $this->activatePanel(FilamentPanel::make()
        ->id('admin')
        ->default()
        ->path('admin')
        ->login()
        ->pages([FilamentTestReportsPage::class])
        ->plugin(PackmanFilamentPlugin::make()->enforce()));
});

it('keeps the sign-in action of the guest login page in an enforced panel', function (): void {
    expect(is_subclass_of(Login::class, SimplePage::class))->toBeTrue();

    Livewire::test(Login::class)
        ->assertSuccessful()
        ->assertSeeHtml('wire:submit="authenticate"');

    $action = Action::make('authenticate')->livewire(new Login);
    AuthorizesActions::configure($action);

    expect($action->getAuthorizationResponse()->allowed())->toBeTrue()
        ->and($action->isVisible())->toBeTrue();
});

it('still denies an unconfigured action on a resource-less page that is not a SimplePage', function (): void {
    $action = Action::make('purge')->livewire(new FilamentTestReportsPage);
    AuthorizesActions::configure($action);

    expect($action->getAuthorizationResponse()->allowed())->toBeFalse();
});
