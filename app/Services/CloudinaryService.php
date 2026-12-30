<?php

namespace App\Services;

use Cloudinary\Api\Utils\ApiUtils;
use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;

class CloudinaryService
{
    public const ALLOWED_FOLDERS = [
        'protokeylabs/products',
        'protokeylabs/series',
        'protokeylabs/banners',
        'protokeylabs/collections',
        'protokeylabs/custom-orders',
        'protokeylabs/reviews',
        'protokeylabs/workshop',
        'protokeylabs/videos',
        'protokeylabs/watermark',
        'protokeylabs/seo',
    ];

    public const WATERMARK_POSITIONS = [
        'tiled',
        'south_east',
        'south_west',
        'north_east',
        'north_west',
        'center',
    ];

    public const MAX_IMAGE_BYTES = 8 * 1024 * 1024;  // 8 MB
    public const MAX_LOGO_BYTES = 4 * 1024 * 1024;   // 4 MB
    public const MAX_VIDEO_BYTES = 50 * 1024 * 1024; // 50 MB
    public const MAX_IMAGE_DIMENSION = 8000;
    public const MAX_SHORT_VIDEO_SECONDS = 60.0;

    public function __construct(
        protected ?SettingService $settingService = null
    ) {}

    protected function settings(): SettingService
    {
        return $this->settingService ?? app(SettingService::class);
    }

    public function getCredentials(): array
    {
        return [
            'cloud_name' => trim((string) config('services.cloudinary.cloud_name', '')),
            'api_key' => trim((string) config('services.cloudinary.api_key', '')),
            'api_secret' => trim((string) config('services.cloudinary.api_secret', '')),
        ];
    }

    public function isConfigured(): bool
    {
        $creds = $this->getCredentials();

        return $creds['cloud_name'] !== '' && $creds['api_key'] !== '' && $creds['api_secret'] !== '';
    }

    public function sanitizeFolder(?string $folder): string
    {
        $folder = trim((string) $folder);
        if (in_array($folder, self::ALLOWED_FOLDERS, true)) {
            return $folder;
        }

        throw new \InvalidArgumentException('Invalid media upload folder.');
    }

    public function generateSignature(array $paramsToSign): array
    {
        $creds = $this->getCredentials();
        if ($creds['api_secret'] === '' || $creds['api_key'] === '' || $creds['cloud_name'] === '') {
            throw new \RuntimeException('Cloudinary credentials are not configured.');
        }

        $folder = $this->sanitizeFolder($paramsToSign['folder'] ?? 'protokeylabs/products');
        $timestamp = isset($paramsToSign['timestamp']) && is_numeric($paramsToSign['timestamp'])
            ? (int) $paramsToSign['timestamp']
            : time();

        $filtered = [
            'folder' => $folder,
            'timestamp' => (string) $timestamp,
            'allowed_formats' => 'jpg,jpeg,png,webp,mp4,webm,mov',
        ];

        if (!empty($paramsToSign['source']) && is_string($paramsToSign['source'])) {
            $filtered['source'] = preg_replace('/[^a-zA-Z0-9_-]/', '', $paramsToSign['source']);
        }

        $signature = ApiUtils::signParameters($filtered, $creds['api_secret']);

        return [
            'signature' => $signature,
            'api_key' => $creds['api_key'],
            'cloud_name' => $creds['cloud_name'],
            'timestamp' => $timestamp,
            'folder' => $folder,
            'allowed_formats' => $filtered['allowed_formats'],
        ];
    }

    public function buildWatermarkUrlSegment(): ?string
    {
        $settings = $this->settings();
        $settings->preload([
            'watermark_enabled',
            'watermark_logo_public_id',
            'watermark_opacity',
            'watermark_position',
            'watermark_scale_pct',
        ]);

        $enabled = filter_var($settings->get('watermark_enabled', false), FILTER_VALIDATE_BOOLEAN);
        $logoPublicId = trim((string) $settings->get('watermark_logo_public_id', ''));

        if (!$enabled || $logoPublicId === '') {
            return null;
        }

        $opacity = max(10, min(100, (int) $settings->get('watermark_opacity', 70)));
        $scalePct = max(8, min(100, (int) $settings->get('watermark_scale_pct', 18)));
        $position = (string) $settings->get('watermark_position', 'south_east');
        if (!in_array($position, self::WATERMARK_POSITIONS, true)) {
            $position = 'south_east';
        }

        // Convert Cloudinary folder slashes to colons required by overlay layer identifiers.
        $overlayId = str_replace('/', ':', $logoPublicId);
        $scaleRatio = number_format(round($scalePct / 100, 2), 2, '.', '');

        if ($position === 'tiled') {
            return "l_{$overlayId}/c_scale,w_{$scaleRatio},fl_relative/o_{$opacity}/fl_layer_apply,fl_tiled";
        }

        $applyParts = ['fl_layer_apply', 'fl_no_overflow', "g_{$position}"];
        if ($position !== 'center') {
            $applyParts[] = 'x_20';
            $applyParts[] = 'y_20';
        }

        return "l_{$overlayId}/c_scale,w_{$scaleRatio},fl_relative/o_{$opacity}/" . implode(',', $applyParts);
    }

