<?php

namespace App\Services;

use Google\Client as GoogleClient;

class GoogleAuthService
{
    public function isConfigured(): bool
    {
        $clientId = trim((string) config('services.google.client_id', ''));
        $clientSecret = trim((string) config('services.google.client_secret', ''));

        return $clientId !== '' && $clientSecret !== '' && !str_contains($clientId, 'placeholder');
    }

    public function getClientId(): string
    {
        return trim((string) config('services.google.client_id', ''));
    }

    /**
     * Verify a Google ID token strictly against client_id (aud), issuer (iss), and email_verified.
     *
     * @return array{sub: string, email: string, email_verified: bool, name: string, picture: ?string}|null
     */
    public function verifyIdToken(string $idToken): ?array
    {
        $clientId = $this->getClientId();
        if ($clientId === '') {
            return null;
        }

        $client = new GoogleClient(['client_id' => $clientId]);
        $payload = $client->verifyIdToken($idToken);

        if (!is_array($payload)) {
            return null;
        }

        $aud = $payload['aud'] ?? '';
        $iss = $payload['iss'] ?? '';
        $sub = $payload['sub'] ?? '';
        $email = $payload['email'] ?? '';
        $emailVerified = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (
            $aud !== $clientId
            || !in_array($iss, ['accounts.google.com', 'https://accounts.google.com'], true)
            || empty($sub)
            || empty($email)
            || !$emailVerified
        ) {
            return null;
        }

        return [
            'sub' => (string) $sub,
            'email' => strtolower(trim((string) $email)),
            'email_verified' => true,
            'name' => (string) ($payload['name'] ?? ($payload['given_name'] ?? 'Collector')),
            'picture' => $payload['picture'] ?? null,
        ];
    }
}
