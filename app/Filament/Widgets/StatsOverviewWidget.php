<?php

namespace App\Filament\Widgets;

use App\Models\CustomOrderRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverviewWidget extends BaseWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $totalRevenue = Order::where('payment_status', 'paid')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->sum('total');

        $totalOrders = Order::count();
        $totalCustomers = User::count();
        $openCommissions = CustomOrderRequest::whereIn('status', ['new', 'reviewing', 'in_production'])->count();
        $lowStockCount = Product::where('stock_qty', '<=', 5)->where('stock_qty', '>', 0)->count();

        return [
            Stat::make('Total Revenue', '$' . number_format($totalRevenue, 2))
                ->description('Settled & fulfilled orders')
                ->descriptionIcon('heroicon-m-arrow-trending-up')
                ->color('success'),

            Stat::make('Orders Placed', number_format($totalOrders))
                ->description('All time order volume')
                ->color('primary'),

            Stat::make('Registered Collectors', number_format($totalCustomers))
                ->description('Active customer accounts')
                ->color('info'),

            Stat::make('Active Commissions', number_format($openCommissions))
                ->description('In review or 3D sculpting')
                ->color('warning'),
        ];
    }
}
