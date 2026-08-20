<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CustomOrderRequestResource\Pages;
use App\Models\CustomOrderRequest;
use Filament\Forms;
use Filament\Schemas\Schema;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CustomOrderRequestResource extends Resource
{
    protected static ?string $model = CustomOrderRequest::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-paint-brush';
    protected static string | \UnitEnum | null $navigationGroup = 'Commissions';
    protected static ?string $navigationLabel = 'Custom Orders';

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Forms\Components\Section::make('Commission Details')->schema([
                Forms\Components\TextInput::make('reference_number')->disabled(),
                Forms\Components\TextInput::make('name')->disabled(),
                Forms\Components\TextInput::make('email')->disabled(),
                Forms\Components\TextInput::make('phone')->disabled(),
                Forms\Components\TextInput::make('character_name')->disabled(),
                Forms\Components\TextInput::make('series_reference')->disabled(),
                Forms\Components\TextInput::make('size_preference')->disabled(),
                Forms\Components\TextInput::make('budget_range')->disabled(),
                Forms\Components\Textarea::make('notes')->disabled()->columnSpanFull(),
            ])->columns(2),

            Forms\Components\Section::make('Studio Actions')->schema([
                Forms\Components\Select::make('status')
                    ->options([
                        'new' => 'New',
                        'reviewing' => 'Reviewing Geometry',
                        'quoted' => 'Quote Sent',
                        'accepted' => 'Accepted',
                        'in_production' => 'In 3D Sculpt & Print',
                        'shipped' => 'Dispatched',
                        'rejected' => 'Rejected',
                        'completed' => 'Completed',
                    ])
                    ->required(),

                Forms\Components\TextInput::make('quoted_price')
                    ->numeric()
                    ->prefix('$'),

                Forms\Components\Textarea::make('admin_notes')
                    ->placeholder('Notes on resin volume, print hours, color mix...')
                    ->columnSpanFull(),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('reference_number')
                    ->searchable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('name')
                    ->searchable(),

                Tables\Columns\TextColumn::make('character_name')
                    ->searchable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('size_preference')
                    ->badge(),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'new' => 'warning',
                        'reviewing', 'in_production' => 'info',
                        'quoted' => 'primary',
                        'accepted', 'completed' => 'success',
                        'rejected' => 'danger',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('quoted_price')
                    ->money('USD')
                    ->placeholder('Unquoted'),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->actions([
                Tables\Actions\EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomOrderRequests::route('/'),
            'edit' => Pages\EditCustomOrderRequest::route('/{record}/edit'),
        ];
    }
}
