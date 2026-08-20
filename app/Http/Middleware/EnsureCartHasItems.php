<?php

namespace App\Http\Middleware;

use App\Services\CartService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCartHasItems
{
    public function __construct(protected CartService $cartService) {}

    public function handle(Request $request, Closure $next): Response
    {
        $cartItems = $this->cartService->getCart($request->user(), $request->session()->getId());

        if ($cartItems->isEmpty()) {
            return redirect()->route('cart.index')->with('error', 'Your shelf is empty. Add figures to proceed to checkout.');
        }

        return $next($request);
    }
}
