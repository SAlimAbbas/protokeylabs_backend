<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminCustomOrderUpdateRequest;
use App\Http\Requests\AdminProductRequest;
use App\Http\Requests\AdminReviewReplyRequest;
use App\Http\Requests\AdminSettingsRequest;
use App\Http\Requests\AdminTrackingRequest;
use App\Mail\CustomOrderUpdatedMail;
use App\Models\AdminUser;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Coupon;
use App\Models\CustomOrderRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariation;
use App\Models\Review;
use App\Models\Series;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CloudinaryService;
use App\Services\CurrencyRateService;
use App\Services\GoogleAuthService;
use App\Services\NotificationService;
use App\Services\OrderService;
use App\Services\RazorpayPaymentService;
use App\Services\SeoSettingsService;
use App\Services\SettingService;
use App\Services\TotpService;
use App\Support\CatalogCache;
use App\Support\HtmlSanitizer;
use App\Support\SafeLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminApiController extends Controller
{
    private const ADMIN_TRUSTED_DEVICE_COOKIE = 'pkl_admin_trusted_device';
    private const ADMIN_REMEMBER_MINUTES = 43200; // 30 days

    public function __construct(
        protected SettingService $settingService,
        protected CloudinaryService $cloudinaryService,
        protected RazorpayPaymentService $razorpayService,
        protected GoogleAuthService $googleAuthService,
        protected OrderService $orderService,
        protected TotpService $totpService,
        protected AuditService $auditService,
        protected NotificationService $notificationService,
        protected CurrencyRateService $currencyRateService,
        protected SeoSettingsService $seoSettingsService
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:32'],
            'remember' => ['nullable', 'boolean'],
            'remember_device' => ['nullable', 'boolean'],
        ]);

        $rememberRequested = (bool) ($validated['remember'] ?? $validated['remember_device'] ?? false);

        $email = strtolower(trim($validated['email']));
        $bucket = sha1($email . '|' . $request->ip());
        $lockKey = 'admin_login_lock:' . $bucket;
        $failKey = 'admin_login_fails:' . $bucket;

        if (Cache::has($lockKey)) {
            $this->auditService->log(
                action: 'admin.login.locked',
                actorType: 'admin',
                actorEmail: $email,
                request: $request
            );

            return response()->json([
                'success' => false,
                'message' => 'Too many failed attempts from this IP for this account. Please try again in 15 minutes.',
            ], 429);
        }

        $admin = AdminUser::where('email', $email)->first();

        if (!$admin || !Hash::check($validated['password'], (string) $admin->password)) {
            $failures = ((int) Cache::get($failKey, 0)) + 1;
            Cache::put($failKey, $failures, now()->addMinutes(15));
            if ($failures >= 5) {
                Cache::put($lockKey, true, now()->addMinutes(15));
            }

            $this->auditService->log(
                action: 'admin.login.failed',
                actorType: 'admin',
                actorEmail: $email,
                metadata: ['failures' => $failures],
                request: $request
            );

            return response()->json([
                'success' => false,
                'message' => 'Invalid administrator credentials.',
            ], 401);
        }

        Cache::forget($failKey);
        Cache::forget($lockKey);

        if ($admin->mfa_enabled && !empty($admin->mfa_secret)) {
            if ($this->isAdminMfaLocked($admin)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many failed MFA attempts for this administrator account. Please try again in 15 minutes.',
                ], 429);
            }

            $code = trim((string) ($validated['code'] ?? ''));
            if ($code === '' && $this->hasValidTrustedDeviceCookie($request, $admin)) {
                return $this->completeAdminLogin($request, $admin, true, true);
            }

            if ($code === '') {
                $mfaToken = bin2hex(random_bytes(32));
                Cache::put("admin_mfa_challenge:{$mfaToken}", [
                    'admin_id' => $admin->id,
                    'ip' => $request->ip(),
                    'remember' => $rememberRequested,
                ], now()->addMinutes(5));

                return response()->json([
                    'success' => true,
                    'mfa_required' => true,
                    'mfa_token' => $mfaToken,
                    'message' => 'Multi-factor verification required.',
                ]);
            }

            if ($failureResponse = $this->attemptAdminMfaVerification($admin, $code, $request)) {
                return $failureResponse;
            }

            return $this->completeAdminLogin($request, $admin, $rememberRequested, $rememberRequested);
        }

        return $this->completeAdminLogin($request, $admin, $rememberRequested, false);
    }

    public function verifyMfa(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mfa_token' => ['required', 'string', 'max:128'],
            'code' => ['required', 'string', 'max:32'],
            'remember' => ['nullable', 'boolean'],
            'remember_device' => ['nullable', 'boolean'],
        ]);

        $challengeKey = 'admin_mfa_challenge:' . $validated['mfa_token'];
        $challenge = Cache::get($challengeKey);

        if (
            !is_array($challenge)
            || empty($challenge['admin_id'])
            || ($challenge['ip'] ?? null) !== $request->ip()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'MFA session expired or invalid. Please sign in again.',
            ], 401);
        }

        $admin = AdminUser::find($challenge['admin_id']);
        if (!$admin || !$admin->mfa_enabled || empty($admin->mfa_secret)) {
            Cache::forget($challengeKey);

            return response()->json([
                'success' => false,
                'message' => 'MFA is not active for this administrator.',
            ], 401);
        }

        if ($failureResponse = $this->attemptAdminMfaVerification($admin, $validated['code'], $request, $challengeKey)) {
            return $failureResponse;
        }

        $rememberDevice = (bool) ($validated['remember_device'] ?? $validated['remember'] ?? ($challenge['remember'] ?? false));
        Cache::forget($challengeKey);

        return $this->completeAdminLogin($request, $admin, $rememberDevice, $rememberDevice);
    }

    public function mfaSetup(Request $request): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');

        $rules = [
            'current_password' => ['required', 'string'],
        ];
        if ($admin->mfa_enabled && !empty($admin->mfa_secret)) {
            $rules['current_code'] = ['required', 'string', 'max:32'];
        }
        $validated = $request->validate($rules);

        if (!Hash::check($validated['current_password'], (string) $admin->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Current administrator password is incorrect.',
            ], 422);
        }

        if ($admin->mfa_enabled && !empty($admin->mfa_secret)) {
            if ($failureResponse = $this->attemptAdminMfaVerification(
                $admin,
                (string) ($validated['current_code'] ?? ''),
                $request,
                null,
                422
            )) {
                return $failureResponse;
            }
        }

        $secret = $this->totpService->generateSecret();
        Cache::put("admin_mfa_pending:{$admin->id}", [
            'secret' => $secret,
            'authorized' => true,
        ], now()->addMinutes(15));

        return response()->json([
            'success' => true,
            'secret' => $secret,
            'otpauth_uri' => $this->totpService->getProvisioningUri('ProtoKeyLabs Admin', $admin->email, $secret),
        ]);
    }

    public function mfaEnable(Request $request): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'code' => ['required', 'string', 'max:16'],
        ]);

        if (!Hash::check($validated['current_password'], (string) $admin->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Current administrator password is incorrect.',
            ], 422);
        }

        $pending = Cache::get("admin_mfa_pending:{$admin->id}");
        $pendingSecret = is_array($pending) && !empty($pending['authorized']) ? ($pending['secret'] ?? null) : null;
        if (!is_string($pendingSecret) || $pendingSecret === '') {
            return response()->json([
                'success' => false,
                'message' => 'No authorized MFA setup session found. Start setup again with your password.',
            ], 422);
        }

        if ($this->isAdminMfaLocked($admin)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many failed MFA attempts for this administrator account. Please try again in 15 minutes.',
            ], 429);
        }

        if (!$this->totpService->verifyCode($pendingSecret, $validated['code'], $admin->id)) {
            $locked = $this->recordFailedMfaAttempt($admin, $request);
            return response()->json([
                'success' => false,
                'message' => $locked
                    ? 'Too many failed MFA verification attempts for this administrator account.'
                    : 'Verification code did not match. Ensure device clock is synced.',
            ], $locked ? 429 : 422);
        }

        $this->clearAdminMfaFailures($admin);
        $recoveryCodes = $this->totpService->generateRecoveryCodes(8);
        $hashedRecoveryCodes = array_map(fn (string $c) => Hash::make($c), $recoveryCodes);

        $admin->forceFill([
            'mfa_secret' => $pendingSecret,
            'mfa_enabled' => true,
            'mfa_recovery_codes' => $hashedRecoveryCodes,
        ])->save();

        Cache::forget("admin_mfa_pending:{$admin->id}");

        $this->auditService->log(
            action: 'admin.mfa.enabled',
            actorType: 'admin',
            actorId: $admin->id,
            actorEmail: $admin->email,
            request: $request
        );

        return response()->json([
            'success' => true,
            'recovery_codes' => $recoveryCodes,
            'admin' => $this->formatAdmin($admin),
            'message' => 'Authenticator MFA is now enabled.',
        ]);
    }

    public function mfaDisable(Request $request): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');

        $validated = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        if (!Hash::check($validated['password'], (string) $admin->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Current administrator password is incorrect.',
            ], 422);
        }

        if ($admin->mfa_enabled) {
            if ($failureResponse = $this->attemptAdminMfaVerification($admin, $validated['code'], $request, null, 422)) {
                return $failureResponse;
            }
        }

        $admin->forceFill([
            'mfa_enabled' => false,
            'mfa_secret' => null,
            'mfa_recovery_codes' => null,
        ])->save();

        $this->auditService->log(
            action: 'admin.mfa.disabled',
            actorType: 'admin',
            actorId: $admin->id,
            actorEmail: $admin->email,
            request: $request
        );

        return response()->json([
            'success' => true,
            'admin' => $this->formatAdmin($admin),
            'message' => 'Authenticator MFA has been disabled.',
        ]);
    }

    protected function completeAdminLogin(
        Request $request,
        AdminUser $admin,
        bool $rememberSession = false,
        bool $trustDevice = false
    ): JsonResponse {
        $admin->refresh();
        if ($rememberSession) {
            Auth::guard('admin')->setRememberDuration(self::ADMIN_REMEMBER_MINUTES);
        }
        Auth::guard('admin')->login($admin, $rememberSession);
        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->put('admin_auth_version', (int) ($admin->auth_version ?: 1));
        }

        $this->auditService->log(
            action: 'admin.login.success',
            actorType: 'admin',
            actorId: $admin->id,
            actorEmail: $admin->email,
            metadata: ['remember_30d' => $rememberSession, 'trusted_device' => $trustDevice],
            request: $request
        );

        $response = response()->json([
            'success' => true,
            'mfa_required' => false,
            'admin' => $this->formatAdmin($admin),
            'message' => 'Administrator session initialized.',
        ]);

        if ($trustDevice && $admin->mfa_enabled) {
            $response->withCookie($this->makeTrustedDeviceCookie($request, $admin));
        }

        return $response;
    }

    protected function trustedDeviceSigningKey(): string
    {
        return hash_hmac('sha256', 'admin-trusted-device-v1', (string) config('app.key'));
    }

    protected function trustedDeviceUaHash(Request $request): string
    {
        return hash('sha256', substr((string) $request->userAgent(), 0, 255));
    }

    protected function makeTrustedDeviceCookie(Request $request, AdminUser $admin)
    {
        $payload = [
            'aid' => (int) $admin->id,
            'av' => (int) ($admin->auth_version ?: 1),
            'ua' => $this->trustedDeviceUaHash($request),
            'exp' => now()->addMinutes(self::ADMIN_REMEMBER_MINUTES)->timestamp,
        ];
        $encoded = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $encoded, $this->trustedDeviceSigningKey());

        return cookie(
            name: self::ADMIN_TRUSTED_DEVICE_COOKIE,
            value: $encoded . '.' . $sig,
            minutes: self::ADMIN_REMEMBER_MINUTES,
            path: '/',
            domain: config('session.domain'),
            secure: (bool) config('session.secure', !app()->environment('local', 'testing')),
            httpOnly: true,
            raw: false,
            sameSite: 'lax'
        );
    }

    protected function hasValidTrustedDeviceCookie(Request $request, AdminUser $admin): bool
    {
        $raw = (string) $request->cookie(self::ADMIN_TRUSTED_DEVICE_COOKIE, '');
        if ($raw === '' || !str_contains($raw, '.')) {
            return false;
        }
        [$encoded, $sig] = explode('.', $raw, 2);
        if ($encoded === '' || $sig === '') {
            return false;
        }
        $expectedSig = hash_hmac('sha256', $encoded, $this->trustedDeviceSigningKey());
        if (!hash_equals($expectedSig, $sig)) {
            return false;
        }
        $padded = str_pad(strtr($encoded, '-_', '+/'), strlen($encoded) % 4 === 0 ? strlen($encoded) : strlen($encoded) + 4 - strlen($encoded) % 4, '=');
        $decoded = json_decode((string) base64_decode($padded, true), true);
        if (!is_array($decoded)) {
            return false;
        }
        if (
            (int) ($decoded['aid'] ?? 0) !== (int) $admin->id
            || (int) ($decoded['av'] ?? 0) !== (int) ($admin->auth_version ?: 1)
            || (int) ($decoded['exp'] ?? 0) < now()->timestamp
        ) {
            return false;
        }

        return hash_equals((string) ($decoded['ua'] ?? ''), $this->trustedDeviceUaHash($request));
    }

    protected function isAdminMfaLocked(AdminUser $admin): bool
    {
        return Cache::has("admin_mfa_lock:{$admin->id}");
    }

    protected function clearAdminMfaFailures(AdminUser $admin): void
    {
        Cache::forget("admin_mfa_fails:{$admin->id}");
        Cache::forget("admin_mfa_lock:{$admin->id}");
    }

    protected function recordFailedMfaAttempt(AdminUser $admin, Request $request): bool
    {
        $failKey = "admin_mfa_fails:{$admin->id}";
        $failures = ((int) Cache::get($failKey, 0)) + 1;
        Cache::put($failKey, $failures, now()->addMinutes(15));

        $locked = $failures >= 5;
        if ($locked) {
            Cache::put("admin_mfa_lock:{$admin->id}", true, now()->addMinutes(15));
        }

        $this->auditService->log(
            action: $locked ? 'admin.mfa.locked' : 'admin.mfa.failed',
            actorType: 'admin',
            actorId: $admin->id,
            actorEmail: $admin->email,
            metadata: ['failures' => $failures],
            request: $request
        );

        return $locked;
    }

    protected function attemptAdminMfaVerification(
        AdminUser $admin,
        string $rawCode,
        Request $request,
        ?string $challengeKey = null,
        int $invalidStatus = 401
    ): ?JsonResponse {
        if ($this->isAdminMfaLocked($admin)) {
            if ($challengeKey) {
                Cache::forget($challengeKey);
            }
            return response()->json([
                'success' => false,
                'message' => 'Too many failed MFA attempts for this administrator account. Please try again in 15 minutes.',
            ], 429);
        }

        if ($this->verifyAdminMfaCode($admin, $rawCode)) {
            $this->clearAdminMfaFailures($admin);
            return null;
        }

        $locked = $this->recordFailedMfaAttempt($admin, $request);
        if ($locked && $challengeKey) {
            Cache::forget($challengeKey);
        }

        return response()->json([
            'success' => false,
            'message' => $locked
                ? 'Too many failed MFA verification attempts for this administrator account.'
                : 'Invalid MFA verification code.',
        ], $locked ? 429 : $invalidStatus);
    }

    protected function verifyAdminMfaCode(AdminUser $admin, string $rawCode): bool
    {
        $clean = strtoupper(preg_replace('/\s+/', '', trim($rawCode)) ?? '');
        if ($clean === '') {
            return false;
        }

        if (!empty($admin->mfa_secret) && $this->totpService->verifyCode((string) $admin->mfa_secret, $clean, $admin->id)) {
            return true;
        }

        $codes = is_array($admin->mfa_recovery_codes) ? $admin->mfa_recovery_codes : [];
        foreach ($codes as $idx => $hashed) {
            if (is_string($hashed) && Hash::check($clean, $hashed)) {
                unset($codes[$idx]);
                $admin->forceFill(['mfa_recovery_codes' => array_values($codes)])->save();
                return true;
            }
        }

        return false;
    }

    public function me(Request $request): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');

        return response()->json([
            'success' => true,
            'admin' => $this->formatAdmin($admin),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');
        $admin->tokens()->delete();
        $admin->setRememberToken(null);
        $admin->save();

        if ($request->hasSession()) {
            Auth::guard('admin')->logout();
            $request->session()->forget('admin_auth_version');
            $request->session()->regenerateToken();
        }

        $this->auditService->log(
            action: 'admin.logout',
            actorType: 'admin',
            actorId: $admin->id,
            actorEmail: $admin->email,
            request: $request
        );

        return response()->json(['success' => true]);
    }

    public function stats(): JsonResponse
    {
        $totalRevenue = (float) Order::where('payment_status', 'paid')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->sum('total');

        $totalOrders = Order::count();
        $totalCustomers = User::count();
        $openCommissions = CustomOrderRequest::whereIn('status', ['new', 'reviewing', 'in_production'])->count();
        $lowStockCount = Product::where('stock_qty', '<=', 5)->count();

        $recentOrders = Order::with('items')->latest()->take(6)->get();
        $lowStockProducts = Product::with('series', 'primaryImage')
            ->where('stock_qty', '<=', 5)
            ->orderBy('stock_qty', 'asc')
            ->take(5)
            ->get();

        return response()->json([
            'success' => true,
            'inr_rate' => $this->resolveAdminInrRate(),
            'metrics' => [
                'totalRevenue' => $totalRevenue,
                'totalOrders' => $totalOrders,
                'totalCustomers' => $totalCustomers,
                'openCommissions' => $openCommissions,
                'lowStockCount' => $lowStockCount,
            ],
            'recentOrders' => $recentOrders,
            'lowStockProducts' => $lowStockProducts,
        ]);
    }

    public function uploadMedia(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:jpeg,png,jpg,webp,mp4,webm,mov', 'max:51200'],
            'folder' => ['nullable', 'string', 'in:' . implode(',', CloudinaryService::ALLOWED_FOLDERS)],
        ]);

        try {
            $folder = $request->input('folder', 'protokeylabs/products');
            $options = $folder === 'protokeylabs/videos'
                ? ['max_duration' => CloudinaryService::MAX_SHORT_VIDEO_SECONDS]
                : [];
            $result = $this->cloudinaryService->uploadMedia(
                $request->file('file'),
                $folder,
                $options
            );

            return response()->json($result);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function uploadWatermarkLogo(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:png,webp,jpg,jpeg', 'max:4096'],
        ]);

        try {
            $result = $this->cloudinaryService->uploadWatermarkLogo($request->file('file'));
            $publicId = (string) ($result['public_id'] ?? '');
            $url = (string) ($result['url'] ?? '');

            $this->settingService->set('watermark_logo_public_id', $publicId, 'media', false);
            $this->settingService->set('watermark_logo_url', $url, 'media', false);
            $this->settingService->set('watermark_enabled', '1', 'media', false);
            CatalogCache::bump();

            /** @var AdminUser $admin */
            $admin = $request->attributes->get('admin_user');
            $this->auditService->log(
                action: 'media.watermark_logo_uploaded',
                actorType: 'admin',
                actorId: $admin->id,
                actorEmail: $admin->email,
                metadata: ['public_id' => $publicId],
                request: $request
            );

            return response()->json([
                ...$result,
                'watermark_enabled' => true,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function uploadSeoAsset(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => ['required', Rule::in(['og_image', 'favicon'])],
            'file' => ['required', 'file', 'mimes:png,webp,jpg,jpeg', 'max:4096'],
        ]);

        $kind = (string) $request->input('kind');
        $settingKey = $kind === 'favicon' ? 'seo_favicon_url' : 'seo_og_image';

        try {
            $result = $this->cloudinaryService->uploadSeoAsset($request->file('file'));
            $url = (string) ($result['url'] ?? '');

            $this->settingService->set($settingKey, $url, 'seo', false);
            CatalogCache::bump();
            $this->seoSettingsService->syncIndexHtml();

            /** @var AdminUser $admin */
            $admin = $request->attributes->get('admin_user');
            $this->auditService->log(
                action: 'media.seo_asset_uploaded',
                actorType: 'admin',
                actorId: $admin->id,
                actorEmail: $admin->email,
                metadata: ['kind' => $kind, 'setting_key' => $settingKey],
                request: $request
            );

            return response()->json([
                ...$result,
                'kind' => $kind,
                'setting_key' => $settingKey,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function uploadShortVideo(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:mp4,webm,mov', 'max:51200'],
        ]);

        try {
            $result = $this->cloudinaryService->uploadMedia(
                $request->file('file'),
                'protokeylabs/videos',
                [
                    'video_only' => true,
                    'max_duration' => CloudinaryService::MAX_SHORT_VIDEO_SECONDS,
                ]
            );

            $url = (string) ($result['url'] ?? '');
            $poster = (string) ($result['thumbnail_url'] ?? '');

            $this->settingService->set('home_short_video_url', $url, 'media', false);
            $this->settingService->set('home_short_video_poster', $poster, 'media', false);
            $this->settingService->set('home_short_video_enabled', '1', 'media', false);
            CatalogCache::bump();

            /** @var AdminUser $admin */
            $admin = $request->attributes->get('admin_user');
            $this->auditService->log(
                action: 'media.short_video_uploaded',
                actorType: 'admin',
                actorId: $admin->id,
                actorEmail: $admin->email,
                metadata: [
                    'public_id' => $result['public_id'] ?? null,
                    'duration' => $result['duration'] ?? null,
                ],
                request: $request
            );

            return response()->json([
                ...$result,
                'home_short_video_enabled' => true,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function cloudinarySignature(Request $request): JsonResponse
    {
        $rawParams = $request->input('params', $request->all());
        if (isset($rawParams['params']) && is_array($rawParams['params'])) {
            $rawParams = $rawParams['params'];
        }

        $validated = validator(is_array($rawParams) ? $rawParams : [], [
            'timestamp' => ['nullable', 'integer'],
            'folder' => ['nullable', 'string', 'in:' . implode(',', CloudinaryService::ALLOWED_FOLDERS)],
            'source' => ['nullable', 'string', 'max:32'],
        ])->validate();

        try {
            $sigData = $this->cloudinaryService->generateSignature($validated);

            return response()->json([
                'success' => true,
                'signature' => $sigData['signature'],
                'api_key' => $sigData['api_key'],
                'cloud_name' => $sigData['cloud_name'],
                'timestamp' => $sigData['timestamp'],
                'folder' => $sigData['folder'],
                'allowed_formats' => $sigData['allowed_formats'],
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function getProducts(Request $request): JsonResponse
    {
        $perPage = min(48, max(1, (int) $request->input('per_page', 24)));
        $products = Product::with(['series', 'category', 'images', 'primaryImage', 'variations'])
            ->orderBy('sort_order')
            ->latest()
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'inr_rate' => $this->resolveAdminInrRate(),
            'products' => $products->items(),
            'pagination' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ],
        ]);
    }

    protected function resolveAdminInrRate(): float
    {
        $rate = $this->currencyRateService->getRateForCurrency('INR');
        return ($rate !== null && $rate > 0) ? $rate : 85.0;
    }

    /**
     * Normalize price/compare_price between INR (authoritative studio base) and USD (storefront/checkout base).
     *
     * @return array{price: float, price_inr: float, compare_price: ?float, compare_price_inr: ?float}
     */
    protected function normalizePricingFields(array $input, float $inrRate): array
    {
        $hasInr = array_key_exists('price_inr', $input) && $input['price_inr'] !== null && $input['price_inr'] !== '';
        if ($hasInr) {
            $priceInr = max(0, round((float) $input['price_inr'], 2));
            $priceUsd = round($priceInr / $inrRate, 2);
        } else {
            $priceUsd = max(0, round((float) ($input['price'] ?? 0), 2));
            $priceInr = round($priceUsd * $inrRate, 2);
        }

        $compareInr = null;
        $compareUsd = null;
        $hasCompareInr = array_key_exists('compare_price_inr', $input)
            && $input['compare_price_inr'] !== null
            && $input['compare_price_inr'] !== ''
            && (float) $input['compare_price_inr'] > 0;
        if ($hasCompareInr) {
            $compareInr = round((float) $input['compare_price_inr'], 2);
            $compareUsd = round($compareInr / $inrRate, 2);
        } elseif (!empty($input['compare_price']) && (float) $input['compare_price'] > 0) {
            $compareUsd = round((float) $input['compare_price'], 2);
            $compareInr = round($compareUsd * $inrRate, 2);
        }

        return [
            'price' => $priceUsd,
            'price_inr' => $priceInr,
            'compare_price' => $compareUsd,
            'compare_price_inr' => $compareInr,
        ];
    }

    /**
     * Sanitize custom text specification fields configured by admin for non-scale / custom products.
     *
     * @return array<int, array{label: string, value: string}>
     */
    protected function sanitizeCustomFields(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach (array_slice($raw, 0, 20) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $label = mb_substr(trim((string) ($entry['label'] ?? '')), 0, 80);
            $value = mb_substr(trim((string) ($entry['value'] ?? '')), 0, 250);
            if ($label === '' || $value === '') {
                continue;
            }
            $clean[] = [
                'label' => $label,
                'value' => $value,
            ];
        }
        return $clean;
    }

    /**
     * Filter variation image_urls to valid HTTPS URLs that belong to this product's saved gallery.
     *
     * @param array<int, string> $allowedUrls
     * @return array<int, string>
     */
    protected function sanitizeVariationImageUrls(mixed $rawUrls, array $allowedUrls): array
    {
        if (!is_array($rawUrls) || empty($allowedUrls)) {
            return [];
        }
        $allowedLookup = array_flip($allowedUrls);
        $clean = [];
        foreach ($rawUrls as $url) {
            $trimmed = is_string($url) ? trim($url) : '';
            if ($trimmed !== '' && isset($allowedLookup[$trimmed]) && !in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }
        return $clean;
    }

    public function storeProduct(AdminProductRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['description'] = HtmlSanitizer::sanitize($validated['description'] ?? '') ?? '';
        if (array_key_exists('materials_and_finish', $validated)) {
            $sanitizedMaterials = HtmlSanitizer::sanitize($validated['materials_and_finish']);
            $validated['materials_and_finish'] = $sanitizedMaterials !== '' ? $sanitizedMaterials : null;
        }

        $inrRate = $this->resolveAdminInrRate();
        $basePrices = $this->normalizePricingFields($validated, $inrRate);
        $weeksMin = (int) ($validated['estimated_weeks_min'] ?? 4);
        $weeksMax = max($weeksMin, (int) ($validated['estimated_weeks_max'] ?? 8));
        $hasScales = array_key_exists('has_scales', $validated) ? (bool) $validated['has_scales'] : true;
        $customFields = $this->sanitizeCustomFields($validated['custom_fields'] ?? []);

        $productData = collect($validated)->except(['images', 'variations', 'custom_fields'])->toArray();
        $productData = array_merge($productData, $basePrices, [
            'has_scales' => $hasScales,
            'custom_fields' => !empty($customFields) ? $customFields : null,
            'estimated_weeks_min' => $weeksMin,
            'estimated_weeks_max' => $weeksMax,
        ]);

        $product = DB::transaction(function () use ($validated, $productData, $inrRate, $hasScales) {
            $product = Product::create($productData);

            $savedImageUrls = [];
            if (!empty($validated['images'])) {
                foreach ($validated['images'] as $idx => $img) {
                    $url = $img['url'] ?? '';
                    if (!$url) {
                        continue;
                    }
                    $savedImageUrls[] = $url;
                    ProductImage::create([
                        'product_id' => $product->id,
                        'url' => $url,
                        'media_type' => $img['media_type'] ?? 'image',
                        'thumbnail_url' => $img['thumbnail_url'] ?? null,
                        'is_primary' => $img['is_primary'] ?? ($idx === 0),
                        'sort_order' => $idx,
                    ]);
                }
            }

            if (!empty($validated['variations'])) {
                foreach ($validated['variations'] as $idx => $v) {
                    $varPrices = $this->normalizePricingFields($v, $inrRate);
                    $version = isset($v['version']) && trim((string) $v['version']) !== ''
                        ? trim((string) $v['version'])
                        : null;
                    $rawScale = isset($v['scale']) ? trim((string) $v['scale']) : '';
                    $scale = $rawScale !== '' ? $rawScale : 'Standard';
                    $defaultLabel = $scale === 'Standard' ? 'Standard' : ($scale . ' Scale');
                    ProductVariation::create([
                        'product_id' => $product->id,
                        'scale' => $scale,
                        'scale_label' => $v['scale_label'] ?? $defaultLabel,
                        'version' => $version,
                        'version_extra_inr' => round((float) ($v['version_extra_inr'] ?? 0), 2),
                        'height_cm' => $v['height_cm'] ?? $product->height_cm,
                        'price' => $varPrices['price'],
                        'compare_price' => $varPrices['compare_price'],
                        'price_inr' => $varPrices['price_inr'],
                        'compare_price_inr' => $varPrices['compare_price_inr'],
                        'sku' => $v['sku'] ?? ($product->sku ? ($product->sku . '-' . $scale) : null),
                        'stock_qty' => $v['stock_qty'],
                        'is_default' => !empty($v['is_default']) || $idx === 0,
                        'sort_order' => $idx,
                        'image_urls' => $this->sanitizeVariationImageUrls($v['image_urls'] ?? [], $savedImageUrls),
                    ]);
                }
            } else {
                ProductVariation::create([
                    'product_id' => $product->id,
                    'scale' => $hasScales ? '1/6' : 'Standard',
                    'scale_label' => $hasScales
                        ? ('1/6 Scale Standard (' . ($product->height_cm ?? 26.0) . ' cm)')
                        : 'Standard',
                    'version' => null,
                    'height_cm' => $product->height_cm,
                    'price' => $product->price,
                    'compare_price' => $product->compare_price,
                    'price_inr' => $product->price_inr,
                    'compare_price_inr' => $product->compare_price_inr,
                    'sku' => $product->sku,
                    'stock_qty' => $product->stock_qty,
                    'is_default' => true,
                    'sort_order' => 0,
                    'image_urls' => [],
                ]);
            }

            return $product;
        });

        CatalogCache::bump();
        $fresh = $product->load(['series', 'images', 'primaryImage', 'variations']);
        $this->notificationService->checkAndNotifyProductStock($fresh);
        foreach ($fresh->variations as $var) {
            $this->notificationService->checkAndNotifyProductStock($fresh, $var);
        }

        return response()->json([
            'success' => true,
            'product' => $fresh,
            'inr_rate' => $inrRate,
            'message' => 'Product created.',
        ]);
    }

    public function updateProduct(AdminProductRequest $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $validated = $request->validated();
        $validated['description'] = HtmlSanitizer::sanitize($validated['description'] ?? '') ?? '';
        if (array_key_exists('materials_and_finish', $validated)) {
            $sanitizedMaterials = HtmlSanitizer::sanitize($validated['materials_and_finish']);
            $validated['materials_and_finish'] = $sanitizedMaterials !== '' ? $sanitizedMaterials : null;
        }

        $inrRate = $this->resolveAdminInrRate();
        $basePrices = $this->normalizePricingFields($validated, $inrRate);
        $hasScales = array_key_exists('has_scales', $validated)
            ? (bool) $validated['has_scales']
            : (bool) ($product->has_scales ?? true);

        $weeksMin = (int) ($validated['estimated_weeks_min'] ?? $product->estimated_weeks_min ?? 4);
        $weeksMax = max($weeksMin, (int) ($validated['estimated_weeks_max'] ?? $product->estimated_weeks_max ?? 8));

        $productData = collect($validated)->except(['images', 'variations', 'custom_fields'])->toArray();
        if (array_key_exists('custom_fields', $validated)) {
            $customFields = $this->sanitizeCustomFields($validated['custom_fields']);
            $productData['custom_fields'] = !empty($customFields) ? $customFields : null;
        }
        $productData = array_merge($productData, $basePrices, [
            'has_scales' => $hasScales,
            'estimated_weeks_min' => $weeksMin,
            'estimated_weeks_max' => $weeksMax,
        ]);

        DB::transaction(function () use ($product, $validated, $productData, $inrRate) {
            $product->update($productData);

            if (array_key_exists('images', $validated)) {
                $product->images()->delete();
                $savedImageUrls = [];
                foreach ($validated['images'] ?? [] as $idx => $img) {
                    $url = $img['url'] ?? '';
                    if (!$url) {
                        continue;
                    }
                    $savedImageUrls[] = $url;
                    ProductImage::create([
                        'product_id' => $product->id,
                        'url' => $url,
                        'media_type' => $img['media_type'] ?? 'image',
                        'thumbnail_url' => $img['thumbnail_url'] ?? null,
                        'is_primary' => $img['is_primary'] ?? ($idx === 0),
                        'sort_order' => $idx,
                    ]);
                }
            } else {
                $savedImageUrls = $product->images()->pluck('url')->all();
            }

            if (array_key_exists('variations', $validated)) {
                $incomingIds = [];
                foreach ($validated['variations'] ?? [] as $idx => $v) {
                    $existing = !empty($v['id'])
                        ? $product->variations()->where('id', (int) $v['id'])->first()
                        : null;

                    $varPrices = $this->normalizePricingFields($v, $inrRate);
                    $version = isset($v['version']) && trim((string) $v['version']) !== ''
                        ? trim((string) $v['version'])
                        : null;
                    $rawScale = isset($v['scale']) ? trim((string) $v['scale']) : '';
                    $scale = $rawScale !== '' ? $rawScale : 'Standard';
                    $defaultLabel = $scale === 'Standard' ? 'Standard' : ($scale . ' Scale');

                    $attrs = [
                        'scale' => $scale,
                        'scale_label' => $v['scale_label'] ?? $defaultLabel,
                        'version' => $version,
                        'version_extra_inr' => round((float) ($v['version_extra_inr'] ?? 0), 2),
                        'height_cm' => $v['height_cm'] ?? $product->height_cm,
                        'price' => $varPrices['price'],
                        'compare_price' => $varPrices['compare_price'],
                        'price_inr' => $varPrices['price_inr'],
                        'compare_price_inr' => $varPrices['compare_price_inr'],
                        'sku' => $v['sku'] ?? ($product->sku ? ($product->sku . '-' . $scale) : null),
                        'stock_qty' => $v['stock_qty'],
                        'is_default' => !empty($v['is_default']) || $idx === 0,
                        'sort_order' => $idx,
                        'image_urls' => $this->sanitizeVariationImageUrls($v['image_urls'] ?? [], $savedImageUrls),
                    ];

                    if ($existing) {
                        $existing->update($attrs);
                        $incomingIds[] = $existing->id;
                    } else {
                        $created = $product->variations()->create($attrs);
                        $incomingIds[] = $created->id;
                    }
                }

                // Only delete variations not referenced by any order_items
                $toRemove = $product->variations()->whereNotIn('id', $incomingIds)->get();
                foreach ($toRemove as $var) {
                    $hasOrders = OrderItem::where('variation_id', $var->id)->exists();
                    if ($hasOrders) {
                        $var->update(['stock_qty' => 0, 'is_default' => false]);
                    } else {
                        $var->delete();
                    }
                }
            }
        });

        CatalogCache::bump();
        $fresh = $product->fresh(['series', 'images', 'primaryImage', 'variations']);
        $this->notificationService->checkAndNotifyProductStock($fresh);
        foreach ($fresh->variations as $var) {
            $this->notificationService->checkAndNotifyProductStock($fresh, $var);
        }

        return response()->json([
            'success' => true,
            'product' => $fresh,
            'inr_rate' => $inrRate,
            'message' => 'Product updated.',
        ]);
    }

    public function deleteProduct(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $product->delete();
        CatalogCache::bump();

        return response()->json(['success' => true, 'message' => 'Product archived.']);
    }

    public function getOrders(Request $request): JsonResponse
    {
        $perPage = min(48, max(1, (int) $request->input('per_page', 24)));
        $orders = Order::with(['items', 'statusHistories', 'user:id,name,email'])
            ->latest()
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'inr_rate' => $this->resolveAdminInrRate(),
            'orders' => $orders->items(),
            'pagination' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    public function updateOrderStatus(Request $request, int $id): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');

        $validated = $request->validate([
            'status' => ['required', 'in:pending,confirmed,processing,shipped,delivered,cancelled,refunded'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $order = Order::findOrFail($id);
        $updated = $this->orderService->adminTransitionStatus(
            $order,
            $validated['status'],
            $admin,
            $validated['note'] ?? null,
            $request
        );

        return response()->json([
            'success' => true,
            'order' => $updated,
            'message' => 'Order status updated.',
        ]);
    }

    public function retryOrderRefund(Request $request, int $id): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');

        $order = Order::findOrFail($id);
        $updated = $this->orderService->retryRefund($order, $admin, $request);

        return response()->json([
            'success' => true,
            'order' => $updated,
            'message' => 'Refund processed successfully via Razorpay.',
        ]);
    }

    public function updateOrderTracking(AdminTrackingRequest $request, int $id): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');
        $validated = $request->validated();
        $order = Order::findOrFail($id);

        $updated = $this->orderService->attachTracking($order, $validated, $admin, $request);

        return response()->json([
            'success' => true,
            'order' => $updated,
            'message' => 'Carrier tracking saved.',
        ]);
    }

    public function getCustomers(Request $request): JsonResponse
    {
        $perPage = min(48, max(1, (int) $request->input('per_page', 24)));
        $customers = User::withCount('orders')
            ->with(['addresses'])
            ->latest()
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'customers' => $customers->items(),
            'pagination' => [
                'current_page' => $customers->currentPage(),
                'last_page' => $customers->lastPage(),
                'per_page' => $customers->perPage(),
                'total' => $customers->total(),
            ],
        ]);
    }

    public function toggleCustomerActive(Request $request, int $id): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');

        $user = User::findOrFail($id);
        $user->is_active = !$user->is_active;

        if (!$user->is_active) {
            $user->auth_version = ((int) $user->auth_version) + 1;
            $user->remember_token = null;
            $user->tokens()->delete();
        }
        $user->save();

        $this->auditService->log(
            action: $user->is_active ? 'customer.activated' : 'customer.deactivated',
            actorType: 'admin',
            actorId: $admin->id,
            actorEmail: $admin->email,
            targetType: 'user',
            targetId: $user->id,
            request: $request
        );

        return response()->json(['success' => true, 'is_active' => $user->is_active]);
    }

    public function getCoupons(Request $request): JsonResponse
    {
        $perPage = min(48, max(1, (int) $request->input('per_page', 24)));
        $coupons = Coupon::latest()->paginate($perPage);

        return response()->json([
            'success' => true,
            'inr_rate' => $this->resolveAdminInrRate(),
            'coupons' => $coupons->items(),
            'pagination' => [
                'current_page' => $coupons->currentPage(),
                'last_page' => $coupons->lastPage(),
                'per_page' => $coupons->perPage(),
                'total' => $coupons->total(),
            ],
        ]);
    }

    public function storeCoupon(Request $request): JsonResponse
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code', '')))]);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64', Rule::unique('coupons', 'code')->withoutTrashed()],
            'type' => ['required', 'in:percent,fixed'],
            'value' => ['required_without:value_inr', 'nullable', 'numeric', 'min:1', 'max:1000000'],
            'value_inr' => ['required_without:value', 'nullable', 'numeric', 'min:1', 'max:10000000'],
            'min_order_value' => ['nullable', 'numeric', 'min:0'],
            'min_order_value_inr' => ['nullable', 'numeric', 'min:0'],
            'max_discount' => ['nullable', 'numeric', 'min:0'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'usage_limit_per_user' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['boolean'],
        ]);

        $inrRate = $this->resolveAdminInrRate();
        if (($validated['type'] ?? '') === 'fixed' && isset($validated['value_inr']) && $validated['value_inr'] !== null) {
            $validated['value'] = round(((float) $validated['value_inr']) / $inrRate, 2);
        } elseif (!isset($validated['value']) && isset($validated['value_inr'])) {
            $validated['value'] = (float) $validated['value_inr'];
        }
        if (array_key_exists('min_order_value_inr', $validated)) {
            $validated['min_order_value'] = $validated['min_order_value_inr'] !== null
                ? round(((float) $validated['min_order_value_inr']) / $inrRate, 2)
                : null;
        }
        unset($validated['value_inr'], $validated['min_order_value_inr']);

        $coupon = Coupon::create($validated);

        return response()->json(['success' => true, 'coupon' => $coupon, 'message' => 'Coupon created.']);
    }

    public function deleteCoupon(int $id): JsonResponse
    {
        Coupon::findOrFail($id)->delete();

        return response()->json(['success' => true, 'message' => 'Coupon deleted.']);
    }

    public function getReviews(Request $request): JsonResponse
    {
        $perPage = min(48, max(1, (int) $request->input('per_page', 24)));
        $reviews = Review::with(['product:id,name,slug', 'user:id,name,avatar'])->latest()->paginate($perPage);

        return response()->json([
            'success' => true,
            'reviews' => $reviews->items(),
            'pagination' => [
                'current_page' => $reviews->currentPage(),
                'last_page' => $reviews->lastPage(),
                'per_page' => $reviews->perPage(),
                'total' => $reviews->total(),
            ],
        ]);
    }

    public function storeReview(Request $request): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'author_name' => ['required', 'string', 'min:2', 'max:120'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'min:3', 'max:2000'],
            'is_approved' => ['nullable', 'boolean'],
            'is_verified' => ['nullable', 'boolean'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:4096'],
        ]);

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
            'product_id' => (int) $validated['product_id'],
            'user_id' => null,
            'author_name' => trim($validated['author_name']),
            'order_id' => null,
            'rating' => (int) $validated['rating'],
            'title' => !empty($validated['title']) ? trim((string) $validated['title']) : null,
            'body' => trim($validated['body']),
            'image_url' => $imageUrl,
            'image_path' => $imagePath,
            'is_approved' => $request->has('is_approved') ? $request->boolean('is_approved') : true,
            'is_verified' => $request->has('is_verified') ? $request->boolean('is_verified') : true,
        ]);

        if ($imagePath !== null && $review->image_url === null) {
            $review->image_url = "/api/reviews/{$review->id}/image";
            $review->save();
        }

        CatalogCache::bump();
        $review->load(['product:id,name,slug', 'user:id,name,avatar']);

        $this->auditService->log(
            action: 'review.created_by_admin',
            actorType: 'admin',
            actorId: $admin->id,
            actorEmail: $admin->email,
            targetType: 'review',
            targetId: $review->id,
            metadata: ['product_id' => $review->product_id, 'author_name' => $review->author_name],
            request: $request
        );

        return response()->json([
            'success' => true,
            'review' => $review,
            'message' => 'Customer review added.',
        ], 201);
    }

    public function toggleReviewApproved(int $id): JsonResponse
    {
        $review = Review::with('product:id,name,slug')->findOrFail($id);
        $review->is_approved = !$review->is_approved;
        $review->save();

        if ($review->is_approved && $review->user_id) {
            $this->notificationService->notifyUser(
                userId: (int) $review->user_id,
                type: 'review_approved',
                title: 'Your review was published',
                message: 'Your collector review on ' . ($review->product?->name ?? 'a figure') . ' is now live.',
                link: $review->product ? "/shop/{$review->product->slug}" : '/shop',
                data: ['review_id' => $review->id, 'product_id' => $review->product_id]
            );
        }

        return response()->json(['success' => true, 'is_approved' => $review->is_approved]);
    }

    public function replyReview(AdminReviewReplyRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $review = Review::findOrFail($id);
        $review->admin_reply = $validated['admin_reply'];
        $review->admin_replied_at = now();
        $review->save();

        return response()->json(['success' => true, 'review' => $review, 'message' => 'Reply posted.']);
    }

    public function deleteReview(int $id): JsonResponse
    {
        Review::findOrFail($id)->delete();

        return response()->json(['success' => true, 'message' => 'Review deleted.']);
    }

    public function getCustomOrders(Request $request): JsonResponse
    {
        $perPage = min(48, max(1, (int) $request->input('per_page', 24)));
        $customOrders = CustomOrderRequest::latest()->paginate($perPage);

        return response()->json([
            'success' => true,
            'customOrders' => $customOrders->items(),
            'inr_rate' => $this->resolveAdminInrRate(),
            'pagination' => [
                'current_page' => $customOrders->currentPage(),
                'last_page' => $customOrders->lastPage(),
                'per_page' => $customOrders->perPage(),
                'total' => $customOrders->total(),
            ],
        ]);
    }

    public function updateCustomOrder(AdminCustomOrderUpdateRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $cor = CustomOrderRequest::findOrFail($id);
        $inrRate = $this->resolveAdminInrRate();

        $payload = [
            'status' => $validated['status'],
            'admin_notes' => $validated['admin_notes'] ?? null,
        ];

        if (array_key_exists('quoted_price_inr', $validated)) {
            $rawInr = $validated['quoted_price_inr'];
            if ($rawInr !== null && $rawInr !== '') {
                $quotedInr = round((float) $rawInr, 2);
                $payload['quoted_price_inr'] = $quotedInr;
                $payload['quoted_price'] = round($quotedInr / $inrRate, 2);
                $payload['quoted_at'] = $cor->quoted_at ?? now();
            } else {
                $payload['quoted_price_inr'] = null;
                $payload['quoted_price'] = null;
                $payload['quoted_at'] = null;
            }
        } elseif (array_key_exists('quoted_price', $validated)) {
            $rawUsd = $validated['quoted_price'];
            if ($rawUsd !== null && $rawUsd !== '') {
                $quotedUsd = round((float) $rawUsd, 2);
                $payload['quoted_price'] = $quotedUsd;
                $payload['quoted_price_inr'] = round($quotedUsd * $inrRate, 2);
                $payload['quoted_at'] = $cor->quoted_at ?? now();
            } else {
                $payload['quoted_price_inr'] = null;
                $payload['quoted_price'] = null;
                $payload['quoted_at'] = null;
            }
        }

        $cor->update($payload);

        if ($cor->user_id) {
            $this->notificationService->notifyUser(
                userId: (int) $cor->user_id,
                type: 'commission_updated',
                title: "Commission {$cor->reference_number} updated",
                message: "Your custom commission ({$cor->character_name}) status is now {$cor->status}.",
                link: '/custom-order',
                data: ['custom_order_id' => $cor->id, 'status' => $cor->status]
            );
        }

        if (is_string($cor->email) && trim($cor->email) !== '') {
            try {
                Mail::to(trim($cor->email))->queue(new CustomOrderUpdatedMail($cor, false));
            } catch (\Throwable $e) {
                Log::warning('Custom order update mail dispatch failed: ' . $e->getMessage(), [
                    'custom_order_id' => $cor->id,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'customOrder' => $cor,
            'inr_rate' => $inrRate,
            'message' => 'Commission updated.',
        ]);
    }

    public function getCustomOrderAttachment(int $id, int $index)
    {
        $cor = CustomOrderRequest::findOrFail($id);
        $images = is_array($cor->reference_images) ? array_values($cor->reference_images) : [];

        if (!isset($images[$index]) || !is_string($images[$index])) {
            abort(404, 'Attachment not found.');
        }

        $path = ltrim($images[$index], '/');
        if (!str_starts_with($path, 'custom-orders/') || str_contains($path, '..')) {
            abort(404, 'Attachment not found.');
        }

        if (!Storage::disk('local')->exists($path)) {
            abort(404, 'Attachment file is missing.');
        }

        return Storage::disk('local')->response($path);
    }

    public function getSeries(): JsonResponse
    {
        $series = Series::withCount('products')->orderBy('sort_order')->orderBy('id')->get();

        return response()->json(['success' => true, 'series' => $series]);
    }

    public function storeSeries(Request $request): JsonResponse
    {
        $validated = $this->validateSeriesPayload($request);
        $series = Series::create($validated)->loadCount('products');
        CatalogCache::bump();

        return response()->json([
            'success' => true,
            'series' => $series,
            'message' => 'Series created.',
        ], 201);
    }

    public function updateSeries(Request $request, int $id): JsonResponse
    {
        $series = Series::findOrFail($id);
        $validated = $this->validateSeriesPayload($request, $series->id);
        $series->update($validated);
        CatalogCache::bump();

        /** @var AdminUser|null $admin */
        $admin = $request->attributes->get('admin_user');
        if ($admin) {
            $this->auditService->log(
                action: 'series.updated',
                actorType: 'admin',
                actorId: $admin->id,
                actorEmail: $admin->email,
                targetType: 'series',
                targetId: $series->id,
                metadata: ['name' => $series->name],
                request: $request
            );
        }

        return response()->json([
            'success' => true,
            'series' => $series->fresh()->loadCount('products'),
            'message' => 'Series updated.',
        ]);
    }

    protected function validateSeriesPayload(Request $request, ?int $ignoreId = null): array
    {
        $reqRule = $ignoreId ? 'sometimes' : 'required';

        $validated = $request->validate([
            'name' => [$reqRule, 'string', 'max:255'],
            'slug' => [
                'nullable',
                'string',
                'max:255',
                'regex:/^[a-z0-9-]+$/',
                Rule::unique('series', 'slug')->withoutTrashed()->ignore($ignoreId),
            ],
            'accent_color' => [$reqRule, 'string', 'max:32'],
            'cover_image' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:10000'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer'],
        ]);

        if (!empty($validated['cover_image']) && !SafeLink::isValidCustomUrl($validated['cover_image'])) {
            throw ValidationException::withMessages([
                'cover_image' => ['Cover image must be a valid https:// URL or single-slash path.'],
            ]);
        }

        if (array_key_exists('description', $validated)) {
            $validated['description'] = HtmlSanitizer::sanitize($validated['description']);
        }

        if ($ignoreId === null && empty($validated['slug']) && !empty($validated['name'])) {
            $base = Str::slug($validated['name']) ?: 'series';
            $candidate = $base;
            $suffix = 2;
            while (Series::withTrashed()->where('slug', $candidate)->exists()) {
                $candidate = "{$base}-{$suffix}";
                $suffix++;
            }
            $validated['slug'] = $candidate;
        }

        return $validated;
    }

    public function deleteSeries(int $id): JsonResponse
    {
        Series::findOrFail($id)->delete();
        CatalogCache::bump();

        return response()->json(['success' => true, 'message' => 'Series deleted.']);
    }

    public function getCategories(): JsonResponse
    {
        $categories = Category::withCount('products')->orderBy('sort_order')->get();

        return response()->json(['success' => true, 'categories' => $categories]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'is_active' => ['boolean'],
        ]);
        if (array_key_exists('description', $validated)) {
            $validated['description'] = HtmlSanitizer::sanitize($validated['description']);
        }

        $category = Category::create($validated);
        CatalogCache::bump();

        return response()->json(['success' => true, 'category' => $category, 'message' => 'Category created.']);
    }

    public function deleteCategory(int $id): JsonResponse
    {
        Category::findOrFail($id)->delete();
        CatalogCache::bump();

        return response()->json(['success' => true, 'message' => 'Category deleted.']);
    }

    public function getContactMessages(Request $request): JsonResponse
    {
        $perPage = min(48, max(1, (int) $request->input('per_page', 24)));
        $query = ContactMessage::latest();
        if ($request->boolean('unread_only')) {
            $query->whereNull('read_at');
        }
        $messages = $query->paginate($perPage);
        $unreadCount = ContactMessage::whereNull('read_at')->count();

        return response()->json([
            'success' => true,
            'messages' => $messages->items(),
            'unread_count' => $unreadCount,
            'pagination' => [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
            ],
        ]);
    }

    public function markContactMessageRead(int $id): JsonResponse
    {
        $message = ContactMessage::findOrFail($id);
        if (!$message->read_at) {
            $message->read_at = now();
            $message->save();
        }

        return response()->json([
            'success' => true,
            'contactMessage' => $message,
            'unread_count' => ContactMessage::whereNull('read_at')->count(),
        ]);
    }

    public function deleteContactMessage(int $id): JsonResponse
    {
        ContactMessage::findOrFail($id)->delete();

        return response()->json([
            'success' => true,
            'message' => 'Contact message deleted.',
            'unread_count' => ContactMessage::whereNull('read_at')->count(),
        ]);
    }

    public function getSettings(): JsonResponse
    {
        $settings = [
            'store_name' => $this->settingService->get('store_name', 'ProtoKeyLabs'),
            'store_tagline' => $this->settingService->get('store_tagline', 'Handcrafted 3D Printed & Hand-Painted Anime Collectibles'),
            'support_email' => $this->settingService->get('support_email', 'protokeylabs@gmail.com'),
            'studio_origin' => $this->settingService->get('studio_origin', 'Kanpur, Uttar Pradesh, India'),
            'free_shipping_threshold' => (float) $this->settingService->get('free_shipping_threshold', 75.0),
            'shipping_fee_standard' => (float) $this->settingService->get('shipping_fee_standard', 9.99),
            'shipping_fee_express' => (float) $this->settingService->get('shipping_fee_express', 24.99),
            'cod_enabled' => (bool) $this->settingService->get('cod_enabled', true),
            'cod_charge' => (float) $this->settingService->get('cod_charge', 2.0),
            'ship_to_unlisted_countries' => filter_var($this->settingService->get('ship_to_unlisted_countries', false), FILTER_VALIDATE_BOOLEAN),
            'instagram_url' => $this->settingService->get('instagram_url', ''),
            'etsy_url' => $this->settingService->get('etsy_url', ''),
            'materials_and_finish' => $this->settingService->get(
                'materials_and_finish',
                '<ul><li>Sculpted at 8K UV Resin precision to eliminate visible layer stepping.</li><li>Hand-airbrushed with high-pigment acrylic lacquers and UV-resistant top coat.</li><li>Base features embedded magnetic keyways for effortless assembly without glue.</li></ul>'
            ),
            'watermark_enabled' => filter_var($this->settingService->get('watermark_enabled', false), FILTER_VALIDATE_BOOLEAN),
            'watermark_logo_public_id' => $this->settingService->get('watermark_logo_public_id', ''),
            'watermark_logo_url' => $this->settingService->get('watermark_logo_url', ''),
            'watermark_opacity' => (int) $this->settingService->get('watermark_opacity', 70),
            'watermark_position' => (string) $this->settingService->get('watermark_position', 'south_east'),
            'watermark_scale_pct' => (int) $this->settingService->get('watermark_scale_pct', 18),
            'home_short_video_enabled' => filter_var($this->settingService->get('home_short_video_enabled', false), FILTER_VALIDATE_BOOLEAN),
            'home_short_video_url' => $this->settingService->get('home_short_video_url', ''),
            'home_short_video_poster' => $this->settingService->get('home_short_video_poster', ''),
            'home_short_video_title' => $this->settingService->get('home_short_video_title', 'Inside ProtoKeyLabs'),
            'home_short_video_cta_label' => $this->settingService->get('home_short_video_cta_label', ''),
            'home_short_video_cta_href' => $this->settingService->get('home_short_video_cta_href', '/shop'),
            'home_short_video_delay_ms' => (int) $this->settingService->get('home_short_video_delay_ms', 5500),
            ...$this->seoSettingsService->getAdminSettings(),
            'integrations' => [
                'razorpay_configured' => $this->razorpayService->isConfigured(),
                'razorpay_online_enabled' => $this->razorpayService->isOnlineEnabled(),
                'razorpay_currency' => $this->razorpayService->getCurrency(),
                'cloudinary_configured' => $this->cloudinaryService->isConfigured(),
                'google_configured' => $this->googleAuthService->isConfigured(),
            ],
        ];

        return response()->json(['success' => true, 'settings' => $settings]);
    }

    public function updateSettings(AdminSettingsRequest $request): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->attributes->get('admin_user');
        $validated = $request->validated();

        foreach ($validated as $key => $val) {
            if ($key === 'materials_and_finish') {
                $val = HtmlSanitizer::sanitize($val) ?? '';
            }
            if (is_bool($val)) {
                $val = $val ? '1' : '0';
            }
            $group = str_starts_with($key, 'seo_') ? 'seo' : 'general';
            $this->settingService->set($key, is_string($val) ? trim($val) : $val, $group, false);
        }
        CatalogCache::bump();
        if (array_intersect(array_keys($validated), SeoSettingsService::SETTING_KEYS) !== []) {
            $this->seoSettingsService->syncIndexHtml();
        }

        $this->auditService->log(
            action: 'settings.updated',
            actorType: 'admin',
            actorId: $admin->id,
            actorEmail: $admin->email,
            metadata: ['keys' => array_keys($validated)],
            request: $request
        );

        return response()->json(['success' => true, 'message' => 'Settings saved successfully.']);
    }

    protected function formatAdmin(AdminUser $admin): array
    {
        return [
            'id' => $admin->id,
            'name' => $admin->name,
            'email' => $admin->email,
            'avatar' => $admin->avatar,
            'is_super_admin' => (bool) $admin->is_super_admin,
            'mfa_enabled' => (bool) $admin->mfa_enabled,
        ];
    }
}
