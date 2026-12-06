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
    ];

    public const MAX_IMAGE_BYTES = 8 * 1024 * 1024;  // 8 MB
    public const MAX_VIDEO_BYTES = 50 * 1024 * 1024; // 50 MB
    public const MAX_IMAGE_DIMENSION = 8000;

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

    public function uploadMedia(UploadedFile $file, string $folder = 'protokeylabs/products'): array
    {
        $folder = $this->sanitizeFolder($folder);
        $creds = $this->getCredentials();

        if ($creds['cloud_name'] === '' || $creds['api_key'] === '' || $creds['api_secret'] === '') {
            throw new \RuntimeException('Cloudinary storage is not configured.');
        }

        $mime = (string) $file->getMimeType();
        $isVideo = str_starts_with($mime, 'video/');
        $size = (int) $file->getSize();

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

            $result = $cloudinary->uploadApi()->upload($uploadPath, [
                'folder' => $folder,
                'public_id' => bin2hex(random_bytes(16)),
                'resource_type' => $isVideo ? 'video' : 'image',
                'allowed_formats' => $isVideo ? ['mp4', 'webm', 'mov'] : ['jpg', 'jpeg', 'png', 'webp'],
            ]);

            $secureUrl = $result['secure_url'] ?? $result['url'];
            $detectedType = ($result['resource_type'] ?? ($isVideo ? 'video' : 'image')) === 'video' ? 'video' : 'image';
            $thumbUrl = $detectedType === 'video'
                ? preg_replace('/\.[^.]+$/', '.jpg', $secureUrl)
                : $secureUrl;

            return [
                'success' => true,
                'url' => $secureUrl,
                'thumbnail_url' => $thumbUrl,
                'public_id' => $result['public_id'] ?? null,
                'media_type' => $detectedType,
                'format' => $result['format'] ?? null,
                'bytes' => $result['bytes'] ?? $size,
                'duration' => $result['duration'] ?? null,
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
