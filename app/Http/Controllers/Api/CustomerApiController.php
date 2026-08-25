<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CustomerApiController extends Controller
{
    public function __construct(protected OrderService $orderService) {}

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'phone' => 'nullable|string|max:20',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'phone' => $validated['phone'] ?? null,
            'is_active' => true,
        ]);

        $token = Str::random(60);
        $user->remember_token = $token;
        $user->save();

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar' => $user->avatar_url,
            ],
            'token' => $token,
            'message' => 'Welcome to ProtoKeyLabs!',
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid email address or password.',
            ], 401);
        }

        if (!$user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Your account has been deactivated. Please contact studio support.',
            ], 403);
        }

        $token = Str::random(60);
        $user->remember_token = $token;
        $user->save();

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar' => $user->avatar_url,
            ],
            'token' => $token,
            'message' => 'Signed in successfully.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar' => $user->avatar_url,
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if ($user) {
            $user->remember_token = null;
            $user->save();
        }

        return response()->json(['success' => true, 'message' => 'Signed out.']);
    }

    public function orders(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $orders = Order::with(['items', 'statusHistories'])
            ->where('user_id', $user->id)
            ->latest()
            ->get();

        return response()->json(['success' => true, 'orders' => $orders]);
    }

    public function order(Request $request, string $orderNumber): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $order = Order::with(['items', 'statusHistories', 'coupon'])
            ->where('order_number', $orderNumber)
            ->where('user_id', $user->id)
            ->firstOrFail();

        return response()->json(['success' => true, 'order' => $order]);
    }

    public function cancelOrder(Request $request, string $orderNumber): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $success = $this->orderService->cancelOrder($order, $user, $request->input('reason'));

        if ($success) {
            return response()->json(['success' => true, 'message' => 'Order cancelled successfully.', 'order' => $order]);
        }

        return response()->json(['success' => false, 'message' => 'Order cannot be cancelled in its current state.'], 400);
    }

    public function wishlist(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $products = Product::whereHas('wishlist', fn ($q) => $q->where('user_id', $user->id))
            ->with(['series', 'primaryImage', 'images'])
            ->get();

        return response()->json(['success' => true, 'products' => $products]);
    }

    public function toggleWishlist(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $request->validate(['product_id' => 'required|exists:products,id']);

        $wish = Wishlist::where('user_id', $user->id)->where('product_id', $request->product_id)->first();
        if ($wish) {
            $wish->delete();
            $added = false;
        } else {
            Wishlist::create(['user_id' => $user->id, 'product_id' => $request->product_id]);
            $added = true;
        }

        return response()->json(['success' => true, 'added' => $added]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $user->id,
            'phone' => 'nullable|string|max:20',
        ]);

        $user->update($request->only('name', 'email', 'phone'));

        return response()->json(['success' => true, 'user' => $user, 'message' => 'Profile updated successfully.']);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $request->validate([
            'current_password' => 'required',
            'password' => 'required|min:8',
        ]);

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json(['success' => false, 'message' => 'Current password does not match.'], 422);
        }

        $user->update(['password' => Hash::make($request->password)]);

        return response()->json(['success' => true, 'message' => 'Password updated securely.']);
    }

    public function addresses(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        return response()->json(['success' => true, 'addresses' => $user->addresses()->orderByDesc('is_default')->get()]);
    }

    public function storeAddress(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'label' => 'required|string|max:50',
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'address_line1' => 'required|string',
            'address_line2' => 'nullable|string',
            'city' => 'required|string',
            'state' => 'required|string',
            'pincode' => 'required|string',
            'country' => 'required|string',
            'is_default' => 'boolean',
        ]);

        if (($validated['is_default'] ?? false) || $user->addresses()->count() === 0) {
            $user->addresses()->update(['is_default' => false]);
            $validated['is_default'] = true;
        }

        $address = $user->addresses()->create($validated);

        return response()->json(['success' => true, 'address' => $address, 'message' => 'Address added.']);
    }

    public function deleteAddress(Request $request, int $id): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $addr = Address::where('user_id', $user->id)->where('id', $id)->firstOrFail();
        $addr->delete();

        return response()->json(['success' => true, 'message' => 'Address removed.']);
    }

    public function setDefaultAddress(Request $request, int $id): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $user->addresses()->update(['is_default' => false]);
        $addr = Address::where('user_id', $user->id)->where('id', $id)->firstOrFail();
        $addr->update(['is_default' => true]);

        return response()->json(['success' => true, 'message' => 'Default address set.']);
    }

    public function submitReview(Request $request, int $productId): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Please sign in to submit a review.'], 401);

        $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'title' => 'nullable|string|max:255',
            'body' => 'required|string|min:10',
        ]);

        $hasOrdered = Order::where('user_id', $user->id)
            ->whereHas('items', fn ($q) => $q->where('product_id', $productId))
            ->where('status', 'delivered')
            ->first();

        $review = Review::updateOrCreate(
            ['user_id' => $user->id, 'product_id' => $productId],
            [
                'order_id' => $hasOrdered?->id,
                'rating' => $request->rating,
                'title' => $request->title,
                'body' => $request->body,
                'is_approved' => true, // Approved immediately for preview
            ]
        );

        return response()->json(['success' => true, 'review' => $review, 'message' => 'Thank you for your review!']);
    }

    protected function resolveCustomer(Request $request): ?User
    {
        $token = $request->bearerToken() ?? $request->header('X-Auth-Token');
        if ($token) {
            $user = User::where('remember_token', $token)->first();
            if ($user && $user->is_active) return $user;
        }

        return $request->user();
    }
}
