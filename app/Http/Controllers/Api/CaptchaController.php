<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CaptchaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function verify(Request $request): JsonResponse
    {
        $proofToken = $this->captchaService->verifyStandalone(
            $request->input('captcha_id'),
            $request->input('captcha_code')
        );

        return response()->json([
            'success' => true,
            'verified' => true,
            'captcha_token' => $proofToken,
            'message' => 'Security code verified.',
        ]);
    }

    public function audio(string $captchaId)
    {
        $wav = $this->captchaService->renderAudioWav($captchaId);

        return response($wav, 200, [
            'Content-Type' => 'audio/wav',
            'Content-Length' => (string) strlen($wav),
            'Cache-Control' => 'private, no-store, no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
