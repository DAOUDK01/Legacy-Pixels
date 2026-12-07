<?php

namespace App\Domain\Media\Storage;

use App\Domain\Media\Exceptions\StorageUnavailable;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * Access tokens for the backend storage identity (specification section 17): a service account
 * authenticates with a signed JWT bearer grant; no user is impersonated and domain-wide delegation
 * is not used. The key comes from configuration (a secret-manager value or a key file path) and the
 * resulting token is cached encrypted. Neither is ever logged or returned to a client.
 */
final class GoogleServiceAccount
{
    private const TOKEN_URI = 'https://oauth2.googleapis.com/token';

    private const GRANT = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    public function token(bool $refresh = false): string
    {
        $credentials = $this->credentials();
        $scope = (string) config('portal.storage.drive.scope', 'https://www.googleapis.com/auth/drive.file');
        $cacheKey = 'media:drive:token:'.sha1($credentials['client_email'].'|'.$scope);

        if (! $refresh && is_string($cached = Cache::get($cacheKey))) {
            try {
                return Crypt::decryptString($cached);
            } catch (\Throwable) {
                // fall through and request a new token
            }
        }

        $now = time();
        try {
            $assertion = JWT::encode([
                'iss' => $credentials['client_email'],
                'scope' => $scope,
                'aud' => self::TOKEN_URI,
                'iat' => $now,
                'exp' => $now + 3600,
            ], $credentials['private_key'], 'RS256', $credentials['private_key_id'] ?? null);
        } catch (\Throwable) {
            throw new StorageUnavailable('Storage credentials are invalid.');
        }

        try {
            $response = Http::asForm()->acceptJson()->timeout(20)->connectTimeout(10)
                ->post(self::TOKEN_URI, ['grant_type' => self::GRANT, 'assertion' => $assertion]);
        } catch (ConnectionException) {
            throw new StorageUnavailable('The storage identity provider is unreachable.');
        }
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new StorageUnavailable('Storage credentials were not accepted.');
        }

        Cache::put($cacheKey, Crypt::encryptString($token), max(60, (int) $response->json('expires_in', 3600) - 120));

        return $token;
    }

    public function email(): string
    {
        return $this->credentials()['client_email'];
    }

    /** @return array{client_email:string, private_key:string, private_key_id?:string} */
    private function credentials(): array
    {
        $raw = config('portal.storage.drive.credentials');
        if (! is_string($raw) || trim($raw) === '') {
            throw new StorageUnavailable('Drive storage is not configured.');
        }
        $json = str_starts_with(ltrim($raw), '{') ? $raw : (is_file($raw) ? (string) file_get_contents($raw) : '');
        $data = json_decode($json, true);
        if (! is_array($data) || empty($data['client_email']) || empty($data['private_key'])) {
            throw new StorageUnavailable('Drive storage credentials are invalid.');
        }

        return $data;
    }
}
