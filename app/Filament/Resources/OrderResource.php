<?php

namespace App\Filament\Resources;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Filament\Resources\OrderResource\Pages;
use App\Models\Order;
use Filament\Forms;
use Filament\Schemas\Schema;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static string | \UnitEnum | null $navigationGroup = 'Sales';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Forms\Components\Group::make()->schema([
                Forms\Components\Section::make('Order Information')->schema([
                    Forms\Components\TextInput::make('order_number')
                        ->disabled(),

                    Forms\Components\Select::make('status')
                        ->options([
                            'pending' => 'Pending',
                            'confirmed' => 'Confirmed',
                            'processing' => 'Processing',
                            'shipped' => 'Shipped',
                            'delivered' => 'Delivered',
                            'cancelled' => 'Cancelled',
                            'refunded' => 'Refunded',
                        ])
                        ->required(),

                    Forms\Components\Select::make('payment_status')
                        ->options([
                            'pending' => 'Pending',
                            'paid' => 'Paid',
                            'failed' => 'Failed',
                            'refunded' => 'Refunded',
                        ])
                        ->required(),

                    Forms\Components\TextInput::make('payment_method')
                        ->disabled(),
                ])->columns(2),

                Forms\Components\Section::make('Fulfillment & Tracking')->schema([
                    Forms\Components\TextInput::make('shipping_carrier')
                        ->placeholder('e.g. DHL Express, FedEx, India Post'),

                    Forms\Components\TextInput::make('tracking_number')
                        ->placeholder('e.g. 9847291823'),

                    Forms\Components\TextInput::make('tracking_url')
                        ->url()
                        ->placeholder('https://carrier.com/track/...'),
                ])->columns(3),

                Forms\Components\Section::make('Customer Notes & Communication')->schema([
                    Forms\Components\Textarea::make('customer_notes')->disabled(),
                    Forms\Components\Textarea::make('admin_notes')->placeholder('Internal studio dispatch notes...'),
                ]),
            ])->columnSpan(['lg' => 2]),

            Forms\Components\Group::make()->schema([
                Forms\Components\Section::make('Financials')->schema([
                    Forms\Components\TextInput::make('subtotal')->prefix('$')->disabled(),
                    Forms\Components\TextInput::make('discount_amount')->prefix('-$')->disabled(),
                    Forms\Components\TextInput::make('shipping_charge')->prefix('$')->disabled(),
                    Forms\Components\TextInput::make('cod_charge')->prefix('$')->disabled(),
                    Forms\Components\TextInput::make('total')->prefix('$')->disabled()->extraAttributes(['class' => 'font-bold text-lg text-amber-500']),
                ]),

                Forms\Components\Section::make('Shipping Destination')->schema([
                    Forms\Components\TextInput::make('shipping_name')->disabled(),
                    Forms\Components\TextInput::make('shipping_phone')->disabled(),
                    Forms\Components\TextInput::make('shipping_address_line1')->disabled(),
                    Forms\Components\TextInput::make('shipping_city')->disabled(),
                    Forms\Components\TextInput::make('shipping_state')->disabled(),
                    Forms\Components\TextInput::make('shipping_pincode')->disabled(),
                    Forms\Components\TextInput::make('shipping_country')->disabled(),
                ]),
            ])->columnSpan(['lg' => 1]),
        ])->columns(3);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('order_number')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->copyable(),

                Tables\Columns\TextColumn::make('shipping_name')
                    ->searchable()
                    ->label('Customer'),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'pending' => 'warning',
                        'confirmed', 'processing' => 'info',
                        'shipped' => 'primary',
                        'delivered' => 'success',
                        'cancelled', 'refunded' => 'danger',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('payment_status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'paid' => 'success',
                        'pending' => 'warning',
                        default => 'danger',
                    }),

                Tables\Columns\TextColumn::make('total')
                    ->money('USD')
                    ->sortable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'confirmed' => 'Confirmed',
                        'processing' => 'Processing',
                        'shipped' => 'Shipped',
                        'delivered' => 'Delivered',
                        'cancelled' => 'Cancelled',
                    ]),

                Tables\Filters\SelectFilter::make('payment_status')
                    ->options([
                        'pending' => 'Pending',
                        'paid' => 'Paid',
                        'failed' => 'Failed',
                    ]),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }
}
