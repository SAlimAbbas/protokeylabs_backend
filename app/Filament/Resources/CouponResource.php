<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CouponResource\Pages;
use App\Models\Coupon;
use Filament\Forms;
use Filament\Schemas\Schema;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class CouponResource extends Resource
{
    protected static ?string $model = Coupon::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-ticket';

    protected static string | \UnitEnum | null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Forms\Components\Section::make('Coupon Config')->schema([
                Forms\Components\TextInput::make('code')
                    ->required()
                    ->unique(Coupon::class, 'code', ignoreRecord: true)
                    ->extraInputAttributes(['style' => 'text-transform: uppercase']),

                Forms\Components\Select::make('type')
                    ->options([
                        'percent' => 'Percentage Discount (%)',
                        'fixed' => 'Fixed Dollar Amount ($)',
                    ])
                    ->required(),

                Forms\Components\TextInput::make('value')
                    ->numeric()
                    ->required(),

                Forms\Components\TextInput::make('min_order_value')
                    ->numeric()
                    ->prefix('$'),

                Forms\Components\TextInput::make('max_discount')
                    ->numeric()
                    ->prefix('$')
                    ->helperText('Cap on percentage discounts'),

                Forms\Components\TextInput::make('usage_limit')
                    ->numeric()
                    ->helperText('Total times this code can be claimed'),

                Forms\Components\DateTimePicker::make('starts_at'),
                Forms\Components\DateTimePicker::make('expires_at'),

                Forms\Components\Toggle::make('is_active')->default(true),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->copyable(),

                Tables\Columns\TextColumn::make('type')
                    ->badge(),

                Tables\Columns\TextColumn::make('value')
                    ->formatStateUsing(fn ($record) => $record->type === 'percent' ? "{$record->value}%" : "\${$record->value}"),

                Tables\Columns\TextColumn::make('used_count')
                    ->label('Redemptions'),

                Tables\Columns\IconColumn::make('is_active')
                    ->boolean(),

                Tables\Columns\TextColumn::make('expires_at')
                    ->dateTime()
                    ->placeholder('Never'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCoupons::route('/'),
            'create' => Pages\CreateCoupon::route('/create'),
            'edit' => Pages\EditCoupon::route('/{record}/edit'),
        ];
    }
}
