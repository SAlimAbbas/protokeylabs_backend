<?php

namespace App\Filament\Widgets;

use App\Models\Product;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class LowStockWidget extends BaseWidget
{
    protected static ?int $sort = 3;

    protected static ?string $heading = 'Low Stock Alert';

    public function table(Table $table): Table
    {
        return $table
            ->query(Product::where('stock_qty', '<=', 5)->orderBy('stock_qty', 'asc')->limit(5))
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('series.name')
                    ->badge(),

                Tables\Columns\TextColumn::make('stock_qty')
                    ->label('Remaining')
                    ->badge()
                    ->color(fn (int $state) => $state === 0 ? 'danger' : 'warning'),
            ])
            ->paginated(false);
    }
}
