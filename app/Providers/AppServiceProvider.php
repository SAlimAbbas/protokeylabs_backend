<?php

namespace App\Providers;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Collection;
use App\Models\CollectionProduct;
use App\Models\CurrencyRate;
use App\Models\Faq;
use App\Models\HomeSection;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariation;
use App\Models\Review;
use App\Models\Series;
use App\Models\Setting;
use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Observers\CatalogCacheObserver;
use App\Services\SettingService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(SettingService::class);
    }

    public function boot(): void
    {
        self::enforceTestingEnvironmentGuard(
            envName: $this->app->environment(),
            isCi: filter_var(env('CI', false), FILTER_VALIDATE_BOOLEAN)
                || filter_var(env('GITHUB_ACTIONS', false), FILTER_VALIDATE_BOOLEAN),
            sapi: PHP_SAPI,
            isCliTestRunner: PHP_SAPI === 'cli' && (
                defined('PHPUNIT_COMPOSER_INSTALL')
                || class_exists(\PHPUnit\Framework\TestCase::class, false)
                || (isset($_SERVER['argv'][1]) && $_SERVER['argv'][1] === 'test')
            )
        );

        self::enforceConfiguredAppUrl($this->app->environment('production'), (string) config('app.url'));

        foreach ([
            Product::class,
            ProductImage::class,
            ProductVariation::class,
            Series::class,
            Category::class,
            Review::class,
            Setting::class,
            OrderItem::class,
            Banner::class,
            Collection::class,
            CollectionProduct::class,
            HomeSection::class,
            Faq::class,
            ShippingZone::class,
            ShippingZoneCountry::class,
            CurrencyRate::class,
            Brand::class,
            Attribute::class,
            AttributeValue::class,
        ] as $modelClass) {
            $modelClass::observe(CatalogCacheObserver::class);
        }
        $json429 = function (Request $request, array $headers) {
            return response()->json([
                'success' => false,
                'message' => 'Too many requests. Please try again later.',
            ], 429, $headers);
        };

        RateLimiter::for('public-read', fn (Request $request) =>
            Limit::perMinute(120)->by($request->ip())->response($json429)
        );

        RateLimiter::for('geo', fn (Request $request) =>
            Limit::perMinute(60)->by($request->ip() . '|' . $request->path())->response($json429)
        );

        RateLimiter::for('search', fn (Request $request) =>
            Limit::perMinute(40)->by($request->ip())->response($json429)
        );

        RateLimiter::for('login', function (Request $request) use ($json429) {
            $email = strtolower(trim((string) $request->input('email', '')));
            $ipLimit = Limit::perMinute(30)->by($request->ip())->response($json429);

            if ($email === '') {
                return [$ipLimit];
            }

            return [
                Limit::perMinute(5)->by($email . '|' . $request->ip())->response($json429),
                $ipLimit,
            ];
        });

        RateLimiter::for('admin-login', function (Request $request) use ($json429) {
            $email = strtolower(trim((string) $request->input('email', '')));

            return [
                Limit::perMinutes(15, 5)
                    ->by('adm_em|' . $email . '|' . $request->ip())
                    ->response($json429),
                Limit::perMinutes(15, 20)
                    ->by('adm_ip|' . $request->ip())
                    ->response($json429),
            ];
        });

        RateLimiter::for('register', fn (Request $request) =>
            Limit::perHour(5)->by($request->ip())->response($json429)
        );

        RateLimiter::for('password', function (Request $request) use ($json429) {
            $email = strtolower(trim((string) $request->input('email', '')));

            return [
                Limit::perHour(3)->by('pw_email:' . $email)->response($json429),
                Limit::perHour(10)->by('pw_ip:' . $request->ip())->response($json429),
            ];
        });

        RateLimiter::for('checkout-quote', fn (Request $request) =>
            Limit::perMinute(30)
                ->by($request->user()?->id ? 'q_u:' . $request->user()->id : 'q_ip:' . $request->ip())
                ->response($json429)
        );

        RateLimiter::for('checkout', fn (Request $request) =>
            Limit::perMinutes(10, 10)
                ->by($request->user()?->id ? 'u:' . $request->user()->id : 'ip:' . $request->ip())
                ->response($json429)
        );

        RateLimiter::for('payment-verify', fn (Request $request) =>
            Limit::perMinutes(10, 20)
                ->by($request->user()?->id ? 'pv_u:' . $request->user()->id : 'pv_ip:' . $request->ip())
                ->response($json429)
        );

        RateLimiter::for('coupon', fn (Request $request) =>
            Limit::perMinute(10)->by($request->ip())->response($json429)
        );

        RateLimiter::for('forms', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by('forms_10m:' . $request->ip())->response($json429),
            Limit::perDay(10)->by('forms_day:' . $request->ip())->response($json429),
        ]);

        RateLimiter::for('review', fn (Request $request) =>
            Limit::perHour(5)
                ->by($request->user()?->id ? 'rev_u:' . $request->user()->id : 'rev_ip:' . $request->ip())
                ->response($json429)
        );

        RateLimiter::for('account', fn (Request $request) =>
            Limit::perMinute(60)
                ->by($request->user()?->id ? 'acc_u:' . $request->user()->id : 'acc_ip:' . $request->ip())
                ->response($json429)
        );

        RateLimiter::for('admin', function (Request $request) use ($json429) {
            $admin = $request->attributes->get('admin_user') ?? $request->user('admin');

            return Limit::perMinute(120)
                ->by($admin ? 'adm:' . $admin->id : 'adm_ip:' . $request->ip())
                ->response($json429);
        });

        RateLimiter::for('webhook', fn (Request $request) =>
            Limit::perMinute(300)->by($request->ip())->response($json429)
        );
    }

    public static function enforceTestingEnvironmentGuard(
        string $envName,
        bool $isCi,
        string $sapi,
        bool $isCliTestRunner
    ): void {
        if ($envName === 'testing' && !$isCi && !($sapi === 'cli' && $isCliTestRunner)) {
            throw new \RuntimeException('APP_ENV=testing is refused outside CI or PHPUnit CLI execution.');
        }
    }

    public static function enforceConfiguredAppUrl(bool $isProduction, string $appUrl): void
    {
        $trimmed = rtrim(trim($appUrl), '/');
        if (!$isProduction || $trimmed === '') {
            return;
        }

        URL::forceRootUrl($trimmed);
        if (str_starts_with(strtolower($trimmed), 'https://')) {
            URL::forceScheme('https');
        }
    }
}
