<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function __construct(protected OrderService $orderService) {}

    public function index(Request $request): Response
    {
        $orders = Order::with(['items', 'statusHistories'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->paginate(10);

        return Inertia::render('Account/Orders/Index', [
            'orders' => $orders,
        ]);
    }

    public function show(Request $request, string $orderNumber): Response
    {
        $order = Order::with(['items', 'statusHistories', 'coupon'])
            ->where('order_number', $orderNumber)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        return Inertia::render('Account/Orders/Show', [
            'order' => $order,
        ]);
    }

    public function cancel(Request $request, string $orderNumber): RedirectResponse
    {
        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $success = $this->orderService->cancelOrder($order, $request->user(), $request->input('reason'));

        if ($success) {
            return back()->with('info', 'Order cancelled successfully.');
        }

        return back()->with('error', 'This order can no longer be cancelled.');
    }

    public function invoice(Request $request, string $orderNumber): HttpResponse
    {
        $order = Order::with(['items', 'user'])
            ->where('order_number', $orderNumber)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $pdf = Pdf::loadView('invoices.order', ['order' => $order]);
        return $pdf->download("invoice-{$order->order_number}.pdf");
    }
}
