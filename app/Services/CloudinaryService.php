<?php

namespace App\Services;

use Cloudinary\Api\Utils\ApiUtils;
use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CloudinaryService
{
    public function __construct(protected SettingService $settingService) {}

    public function getCredentials(): array
    {
        $cloudName = $this->settingService->get('cloudinary_cloud_name') ?: env('CLOUDINARY_CLOUD_NAME');
        $apiKey = $this->settingService->get('cloudinary_api_key') ?: env('CLOUDINARY_API_KEY');
        $apiSecret = $this->settingService->get('cloudinary_api_secret') ?: env('CLOUDINARY_API_SECRET');
        $uploadPreset = $this->settingService->get('cloudinary_upload_preset') ?: env('CLOUDINARY_UPLOAD_PRESET');

        return [
            'cloud_name' => trim((string)$cloudName),
            'api_key' => trim((string)$apiKey),
            'api_secret' => trim((string)$apiSecret),
            'upload_preset' => trim((string)$uploadPreset),
        ];
    }

    public function generateSignature(array $paramsToSign): array
    {
        $creds = $this->getCredentials();
        $apiSecret = trim((string)$creds['api_secret']);
        $apiKey = trim((string)$creds['api_key']);
        $cloudName = trim((string)$creds['cloud_name']);

        if (empty($apiSecret) || empty($apiKey)) {
            Log::warning('Cloudinary signature requested without api_key or api_secret in database settings.');
            return [
                'signature' => '',
                'api_key' => $apiKey,
                'cloud_name' => $cloudName,
                'timestamp' => $paramsToSign['timestamp'] ?? time(),
            ];
        }

        // Filter out keys that must not be signed according to Cloudinary specification
        $filtered = [];
        foreach ($paramsToSign as $k => $v) {
            if (!in_array($k, ['file', 'cloud_name', 'resource_type', 'api_key', 'signature', 'callback']) && $v !== null && $v !== '') {
                $filtered[$k] = (string) $v;
            }
        }

        // Use official Cloudinary SDK signing
        try {
            $signature = ApiUtils::signParameters($filtered, $apiSecret);
        } catch (\Throwable $e) {
            ksort($filtered);
            $toSign = [];
            foreach ($filtered as $k => $v) {
                $toSign[] = "{$k}={$v}";
            }
            $stringToSign = implode('&', $toSign) . $apiSecret;
            $signature = sha1($stringToSign);
            Log::info("Cloudinary fallback signature string: {$stringToSign}");
        }

        return [
            'signature' => $signature,
            'api_key' => $apiKey,
            'cloud_name' => $cloudName,
            'timestamp' => $filtered['timestamp'] ?? ($paramsToSign['timestamp'] ?? time()),
        ];
    }

    public function uploadMedia(UploadedFile $file, string $folder = 'protokeylabs/products'): array
    {
        $creds = $this->getCredentials();
        $cloudName = $creds['cloud_name'];
        $apiKey = $creds['api_key'];
        $apiSecret = $creds['api_secret'];
        $uploadPreset = $creds['upload_preset'];

        $mime = $file->getMimeType();
        $isVideo = str_starts_with($mime, 'video/');
        $resourceType = $isVideo ? 'video' : 'image';

        // 1. If Cloudinary SDK is initialized with API credentials
        if (!empty($cloudName) && !empty($apiKey) && !empty($apiSecret)) {
            try {
                $cloudinary = new Cloudinary([
                    'cloud' => [
                        'cloud_name' => $cloudName,
                        'api_key'    => $apiKey,
                        'api_secret' => $apiSecret,
                    ],
                    'url' => [
                        'secure' => true
                    ]
                ]);

                $uploadOptions = [
                    'folder' => $folder,
                    'resource_type' => 'auto',
                ];

                if (!empty($uploadPreset)) {
                    $uploadOptions['upload_preset'] = $uploadPreset;
                }

                $result = $cloudinary->uploadApi()->upload(
                    $file->getRealPath(),
                    $uploadOptions
                );

                $secureUrl = $result['secure_url'] ?? $result['url'];
                $publicId = $result['public_id'] ?? null;
                $detectedType = ($result['resource_type'] ?? $resourceType) === 'video' ? 'video' : 'image';

                $thumbUrl = $detectedType === 'video'
                    ? preg_replace('/\.[^.]+$/', '.jpg', $secureUrl)
                    : $secureUrl;

                return [
                    'success' => true,
                    'url' => $secureUrl,
                    'thumbnail_url' => $thumbUrl,
                    'public_id' => $publicId,
                    'media_type' => $detectedType,
                    'format' => $result['format'] ?? null,
                    'bytes' => $result['bytes'] ?? $file->getSize(),
                    'duration' => $result['duration'] ?? null,
                    'provider' => 'cloudinary_sdk',
                ];
            } catch (\Exception $e) {
                Log::error('Cloudinary SDK Upload Error: ' . $e->getMessage());
            }
        }

        // 2. Direct API signature fallback
        if (!empty($cloudName) && !empty($apiKey) && !empty($apiSecret)) {
            try {
                $timestamp = time();
                $params = [
                    'timestamp' => $timestamp,
                    'folder' => $folder,
                ];
                ksort($params);
                $sigString = "folder={$folder}&timestamp={$timestamp}" . $apiSecret;
                $params['signature'] = sha1($sigString);
                $params['api_key'] = $apiKey;

                $apiUrl = "https://api.cloudinary.com/v1_1/{$cloudName}/{$resourceType}/upload";
                $response = Http::attach(
                    'file',
                    file_get_contents($file->getRealPath()),
                    $file->getClientOriginalName()
                )->post($apiUrl, $params);

                if ($response->successful()) {
                    $json = $response->json();
                    $secureUrl = $json['secure_url'];
                    $detectedType = ($json['resource_type'] ?? $resourceType) === 'video' ? 'video' : 'image';
                    $thumbUrl = $detectedType === 'video' ? preg_replace('/\.[^.]+$/', '.jpg', $secureUrl) : $secureUrl;

                    return [
                        'success' => true,
                        'url' => $secureUrl,
                        'thumbnail_url' => $thumbUrl,
                        'public_id' => $json['public_id'] ?? null,
                        'media_type' => $detectedType,
                        'format' => $json['format'] ?? null,
                        'bytes' => $json['bytes'] ?? $file->getSize(),
                        'duration' => $json['duration'] ?? null,
                        'provider' => 'cloudinary_signed_api',
                    ];
                }
            } catch (\Exception $e) {
                Log::error('Cloudinary Direct API Error: ' . $e->getMessage());
            }
        }

        // 3. Unsigned upload preset fallback
        if (!empty($cloudName) && !empty($uploadPreset)) {
            try {
                $apiUrl = "https://api.cloudinary.com/v1_1/{$cloudName}/auto/upload";
                $response = Http::attach(
                    'file',
                    file_get_contents($file->getRealPath()),
                    $file->getClientOriginalName()
                )->post($apiUrl, [
                    'upload_preset' => $uploadPreset,
                    'folder' => $folder,
                ]);

                if ($response->successful()) {
                    $json = $response->json();
                    $secureUrl = $json['secure_url'];
                    $detectedType = ($json['resource_type'] ?? $resourceType) === 'video' ? 'video' : 'image';
                    $thumbUrl = $detectedType === 'video' ? preg_replace('/\.[^.]+$/', '.jpg', $secureUrl) : $secureUrl;

                    return [
                        'success' => true,
                        'url' => $secureUrl,
                        'thumbnail_url' => $thumbUrl,
                        'public_id' => $json['public_id'] ?? null,
                        'media_type' => $detectedType,
                        'format' => $json['format'] ?? null,
                        'bytes' => $json['bytes'] ?? $file->getSize(),
                        'duration' => $json['duration'] ?? null,
                        'provider' => 'cloudinary_preset',
                    ];
                }
            } catch (\Exception $e) {
                Log::error('Cloudinary Preset Upload Error: ' . $e->getMessage());
            }
        }

        // 4. Local Storage Fallback
        $storageFolder = $isVideo ? 'products/videos' : 'products/images';
        $path = $file->store($storageFolder, 'public');
        $url = asset('storage/' . $path);

        return [
            'success' => true,
            'url' => $url,
            'thumbnail_url' => $url,
            'public_id' => null,
            'media_type' => $resourceType,
            'format' => $file->getClientOriginalExtension(),
            'bytes' => $file->getSize(),
            'duration' => null,
            'provider' => 'local_fallback',
        ];
    }
}
