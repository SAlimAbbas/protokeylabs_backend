<?php

namespace App\Services;

use App\Support\SafeLink;
use Illuminate\Support\Facades\File;

class SeoSettingsService
{
    public const DEFAULT_SITE_URL = 'https://protokeylabs.com';
    public const DEFAULT_TITLE = 'ProtoKeyLabs — Hand-Painted Anime Collectible Figures';
    public const DEFAULT_DESCRIPTION = 'Shop 8K UV resin and hand-painted anime & gaming collectible figures crafted by ProtoKeyLabs Studio. Worldwide shipping, custom commissions, and collector-grade packaging.';
    public const DEFAULT_OG_IMAGE = '/og-image.png';
    public const DEFAULT_OG_IMAGE_ALT = 'ProtoKeyLabs — Hand-Painted Anime Collectible Figures Studio';
    public const DEFAULT_TWITTER_CARD = 'summary_large_image';
    public const DEFAULT_FAVICON_URL = '/favicon.svg';
    public const DEFAULT_GOOGLE_VERIFICATION = 'lGpSYeAbCvbn2-qgHl3vPwQhfoecE_f1GFI74xFURlU';

    public const SETTING_KEYS = [
        'seo_title',
        'seo_description',
        'seo_keywords',
        'seo_canonical_url',
        'seo_og_title',
        'seo_og_description',
        'seo_og_image',
        'seo_og_image_alt',
        'seo_twitter_card',
        'seo_twitter_handle',
        'seo_favicon_url',
        'seo_google_site_verification',
        'seo_robots_index',
    ];

