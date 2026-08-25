<?php

namespace App\Services;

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
            'cloud_name' => $cloudName,
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
            'upload_preset' => $uploadPreset,
        ];
    }

    public function uploadMedia(UploadedFile $file, string $folder = 'protokeylabs/products'): array
    {
        $creds = $this->getCredentials();
        $cloudName = $creds['cloud_name'];
        $mime = $file->getMimeType();
        $isVideo = str_starts_with($mime, 'video/');
        $resourceType = $isVideo ? 'video' : 'image';

        // If credentials are configured, upload to Cloudinary API
        if (!empty($cloudName)) {
            $apiUrl = "https://api.cloudinary.com/v1_1/{$cloudName}/{$resourceType}/upload";
            $timestamp = time();

            $params = [
                'timestamp' => $timestamp,
                'folder' => $folder,
            ];

            if (!empty($creds['upload_preset'])) {
                $params['upload_preset'] = $creds['upload_preset'];
            } elseif (!empty($creds['api_key']) && !empty($creds['api_secret'])) {
                $params['api_key'] = $creds['api_key'];
                // Generate SHA1 signature
                ksort($params);
                $sigString = '';
                foreach ($params as $k => $v) {
                    if ($k !== 'api_key') {
                        $sigString .= "{$k}={$v}&";
                    }
                }
                $sigString = rtrim($sigString, '&') . $creds['api_secret'];
                $params['signature'] = sha1($sigString);
            }

            try {
                $response = Http::attach(
                    'file',
                    file_get_contents($file->getRealPath()),
                    $file->getClientOriginalName()
                )->post($apiUrl, $params);

                if ($response->successful()) {
                    $json = $response->json();
                    $secureUrl = $json['secure_url'];
                    $publicId = $json['public_id'];
                    $thumbUrl = $isVideo
                        ? preg_replace('/\.[^.]+$/', '.jpg', $secureUrl)
                        : $secureUrl;

                    return [
                        'success' => true,
                        'url' => $secureUrl,
                        'thumbnail_url' => $thumbUrl,
                        'public_id' => $publicId,
                        'media_type' => $resourceType,
                        'format' => $json['format'] ?? null,
                        'bytes' => $json['bytes'] ?? $file->getSize(),
                        'duration' => $json['duration'] ?? null,
                        'provider' => 'cloudinary',
                    ];
                }

                Log::warning('Cloudinary API upload error: ' . $response->body());
            } catch (\Exception $e) {
                Log::error('Cloudinary Exception: ' . $e->getMessage());
            }
        }

        // Local Storage Fallback if Cloudinary is not configured yet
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
