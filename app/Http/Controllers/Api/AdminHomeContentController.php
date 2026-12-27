<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Faq;
use App\Models\HomeSection;
use App\Models\Product;
use App\Models\ProductTag;
use App\Models\Series;
use App\Services\AuditService;
use App\Services\CloudinaryService;
use App\Support\CatalogCache;
use App\Support\HtmlSanitizer;
use App\Support\SafeLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminHomeContentController extends Controller
{
    public function __construct(
        protected CloudinaryService $cloudinaryService,
        protected AuditService $auditService
    ) {}

    // -------------------------------------------------------------------------
    // Banners
    // -------------------------------------------------------------------------

    public function getBanners(): JsonResponse
    {
        $banners = Banner::orderBy('sort_order')->orderBy('id')->get();
        $activeCount = Banner::where('is_active', true)->count();

        return response()->json([
            'success' => true,
            'banners' => $banners,
            'active_count' => $activeCount,
            'max_active' => Banner::MAX_ACTIVE,
        ]);
    }

    public function uploadBannerImage(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'variant' => ['required', 'string', Rule::in(['desktop', 'mobile'])],
            'file' => ['required', 'file', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
        ]);

        $file = $request->file('file');
        $info = @getimagesize($file->getRealPath());
        if ($info === false || empty($info[0]) || empty($info[1])) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded file is not a valid JPG, PNG, or WEBP image.'],
            ]);
        }

        $minWidth = $validated['variant'] === 'desktop' ? 1200 : 600;
        if ((int) $info[0] < $minWidth) {
            $recommended = $validated['variant'] === 'desktop' ? '1920 x 720 (8:3)' : '1080 x 1350 (4:5)';
            throw ValidationException::withMessages([
                'file' => ["Image width must be at least {$minWidth}px. Recommended {$validated['variant']} size: {$recommended}."],
            ]);
        }

        try {
            $result = $this->cloudinaryService->uploadMedia($file, 'protokeylabs/banners');

            return response()->json([
                ...$result,
                'width' => (int) $info[0],
                'height' => (int) $info[1],
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function storeBanner(Request $request): JsonResponse
    {
        $data = $this->validateBannerPayload($request);

        return DB::transaction(function () use ($request, $data) {
            if (!empty($data['is_active']) && Banner::where('is_active', true)->count() >= Banner::MAX_ACTIVE) {
                throw ValidationException::withMessages([
                    'is_active' => ['Maximum of 5 active banners allowed. Deactivate an existing banner before adding another active banner.'],
                ]);
            }

            if (!isset($data['sort_order'])) {
                $data['sort_order'] = ((int) Banner::max('sort_order')) + 1;
            }

            $banner = Banner::create($data);
            $this->audit($request, 'banner.created', 'banner', $banner->id, ['title' => $banner->title]);

            return response()->json([
                'success' => true,
                'banner' => $banner,
                'message' => 'Banner created.',
            ], 201);
        });
    }

    public function updateBanner(Request $request, int $id): JsonResponse
    {
        $banner = Banner::findOrFail($id);
        $data = $this->validateBannerPayload($request, false);

        $effectiveType = $data['link_type'] ?? $banner->link_type;
        $effectiveTarget = array_key_exists('link_target', $data) ? $data['link_target'] : $banner->link_target;
        $effectiveUrl = array_key_exists('link_url', $data) ? $data['link_url'] : $banner->link_url;
        $this->assertValidLinkFields($effectiveType, $effectiveTarget, $effectiveUrl, 'link_target', 'link_url');

        return DB::transaction(function () use ($request, $banner, $data) {
            $nextActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $banner->is_active;
            if ($nextActive) {
                $otherActive = Banner::where('is_active', true)->where('id', '!=', $banner->id)->count();
                if ($otherActive >= Banner::MAX_ACTIVE) {
                    throw ValidationException::withMessages([
                        'is_active' => ['Maximum of 5 active banners allowed. Deactivate another banner first.'],
                    ]);
                }
            }

            $banner->update($data);
            $this->audit($request, 'banner.updated', 'banner', $banner->id, ['title' => $banner->title]);

            return response()->json([
                'success' => true,
                'banner' => $banner->fresh(),
                'message' => 'Banner updated.',
            ]);
        });
    }

    public function deleteBanner(Request $request, int $id): JsonResponse
    {
        $banner = Banner::findOrFail($id);
        $banner->delete();
        $this->audit($request, 'banner.deleted', 'banner', $banner->id, ['title' => $banner->title]);

        return response()->json(['success' => true, 'message' => 'Banner deleted.']);
    }

    public function reorderBanners(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ordered_ids' => ['required', 'array', 'min:1'],
            'ordered_ids.*' => ['integer', 'distinct'],
        ]);

        $ids = array_values(array_map('intval', $validated['ordered_ids']));
        $existingCount = Banner::whereIn('id', $ids)->count();
        if ($existingCount !== count($ids)) {
            throw ValidationException::withMessages([
                'ordered_ids' => ['One or more banner IDs are invalid.'],
            ]);
        }

        DB::transaction(function () use ($ids) {
            foreach ($ids as $pos => $bannerId) {
                Banner::where('id', $bannerId)->update(['sort_order' => $pos + 1]);
            }
            CatalogCache::bump();
        });

        $this->audit($request, 'banner.reordered', 'banner', null, ['ordered_ids' => $ids]);

        return response()->json(['success' => true, 'message' => 'Banner order updated.']);
    }

    // -------------------------------------------------------------------------
    // Collections & Tags
    // -------------------------------------------------------------------------

    public function getCollections(): JsonResponse
    {
        $collections = Collection::withCount(['products', 'homeSections'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'collections' => $collections,
            'tags' => ProductTag::orderBy('name')->get(['id', 'name', 'slug']),
        ]);
    }

    public function showCollection(int $id): JsonResponse
    {
        $collection = Collection::with(['products' => function ($q) {
            $q->select('products.id', 'products.name', 'products.slug', 'products.price', 'products.is_active')
                ->with('primaryImage');
        }])->findOrFail($id);

        return response()->json([
            'success' => true,
            'collection' => $collection,
        ]);
    }

    public function storeCollection(Request $request): JsonResponse
    {
        $data = $this->validateCollectionPayload($request);
        $productIds = $data['product_ids'] ?? null;
        unset($data['product_ids']);

        return DB::transaction(function () use ($request, $data, $productIds) {
            $collection = Collection::create($data);
            if ($collection->type === 'manual' && is_array($productIds)) {
                $this->syncManualProducts($collection, $productIds);
            }
            $this->audit($request, 'collection.created', 'collection', $collection->id, ['name' => $collection->name]);

            return response()->json([
                'success' => true,
                'collection' => $collection->fresh('products:id,name,slug'),
                'message' => 'Collection created.',
            ], 201);
        });
    }

    public function updateCollection(Request $request, int $id): JsonResponse
    {
        $collection = Collection::findOrFail($id);
        $data = $this->validateCollectionPayload($request, $collection->id);
        $productIds = $data['product_ids'] ?? null;
        unset($data['product_ids']);

        return DB::transaction(function () use ($request, $collection, $data, $productIds) {
            $collection->update($data);
            if ($collection->type === 'manual' && is_array($productIds)) {
                $this->syncManualProducts($collection, $productIds);
            }
            $this->audit($request, 'collection.updated', 'collection', $collection->id, ['name' => $collection->name]);

            return response()->json([
                'success' => true,
                'collection' => $collection->fresh('products:id,name,slug'),
                'message' => 'Collection updated.',
            ]);
        });
    }

    public function deleteCollection(Request $request, int $id): JsonResponse
    {
        $collection = Collection::findOrFail($id);

        $usedInSection = HomeSection::where('collection_id', $collection->id)->exists()
            || HomeSection::where('type', 'collection_tiles')->get()->contains(function (HomeSection $sec) use ($collection) {
                $ids = array_map('intval', (array) ($sec->config['collection_ids'] ?? []));
                return in_array($collection->id, $ids, true);
            });

        if ($usedInSection) {
            return response()->json([
                'success' => false,
                'message' => 'This collection is used by an active homepage section. Remove it from the homepage layout before deleting.',
            ], 422);
        }

        $collection->delete();
        $this->audit($request, 'collection.deleted', 'collection', $collection->id, ['name' => $collection->name]);

        return response()->json(['success' => true, 'message' => 'Collection deleted.']);
    }

    // -------------------------------------------------------------------------
    // Home Sections
    // -------------------------------------------------------------------------

    public function getHomeSections(): JsonResponse
    {
        $sections = HomeSection::with('collection:id,name,slug')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'sections' => $sections,
            'available_types' => HomeSection::TYPES,
        ]);
    }

    public function storeHomeSection(Request $request): JsonResponse
    {
        $data = $this->validateHomeSectionPayload($request);
        if (!isset($data['sort_order'])) {
            $data['sort_order'] = ((int) HomeSection::max('sort_order')) + 1;
        }

        $section = HomeSection::create($data);
        $this->audit($request, 'home_section.created', 'home_section', $section->id, ['type' => $section->type]);

        return response()->json([
            'success' => true,
            'section' => $section->load('collection:id,name,slug'),
            'message' => 'Section added to homepage layout.',
        ], 201);
    }

    public function updateHomeSection(Request $request, int $id): JsonResponse
    {
        $section = HomeSection::findOrFail($id);
        $data = $this->validateHomeSectionPayload($request, $section);

        $section->update($data);
        $this->audit($request, 'home_section.updated', 'home_section', $section->id, ['type' => $section->type]);

        return response()->json([
            'success' => true,
            'section' => $section->fresh('collection:id,name,slug'),
            'message' => 'Section updated.',
        ]);
    }

    public function deleteHomeSection(Request $request, int $id): JsonResponse
    {
        $section = HomeSection::findOrFail($id);
        if ($section->type === 'banner_hero') {
            return response()->json([
                'success' => false,
                'message' => 'The banner hero section cannot be removed. Deactivate all banners to hide it.',
            ], 422);
        }

        $section->delete();
        $this->audit($request, 'home_section.deleted', 'home_section', $section->id, ['type' => $section->type]);

        return response()->json(['success' => true, 'message' => 'Section removed.']);
    }

    public function reorderHomeSections(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ordered_ids' => ['required', 'array', 'min:1'],
            'ordered_ids.*' => ['integer', 'distinct'],
        ]);

        $ids = array_values(array_map('intval', $validated['ordered_ids']));
        $sections = HomeSection::whereIn('id', $ids)->get()->keyBy('id');
        if ($sections->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'ordered_ids' => ['One or more section IDs are invalid.'],
            ]);
        }

        $hero = HomeSection::where('type', 'banner_hero')->first();
        if ($hero && in_array($hero->id, $ids, true) && $ids[0] !== $hero->id) {
            throw ValidationException::withMessages([
                'ordered_ids' => ['The banner hero section must remain first on the homepage.'],
            ]);
        }

        DB::transaction(function () use ($ids) {
            foreach ($ids as $pos => $secId) {
                HomeSection::where('id', $secId)->update(['sort_order' => $pos + 1]);
            }
            CatalogCache::bump();
        });

        $this->audit($request, 'home_section.reordered', 'home_section', null, ['ordered_ids' => $ids]);

        return response()->json(['success' => true, 'message' => 'Homepage layout order updated.']);
    }

    // -------------------------------------------------------------------------
    // FAQs
    // -------------------------------------------------------------------------

    public function getFaqs(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'faqs' => Faq::orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function storeFaq(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'max:500'],
            'answer' => ['required', 'string', 'max:4000'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer'],
        ]);
        if (!isset($validated['sort_order'])) {
            $validated['sort_order'] = ((int) Faq::max('sort_order')) + 1;
        }

        $faq = Faq::create($validated);
        $this->audit($request, 'faq.created', 'faq', $faq->id);

        return response()->json(['success' => true, 'faq' => $faq, 'message' => 'FAQ added.'], 201);
    }

    public function updateFaq(Request $request, int $id): JsonResponse
    {
        $faq = Faq::findOrFail($id);
        $validated = $request->validate([
            'question' => ['required', 'string', 'max:500'],
            'answer' => ['required', 'string', 'max:4000'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer'],
        ]);

        $faq->update($validated);
        $this->audit($request, 'faq.updated', 'faq', $faq->id);

        return response()->json(['success' => true, 'faq' => $faq->fresh(), 'message' => 'FAQ updated.']);
    }

    public function deleteFaq(Request $request, int $id): JsonResponse
    {
        $faq = Faq::findOrFail($id);
        $faq->delete();
        $this->audit($request, 'faq.deleted', 'faq', $faq->id);

        return response()->json(['success' => true, 'message' => 'FAQ deleted.']);
    }

    // -------------------------------------------------------------------------
    // Validators & Helpers
    // -------------------------------------------------------------------------

    protected function validateBannerPayload(Request $request, bool $creating = true): array
    {
        $reqRule = $creating ? 'required' : 'sometimes';

        $validated = $request->validate([
            'title' => [$reqRule, 'string', 'max:120'],
            'desktop_image' => [$reqRule, 'string', 'max:500'],
            'mobile_image' => [$reqRule, 'string', 'max:500'],
            'link_type' => [$reqRule, 'string', Rule::in(Banner::LINK_TYPES)],
            'link_target' => ['nullable', 'string', 'max:255'],
            'link_url' => ['nullable', 'string', 'max:500'],
            'open_in_new_tab' => ['boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer'],
        ]);

        foreach (['desktop_image', 'mobile_image'] as $imgField) {
            if (isset($validated[$imgField]) && !SafeLink::isValidCustomUrl($validated[$imgField])) {
                throw ValidationException::withMessages([
                    $imgField => ['Image must be a valid https:// URL or single-slash path.'],
                ]);
            }
        }

        if (isset($validated['link_type'])) {
            $this->assertValidLinkFields(
                $validated['link_type'],
                $validated['link_target'] ?? null,
                $validated['link_url'] ?? null,
                'link_target',
                'link_url'
            );
        }

        return $validated;
    }

    protected function validateCollectionPayload(Request $request, ?int $ignoreId = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => [
                'nullable',
                'string',
                'max:140',
                'regex:/^[a-z0-9-]+$/',
                Rule::unique('collections', 'slug')->withoutTrashed()->ignore($ignoreId),
            ],
            'description' => ['nullable', 'string', 'max:10000'],
            'cover_image' => ['nullable', 'string', 'max:500'],
            'type' => ['required', 'string', Rule::in(Collection::TYPES)],
            'rule' => ['nullable', 'string', Rule::in(Collection::RULES)],
            'source_id' => ['nullable', 'integer', 'min:1'],
            'product_limit' => ['integer', 'min:1', 'max:48'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer'],
            'product_ids' => ['nullable', 'array', 'max:100'],
            'product_ids.*' => ['integer', 'exists:products,id'],
        ]);

        if (!empty($validated['cover_image']) && !SafeLink::isValidCustomUrl($validated['cover_image'])) {
            throw ValidationException::withMessages([
                'cover_image' => ['Cover image must be a valid https:// URL or single-slash path.'],
            ]);
        }

        if (array_key_exists('description', $validated)) {
            $validated['description'] = HtmlSanitizer::sanitize($validated['description']);
        }

        if (empty($validated['slug'])) {
            $base = Str::slug($validated['name']) ?: 'collection';
            $candidate = $base;
            $suffix = 2;
            while (Collection::withTrashed()->where('slug', $candidate)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
                $candidate = "{$base}-{$suffix}";
                $suffix++;
            }
            $validated['slug'] = $candidate;
        }

        $type = $validated['type'];
        if ($type === 'rule') {
            if (empty($validated['rule'])) {
                throw ValidationException::withMessages(['rule' => ['Please choose a product rule for rule-based collections.']]);
            }
            $validated['source_id'] = null;
        } elseif ($type === 'series') {
            $validated['rule'] = null;
            if (empty($validated['source_id']) || !Series::where('id', $validated['source_id'])->exists()) {
                throw ValidationException::withMessages(['source_id' => ['Please select a valid series.']]);
            }
        } elseif ($type === 'category') {
            $validated['rule'] = null;
            if (empty($validated['source_id']) || !Category::where('id', $validated['source_id'])->exists()) {
                throw ValidationException::withMessages(['source_id' => ['Please select a valid category.']]);
            }
        } elseif ($type === 'tag') {
            $validated['rule'] = null;
            if (empty($validated['source_id']) || !ProductTag::where('id', $validated['source_id'])->exists()) {
                throw ValidationException::withMessages(['source_id' => ['Please select a valid product tag.']]);
            }
        } else {
            $validated['rule'] = null;
            $validated['source_id'] = null;
        }

        return $validated;
    }

    protected function validateHomeSectionPayload(Request $request, ?HomeSection $existing = null): array
    {
        $typeRule = $existing ? ['sometimes', 'string', Rule::in(HomeSection::TYPES)] : ['required', 'string', Rule::in(HomeSection::TYPES)];

        $validated = $request->validate([
            'type' => $typeRule,
            'title' => ['nullable', 'string', 'max:160'],
            'subtitle' => ['nullable', 'string', 'max:300'],
            'collection_id' => ['nullable', 'integer', 'exists:collections,id'],
            'config' => ['nullable', 'array'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer'],
        ]);

        $type = $validated['type'] ?? $existing?->type ?? '';
        $cfg = array_key_exists('config', $validated) ? ($validated['config'] ?? []) : ($existing?->config ?? []);

        if ($existing && $existing->type === 'banner_hero' && isset($validated['type']) && $validated['type'] !== 'banner_hero') {
            throw ValidationException::withMessages(['type' => ['The fixed banner hero section type cannot be changed.']]);
        }

        if (in_array($type, ['product_grid', 'product_carousel'], true)) {
            $colId = $validated['collection_id'] ?? $existing?->collection_id;
            if (!$colId) {
                throw ValidationException::withMessages(['collection_id' => ['Select a collection for this product section.']]);
            }
        }

        if ($type === 'collection_tiles') {
            $ids = array_values(array_filter(array_map('intval', (array) ($cfg['collection_ids'] ?? []))));
            if (count($ids) < 3 || count($ids) > 6) {
                throw ValidationException::withMessages(['config.collection_ids' => ['Select between 3 and 6 collections for collection tiles.']]);
            }
            if (Collection::whereIn('id', $ids)->count() !== count(array_unique($ids))) {
                throw ValidationException::withMessages(['config.collection_ids' => ['One or more selected collections do not exist.']]);
            }
        }

        if ($type === 'statement') {
            $headline = trim((string) ($cfg['headline'] ?? $validated['title'] ?? $existing?->title ?? ''));
            if ($headline === '' || mb_strlen($headline) > 200) {
                throw ValidationException::withMessages(['config.headline' => ['Statement headline is required (max 200 characters).']]);
            }
            $this->assertValidLinkFields(
                $cfg['link_type'] ?? 'none',
                $cfg['link_target'] ?? null,
                $cfg['link_url'] ?? null,
                'config.link_target',
                'config.link_url'
            );
        }

        if ($type === 'promo_tiles') {
            $tiles = (array) ($cfg['tiles'] ?? []);
            if (count($tiles) < 2 || count($tiles) > 4) {
                throw ValidationException::withMessages(['config.tiles' => ['Promo tiles require between 2 and 4 tiles.']]);
            }
            foreach ($tiles as $idx => $tile) {
                if (!is_array($tile)) {
                    throw ValidationException::withMessages(["config.tiles.{$idx}" => ['Invalid tile configuration.']]);
                }
                $dImg = $tile['desktop_image'] ?? $tile['image'] ?? '';
                if (!SafeLink::isValidCustomUrl($dImg)) {
                    throw ValidationException::withMessages(["config.tiles.{$idx}.desktop_image" => ['Valid image URL required for tile.']]);
                }
                if (!empty($tile['mobile_image']) && !SafeLink::isValidCustomUrl($tile['mobile_image'])) {
                    throw ValidationException::withMessages(["config.tiles.{$idx}.mobile_image" => ['Invalid mobile image URL.']]);
                }
                $this->assertValidLinkFields(
                    $tile['link_type'] ?? 'none',
                    $tile['link_target'] ?? null,
                    $tile['link_url'] ?? null,
                    "config.tiles.{$idx}.link_target",
                    "config.tiles.{$idx}.link_url"
                );
            }
        }

        if ($type === 'wide_banner') {
            if (!SafeLink::isValidCustomUrl($cfg['desktop_image'] ?? null)) {
                throw ValidationException::withMessages(['config.desktop_image' => ['Desktop banner image is required.']]);
            }
            if (!SafeLink::isValidCustomUrl($cfg['mobile_image'] ?? null)) {
                throw ValidationException::withMessages(['config.mobile_image' => ['Mobile banner image is required.']]);
            }
            $this->assertValidLinkFields(
                $cfg['link_type'] ?? 'none',
                $cfg['link_target'] ?? null,
                $cfg['link_url'] ?? null,
                'config.link_target',
                'config.link_url'
            );
        }

        if ($type === 'usp_strip') {
            $items = (array) ($cfg['items'] ?? []);
            if (count($items) < 3 || count($items) > 4) {
                throw ValidationException::withMessages(['config.items' => ['Provide 3 or 4 short text items.']]);
            }
            foreach ($items as $idx => $entry) {
                if (!is_array($entry) || trim((string) ($entry['title'] ?? '')) === '') {
                    throw ValidationException::withMessages(["config.items.{$idx}.title" => ['Item title is required.']]);
                }
            }
        }

        if ($type === 'workshop_gallery') {
            $images = (array) ($cfg['images'] ?? []);
            if (count($images) < 1 || count($images) > 24) {
                throw ValidationException::withMessages(['config.images' => ['Add between 1 and 24 workshop images.']]);
            }
            $allowedAspects = ['auto', 'portrait', 'landscape', 'square'];
            foreach ($images as $idx => $img) {
                if (!is_array($img) || !SafeLink::isValidCustomUrl($img['url'] ?? null)) {
                    throw ValidationException::withMessages(["config.images.{$idx}.url" => ['Valid image URL is required.']]);
                }
                if (isset($img['caption']) && mb_strlen((string) $img['caption']) > 140) {
                    throw ValidationException::withMessages(["config.images.{$idx}.caption" => ['Caption must be 140 characters or fewer.']]);
                }
                $aspect = (string) ($img['aspect'] ?? 'auto');
                if ($aspect !== '' && !in_array($aspect, $allowedAspects, true)) {
                    throw ValidationException::withMessages(["config.images.{$idx}.aspect" => ['Unsupported aspect preset.']]);
                }
            }
        }

        return $validated;
    }

    protected function assertValidLinkFields(
        ?string $linkType,
        ?string $linkTarget,
        ?string $linkUrl,
        string $targetKey,
        string $urlKey
    ): void {
        $type = $linkType ?: 'none';
        if (!in_array($type, Banner::LINK_TYPES, true)) {
            throw ValidationException::withMessages([$targetKey => ['Unsupported link type.']]);
        }

        if ($type === 'none') {
            return;
        }

        if ($type === 'url') {
            if (!SafeLink::isValidCustomUrl($linkUrl)) {
                throw ValidationException::withMessages([
                    $urlKey => ['Custom URL must begin with https:// or a single / path and contain no control characters.'],
                ]);
            }
            return;
        }

        if (trim((string) $linkTarget) === '') {
            throw ValidationException::withMessages([
                $targetKey => ['Please select or enter a target for this link type.'],
            ]);
        }
    }

    protected function syncManualProducts(Collection $collection, array $productIds): void
    {
        $sync = [];
        foreach (array_values(array_unique(array_map('intval', $productIds))) as $pos => $pid) {
            $sync[$pid] = ['position' => $pos + 1];
        }
        $collection->products()->sync($sync);
        CatalogCache::bump();
    }

    protected function audit(Request $request, string $action, string $targetType, ?int $targetId, array $metadata = []): void
    {
        /** @var AdminUser|null $admin */
        $admin = $request->attributes->get('admin_user');
        $this->auditService->log(
            action: $action,
            actorType: 'admin',
            actorId: $admin?->id,
            actorEmail: $admin?->email,
            targetType: $targetType,
            targetId: $targetId,
            metadata: $metadata,
            request: $request
        );
    }
}
