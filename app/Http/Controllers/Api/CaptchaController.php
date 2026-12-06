<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CaptchaService;
use Illuminate\Http\JsonResponse;

class CaptchaController extends Controller
{
    public function __construct(protected CaptchaService $captchaService) {}

    public function challenge(): JsonResponse
    {
        $challenge = $this->captchaService->generateChallenge();

        return response()->json([
            'success' => true,
            'required' => $this->captchaService->isRequired(),
            'captcha_id' => $challenge['captcha_id'],
            'image_data_url' => $challenge['image_data_url'],
            'expires_in' => $challenge['expires_in'],
        ]);
    }
}
