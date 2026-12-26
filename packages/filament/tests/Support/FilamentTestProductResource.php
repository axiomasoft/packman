<?php

declare(strict_types=1);

namespace Packman\Filament\Tests\Support;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;
use Packman\Filament\Concerns\Authorization\AuthorizesResource;

class FilamentTestProductResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $model = FilamentTestProduct::class;

    protected static ?string $slug = 'products';

    #[Override]
    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name'),
        ]);
    }

    #[Override]
    public static function getPages(): array
    {
        return [];
    }
}
