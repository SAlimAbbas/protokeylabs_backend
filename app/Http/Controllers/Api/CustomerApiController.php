<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\ReviewResource;
use App\Models\Address;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\CaptchaService;
use App\Services\CloudinaryService;
use App\Services\GoogleAuthService;
use App\Services\NotificationService;
use App\Services\OrderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerApiController extends Controller
{
    private const OAUTH_NONCE_COOKIE = 'pkl_oauth_nonce';

    public function __construct(
        protected OrderService $orderService,
        protected GoogleAuthService $googleAuthService,
        protected CaptchaService $captchaService,
        protected NotificationService $notificationService,
        protected CloudinaryService $cloudinaryService
    ) {}

    public function register(Request $request): JsonResponse
    {
        $this->captchaService->verifyOrFail(
            $request->input('captcha_id'),
            $request->input('captcha_code'),
            'captcha_code',
            $request->input('captcha_token')
        );
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[\d\s+\-()]{7,20}$/'],
        ], [
            'phone.regex' => 'Phone number must contain only numbers and standard symbols (+, -, ()). Letters are not allowed.',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'phone' => $validated['phone'] ?? null,
            'is_active' => true,
        ]);

        if ($request->has('session_cart') && is_array($request->session_cart)) {
            $this->mergeCartItems($user, $request->session_cart);
        }
        if ($request->has('session_wishlist') && is_array($request->session_wishlist)) {
            $this->mergeWishlistItems($user, $request->session_wishlist);
        }

        $this->startCustomerSession($request, $user);

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            Log::warning('Email verification send failed on register: ' . $e->getMessage());
        }

        $this->notificationService->notifyAdmin(
            type: 'new_customer',
            title: "New customer: {$user->name}",
            message: "{$user->name} ({$user->email}) registered a new collector account.",
            link: '/admin/customers',
            data: ['user_id' => $user->id]
        );
        $this->notificationService->notifyUser(
            userId: $user->id,
            type: 'account_welcome',
            title: 'Welcome to ProtoKeyLabs',
            message: 'Your collector account is ready. Track orders and notifications anytime from your account hub.',
            link: '/shop'
        );

        return response()->json([
            'success' => true,
            'user' => $this->formatUser($user),
            'cart_items' => $this->formatCartItems($user),
            'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
            'message' => 'Account created successfully.',
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $this->captchaService->verifyOrFail(
            $request->input('captcha_id'),
            $request->input('captcha_code'),
            'captcha_code',
            $request->input('captcha_token')
        );

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', strtolower(trim($validated['email'])))->first();

        if (!$user || !Hash::check($validated['password'], (string) $user->password)) {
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

        if ($request->has('session_cart') && is_array($request->session_cart)) {
            $this->mergeCartItems($user, $request->session_cart);
        }
        if ($request->has('session_wishlist') && is_array($request->session_wishlist)) {
            $this->mergeWishlistItems($user, $request->session_wishlist);
        }

        $this->startCustomerSession($request, $user);

        return response()->json([
            'success' => true,
            'user' => $this->formatUser($user),
            'cart_items' => $this->formatCartItems($user),
            'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
            'message' => 'Signed in successfully.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'success' => true,
            'user' => $this->formatUser($user),
            'cart_items' => $this->formatCartItems($user),
            'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            $user->tokens()->delete();
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->forget('user_auth_version');
            $request->session()->regenerateToken();
        }

        return response()->json(['success' => true, 'message' => 'Signed out.']);
    }

    // =========================================================================
    // Email Verification
    // =========================================================================

    public function resendVerificationEmail(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedEmail() && empty($user->pending_email)) {
            return response()->json(['success' => true, 'message' => 'Email address is already verified.']);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['success' => true, 'message' => 'Verification link sent.']);
    }

    public function verifyEmail(Request $request, int $id, string $hash)
    {
        $frontendUrl = rtrim((string) config('services.frontend.url', 'http://localhost:3000'), '/');
        $user = User::find($id);

        if (!$user) {
            return redirect()->away($frontendUrl . '/verify-email?verified=0&error=invalid_link');
        }

        $expectedEmail = $user->pending_email ?: $user->email;
        if (!hash_equals(sha1($expectedEmail), $hash)) {
            return redirect()->away($frontendUrl . '/verify-email?verified=0&error=invalid_link');
        }

        if (!empty($user->pending_email)) {
            $emailTaken = User::where('email', $user->pending_email)
                ->where('id', '!=', $user->id)
                ->exists();

            if ($emailTaken) {
                return redirect()->away($frontendUrl . '/verify-email?verified=0&error=email_taken');
            }

            $user->email = $user->pending_email;
            $user->pending_email = null;
            $user->email_verified_at = now();
            $user->save();

            return redirect()->away($frontendUrl . '/verify-email?verified=1&changed=1');
        }

        if (!$user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect()->away($frontendUrl . '/verify-email?verified=1');
    }

    // =========================================================================
    // Google OAuth Authentication (SEC-08, SEC-09, SEC-14)
    // =========================================================================

    protected function sanitizeRelativeRedirect(?string $path): string
    {
        $path = trim((string) $path);
        if (
            $path === ''
            || !str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
        ) {
            return '/account/orders';
        }

        return $path;
    }

    public function getGoogleAuthUrl(Request $request): JsonResponse
    {
        $safeRedirect = $this->sanitizeRelativeRedirect($request->query('redirect'));

        if (!$this->googleAuthService->isConfigured()) {
            return response()->json([
                'success' => true,
                'configured' => false,
                'url' => null,
                'message' => 'Google OAuth is not configured on the server.',
            ]);
        }

        $nonce = bin2hex(random_bytes(32));
        $authUrl = $this->createGoogleAuthorizationUrl($safeRedirect, hash('sha256', $nonce), $request);

        return response()->json([
            'success' => true,
            'configured' => true,
            'url' => $authUrl,
        ])->withCookie($this->makeOAuthNonceCookie($nonce, 10));
    }

    public function googleRedirect(Request $request)
    {
        $safeRedirect = $this->sanitizeRelativeRedirect($request->query('redirect'));
        $frontendUrl = config('services.frontend.url', 'http://localhost:3000');

        if (!$this->googleAuthService->isConfigured()) {
            return redirect()->away($frontendUrl . '/auth/callback?error=oauth_unconfigured');
        }

        $nonce = bin2hex(random_bytes(32));
        $authUrl = $this->createGoogleAuthorizationUrl($safeRedirect, hash('sha256', $nonce), $request);

        return redirect()->away($authUrl)->withCookie($this->makeOAuthNonceCookie($nonce, 10));
    }

    protected function resolveGoogleRedirectUri(?Request $request = null): string
    {
        $redirectUri = trim((string) config('services.google.redirect', '/api/auth/google/callback'));
        if ($redirectUri === '') {
            $redirectUri = '/api/auth/google/callback';
        }
        if (str_starts_with($redirectUri, '/')) {
            if (app()->environment('production')) {
                $appUrl = rtrim((string) config('app.url', ''), '/');
                if ($appUrl === '' || str_contains($appUrl, 'localhost') || str_contains($appUrl, '127.0.0.1')) {
                    abort(503, 'Google OAuth redirect URI must be configured for production.');
                }
                return $appUrl . $redirectUri;
            }
            if ($request) {
                return rtrim($request->getSchemeAndHttpHost(), '/') . $redirectUri;
            }
            return url($redirectUri);
        }

        return $redirectUri;
    }

    protected function createGoogleAuthorizationUrl(string $safeRedirect, string $nonceHash, ?Request $request = null): string
    {
        $state = Str::random(40);
        $codeVerifier = Str::random(64);
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        Cache::put("oauth_state:{$state}", [
            'redirect' => $safeRedirect,
            'code_verifier' => $codeVerifier,
            'nonce_hash' => $nonceHash,
        ], now()->addMinutes(10));

        $redirectUri = $this->resolveGoogleRedirectUri($request);

        $params = [
            'client_id' => $this->googleAuthService->getClientId(),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'access_type' => 'offline',
            'prompt' => 'select_account',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];

        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
    }

    public function googleCallback(Request $request)
    {
        $frontendUrl = config('services.frontend.url', 'http://localhost:3000');

        $stateKey = (string) $request->query('state', '');
        $stateData = $stateKey !== '' ? Cache::pull("oauth_state:{$stateKey}") : null;
        $cookieNonce = (string) $request->cookie(self::OAUTH_NONCE_COOKIE, '');

        if (
            !is_array($stateData)
            || empty($stateData['nonce_hash'])
            || $cookieNonce === ''
            || !hash_equals((string) $stateData['nonce_hash'], hash('sha256', $cookieNonce))
        ) {
            return redirect()->away($frontendUrl . '/auth/callback?error=invalid_state');
        }

        $safeRedirect = $this->sanitizeRelativeRedirect($stateData['redirect'] ?? '/account/orders');

        if ($request->has('error')) {
            return redirect()->away($frontendUrl . '/auth/callback?error=oauth_denied');
        }

        $code = (string) $request->query('code', '');
        if ($code === '' || !$this->googleAuthService->isConfigured()) {
            return redirect()->away($frontendUrl . '/auth/callback?error=oauth_failed');
        }

        try {
            $redirectUri = $this->resolveGoogleRedirectUri($request);

            $tokenResponse = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'code' => $code,
                'client_id' => $this->googleAuthService->getClientId(),
                'client_secret' => config('services.google.client_secret'),
                'redirect_uri' => $redirectUri,
                'grant_type' => 'authorization_code',
                'code_verifier' => $stateData['code_verifier'],
            ]);

            if (!$tokenResponse->successful()) {
                return redirect()->away($frontendUrl . '/auth/callback?error=oauth_failed');
            }

            $idToken = (string) ($tokenResponse->json('id_token') ?? '');
            $claims = $idToken !== '' ? $this->googleAuthService->verifyIdToken($idToken) : null;

            if (!$claims) {
                return redirect()->away($frontendUrl . '/auth/callback?error=unverified_email');
            }

            $user = $this->resolveGoogleUser($claims);
            if ($user instanceof JsonResponse) {
                return redirect()->away($frontendUrl . '/auth/callback?error=password_signin_required');
            }

            if (!$user->is_active) {
                return redirect()->away($frontendUrl . '/auth/callback?error=account_disabled');
            }

            $exchangeCode = bin2hex(random_bytes(32));
            Cache::put("oauth_exchange:{$exchangeCode}", [
                'user_id' => $user->id,
                'nonce_hash' => $stateData['nonce_hash'],
            ], now()->addSeconds(60));

            return redirect()->away(
                $frontendUrl . '/auth/callback?code=' . urlencode($exchangeCode) . '&redirect=' . urlencode($safeRedirect)
            );
        } catch (\Throwable $e) {
            Log::error('Google OAuth callback error', ['exception' => get_class($e)]);
            return redirect()->away($frontendUrl . '/auth/callback?error=oauth_failed');
        }
    }

    public function exchangeGoogleCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:128'],
            'session_cart' => ['nullable', 'array'],
            'session_wishlist' => ['nullable', 'array'],
        ]);

        $cookieNonce = (string) $request->cookie(self::OAUTH_NONCE_COOKIE, '');
        $payload = Cache::pull('oauth_exchange:' . $validated['code']);
        if (
            !is_array($payload)
            || empty($payload['user_id'])
            || empty($payload['nonce_hash'])
            || $cookieNonce === ''
            || !hash_equals((string) $payload['nonce_hash'], hash('sha256', $cookieNonce))
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid, expired, or unverified OAuth exchange code.',
            ], 401)->withCookie($this->expireOAuthNonceCookie());
        }

        $user = User::find($payload['user_id']);
        if (!$user || !$user->is_active) {
            return response()->json(['success' => false, 'message' => 'Account unavailable.'], 403)
                ->withCookie($this->expireOAuthNonceCookie());
        }

        if (!empty($validated['session_cart'])) {
            $this->mergeCartItems($user, $validated['session_cart']);
        }
        if (!empty($validated['session_wishlist'])) {
            $this->mergeWishlistItems($user, $validated['session_wishlist']);
        }

        $this->startCustomerSession($request, $user);

        return response()->json([
            'success' => true,
            'user' => $this->formatUser($user),
            'cart_items' => $this->formatCartItems($user),
            'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
            'message' => 'Signed in with Google successfully.',
        ])->withCookie($this->expireOAuthNonceCookie());
    }

    public function googleVerify(Request $request): JsonResponse
    {
        if ($request->has('is_demo') || $request->has('demo')) {
            return response()->json([
                'success' => false,
                'message' => 'Demo sign-in is disabled.',
            ], 422);
        }

        $validated = $request->validate([
            'credential' => ['required', 'string'],
            'session_cart' => ['nullable', 'array'],
            'session_wishlist' => ['nullable', 'array'],
        ]);

        $claims = $this->googleAuthService->verifyIdToken($validated['credential']);
        if (!$claims) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or unverified Google credential.',
            ], 401);
        }

        $user = $this->resolveGoogleUser($claims);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        if (!$user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Your account has been deactivated.',
            ], 403);
        }

        if (!empty($validated['session_cart'])) {
            $this->mergeCartItems($user, $validated['session_cart']);
        }
        if (!empty($validated['session_wishlist'])) {
            $this->mergeWishlistItems($user, $validated['session_wishlist']);
        }

        $this->startCustomerSession($request, $user);

        return response()->json([
            'success' => true,
            'user' => $this->formatUser($user),
            'cart_items' => $this->formatCartItems($user),
            'wishlist_ids' => Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray(),
            'message' => 'Signed in with Google successfully.',
        ]);
    }

    protected function resolveGoogleUser(array $claims): User|JsonResponse
    {
        $sub = $claims['sub'];
        $email = $claims['email'];

        $user = User::where('google_id', $sub)->first();
        if ($user) {
            return $user;
        }

        $existingByEmail = User::where('email', $email)->first();
        if ($existingByEmail) {
            if ($existingByEmail->email_verified_at === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please sign in with your password and verify your email before linking Google.',
                ], 409);
            }

            $existingByEmail->google_id = $sub;
            if ($claims['picture'] && empty($existingByEmail->avatar)) {
                $existingByEmail->avatar = $claims['picture'];
            }
            $existingByEmail->save();

            return $existingByEmail;
        }

        $created = User::create([
            'name' => $claims['name'],
            'email' => $email,
            'google_id' => $sub,
            'avatar' => $claims['picture'],
            'password' => Hash::make(Str::random(32)),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->notificationService->notifyAdmin(
            type: 'new_customer',
            title: "New customer (Google): {$created->name}",
            message: "{$created->name} ({$created->email}) signed up via Google.",
            link: '/admin/customers',
            data: ['user_id' => $created->id]
        );
        $this->notificationService->notifyUser(
            userId: $created->id,
            type: 'account_welcome',
            title: 'Welcome to ProtoKeyLabs',
            message: 'Your Google account is linked and ready.',
            link: '/shop'
        );

        return $created;
    }

    // =========================================================================
    // Password Recovery & Reset (SEC-13)
    // =========================================================================

    public function forgotPassword(Request $request): JsonResponse
    {
        $this->captchaService->verifyOrFail(
            $request->input('captcha_id'),
            $request->input('captcha_code'),
            'captcha_code',
            $request->input('captcha_token')
        );
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        try {
            Password::broker()->sendResetLink([
                'email' => strtolower(trim($validated['email'])),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Password reset dispatch issue', ['exception' => get_class($e)]);
        }

        return response()->json([
            'success' => true,
            'message' => 'If an account exists with that email, password recovery instructions have been sent.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::broker()->reset(
            [
                'email' => strtolower(trim($validated['email'])),
                'password' => $validated['password'],
                'password_confirmation' => $request->input('password_confirmation'),
                'token' => $validated['token'],
            ],
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => null,
                    'auth_version' => ((int) $user->auth_version) + 1,
                ])->save();

                $user->tokens()->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired password reset token.',
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Your password has been reset. You can now sign in with your new password.',
        ]);
    }

    // =========================================================================
    // Cart Database Operations (SEC-07)
    // =========================================================================

    public function getCart(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'success' => true,
            'items' => $this->formatCartItems($user),
        ]);
    }

    public function syncCart(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'items' => ['required', 'array', 'max:20'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.qty' => ['nullable', 'integer', 'min:1', 'max:10'],
            'items.*.scale' => ['nullable', 'string', 'max:32'],
            'items.*.variation_id' => ['nullable', 'integer'],
        ]);

        $this->mergeCartItems($user, $validated['items'], true);

        return response()->json([
            'success' => true,
            'items' => $this->formatCartItems($user),
            'message' => 'Cart synchronized with database.',
        ]);
    }

    public function addToCart(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'qty' => ['nullable', 'integer', 'min:1', 'max:10'],
            'scale' => ['nullable', 'string', 'max:32'],
            'variation_id' => ['nullable', 'integer'],
        ]);

        $product = Product::active()->findOrFail($validated['product_id']);
        $variation = $this->resolveProductVariation(
            $product,
            isset($validated['variation_id']) ? (int) $validated['variation_id'] : null
        );

        $qty = min(10, max(1, (int) ($validated['qty'] ?? 1)));
        $scale = $variation ? $variation->scale : null;
        $version = $variation ? $variation->version : null;

        $existing = CartItem::where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->where(function ($q) use ($variation) {
                if ($variation) {
                    $q->where('variation_id', $variation->id);
                } else {
                    $q->whereNull('variation_id');
                }
            })
            ->first();

        if ($existing) {
            $existing->qty = min(10, $existing->qty + $qty);
            if ($variation) {
                $existing->variation_id = $variation->id;
                $existing->scale = $scale;
                $existing->version = $version;
            }
            $existing->save();
        } else {
            CartItem::create([
                'user_id' => $user->id,
                'product_id' => $product->id,
                'scale' => $scale,
                'version' => $version,
                'variation_id' => $variation?->id,
                'qty' => $qty,
            ]);
        }

        return response()->json([
            'success' => true,
            'items' => $this->formatCartItems($user),
            'message' => 'Added to cart.',
        ]);
    }

    public function updateCartQty(Request $request, int $productId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'qty' => ['required', 'integer', 'max:10'],
            'scale' => ['nullable', 'string', 'max:32'],
            'variation_id' => ['nullable', 'integer'],
        ]);

        $qty = (int) $validated['qty'];
        $scale = $validated['scale'] ?? null;
        $variationId = $validated['variation_id'] ?? null;

        $itemQuery = CartItem::where('user_id', $user->id)
            ->where('product_id', $productId);

        if ($variationId) {
            $itemQuery->where('variation_id', (int) $variationId);
        } else {
            $itemQuery->where(function ($q) use ($scale) {
                if ($scale) {
                    $q->where('scale', $scale);
                } else {
                    $q->whereNull('scale')->orWhere('scale', '');
                }
            });
        }

        if ($qty <= 0) {
            $itemQuery->delete();
        } else {
            $item = $itemQuery->first();
            if ($item) {
                $item->qty = min(10, $qty);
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
        /** @var User $user */
        $user = $request->user();
        $scale = $request->input('scale') ?: null;
        $variationId = $request->input('variation_id');

        $query = CartItem::where('user_id', $user->id)
            ->where('product_id', $productId);

        if ($variationId) {
            $query->where('variation_id', (int) $variationId);
        } else {
            $query->where(function ($q) use ($scale) {
                if ($scale) {
                    $q->where('scale', $scale);
                } else {
                    $q->whereNull('scale')->orWhere('scale', '');
                }
            });
        }

        $query->delete();

        return response()->json([
            'success' => true,
            'items' => $this->formatCartItems($user),
        ]);
    }

    public function clearCart(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        CartItem::where('user_id', $user->id)->delete();

        return response()->json(['success' => true, 'items' => []]);
    }

    // =========================================================================
    // Wishlist Database Operations
    // =========================================================================

    public function wishlist(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $products = Product::whereHas('wishlist', fn ($q) => $q->where('user_id', $user->id))
            ->with(['series', 'primaryImage', 'images', 'variations'])
            ->active()
            ->get();

        $ids = Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray();

        return response()->json([
            'success' => true,
            'ids' => $ids,
            'products' => ProductResource::collection($products),
        ]);
    }

    public function toggleWishlist(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate(['product_id' => ['required', 'integer', 'exists:products,id']]);

        $wish = Wishlist::where('user_id', $user->id)->where('product_id', $validated['product_id'])->first();
        if ($wish) {
            $wish->delete();
            $added = false;
        } else {
            Wishlist::create(['user_id' => $user->id, 'product_id' => $validated['product_id']]);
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
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'product_ids' => ['required', 'array', 'max:100'],
            'product_ids.*' => ['integer', 'exists:products,id'],
        ]);

        $this->mergeWishlistItems($user, $validated['product_ids']);

        $ids = Wishlist::where('user_id', $user->id)->pluck('product_id')->toArray();
        $products = Product::whereIn('id', $ids)->with(['series', 'primaryImage', 'images', 'variations'])->active()->get();

        return response()->json([
            'success' => true,
            'ids' => $ids,
            'products' => ProductResource::collection($products),
            'message' => 'Wishlist synchronized with database.',
        ]);
    }

    // =========================================================================
    // Orders, Invoice, Addresses, Profile & Reviews
    // =========================================================================

    public function orders(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $orders = Order::with(['items', 'statusHistories'])
            ->where('user_id', $user->id)
            ->latest()
            ->paginate(20);

        return response()->json([
            'success' => true,
            'orders' => OrderResource::collection($orders->items()),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    public function order(Request $request, string $orderNumber): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $order = Order::with(['items', 'statusHistories'])
            ->where('order_number', $orderNumber)
            ->where('user_id', $user->id)
            ->firstOrFail();

        return response()->json(['success' => true, 'order' => new OrderResource($order)]);
    }

    public function cancelOrder(Request $request, string $orderNumber): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $order = Order::where('order_number', $orderNumber)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $success = $this->orderService->cancelOrder($order, $user, $validated['reason'] ?? null);

        if ($success) {
            return response()->json([
                'success' => true,
                'message' => 'Order cancelled successfully.',
                'order' => new OrderResource($order->fresh(['items', 'statusHistories'])),
            ]);
        }

        return response()->json(['success' => false, 'message' => 'Order cannot be cancelled in its current state.'], 400);
    }

    public function invoice(Request $request, string $orderNumber): HttpResponse
    {
        /** @var User $user */
        $user = $request->user();

        $order = Order::with(['items', 'user'])
            ->where('order_number', $orderNumber)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $pdf = Pdf::loadView('invoices.order', ['order' => $order]);

        return $pdf->download("invoice-{$order->order_number}.pdf");
    }

    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,' . $user->id],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[\d\s+\-()]{7,20}$/'],
            'current_password' => ['nullable', 'string'],
        ], [
            'phone.regex' => 'Phone number must contain only numbers and standard phone symbols (+, -, ()).',
        ]);

        $newEmail = strtolower(trim($validated['email']));
        $emailChanged = $newEmail !== strtolower($user->email);

        if ($emailChanged) {
            if (empty($validated['current_password']) || !Hash::check($validated['current_password'], (string) $user->password)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Current password is required to change your email address.',
                ], 422);
            }

            $emailPendingConflict = User::where('pending_email', $newEmail)
                ->where('id', '!=', $user->id)
                ->exists();

            if ($emailPendingConflict) {
                return response()->json([
                    'success' => false,
                    'message' => 'That email address is already pending verification on another account.',
                ], 422);
            }

            $oldEmail = $user->email;
            $user->pending_email = $newEmail;
            $user->name = $validated['name'];
            $user->phone = $validated['phone'] ?? null;
            $user->save();

            try {
                Mail::raw(
                    'Hello ' . e($user->name) . ", a request was made to change your ProtoKeyLabs account email to {$newEmail}. A verification link has been sent to the new address. If you did not authorize this, contact support immediately.",
                    function ($m) use ($oldEmail) {
                        $m->to($oldEmail)->subject('ProtoKeyLabs Security Notice: Email Change Requested');
                    }
                );
                $user->sendEmailVerificationNotification();
            } catch (\Throwable $e) {
                Log::warning('Email change notification issue: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'user' => $this->formatUser($user),
                'message' => 'Confirmation link sent to your new email address. Your current email stays active until verified.',
            ]);
        }

        $user->update([
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'user' => $this->formatUser($user),
            'message' => 'Profile updated successfully.',
        ]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (!Hash::check($validated['current_password'], (string) $user->password)) {
            return response()->json(['success' => false, 'message' => 'Current password does not match.'], 422);
        }

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => null,
            'auth_version' => ((int) $user->auth_version) + 1,
        ])->save();

        $user->tokens()->delete();

        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->put('user_auth_version', $user->auth_version);
        }

        return response()->json(['success' => true, 'message' => 'Password updated securely.']);
    }

    public function addresses(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'success' => true,
            'addresses' => $user->addresses()->orderByDesc('is_default')->get(),
        ]);
    }

    public function storeAddress(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', 'regex:/^[\d\s+\-()]{7,20}$/'],
            'address_line1' => ['required', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['required', 'string', 'max:100'],
            'state_code' => ['nullable', 'string', 'max:32'],
            'pincode' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Za-z\s\-]{2,20}$/'],
            'country' => ['required', 'string', 'max:100'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'is_default' => ['boolean'],
        ]);

        if ($request->boolean('is_default')) {
            $user->addresses()->update(['is_default' => false]);
        }

        $address = $user->addresses()->create($validated);

        return response()->json(['success' => true, 'address' => $address, 'message' => 'Address saved successfully.']);
    }

    public function deleteAddress(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $addr = Address::where('user_id', $user->id)->where('id', $id)->firstOrFail();
        $addr->delete();

        return response()->json(['success' => true, 'message' => 'Address deleted.']);
    }

    public function setDefaultAddress(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->addresses()->update(['is_default' => false]);
        $addr = Address::where('user_id', $user->id)->where('id', $id)->firstOrFail();
        $addr->update(['is_default' => true]);

        return response()->json(['success' => true, 'message' => 'Default address set.']);
    }

    public function reviewEligibility(Request $request, int $productId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        Product::active()->findOrFail($productId);

        $hasReviewed = Review::where('user_id', $user->id)
            ->where('product_id', $productId)
            ->exists();

        $deliveredOrder = Order::where('user_id', $user->id)
            ->where('status', 'delivered')
            ->whereHas('items', fn ($q) => $q->where('product_id', $productId))
            ->latest()
            ->first();

        $hasPendingOrder = false;
        if (!$deliveredOrder) {
            $hasPendingOrder = Order::where('user_id', $user->id)
                ->whereNotIn('status', ['delivered', 'cancelled', 'refunded'])
                ->whereHas('items', fn ($q) => $q->where('product_id', $productId))
                ->exists();
        }

        $emailVerified = $user->hasVerifiedEmail();
        $canReview = $emailVerified && !$hasReviewed && $deliveredOrder !== null;

        $reason = match (true) {
            !$emailVerified => 'email_unverified',
            $hasReviewed => 'already_reviewed',
            $deliveredOrder !== null => 'ok',
            $hasPendingOrder => 'awaiting_delivery',
            default => 'purchase_required',
        };

        return response()->json([
            'success' => true,
            'can_review' => $canReview,
            'has_reviewed' => $hasReviewed,
            'has_delivered_purchase' => $deliveredOrder !== null,
            'has_pending_order' => $hasPendingOrder,
            'reason' => $reason,
        ]);
    }

    public function submitReview(Request $request, int $productId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (!$user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'message' => 'Please verify your email address before submitting a review.',
            ], 403);
        }

        Product::active()->findOrFail($productId);

        if ($request->hasFile('images') || is_array($request->file('image'))) {
            throw ValidationException::withMessages([
                'image' => ['Only a single image may be uploaded per review.'],
            ]);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'min:3', 'max:2000'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:4096'],
        ]);

        if (Review::where('user_id', $user->id)->where('product_id', $productId)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'You have already reviewed this product.',
            ], 422);
        }

        $deliveredOrder = Order::where('user_id', $user->id)
            ->where('status', 'delivered')
            ->whereHas('items', fn ($q) => $q->where('product_id', $productId))
            ->latest()
            ->first();

        if (!$deliveredOrder) {
            return response()->json([
                'success' => false,
                'message' => 'Only customers who have purchased and received this product (Delivered order) can submit a review.',
            ], 403);
        }

        $imageUrl = null;
        $imagePath = null;
        if ($request->hasFile('image')) {
            $file = $request->file('image');
            try {
                if ($this->cloudinaryService->isConfigured()) {
                    $uploaded = $this->cloudinaryService->uploadMedia($file, 'protokeylabs/reviews');
                    $imageUrl = $uploaded['url'] ?? null;
                } else {
                    $imagePath = $this->cloudinaryService->storePrivateImageStripExif($file, 'reviews', 'local');
                }
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages([
                    'image' => [$e->getMessage()],
                ]);
            }
        }

        $review = Review::create([
            'user_id' => $user->id,
            'product_id' => $productId,
            'order_id' => $deliveredOrder->id,
            'rating' => (int) $validated['rating'],
            'title' => $validated['title'] ?? null,
            'body' => $validated['body'],
            'image_url' => $imageUrl,
            'image_path' => $imagePath,
            'is_approved' => false,
        ]);

        if ($imagePath !== null && $review->image_url === null) {
            $review->image_url = "/api/reviews/{$review->id}/image";
            $review->save();
        }

        $review->load('user:id,name,avatar', 'product:id,name');

        $this->notificationService->notifyAdmin(
            type: 'new_review',
            title: "New review on " . ($review->product?->name ?? 'product'),
            message: "{$user->name} rated " . ($review->rating) . "/5 and is awaiting moderation.",
            link: '/admin/reviews',
            data: ['review_id' => $review->id, 'product_id' => $productId]
        );

        return response()->json([
            'success' => true,
            'review' => new ReviewResource($review),
            'message' => 'Thank you! Your review has been submitted for moderation.',
        ]);
    }

    public function getReviewImage(Request $request, int $id)
    {
        $review = Review::findOrFail($id);

        $viewer = Auth::guard('web')->user() ?? Auth::guard('sanctum')->user();
        $isAuthor = $viewer instanceof User && (int) $viewer->id === (int) $review->user_id;
        $isAdmin = Auth::guard('admin')->check();

        if (!$review->is_approved && !$isAuthor && !$isAdmin) {
            abort(404);
        }

        if (!$review->image_path || !Storage::disk('local')->exists($review->image_path)) {
            abort(404);
        }

        $mime = Storage::disk('local')->mimeType($review->image_path) ?: 'image/jpeg';
        $cacheControl = $review->is_approved ? 'public, max-age=86400' : 'private, no-store';

        return response()->file(Storage::disk('local')->path($review->image_path), [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $cacheControl,
        ]);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    protected function startCustomerSession(Request $request, User $user): void
    {
        $user->refresh();
        Auth::guard('web')->login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->put('user_auth_version', (int) ($user->auth_version ?: 1));
        }
    }

    protected function makeOAuthNonceCookie(string $nonce, int $minutes)
    {
        return cookie(
            name: self::OAUTH_NONCE_COOKIE,
            value: $nonce,
            minutes: $minutes,
            path: '/',
            domain: config('session.domain'),
            secure: (bool) config('session.secure', !app()->environment('local', 'testing')),
            httpOnly: true,
            raw: false,
            sameSite: 'lax'
        );
    }

    protected function expireOAuthNonceCookie()
    {
        return cookie()->forget(
            name: self::OAUTH_NONCE_COOKIE,
            path: '/',
            domain: config('session.domain')
        );
    }

    protected function formatUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'pending_email' => $user->pending_email,
            'phone' => $user->phone,
            'avatar' => $user->avatar_url,
            'email_verified' => $user->hasVerifiedEmail(),
        ];
    }

    protected function resolveProductVariation(Product $product, ?int $variationId)
    {
        $variationCount = $product->variations()->count();

        if ($variationCount > 0) {
            if ($variationId === null) {
                if ($variationCount === 1 && !($product->has_scales ?? true)) {
                    return $product->variations()->first();
                }

                throw ValidationException::withMessages([
                    'variation_id' => ["Please select a scale variation for {$product->name}."],
                ]);
            }

            $variation = $product->variations()->where('id', $variationId)->first();
            if (!$variation) {
                throw ValidationException::withMessages([
                    'variation_id' => ['Selected variation does not belong to this product.'],
                ]);
            }

            return $variation;
        }

        if ($variationId !== null) {
            throw ValidationException::withMessages([
                'variation_id' => ['Selected variation does not belong to this product.'],
            ]);
        }

        return null;
    }

    protected function mergeCartItems(User $user, array $items, bool $strict = false): void
    {
        foreach (array_slice($items, 0, 20) as $item) {
            if (empty($item['product_id'])) {
                continue;
            }
            $product = Product::active()->find((int) $item['product_id']);
            if (!$product) {
                continue;
            }

            $qty = min(10, max(1, (int) ($item['qty'] ?? 1)));
            $variationId = !empty($item['variation_id']) ? (int) $item['variation_id'] : null;

            try {
                $variation = $this->resolveProductVariation($product, $variationId);
            } catch (ValidationException $e) {
                if ($strict) {
                    throw $e;
                }
                continue;
            }

            $effectiveScale = $variation ? $variation->scale : null;
            $effectiveVersion = $variation ? $variation->version : null;

            $existing = CartItem::where('user_id', $user->id)
                ->where('product_id', $product->id)
                ->where(function ($q) use ($variation) {
                    if ($variation) {
                        $q->where('variation_id', $variation->id);
                    } else {
                        $q->whereNull('variation_id');
                    }
                })
                ->first();

            if ($existing) {
                $existing->qty = min(10, max($existing->qty, $qty));
                if ($variation) {
                    $existing->variation_id = $variation->id;
                    $existing->scale = $effectiveScale;
                    $existing->version = $effectiveVersion;
                }
                $existing->save();
            } else {
                CartItem::create([
                    'user_id' => $user->id,
                    'product_id' => $product->id,
                    'scale' => $effectiveScale,
                    'version' => $effectiveVersion,
                    'variation_id' => $variation?->id,
                    'qty' => $qty,
                ]);
            }
        }
    }

    protected function mergeWishlistItems(User $user, array $productIds): void
    {
        $validIds = Product::active()
            ->whereIn('id', array_slice(array_map('intval', $productIds), 0, 100))
            ->pluck('id');

        foreach ($validIds as $productId) {
            Wishlist::firstOrCreate([
                'user_id' => $user->id,
                'product_id' => $productId,
            ]);
        }
    }

    protected function formatCartItems(User $user): array
    {
        $cartItems = CartItem::with(['product.series', 'product.primaryImage', 'product.images', 'product.variations', 'variation'])
            ->where('user_id', $user->id)
            ->get();

        return $cartItems->map(function ($item) {
            $product = $item->product;
            if (!$product) {
                return null;
            }

            $primaryImg = $product->primaryImage?->url ?? $product->images->first()?->url;
            if (is_string($primaryImg)) {
                $primaryImg = app(\App\Services\CloudinaryService::class)->applyWatermarkToUrl($primaryImg);
            }
            $price = (float) $product->price;
            $comparePrice = $product->compare_price ? (float) $product->compare_price : null;
            $priceInr = $product->price_inr !== null ? (float) $product->price_inr : null;
            $comparePriceInr = $product->compare_price_inr !== null ? (float) $product->compare_price_inr : null;
            $stockQty = (int) $product->stock_qty;

            $version = $item->version;

            if ($item->variation_id && $item->variation && $item->variation->product_id === $product->id) {
                $price = (float) $item->variation->price;
                $comparePrice = $item->variation->compare_price ? (float) $item->variation->compare_price : null;
                $priceInr = $item->variation->price_inr !== null ? (float) $item->variation->price_inr : $priceInr;
                $comparePriceInr = $item->variation->compare_price_inr !== null ? (float) $item->variation->compare_price_inr : null;
                $stockQty = (int) $item->variation->stock_qty;
                $version = $item->variation->version ?? $version;
            } elseif ($item->scale) {
                $var = $product->variations->firstWhere('scale', $item->scale);
                if ($var) {
                    $price = (float) $var->price;
                    $comparePrice = $var->compare_price ? (float) $var->compare_price : null;
                    $priceInr = $var->price_inr !== null ? (float) $var->price_inr : $priceInr;
                    $comparePriceInr = $var->compare_price_inr !== null ? (float) $var->compare_price_inr : null;
                    $stockQty = (int) $var->stock_qty;
                    $version = $var->version ?? $version;
                }
            }

            return [
                'id' => $item->id,
                'product_id' => $product->id,
                'variation_id' => $item->variation_id,
                'has_scales' => (bool) ($product->has_scales ?? true),
                'name' => $product->name,
                'slug' => $product->slug,
                'image' => $primaryImg,
                'price' => $price,
                'compare_price' => $comparePrice,
                'price_inr' => $priceInr,
                'compare_price_inr' => $comparePriceInr,
                'qty' => (int) $item->qty,
                'stock_qty' => $stockQty,
                'series' => $product->series?->name ?? 'ProtoKeyLabs',
                'scale' => $item->scale,
                'version' => $version,
            ];
        })->filter()->values()->toArray();
    }
}