    public function applyWatermarkToUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return $url;
        }

        if (!str_contains($url, 'res.cloudinary.com') || str_contains($url, '/protokeylabs/watermark/') || str_contains($url, '/protokeylabs/seo/')) {
            return $url;
        }

        // Avoid double-applying overlay layers if URL already contains a layer transform.
        if (str_contains($url, 'fl_layer_apply') || str_contains($url, '/l_')) {
            return $url;
        }

        $segment = $this->buildWatermarkUrlSegment();
        if ($segment === null) {
            return $url;
        }

        $marker = null;
        if (str_contains($url, '/image/upload/')) {
            $marker = '/image/upload/';
        } elseif (str_contains($url, '/video/upload/')) {
            $marker = '/video/upload/';
        }

        if ($marker === null) {
            return $url;
        }

        $idx = strpos($url, $marker);
        if ($idx === false) {
            return $url;
        }

        $prefix = substr($url, 0, $idx + strlen($marker));
        $rest = substr($url, $idx + strlen($marker));

        if (preg_match('/^([^\/]+)\/(v\d+\/.*)$/', $rest, $matches)) {
            return $prefix . $matches[1] . '/' . $segment . '/' . $matches[2];
        }

        return $prefix . $segment . '/' . $rest;
    }

    public function uploadWatermarkLogo(UploadedFile $file): array
    {
        if ((int) $file->getSize() > self::MAX_LOGO_BYTES) {
            throw new \InvalidArgumentException('Watermark logo exceeds the 4 MB limit.');
        }

        return $this->uploadMedia($file, 'protokeylabs/watermark', [
            'apply_watermark' => false,
        ]);
    }

    public function uploadSeoAsset(UploadedFile $file): array
    {
        if ((int) $file->getSize() > self::MAX_LOGO_BYTES) {
            throw new \InvalidArgumentException('SEO image exceeds the 4 MB limit.');
        }

        return $this->uploadMedia($file, 'protokeylabs/seo', [
            'apply_watermark' => false,
        ]);
    }

    public function uploadMedia(UploadedFile $file, string $folder = 'protokeylabs/products', array $options = []): array
    {
        $folder = $this->sanitizeFolder($folder);
        $creds = $this->getCredentials();

        if ($creds['cloud_name'] === '' || $creds['api_key'] === '' || $creds['api_secret'] === '') {
            throw new \RuntimeException('Cloudinary storage is not configured.');
        }

        $mime = (string) $file->getMimeType();
        $isVideo = str_starts_with($mime, 'video/');
        $size = (int) $file->getSize();

        if (($options['video_only'] ?? false) && !$isVideo) {
            throw new \InvalidArgumentException('Uploaded file must be a vertical MP4, WEBM, or MOV video.');
        }

        if ($isVideo && $size > self::MAX_VIDEO_BYTES) {
            throw new \InvalidArgumentException('Video file exceeds the 50 MB limit.');
        }
        if (!$isVideo && $size > self::MAX_IMAGE_BYTES) {
            throw new \InvalidArgumentException('Image file exceeds the 8 MB limit.');
        }

        $uploadPath = $file->getRealPath();
        $tempReencodedPath = null;

        if (!$isVideo) {
            $prepared = $this->validateAndPrepareImage($file);
            $uploadPath = $prepared['path'];
            $tempReencodedPath = $prepared['temp_path'];
        }

        try {
            $cloudinary = new Cloudinary([
                'cloud' => [
                    'cloud_name' => $creds['cloud_name'],
                    'api_key' => $creds['api_key'],
                    'api_secret' => $creds['api_secret'],
                ],
                'url' => ['secure' => true],
            ]);

            $uploadOptions = [
                'folder' => $folder,
                'public_id' => bin2hex(random_bytes(16)),
                'resource_type' => $isVideo ? 'video' : 'image',
                'allowed_formats' => $isVideo ? ['mp4', 'webm', 'mov'] : ['jpg', 'jpeg', 'png', 'webp'],
            ];

            $result = $cloudinary->uploadApi()->upload($uploadPath, $uploadOptions);

            $duration = isset($result['duration']) ? (float) $result['duration'] : null;
            $maxDuration = isset($options['max_duration']) ? (float) $options['max_duration'] : null;
            if ($isVideo && $maxDuration !== null && $duration !== null && $duration > ($maxDuration + 1.0)) {
                if (!empty($result['public_id'])) {
                    try {
                        $cloudinary->uploadApi()->destroy($result['public_id'], ['resource_type' => 'video']);
                    } catch (\Throwable) {
                        // Best-effort cleanup if duration exceeds limit
                    }
                }
                throw new \InvalidArgumentException("Video duration ({$duration}s) exceeds the {$maxDuration}s maximum.");
            }

            $secureUrl = $result['secure_url'] ?? $result['url'];
            $detectedType = ($result['resource_type'] ?? ($isVideo ? 'video' : 'image')) === 'video' ? 'video' : 'image';
            $thumbUrl = $detectedType === 'video'
                ? preg_replace('/\.[^.]+$/', '.jpg', $secureUrl)
                : $secureUrl;
            $applyWatermark = ($options['apply_watermark'] ?? true)
                && $folder !== 'protokeylabs/watermark'
                && $folder !== 'protokeylabs/seo'
                && $this->buildWatermarkUrlSegment() !== null;

            return [
                'success' => true,
                'url' => $secureUrl,
                'thumbnail_url' => $thumbUrl,
                'public_id' => $result['public_id'] ?? null,
                'media_type' => $detectedType,
                'format' => $result['format'] ?? null,
                'width' => $result['width'] ?? null,
                'height' => $result['height'] ?? null,
                'bytes' => $result['bytes'] ?? $size,
                'duration' => $duration,
                'watermarked' => $applyWatermark,
                'provider' => 'cloudinary_sdk',
            ];
        } finally {
            if ($tempReencodedPath && file_exists($tempReencodedPath)) {
                @unlink($tempReencodedPath);
            }
        }
    }

    public function storePrivateImageStripExif(UploadedFile $file, string $directory = 'custom-orders', string $disk = 'local'): string
    {
        if ((int) $file->getSize() > self::MAX_IMAGE_BYTES) {
            throw new \InvalidArgumentException('Image file exceeds the 8 MB limit.');
        }

        $prepared = $this->validateAndPrepareImage($file);
        try {
            $contents = @file_get_contents($prepared['path']);
            if ($contents === false) {
                throw new \RuntimeException('Failed to read processed image.');
            }

            $filename = bin2hex(random_bytes(16)) . '.' . $prepared['ext'];
            $storagePath = trim($directory, '/') . '/' . $filename;
            \Illuminate\Support\Facades\Storage::disk($disk)->put($storagePath, $contents);

            return $storagePath;
        } finally {
            if ($prepared['temp_path'] && file_exists($prepared['temp_path'])) {
                @unlink($prepared['temp_path']);
            }
        }
    }

    protected function validateAndPrepareImage(UploadedFile $file): array
    {
        $sourcePath = $file->getRealPath();
        $mime = (string) $file->getMimeType();
        $info = @getimagesize($sourcePath);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            throw new \InvalidArgumentException('Uploaded file is not a valid image.');
        }
        if ($info[0] > self::MAX_IMAGE_DIMENSION || $info[1] > self::MAX_IMAGE_DIMENSION) {
            throw new \InvalidArgumentException('Image dimensions exceed maximum allowed size.');
        }

        $detectedMime = $info['mime'] ?? $mime;
        $ext = match ($detectedMime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        $tempReencodedPath = $this->reencodeImageStripExif($sourcePath, $detectedMime);

        return [
            'path' => $tempReencodedPath ?? $sourcePath,
            'temp_path' => $tempReencodedPath,
            'ext' => $ext,
        ];
    }

    public function reencodeImageStripExif(string $sourcePath, string $mime): ?string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }

        $image = match ($mime) {
            'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($sourcePath),
            'image/png' => @imagecreatefrompng($sourcePath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
            default => false,
        };

        if (!$image) {
            throw new \InvalidArgumentException('Unsupported or corrupted image file.');
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'pkl_img_');
        if ($tmpFile === false) {
            imagedestroy($image);
            return null;
        }

        $saved = match ($mime) {
            'image/png' => (function () use ($image, $tmpFile) {
                imagealphablending($image, false);
                imagesavealpha($image, true);
                return imagepng($image, $tmpFile, 6);
            })(),
            'image/webp' => function_exists('imagewebp') ? imagewebp($image, $tmpFile, 90) : imagepng($image, $tmpFile, 6),
            default => imagejpeg($image, $tmpFile, 90),
        };

        imagedestroy($image);

        if (!$saved) {
            @unlink($tmpFile);
            return null;
        }

        return $tmpFile;
    }
}
