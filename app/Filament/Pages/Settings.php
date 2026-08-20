<?php

namespace App\Filament\Pages;

use App\Services\SettingService;
use Filament\Forms;
use Filament\Schemas\Schema;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class Settings extends Page
{
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string | \UnitEnum | null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.pages.settings';

    public ?array $data = [];

    public function mount(SettingService $settingService): void
    {
        $this->form->fill([
            'store_name' => $settingService->get('store_name', 'ProtoKeyLabs'),
            'store_tagline' => $settingService->get('store_tagline', 'Handcrafted 3D Printed & Hand-Painted Anime Collectible Figures'),
            'support_email' => $settingService->get('support_email', 'orders@protokeylab.com'),
            'studio_origin' => $settingService->get('studio_origin', 'Kanpur, Uttar Pradesh, India'),
            'free_shipping_threshold' => $settingService->get('free_shipping_threshold', 75.0),
            'shipping_fee_standard' => $settingService->get('shipping_fee_standard', 9.99),
            'shipping_fee_express' => $settingService->get('shipping_fee_express', 24.99),
            'cod_charge' => $settingService->get('cod_charge', 2.0),
            'cod_enabled' => (bool) $settingService->get('cod_enabled', true),
            'razorpay_key_id' => $settingService->get('razorpay_key_id', ''),
            'razorpay_key_secret' => $settingService->get('razorpay_key_secret', ''),
            'instagram_url' => $settingService->get('instagram_url', 'https://instagram.com/protokeylabs'),
            'etsy_url' => $settingService->get('etsy_url', 'https://etsy.com/shop/ProtoKeyLabs'),
        ]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\Tabs::make('Settings')->tabs([
                    Forms\Components\Tabs\Tab::make('Store Profile')->schema([
                        Forms\Components\TextInput::make('store_name')->required(),
                        Forms\Components\TextInput::make('store_tagline')->required(),
                        Forms\Components\TextInput::make('support_email')->email()->required(),
                        Forms\Components\TextInput::make('studio_origin')->required(),
                    ])->columns(2),

                    Forms\Components\Tabs\Tab::make('Shipping & Delivery')->schema([
                        Forms\Components\TextInput::make('free_shipping_threshold')
                            ->label('Free Shipping Minimum ($)')
                            ->numeric()
                            ->required(),
                        Forms\Components\TextInput::make('shipping_fee_standard')
                            ->label('Standard Air Shipping Fee ($)')
                            ->numeric()
                            ->required(),
                        Forms\Components\TextInput::make('shipping_fee_express')
                            ->label('Express Priority Fee ($)')
                            ->numeric()
                            ->required(),
                    ])->columns(3),

                    Forms\Components\Tabs\Tab::make('Payments & COD')->schema([
                        Forms\Components\Toggle::make('cod_enabled')
                            ->label('Enable Cash on Delivery (COD)'),
                        Forms\Components\TextInput::make('cod_charge')
                            ->label('COD Handling Fee ($)')
                            ->numeric(),
                        Forms\Components\TextInput::make('razorpay_key_id')
                            ->label('Razorpay Key ID'),
                        Forms\Components\TextInput::make('razorpay_key_secret')
                            ->label('Razorpay Key Secret')
                            ->password(),
                    ])->columns(2),

                    Forms\Components\Tabs\Tab::make('Social Channels')->schema([
                        Forms\Components\TextInput::make('instagram_url')->url(),
                        Forms\Components\TextInput::make('etsy_url')->url(),
                    ])->columns(2),
                ]),
            ])
            ->statePath('data');
    }

    public function submit(SettingService $settingService): void
    {
        $state = $this->form->getState();

        foreach ($state as $key => $value) {
            $isSecret = str_contains($key, 'secret');
            $settingService->set($key, $value, 'general', $isSecret);
        }

        Notification::make()
            ->title('Settings Saved')
            ->success()
            ->send();
    }
}
