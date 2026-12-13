<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Auth\Pages\Login;
use Filament\Pages\SimplePage;
use Filament\Panel as FilamentPanel;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Livewire\Livewire;
use Packman\Filament\Internal\Surface\FilamentContext;
use Packman\Filament\PackmanFilamentPlugin;
use Packman\Filament\Security\Authorization\AuthorizesActions;
use Packman\Filament\Tests\Support\FilamentTestReportsPage;
use Packman\Filament\Tests\Support\FilamentTestState;
use Packman\Filament\Tests\Support\FilamentTestStatsWidget;
use Packman\Filament\Tests\Support\FilamentTestUnprotectedResource;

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

it('keeps form actions on a page of a resource that another plugin registers without AuthorizesResource', function (): void {
    // ControLlm-style resource: gated by its own canX(), so Packman has no resource key for its actions.
    $page = new class extends CreateRecord
    {
        protected static string $resource = FilamentTestUnprotectedResource::class;
    };
    expect(FilamentContext::resourceOf($page))->toBeNull();

    foreach (['create', 'cancel', 'createAnother'] as $name) {
        $action = Action::make($name)->livewire($page);
        AuthorizesActions::configure($action);

        expect($action->getAuthorizationResponse()->allowed())->toBeTrue();
    }
});

it('keeps an action on a boot-gated resource-less page', function (): void {
    $action = Action::make('refresh')->livewire(new FilamentTestReportsPage);
    AuthorizesActions::configure($action);

    expect($action->getAuthorizationResponse()->allowed())->toBeTrue();
});

it('still denies an unconfigured action on a widget that the panel does not exclude', function (): void {
    $widget = new class extends FilamentTestStatsWidget implements HasActions, HasSchemas
    {
        use InteractsWithActions;
        use InteractsWithSchemas;
    };
    $action = Action::make('purge')->livewire($widget);
    AuthorizesActions::configure($action);

    expect($action->getAuthorizationResponse()->allowed())->toBeFalse();
});
