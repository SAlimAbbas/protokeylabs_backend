<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CaptchaService
{
    private const CACHE_PREFIX = 'captcha:challenge:';
    private const PROOF_PREFIX = 'captcha:proof:';
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 5;
    private const TTL_SECONDS = 600;
    private const PROOF_TTL_SECONDS = 300;
    private const MAX_ATTEMPTS = 5;

    public function isRequired(): bool
    {
        $configured = config('services.captcha.required');
        if ($configured !== null) {
            return (bool) $configured;
        }

        return !app()->environment('testing') && !app()->runningUnitTests();
    }

    /**
     * Generate a distorted alphanumeric PNG CAPTCHA challenge backed by server cache.
     *
     * @return array{captcha_id: string, image_data_url: string, expires_in: int}
     */
    public function generateChallenge(): array
    {
        $code = '';
        $maxIndex = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $maxIndex)];
        }

        $captchaId = (string) Str::uuid();
        Cache::put(
            self::CACHE_PREFIX . $captchaId,
            [
                'digest' => $this->hashAnswer($code),
                'encrypted_code' => Crypt::encryptString($code),
                'attempts' => 0,
            ],
            now()->addSeconds(self::TTL_SECONDS)
        );

        return [
            'captcha_id' => $captchaId,
            'image_data_url' => $this->renderPngDataUrl($code),
            'expires_in' => self::TTL_SECONDS,
        ];
    }

    /**
     * Validate user answer and mint a single-use pre-verification proof token (used by Verify button).
     */
    public function verifyStandalone(?string $captchaId, ?string $answer, string $field = 'captcha_code'): string
    {
        $id = trim((string) $captchaId);
        $this->consumeRawChallenge($id, $answer, $field);

        $proofToken = bin2hex(random_bytes(24));
        Cache::put(
            self::PROOF_PREFIX . $proofToken,
            $this->hashAnswer($id),
            now()->addSeconds(self::PROOF_TTL_SECONDS)
        );

        return $proofToken;
    }

    /**
     * Generate spoken PCM WAV audio stream matching the challenge characters.
     */
    public function renderAudioWav(string $captchaId): string
    {
        $id = trim($captchaId);
        $stored = $id !== '' ? Cache::get(self::CACHE_PREFIX . $id) : null;
        if (!is_array($stored) || empty($stored['encrypted_code'])) {
            abort(404, 'Security challenge expired.');
        }

        try {
            $code = strtoupper((string) Crypt::decryptString((string) $stored['encrypted_code']));
        } catch (\Throwable) {
            abort(404, 'Security audio unavailable.');
        }

        $pcmChunks = [];
        // 150ms soft acoustic intro
        $pcmChunks[] = $this->generateNoiseGapPcm(2400);

        $audioDir = resource_path('captcha_audio');
        $len = strlen($code);
        for ($i = 0; $i < $len; $i++) {
            $ch = $code[$i];
            $clipPath = $audioDir . DIRECTORY_SEPARATOR . "{$ch}.wav";
            if (is_file($clipPath)) {
                $wav = file_get_contents($clipPath);
                if (is_string($wav) && strlen($wav) > 44) {
                    $pcmChunks[] = $this->extractWavPcmData($wav);
                }
            }
            $pcmChunks[] = $this->generateNoiseGapPcm(random_int(1600, 2400));
        }

        $pcmData = implode('', $pcmChunks);
        return $this->wrapPcmAsWav($pcmData, 8000, 1, 16);
    }

    /**
     * Validate user-submitted CAPTCHA answer or single-use pre-verified proof token.
     */
    public function verifyOrFail(?string $captchaId, ?string $answer, string $field = 'captcha_code', ?string $captchaToken = null): void
    {
        if (!$this->isRequired()) {
            return;
        }

        $id = trim((string) $captchaId);
        $token = trim((string) $captchaToken);
        if ($token !== '' && $id !== '') {
            $expectedProof = Cache::pull(self::PROOF_PREFIX . $token);
            if (is_string($expectedProof) && hash_equals($expectedProof, $this->hashAnswer($id))) {
                return;
            }
        }

        $this->consumeRawChallenge($id, $answer, $field);
    }

    protected function consumeRawChallenge(string $id, ?string $answer, string $field): void
    {
        $cleanAnswer = strtoupper(preg_replace('/\s+/', '', (string) $answer) ?? '');

        if ($id === '' || $cleanAnswer === '') {
            throw ValidationException::withMessages([
                $field => ['Please enter the security code shown in the image.'],
            ]);
        }

        $key = self::CACHE_PREFIX . $id;
        $stored = Cache::get($key);

        if (!is_array($stored) || empty($stored['digest'])) {
            throw ValidationException::withMessages([
                $field => ['Security code expired or invalid. Refresh the image and try again.'],
            ]);
        }

        $expectedDigest = (string) $stored['digest'];
        $submittedDigest = $this->hashAnswer($cleanAnswer);

        if (!hash_equals($expectedDigest, $submittedDigest)) {
            $attempts = ((int) ($stored['attempts'] ?? 0)) + 1;
            if ($attempts >= self::MAX_ATTEMPTS) {
                Cache::forget($key);
                throw ValidationException::withMessages([
                    $field => ['Too many incorrect attempts. Refresh the security code and try again.'],
                ]);
            }

            $stored['attempts'] = $attempts;
            Cache::put($key, $stored, now()->addSeconds(self::TTL_SECONDS));

            throw ValidationException::withMessages([
                $field => ['Security code did not match. Please try again.'],
            ]);
        }

        // Single-use consumption
        Cache::forget($key);
    }

    protected function extractWavPcmData(string $wav): string
    {
        $offset = 12;
        $totalLen = strlen($wav);
        while ($offset + 8 <= $totalLen) {
            $chunkId = substr($wav, $offset, 4);
            $chunkSize = unpack('V', substr($wav, $offset + 4, 4))[1] ?? 0;
            if ($chunkId === 'data') {
                return substr($wav, $offset + 8, $chunkSize);
            }
            $offset += 8 + $chunkSize + ($chunkSize % 2);
        }

        return substr($wav, 44);
    }

    protected function generateNoiseGapPcm(int $bytes): string
    {
        // Subtle 16-bit low-amplitude floor noise
        $samples = intdiv($bytes, 2);
        $out = '';
        for ($i = 0; $i < $samples; $i++) {
            $val = random_int(-32, 32);
            $out .= pack('v', $val & 0xFFFF);
        }
        return $out;
    }

    protected function wrapPcmAsWav(string $pcm, int $sampleRate, int $channels, int $bitsPerSample): string
    {
        $dataLen = strlen($pcm);
        $byteRate = $sampleRate * $channels * intdiv($bitsPerSample, 8);
        $blockAlign = $channels * intdiv($bitsPerSample, 8);
        $header = 'RIFF'
            . pack('V', 36 + $dataLen)
            . 'WAVEfmt '
            . pack('VvvVVvv', 16, 1, $channels, $sampleRate, $byteRate, $blockAlign, $bitsPerSample)
            . 'data'
            . pack('V', $dataLen);

        return $header . $pcm;
    }

    protected function hashAnswer(string $code): string
    {
        $secret = (string) config('app.key', 'protokeylabs-captcha-fallback');
        return hash_hmac('sha256', strtoupper($code), $secret);
    }

    /**
     * Render a high-contrast distorted alphanumeric PNG with cross-lines, grid noise, and wave shear.
     */
    protected function renderPngDataUrl(string $code): string
    {
        $width = 210;
        $height = 68;

        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 24, 24, 24);
        imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $bg);

        // Background cross-hatch grid (spiderweb / cut look matching reference styles)
        $gridColor = imagecolorallocate($img, 46, 46, 52);
        for ($x = random_int(4, 14); $x < $width; $x += random_int(14, 20)) {
            imageline($img, $x, 0, $x + random_int(-8, 8), $height - 1, $gridColor);
        }
        for ($y = random_int(6, 14); $y < $height; $y += random_int(12, 18)) {
            imageline($img, 0, $y, $width - 1, $y + random_int(-6, 6), $gridColor);
        }

        // Light interference speckles
        for ($i = 0; $i < 160; $i++) {
            $dotColor = imagecolorallocate($img, random_int(55, 110), random_int(55, 100), random_int(55, 100));
            imagesetpixel($img, random_int(0, $width - 1), random_int(0, $height - 1), $dotColor);
        }

        // Render each glyph scaled and slightly rotated/offset onto character sprites
        $charColors = [
            imagecolorallocate($img, 244, 242, 238),
            imagecolorallocate($img, 232, 160, 58),
            imagecolorallocate($img, 224, 218, 205),
            imagecolorallocate($img, 240, 178, 84),
        ];

        $len = strlen($code);
        $slotWidth = (int) floor(($width - 24) / max(1, $len));

        for ($i = 0; $i < $len; $i++) {
            $char = $code[$i];
            $glyphW = 14;
            $glyphH = 18;
            $src = imagecreatetruecolor($glyphW, $glyphH);
            $transBg = imagecolorallocate($src, 0, 0, 0);
            imagefill($src, 0, 0, $transBg);
            imagecolortransparent($src, $transBg);

            $fg = $charColors[$i % count($charColors)];
            imagestring($src, 5, 2, 1, $char, $fg);

            // Upscale crisp bitmap char and apply random angle (-18..18 deg)
            $scaledW = 34;
            $scaledH = 44;
            $scaled = imagecreatetruecolor($scaledW, $scaledH);
            $sBg = imagecolorallocate($scaled, 0, 0, 0);
            imagefill($scaled, 0, 0, $sBg);
            imagecolortransparent($scaled, $sBg);
            imagecopyresampled($scaled, $src, 0, 0, 0, 0, $scaledW, $scaledH, $glyphW, $glyphH);

            $angle = random_int(-18, 18);
            $rotated = imagerotate($scaled, $angle, $sBg);
            imagecolortransparent($rotated, $sBg);

            $destX = 12 + ($i * $slotWidth) + random_int(-3, 4);
            $destY = random_int(6, 16);
            imagecopy($img, $rotated, $destX, $destY, 0, 0, imagesx($rotated), imagesy($rotated));

            imagedestroy($src);
            imagedestroy($scaled);
            imagedestroy($rotated);
        }

        // Sinusoidal horizontal wave distortion for OCR resistance while staying crisp for humans
        $warped = imagecreatetruecolor($width, $height);
        imagefilledrectangle($warped, 0, 0, $width - 1, $height - 1, $bg);
        $phase = random_int(0, 314) / 100.0;
        $ampX = 2.4;
        $freq = 0.11;
        for ($y = 0; $y < $height; $y++) {
            $shiftX = (int) round(sin($y * $freq + $phase) * $ampX);
            imagecopy($warped, $img, max(0, $shiftX), $y, max(0, -$shiftX), $y, $width - abs($shiftX), 1);
        }

        // Foreground cut/strike arcs matching reference style
        for ($l = 0; $l < 4; $l++) {
            $cutColor = $l % 2 === 0
                ? imagecolorallocate($warped, 232, 160, 58)
                : imagecolorallocate($warped, 160, 159, 168);
            imageline(
                $warped,
                random_int(0, 30),
                random_int(8, $height - 8),
                random_int($width - 35, $width - 1),
                random_int(8, $height - 8),
                $cutColor
            );
        }

        ob_start();
        imagepng($warped);
        $pngBytes = (string) ob_get_clean();

        imagedestroy($img);
        imagedestroy($warped);

        return 'data:image/png;base64,' . base64_encode($pngBytes);
    }
}