    public function __construct(
        protected SettingService $settingService
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getAdminSettings(): array
    {
        $this->settingService->preload(self::SETTING_KEYS);

        return [
            'seo_title' => $this->readString('seo_title', self::DEFAULT_TITLE),
            'seo_description' => $this->readString('seo_description', self::DEFAULT_DESCRIPTION),
            'seo_keywords' => $this->readString('seo_keywords', ''),
            'seo_canonical_url' => $this->readString('seo_canonical_url', self::DEFAULT_SITE_URL),
            'seo_og_title' => $this->readString('seo_og_title', ''),
            'seo_og_description' => $this->readString('seo_og_description', ''),
            'seo_og_image' => $this->readString('seo_og_image', self::DEFAULT_OG_IMAGE),
            'seo_og_image_alt' => $this->readString('seo_og_image_alt', self::DEFAULT_OG_IMAGE_ALT),
            'seo_twitter_card' => $this->normalizeTwitterCard($this->readString('seo_twitter_card', self::DEFAULT_TWITTER_CARD)),
            'seo_twitter_handle' => $this->readString('seo_twitter_handle', ''),
            'seo_favicon_url' => $this->readString('seo_favicon_url', self::DEFAULT_FAVICON_URL),
            'seo_google_site_verification' => $this->readString('seo_google_site_verification', self::DEFAULT_GOOGLE_VERIFICATION),
            'seo_robots_index' => filter_var($this->settingService->get('seo_robots_index', true), FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getPublicPayload(): array
    {
        $raw = $this->getAdminSettings();
        $siteUrl = $this->normalizeSiteUrl((string) $raw['seo_canonical_url']);
        $title = $raw['seo_title'] !== '' ? (string) $raw['seo_title'] : self::DEFAULT_TITLE;
        $description = $raw['seo_description'] !== '' ? (string) $raw['seo_description'] : self::DEFAULT_DESCRIPTION;
        $ogTitle = $raw['seo_og_title'] !== '' ? (string) $raw['seo_og_title'] : $title;
        $ogDescription = $raw['seo_og_description'] !== '' ? (string) $raw['seo_og_description'] : $description;
        $ogImage = $this->resolveAbsoluteUrl((string) ($raw['seo_og_image'] ?: self::DEFAULT_OG_IMAGE), $siteUrl);
        $faviconUrl = $this->resolveSafeUrl((string) ($raw['seo_favicon_url'] ?: self::DEFAULT_FAVICON_URL), self::DEFAULT_FAVICON_URL);
        $twitterHandle = $this->normalizeTwitterHandle((string) $raw['seo_twitter_handle']);

        return [
            'site_url' => $siteUrl,
            'title' => $title,
            'description' => $description,
            'keywords' => (string) $raw['seo_keywords'],
            'og_title' => $ogTitle,
            'og_description' => $ogDescription,
            'og_image' => $ogImage,
            'og_image_alt' => (string) ($raw['seo_og_image_alt'] ?: $title),
            'twitter_card' => (string) $raw['seo_twitter_card'],
            'twitter_handle' => $twitterHandle,
            'favicon_url' => $faviconUrl,
            'google_site_verification' => (string) $raw['seo_google_site_verification'],
            'robots_index' => (bool) $raw['seo_robots_index'],
        ];
    }

    /**
     * Sync saved SEO metadata into a static SPA index.html file so non-JS crawlers
     * (WhatsApp, X/Twitter, Facebook, Discord, Googlebot) receive updated tags.
     */
    public function syncIndexHtml(?string $targetPath = null): bool
    {
        $path = $targetPath ?: dirname(base_path()) . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . 'index.html';
        if (!File::isFile($path) || !File::isWritable($path)) {
            return false;
        }

        $html = File::get($path);
        if (!is_string($html) || !str_contains($html, '</head>')) {
            return false;
        }

        $seo = $this->getPublicPayload();
        $siteUrl = $seo['site_url'];
        $canonicalHome = rtrim($siteUrl, '/') . '/';
        $robots = $seo['robots_index'] ? 'index, follow' : 'noindex, nofollow';
        $faviconType = $this->detectIconMime($seo['favicon_url']);
        $ogImageType = $this->detectImageMime($seo['og_image']);

        $replaceOrInsert = static function (string $doc, string $pattern, string $tag): string {
            if (preg_match($pattern, $doc) === 1) {
                return (string) preg_replace($pattern, $tag, $doc, 1);
            }
            return (string) preg_replace('/<\/head>/i', "    {$tag}\n  </head>", $doc, 1);
        };

        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $html = $replaceOrInsert($html, '/<title>.*?<\/title>/is', '<title>' . $esc($seo['title']) . '</title>');
        $html = $replaceOrInsert($html, '/<link\s+rel="icon"[^>]*\/?>/i', '<link rel="icon" type="' . $esc($faviconType) . '" href="' . $esc($seo['favicon_url']) . '" />');
        $html = $replaceOrInsert($html, '/<link\s+rel="canonical"[^>]*\/?>/i', '<link rel="canonical" href="' . $esc($canonicalHome) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+name="description"[^>]*\/?>/is', '<meta name="description" content="' . $esc($seo['description']) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+name="robots"[^>]*\/?>/i', '<meta name="robots" content="' . $esc($robots) . '" />');

        if ($seo['keywords'] !== '') {
            $html = $replaceOrInsert($html, '/<meta\s+name="keywords"[^>]*\/?>/i', '<meta name="keywords" content="' . $esc($seo['keywords']) . '" />');
        } else {
            $html = (string) preg_replace('/\s*<meta\s+name="keywords"[^>]*\/?>/i', '', $html);
        }

        if ($seo['google_site_verification'] !== '') {
            $html = $replaceOrInsert(
                $html,
                '/<meta\s+name="google-site-verification"[^>]*\/?>/i',
                '<meta name="google-site-verification" content="' . $esc($seo['google_site_verification']) . '" />'
            );
        } else {
            $html = (string) preg_replace('/\s*<meta\s+name="google-site-verification"[^>]*\/?>/i', '', $html);
        }

        $html = $replaceOrInsert($html, '/<meta\s+property="og:url"[^>]*\/?>/i', '<meta property="og:url" content="' . $esc($canonicalHome) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+property="og:title"[^>]*\/?>/i', '<meta property="og:title" content="' . $esc($seo['og_title']) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+property="og:description"[^>]*\/?>/is', '<meta property="og:description" content="' . $esc($seo['og_description']) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+property="og:image"[^>]*\/?>/i', '<meta property="og:image" content="' . $esc($seo['og_image']) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+property="og:image:type"[^>]*\/?>/i', '<meta property="og:image:type" content="' . $esc($ogImageType) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+property="og:image:alt"[^>]*\/?>/i', '<meta property="og:image:alt" content="' . $esc($seo['og_image_alt']) . '" />');

        $html = $replaceOrInsert($html, '/<meta\s+name="twitter:card"[^>]*\/?>/i', '<meta name="twitter:card" content="' . $esc($seo['twitter_card']) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+name="twitter:title"[^>]*\/?>/i', '<meta name="twitter:title" content="' . $esc($seo['og_title']) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+name="twitter:description"[^>]*\/?>/is', '<meta name="twitter:description" content="' . $esc($seo['og_description']) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+name="twitter:image"[^>]*\/?>/i', '<meta name="twitter:image" content="' . $esc($seo['og_image']) . '" />');
        $html = $replaceOrInsert($html, '/<meta\s+name="twitter:image:alt"[^>]*\/?>/i', '<meta name="twitter:image:alt" content="' . $esc($seo['og_image_alt']) . '" />');

        if ($seo['twitter_handle'] !== '') {
            $html = $replaceOrInsert($html, '/<meta\s+name="twitter:site"[^>]*\/?>/i', '<meta name="twitter:site" content="' . $esc($seo['twitter_handle']) . '" />');
        } else {
            $html = (string) preg_replace('/\s*<meta\s+name="twitter:site"[^>]*\/?>/i', '', $html);
        }

        File::put($path, $html);

        return true;
    }

    private function readString(string $key, string $default): string
    {
        $val = $this->settingService->get($key, $default);
        return is_string($val) ? trim($val) : $default;
    }

    private function normalizeSiteUrl(string $value): string
    {
        $trimmed = rtrim(trim($value), '/');
        if ($trimmed === '' || !str_starts_with(strtolower($trimmed), 'https://') || filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return self::DEFAULT_SITE_URL;
        }
        return $trimmed;
    }

    private function resolveSafeUrl(string $value, string $fallback): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || !SafeLink::isValidCustomUrl($trimmed)) {
            return $fallback;
        }
        return $trimmed;
    }

    private function resolveAbsoluteUrl(string $value, string $siteUrl): string
    {
        $safe = $this->resolveSafeUrl($value, self::DEFAULT_OG_IMAGE);
        if (str_starts_with($safe, 'https://')) {
            return $safe;
        }
        return rtrim($siteUrl, '/') . '/' . ltrim($safe, '/');
    }

    private function normalizeTwitterCard(string $card): string
    {
        return in_array($card, ['summary_large_image', 'summary'], true)
            ? $card
            : self::DEFAULT_TWITTER_CARD;
    }

    private function normalizeTwitterHandle(string $handle): string
    {
        $clean = trim($handle);
        if ($clean === '') {
            return '';
        }
        $clean = ltrim($clean, '@');
        if (!preg_match('/^[A-Za-z0-9_]{1,15}$/', $clean)) {
            return '';
        }
        return '@' . $clean;
    }

    private function detectIconMime(string $url): string
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        return match (true) {
            str_ends_with($path, '.svg') => 'image/svg+xml',
            str_ends_with($path, '.ico') => 'image/x-icon',
            str_ends_with($path, '.webp') => 'image/webp',
            str_ends_with($path, '.jpg'), str_ends_with($path, '.jpeg') => 'image/jpeg',
            default => 'image/png',
        };
    }

    private function detectImageMime(string $url): string
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        return match (true) {
            str_ends_with($path, '.jpg'), str_ends_with($path, '.jpeg') => 'image/jpeg',
            str_ends_with($path, '.webp') => 'image/webp',
            default => 'image/png',
        };
    }
}
