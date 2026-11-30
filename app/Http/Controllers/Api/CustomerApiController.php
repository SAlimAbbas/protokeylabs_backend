<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\OrderService;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class CustomerApiController extends Controller
{
    public function __construct(
        protected OrderService $orderService,
        protected SettingService $settingService
    ) {}

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[\d\s+\-()]{7,20}$/'],
        ], [
            'phone.regex' => 'Phone number must contain only numbers and standard symbols (+, -, ()). Letters are not allowed.',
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

        // Auto-merge any guest session cart & wishlist sent during registration
        if ($request->has('session_cart') && is_array($request->session_cart)) {
            $this->mergeCartItems($user, $request->session_cart);
        }
        if ($request->has('session_wishlist') && is_array($request->session_wishlist)) {
            $this->mergeWishlistItems($user, $request->session_wishlist);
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
            'token' => $token,
            'cart_items' => $this->formatCartItems($user),
            'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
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

        // Auto-merge any guest session cart & wishlist sent during login
        if ($request->has('session_cart') && is_array($request->session_cart)) {
            $this->mergeCartItems($user, $request->session_cart);
        }
        if ($request->has('session_wishlist') && is_array($request->session_wishlist)) {
            $this->mergeWishlistItems($user, $request->session_wishlist);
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
            'token' => $token,
            'cart_items' => $this->formatCartItems($user),
            'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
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
            'cart_items' => $this->formatCartItems($user),
            'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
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

    // =========================================================================
    // Google OAuth Authentication
    // =========================================================================

    /**
     * Resolve Google OAuth settings and URLs
     */
    protected function getGoogleConfig(): array
    {
        $clientId = $this->settingService->get('google_client_id') ?: env('GOOGLE_CLIENT_ID', '');
        $clientSecret = $this->settingService->get('google_client_secret') ?: env('GOOGLE_CLIENT_SECRET', '');
        $redirectUri = env('GOOGLE_REDIRECT_URI') ?: url('/api/auth/google/callback');
        $frontendUrl = env('FRONTEND_URL', 'http://localhost:3000');

        return [
            'client_id' => trim((string) $clientId),
            'client_secret' => trim((string) $clientSecret),
            'redirect_uri' => $redirectUri,
            'frontend_url' => rtrim($frontendUrl, '/'),
            'configured' => !empty($clientId) && !empty($clientSecret) && !str_contains($clientId, 'placeholder'),
        ];
    }

    /**
     * Get Google OAuth authorization URL as JSON
     */
    public function getGoogleAuthUrl(Request $request): JsonResponse
    {
        $config = $this->getGoogleConfig();

        $targetRedirect = $request->query('redirect', '/account/orders');
        $sessionCart = $request->query('session_cart', []);
        $sessionWishlist = $request->query('session_wishlist', []);

        $stateData = [
            'redirect' => $targetRedirect,
            'session_cart' => is_string($sessionCart) ? json_decode($sessionCart, true) : $sessionCart,
            'session_wishlist' => is_string($sessionWishlist) ? json_decode($sessionWishlist, true) : $sessionWishlist,
            'ts' => time(),
        ];
        $state = base64_encode(json_encode($stateData));

        if (!$config['configured']) {
            return response()->json([
                'success' => true,
                'configured' => false,
                'client_id' => $config['client_id'],
                'url' => null,
                'message' => 'Google Client ID and Secret are not configured yet in Admin Settings.',
            ]);
        }

        $params = [
            'client_id' => $config['client_id'],
            'redirect_uri' => $config['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'access_type' => 'offline',
            'prompt' => 'select_account',
            'state' => $state,
        ];

        $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);

        return response()->json([
            'success' => true,
            'configured' => true,
            'client_id' => $config['client_id'],
            'url' => $authUrl,
        ]);
    }

    /**
     * Redirect browser directly to Google sign-in
     */
    public function googleRedirect(Request $request)
    {
        $config = $this->getGoogleConfig();
        $frontendUrl = $config['frontend_url'];

        $targetRedirect = $request->query('redirect', '/account/orders');
        $sessionCart = $request->query('session_cart', []);
        $sessionWishlist = $request->query('session_wishlist', []);

        $stateData = [
            'redirect' => $targetRedirect,
            'session_cart' => is_string($sessionCart) ? json_decode($sessionCart, true) : $sessionCart,
            'session_wishlist' => is_string($sessionWishlist) ? json_decode($sessionWishlist, true) : $sessionWishlist,
            'ts' => time(),
        ];
        $state = base64_encode(json_encode($stateData));

        if (!$config['configured']) {
            // Forward cleanly to frontend callback with clear notification
            return redirect()->away($frontendUrl . '/auth/callback?not_configured=1&redirect=' . urlencode($targetRedirect));
        }

        $params = [
            'client_id' => $config['client_id'],
            'redirect_uri' => $config['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'access_type' => 'offline',
            'prompt' => 'select_account',
            'state' => $state,
        ];

        $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);

        return redirect()->away($authUrl);
    }

    /**
     * Process redirect callback from Google OAuth
     */
    public function googleCallback(Request $request)
    {
        $config = $this->getGoogleConfig();
        $frontendUrl = $config['frontend_url'];

        // Decode state
        $stateData = [];
        if ($request->has('state')) {
            try {
                $decoded = json_decode(base64_decode($request->query('state')), true);
                if (is_array($decoded)) {
                    $stateData = $decoded;
                }
            } catch (\Throwable $e) {}
        }

        $targetRedirect = $stateData['redirect'] ?? '/account/orders';
        $sessionCart = $stateData['session_cart'] ?? [];
        $sessionWishlist = $stateData['session_wishlist'] ?? [];

        if ($request->has('error')) {
            $error = $request->query('error_description') ?: $request->query('error');
            return redirect()->away($frontendUrl . '/auth/callback?error=' . urlencode($error));
        }

        $code = $request->query('code');
        if (!$code) {
            return redirect()->away($frontendUrl . '/auth/callback?error=' . urlencode('No authorization code returned from Google.'));
        }

        try {
            // Exchange code with Google
            $tokenResponse = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'code' => $code,
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'redirect_uri' => $config['redirect_uri'],
                'grant_type' => 'authorization_code',
            ]);

            if (!$tokenResponse->successful()) {
                Log::error('Google OAuth token exchange failed', ['response' => $tokenResponse->json()]);
                $msg = $tokenResponse->json('error_description') ?: 'Failed to authenticate authorization code with Google.';
                return redirect()->away($frontendUrl . '/auth/callback?error=' . urlencode($msg));
            }

            $tokenData = $tokenResponse->json();
            $accessToken = $tokenData['access_token'] ?? null;
            $idToken = $tokenData['id_token'] ?? null;

            // Fetch user profile
            $userInfoResponse = Http::withToken($accessToken)->timeout(10)->get('https://www.googleapis.com/oauth2/v3/userinfo');
            if (!$userInfoResponse->successful() && $idToken) {
                $userInfoResponse = Http::timeout(10)->get("https://oauth2.googleapis.com/tokeninfo?id_token={$idToken}");
            }

            if (!$userInfoResponse->successful()) {
                return redirect()->away($frontendUrl . '/auth/callback?error=' . urlencode('Failed to retrieve profile information from Google.'));
            }

            $googleUser = $userInfoResponse->json();
            $googleId = $googleUser['sub'] ?? null;
            $email = $googleUser['email'] ?? null;
            $name = $googleUser['name'] ?? ($googleUser['given_name'] ?? 'Google Collector');
            $avatar = $googleUser['picture'] ?? null;

            if (!$email) {
                return redirect()->away($frontendUrl . '/auth/callback?error=' . urlencode('Google did not provide an email address.'));
            }

            $user = User::where('google_id', $googleId)->orWhere('email', $email)->first();

            if (!$user) {
                $user = User::create([
                    'name' => $name,
                    'email' => $email,
                    'google_id' => $googleId,
                    'avatar' => $avatar,
                    'password' => Hash::make(Str::random(32)),
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);
            } else {
                $user->google_id = $googleId;
                if ($avatar && empty($user->avatar)) {
                    $user->avatar = $avatar;
                }
                if (!$user->email_verified_at) {
                    $user->email_verified_at = now();
                }
                $user->save();
            }

            if (!$user->is_active) {
                return redirect()->away($frontendUrl . '/auth/callback?error=' . urlencode('Your collector account has been deactivated. Please contact support.'));
            }

            $token = Str::random(60);
            $user->remember_token = $token;
            $user->save();

            // Merge guest items
            if (!empty($sessionCart) && is_array($sessionCart)) {
                $this->mergeCartItems($user, $sessionCart);
            }
            if (!empty($sessionWishlist) && is_array($sessionWishlist)) {
                $this->mergeWishlistItems($user, $sessionWishlist);
            }

            return redirect()->away($frontendUrl . '/auth/callback?token=' . urlencode($token) . '&redirect=' . urlencode($targetRedirect));
        } catch (\Throwable $e) {
            Log::error('Google OAuth callback error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return redirect()->away($frontendUrl . '/auth/callback?error=' . urlencode('Google Authentication Error: ' . $e->getMessage()));
        }
    }

    /**
     * Direct Google Credential verification endpoint (POST /api/auth/google)
     * Handles Google Identity Services token or instant demo collector sign-in
     */
    public function googleVerify(Request $request): JsonResponse
    {
        $credential = $request->input('credential');
        $isDemo = $request->boolean('is_demo') 
            || filter_var($request->input('is_demo'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('demo'), FILTER_VALIDATE_BOOLEAN);

        // Immediate demo collector sign-in
        if ($isDemo) {
            $user = User::firstOrCreate(
                ['email' => 'collector.saiyan@gmail.com'],
                [
                    'name' => 'Son Goku (Collector)',
                    'google_id' => 'google_demo_saiyan_9001',
                    'avatar' => 'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=200&auto=format&fit=crop&q=80',
                    'password' => Hash::make(Str::random(32)),
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]
            );

            $token = Str::random(60);
            $user->remember_token = $token;
            $user->save();

            if ($request->has('session_cart') && is_array($request->session_cart)) {
                $this->mergeCartItems($user, $request->session_cart);
            }
            if ($request->has('session_wishlist') && is_array($request->session_wishlist)) {
                $this->mergeWishlistItems($user, $request->session_wishlist);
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
                'token' => $token,
                'cart_items' => $this->formatCartItems($user),
                'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
                'message' => 'Signed in with Google (Demo Collector)!',
            ]);
        }

        if (empty($credential)) {
            return response()->json([
                'success' => false,
                'message' => 'Google credential token is required.',
            ], 422);
        }

        try {
            $verifyResponse = Http::timeout(10)->get("https://oauth2.googleapis.com/tokeninfo?id_token={$credential}");

            if (!$verifyResponse->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or expired Google credential token.',
                ], 401);
            }

            $googleData = $verifyResponse->json();
            $googleId = $googleData['sub'] ?? null;
            $email = $googleData['email'] ?? null;
            $name = $googleData['name'] ?? ($googleData['given_name'] ?? 'Google Collector');
            $avatar = $googleData['picture'] ?? null;

            if (!$email) {
                return response()->json([
                    'success' => false,
                    'message' => 'No email address found for this Google account.',
                ], 400);
            }

            $user = User::where('google_id', $googleId)->orWhere('email', $email)->first();

            if (!$user) {
                $user = User::create([
                    'name' => $name,
                    'email' => $email,
                    'google_id' => $googleId,
                    'avatar' => $avatar,
                    'password' => Hash::make(Str::random(32)),
                    'is_active' => true,
                    'email_verified_at' => now(),
                ]);
            } else {
                $user->google_id = $googleId;
                if ($avatar && empty($user->avatar)) {
                    $user->avatar = $avatar;
                }
                if (!$user->email_verified_at) {
                    $user->email_verified_at = now();
                }
                $user->save();
            }

            if (!$user->is_active) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your collector account has been deactivated.',
                ], 403);
            }

            $token = Str::random(60);
            $user->remember_token = $token;
            $user->save();

            if ($request->has('session_cart') && is_array($request->session_cart)) {
                $this->mergeCartItems($user, $request->session_cart);
            }
            if ($request->has('session_wishlist') && is_array($request->session_wishlist)) {
                $this->mergeWishlistItems($user, $request->session_wishlist);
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
                'token' => $token,
                'cart_items' => $this->formatCartItems($user),
                'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
                'message' => 'Signed in with Google successfully!',
            ]);
        } catch (\Throwable $e) {
            Log::error('Google credential verification failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Google token verification failed.',
            ], 500);
        }
    }

    // =========================================================================
    // Password Recovery & Reset
    // =========================================================================

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $user = User::where('email', $validated['email'])->first();
        if (!$user) {
            return response()->json([
                'success' => true,
                'message' => 'If an account exists with that email, we have sent recovery instructions.',
            ]);
        }

        $token = Str::random(64);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            [
                'token' => Hash::make($token),
                'created_at' => now(),
            ]
        );

        $frontendUrl = env('FRONTEND_URL', 'http://localhost:3000');
        $resetUrl = rtrim($frontendUrl, '/') . '/reset-password?token=' . urlencode($token) . '&email=' . urlencode($user->email);

        $mailSent = false;
        try {
            if (config('mail.mailers.smtp.password') || env('MAIL_PASSWORD')) {
                Mail::send([], [], function ($message) use ($user, $resetUrl) {
                    $html = "
                    <div style='background-color:#0A0A0A;color:#F4F2EE;font-family:sans-serif;padding:32px;border-radius:16px;max-width:550px;margin:auto;border:1px solid #2A2A34;'>
                        <div style='text-align:center;margin-bottom:24px;'>
                            <h1 style='color:#E8A03A;letter-spacing:2px;margin:0;'>PROTOKEYLABS</h1>
                            <p style='color:#8A8794;font-size:12px;margin-top:4px;'>ANIME RESIN STATUES & CUSTOM COMMISSIONS</p>
                        </div>
                        <h2 style='color:#F4F2EE;font-size:20px;margin-bottom:12px;'>Password Reset Request</h2>
                        <p style='color:#A09FA8;font-size:14px;line-height:1.6;'>Hello {$user->name},</p>
                        <p style='color:#A09FA8;font-size:14px;line-height:1.6;'>We received a request to reset your password for your ProtoKeyLabs collector vault. Click the button below to choose a new password:</p>
                        <div style='text-align:center;margin:28px 0;'>
                            <a href='{$resetUrl}' style='background-color:#E8A03A;color:#0A0A0A;font-weight:bold;text-decoration:none;padding:12px 28px;border-radius:8px;font-size:14px;display:inline-block;'>RESET PASSWORD</a>
                        </div>
                        <p style='color:#706E7A;font-size:12px;line-height:1.5;'>This password reset link is valid for 60 minutes. If you did not request a password reset, you can safely ignore this email.</p>
                        <div style='border-top:1px solid #1E1E26;margin-top:24px;padding-top:16px;font-size:11px;color:#555;'>
                            If you have trouble clicking the button, copy and paste this URL into your browser:<br/>
                            <a href='{$resetUrl}' style='color:#E8A03A;'>{$resetUrl}</a>
                        </div>
                    </div>";
                    $message->to($user->email, $user->name)
                        ->subject('Reset Your ProtoKeyLabs Password')
                        ->html($html);
                });
                $mailSent = true;
            }
        } catch (\Throwable $e) {
            Log::warning('Password reset mail send failed: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Password reset instructions sent. Please check your inbox.',
            'reset_url' => app()->environment('local') ? $resetUrl : null,
            'mail_sent' => $mailSent,
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $record = DB::table('password_reset_tokens')
            ->where('email', $validated['email'])
            ->first();

        if (!$record) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired password reset request. Please request a new recovery link.',
            ], 400);
        }

        if (!Hash::check($validated['token'], $record->token)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid reset token. Please request a new password recovery link.',
            ], 400);
        }

        if (now()->diffInMinutes($record->created_at) > 60) {
            DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();
            return response()->json([
                'success' => false,
                'message' => 'This password reset link has expired (60-minute limit). Please request a new one.',
            ], 400);
        }

        $user = User::where('email', $validated['email'])->first();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User account not found.',
            ], 404);
        }

        $user->password = Hash::make($validated['password']);
        $user->remember_token = Str::random(60);
        $user->save();

        DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();

        return response()->json([
            'success' => true,
            'message' => 'Your password has been successfully reset! You can now sign in with your new password.',
        ]);
    }

    // =========================================================================
    // Cart Database Operations
    // =========================================================================

    public function getCart(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        return response()->json([
            'success' => true,
            'items' => $this->formatCartItems($user),
        ]);
    }

    public function syncCart(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $items = $request->input('items', []);
        $this->mergeCartItems($user, $items);

        return response()->json([
            'success' => true,
            'items' => $this->formatCartItems($user),
            'message' => 'Cart synchronized with database.',
        ]);
    }

    public function addToCart(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $request->validate([
            'product_id' => 'required|exists:products,id',
            'qty' => 'nullable|integer|min:1',
            'scale' => 'nullable|string',
            'variation_id' => 'nullable|integer',
        ]);

        $productId = (int) $request->product_id;
        $qty = (int) ($request->qty ?? 1);
        $scale = $request->scale ?: null;
        $variationId = $request->variation_id ?: null;

        $existing = CartItem::where('user_id', $user->id)
            ->where('product_id', $productId)
            ->where(function ($q) use ($scale) {
                if ($scale) {
                    $q->where('scale', $scale);
                } else {
                    $q->whereNull('scale')->orWhere('scale', '');
                }
            })
            ->first();

        if ($existing) {
            $existing->qty += $qty;
            if ($variationId) $existing->variation_id = $variationId;
            $existing->save();
        } else {
            CartItem::create([
                'user_id' => $user->id,
                'product_id' => $productId,
                'scale' => $scale,
                'variation_id' => $variationId,
                'qty' => $qty,
            ]);
        }

        return response()->json([
            'success' => true,
            'items' => $this->formatCartItems($user),
            'message' => 'Added to shelf.',
        ]);
    }

    public function updateCartQty(Request $request, int $productId): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $request->validate([
            'qty' => 'required|integer',
            'scale' => 'nullable|string',
        ]);

        $qty = (int) $request->qty;
        $scale = $request->scale ?: null;

        $itemQuery = CartItem::where('user_id', $user->id)
            ->where('product_id', $productId)
            ->where(function ($q) use ($scale) {
                if ($scale) {
                    $q->where('scale', $scale);
                } else {
                    $q->whereNull('scale')->orWhere('scale', '');
                }
            });

        if ($qty <= 0) {
            $itemQuery->delete();
        } else {
            $item = $itemQuery->first();
            if ($item) {
                $item->qty = $qty;
                $item->save();
            }
        }

        return response()->json([
            'success' => true,
            'items' => $this->formatCartItems($user),
        ]);
    }

    public function removeFromCart(Request $request, int $productId): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $scale = $request->input('scale') ?: null;

        CartItem::where('user_id', $user->id)
            ->where('product_id', $productId)
            ->where(function ($q) use ($scale) {
                if ($scale) {
                    $q->where('scale', $scale);
                } else {
                    $q->whereNull('scale')->orWhere('scale', '');
                }
            })
            ->delete();

        return response()->json([
            'success' => true,
            'items' => $this->formatCartItems($user),
        ]);
    }

    public function clearCart(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        CartItem::where('user_id', $user->id)->delete();

        return response()->json(['success' => true, 'items' => []]);
    }

    // =========================================================================
    // Wishlist Database Operations
    // =========================================================================

    public function wishlist(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $products = Product::whereHas('wishlist', fn ($q) => $q->where('user_id', $user->id))
            ->with(['series', 'primaryImage', 'images', 'variations'])
            ->get();

        $ids = Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray();

        return response()->json([
            'success' => true,
            'ids' => $ids,
            'products' => $products,
        ]);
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

        $ids = Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray();

        return response()->json([
            'success' => true,
            'added' => $added,
            'ids' => $ids,
        ]);
    }

    public function syncWishlist(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $productIds = $request->input('product_ids', []);
        $this->mergeWishlistItems($user, $productIds);

        $ids = Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray();
        $products = Product::whereIn('id', $ids)->with(['series', 'primaryImage', 'images'])->get();

        return response()->json([
            'success' => true,
            'ids' => $ids,
            'products' => $products,
            'message' => 'Wishlist synchronized with database.',
        ]);
    }

    // =========================================================================
    // Orders, Addresses, Profile & Reviews
    // =========================================================================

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

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $user->id,
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[\d\s+\-()]{7,20}$/'],
        ], [
            'phone.regex' => 'Phone number must contain only numbers and standard phone symbols (+, -, ()).',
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
            'name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:20', 'regex:/^[\d\s+\-()]{7,20}$/'],
            'address_line1' => 'required|string|max:255',
            'address_line2' => 'nullable|string|max:255',
            'city' => 'required|string|max:100',
            'state' => 'required|string|max:100',
            'pincode' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Za-z\s\-]{3,10}$/'],
            'country' => 'nullable|string|max:100',
            'is_default' => 'boolean',
        ]);

        if ($request->boolean('is_default')) {
            $user->addresses()->update(['is_default' => false]);
        }

        $address = $user->addresses()->create($validated);

        return response()->json(['success' => true, 'address' => $address, 'message' => 'Address saved successfully.']);
    }

    public function deleteAddress(Request $request, int $id): JsonResponse
    {
        $user = $this->resolveCustomer($request);
        if (!$user) return response()->json(['message' => 'Unauthorized'], 401);

        $addr = Address::where('user_id', $user->id)->where('id', $id)->firstOrFail();
        $addr->delete();

        return response()->json(['success' => true, 'message' => 'Address deleted.']);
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

        $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'title' => 'nullable|string|max:255',
            'body' => 'required|string|min:3',
            'author_name' => 'nullable|string|max:100',
        ]);

        if (!$user) {
            $authorName = $request->input('author_name', 'Verified Collector');
            $user = User::firstOrCreate(
                ['email' => $request->input('email', 'collector_' . Str::random(8) . '@protokeylab.com')],
                ['name' => $authorName, 'password' => Hash::make(Str::random(16)), 'is_active' => true]
            );
        }

        $review = Review::create([
            'user_id' => $user->id,
            'product_id' => $productId,
            'rating' => (int) $request->rating,
            'title' => $request->title ?: 'Verified Collector Review',
            'body' => $request->body,
            'is_approved' => true,
        ]);

        $review->load('user');

        return response()->json([
            'success' => true,
            'review' => $review,
            'message' => 'Thank you for your feedback! Your review has been saved to studio records.',
        ]);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    protected function mergeCartItems(User $user, array $items): void
    {
        foreach ($items as $item) {
            if (empty($item['product_id'])) continue;
            $productId = (int) $item['product_id'];
            $qty = max(1, (int) ($item['qty'] ?? 1));
            $scale = !empty($item['scale']) ? (string) $item['scale'] : null;
            $variationId = !empty($item['variation_id']) ? (int) $item['variation_id'] : null;

            $existing = CartItem::where('user_id', $user->id)
                ->where('product_id', $productId)
                ->where(function ($q) use ($scale) {
                    if ($scale) {
                        $q->where('scale', $scale);
                    } else {
                        $q->whereNull('scale')->orWhere('scale', '');
                    }
                })
                ->first();

            if ($existing) {
                $existing->qty = max($existing->qty, $qty);
                if ($variationId) $existing->variation_id = $variationId;
                $existing->save();
            } else {
                CartItem::create([
                    'user_id' => $user->id,
                    'product_id' => $productId,
                    'scale' => $scale,
                    'variation_id' => $variationId,
                    'qty' => $qty,
                ]);
            }
        }
    }

    protected function mergeWishlistItems(User $user, array $productIds): void
    {
        foreach ($productIds as $productId) {
            if (empty($productId)) continue;
            Wishlist::firstOrCreate([
                'user_id' => $user->id,
                'product_id' => (int) $productId,
            ]);
        }
    }

    protected function formatCartItems(User $user): array
    {
        $cartItems = CartItem::with(['product.series', 'product.primaryImage', 'product.images', 'product.variations'])
            ->where('user_id', $user->id)
            ->get();

        return $cartItems->map(function ($item) {
            $product = $item->product;
            if (!$product) return null;

            $primaryImg = $product->primary_image_url
                ?? $product->images->first()?->url
                ?? 'https://images.unsplash.com/photo-1607604276583-eef5d076aa5f?w=600&auto=format&fit=crop&q=80';

            $price = (float) $product->price;
            $stockQty = (int) $product->stock_qty;

            if ($item->variation_id && $item->variation) {
                $price = (float) $item->variation->price;
                $stockQty = (int) $item->variation->stock_qty;
            } elseif ($item->scale) {
                $var = $product->variations->where('scale', $item->scale)->first();
                if ($var) {
                    $price = (float) $var->price;
                    $stockQty = (int) $var->stock_qty;
                }
            }

            return [
                'id' => $item->id,
                'product_id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'image' => $primaryImg,
                'price' => $price,
                'compare_price' => $product->compare_price ? (float) $product->compare_price : null,
                'qty' => (int) $item->qty,
                'stock_qty' => $stockQty,
                'series' => $product->series?->name ?? 'ProtoKeyLabs',
                'scale' => $item->scale,
                'variation_id' => $item->variation_id,
            ];
        })->filter()->values()->toArray();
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
