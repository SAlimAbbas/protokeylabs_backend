<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Collection;
use App\Models\Product;
use App\Models\Series;

class SafeLink
{
    /**
     * Validates that a custom URL is strictly https:// or a single leading-slash internal path,
     * with no protocol-relative prefixes (//), backslashes, dangerous schemes, or control chars.
     */
    public static function isValidCustomUrl(?string $value): bool
    {
        if (!is_string($value)) {
            return false;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed !== $value) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }

        if (str_contains($trimmed, '\\')) {
            return false;
        }

        if (str_starts_with($trimmed, '/')) {
            return !str_starts_with($trimmed, '//');
        }

        if (!preg_match('#^https://[a-zA-Z0-9.-]+(?::\d+)?(?:/[^\s]*)?$#', $trimmed)) {
            return false;
        }

        return filter_var($trimmed, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Resolves a link specification to { href, external, open_in_new_tab }.
     * Optional $slugMaps may pass preloaded [type => [idOrSlug => slug]] lookups to avoid extra queries.
     */
    public static function resolve(
        ?string $linkType,
        ?string $linkTarget,
        ?string $linkUrl,
        bool $openInNewTab = false,
        array $slugMaps = []
    ): array {
        $type = $linkType ?: 'none';
        $target = trim((string) ($linkTarget ?? ''));

        $lookupSlug = function (string $bucket, string $raw) use ($slugMaps): ?string {
            if ($raw === '') {
                return null;
            }
            if (isset($slugMaps[$bucket][$raw])) {
                return $slugMaps[$bucket][$raw];
            }
            if (!is_numeric($raw)) {
                return $raw;
            }
            $id = (int) $raw;

            return match ($bucket) {
                'collection' => Collection::where('id', $id)->value('slug'),
                'series' => Series::where('id', $id)->value('slug'),
                'category' => Category::where('id', $id)->value('slug'),
                'product' => Product::where('id', $id)->value('slug'),
                default => null,
            };
        };

        $href = match ($type) {
            'collection' => ($slug = $lookupSlug('collection', $target)) ? "/collections/{$slug}" : null,
            'series' => ($slug = $lookupSlug('series', $target)) ? '/shop?series=' . urlencode($slug) : null,
            'category' => ($slug = $lookupSlug('category', $target)) ? '/shop?category=' . urlencode($slug) : null,
            'product' => ($slug = $lookupSlug('product', $target)) ? "/shop/{$slug}" : null,
            'url' => self::isValidCustomUrl($linkUrl) ? trim((string) $linkUrl) : null,
            default => null,
        };

        if ($href === null) {
            return [
                'href' => null,
                'external' => false,
                'open_in_new_tab' => false,
            ];
        }

        $isExternal = str_starts_with($href, 'https://');

        return [
            'href' => $href,
            'external' => $isExternal,
            'open_in_new_tab' => $isExternal ? $openInNewTab : false,
        ];
    }
}
