<?php

declare(strict_types=1);

namespace Packman\Filament\Tests\Support;

use Filament\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Packman\Filament\Concerns\Authorization\AuthorizesWidget;

class FilamentTestTableWidget extends TableWidget
{
    use AuthorizesWidget;

    public static bool $earlyHookExecuted = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(FilamentTestOrder::query())
            ->columns([
                TextColumn::make('number'),
            ])
            ->toolbarActions([
                BulkAction::make('widgetPurge')
                    ->mountUsing(static function (): void {
                        self::$earlyHookExecuted = true;
                    })
                    ->action(static function (): void {}),
            ]);
    }
}
