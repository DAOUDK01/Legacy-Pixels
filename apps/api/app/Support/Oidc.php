<?php

namespace App\Support;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * OpenID Connect authorization-code flow with PKCE (specification section 4). The id_token's issuer,
 * audience, signature, expiry and nonce are all validated server-side against the provider's
 * published keys. Google Workspace is the expected provider but any compliant issuer works.
 */
final class Oidc
{
    public static function configured(): bool
    {
        $c = config('portal.oidc');

        return ! empty($c['client_id']) && ! empty($c['client_secret']) && ! empty($c['redirect_uri']);
    }

    /** @return array<string,mixed> provider metadata (cached for an hour) */
    public static function discovery(): array
    {
        $issuer = rtrim((string) config('portal.oidc.issuer'), '/');

        return Cache::remember('oidc:discovery:'.sha1($issuer), 3600, static function () use ($issuer) {
            $response = Http::timeout(10)->get($issuer.'/.well-known/openid-configuration');
            if (! $response->successful()) {
                throw new RuntimeException('OIDC discovery failed.');
            }

            return $response->json();
        });
    }

    /**
     * Start a login (or re-authentication) and return the provider URL plus the state to remember.
     *
     * @return array{url:string,state:string}
     */
    public static function begin(string $next, bool $reauth = false): array
    {
        $c = config('portal.oidc');
        $state = Str::random(40);
        $nonce = Str::random(40);
        $verifier = Str::random(64);
        Cache::put("oidc:state:$state", ['nonce' => $nonce, 'verifier' => $verifier, 'next' => $next, 'reauth' => $reauth], 600);

        $params = [
            'client_id' => $c['client_id'],
            'redirect_uri' => $c['redirect_uri'],
            'response_type' => 'code',
            'scope' => $c['scopes'],
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        if (! empty($c['hosted_domain'])) {
            $params['hd'] = $c['hosted_domain'];
        }
        if ($reauth) {
            $params['prompt'] = 'login';
            $params['max_age'] = 0;
        }

        return ['url' => self::discovery()['authorization_endpoint'].'?'.http_build_query($params), 'state' => $state];
    }

    /**
     * Complete the flow: exchange the code and return the verified id_token claims plus flow context.
     *
     * @return array{claims:array<string,mixed>,next:string,reauth:bool}
     */
    public static function complete(string $state, string $code): array
    {
        $flow = Cache::pull("oidc:state:$state");
        if (! is_array($flow)) {
            throw new RuntimeException('state_expired');
        }
        $c = config('portal.oidc');
        $meta = self::discovery();

        $token = Http::asForm()->timeout(10)->post($meta['token_endpoint'], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $c['redirect_uri'],
            'client_id' => $c['client_id'],
            'client_secret' => $c['client_secret'],
            'code_verifier' => $flow['verifier'],
        ]);
        if (! $token->successful() || empty($token->json('id_token'))) {
            throw new RuntimeException('token_exchange_failed');
        }

        $claims = self::verifyIdToken((string) $token->json('id_token'), $flow['nonce']);

        return ['claims' => $claims, 'next' => (string) $flow['next'], 'reauth' => (bool) $flow['reauth']];
    }

    /** @return array<string,mixed> verified claims */
    public static function verifyIdToken(string $idToken, string $expectedNonce): array
    {
        $c = config('portal.oidc');
        $meta = self::discovery();
        $jwks = Cache::remember('oidc:jwks:'.sha1($meta['jwks_uri']), 3600, static fn () => Http::timeout(10)->get($meta['jwks_uri'])->json());

        JWT::$leeway = 60;
        $claims = (array) JWT::decode($idToken, JWK::parseKeySet($jwks, 'RS256')); // signature + exp/nbf/iat

        $issuer = rtrim((string) $c['issuer'], '/');
        $iss = rtrim((string) ($claims['iss'] ?? ''), '/');
        // Google issues tokens with either form of its issuer.
        $validIssuers = [$issuer, preg_replace('#^https://#', '', $issuer), rtrim((string) ($meta['issuer'] ?? ''), '/')];
        if (! in_array($iss, $validIssuers, true)) {
            throw new RuntimeException('invalid_issuer');
        }
        $aud = $claims['aud'] ?? null;
        if (! (is_array($aud) ? in_array($c['client_id'], $aud, true) : $aud === $c['client_id'])) {
            throw new RuntimeException('invalid_audience');
        }
        if (! hash_equals($expectedNonce, (string) ($claims['nonce'] ?? ''))) {
            throw new RuntimeException('invalid_nonce');
        }
        if (empty($claims['sub'])) {
            throw new RuntimeException('missing_subject');
        }
        if (array_key_exists('email_verified', $claims) && ! filter_var($claims['email_verified'], FILTER_VALIDATE_BOOL)) {
            throw new RuntimeException('email_not_verified');
        }
        if (! empty($c['hosted_domain']) && ($claims['hd'] ?? null) !== $c['hosted_domain']) {
            throw new RuntimeException('wrong_domain');
        }

        return $claims;
    }

    /** True when the provider asserts multi-factor authentication for this login. */
    public static function hasMfa(array $claims): bool
    {
        $amr = (array) ($claims['amr'] ?? []);

        return (bool) array_intersect($amr, ['mfa', 'otp', 'hwk', 'swk', 'sms', 'fpt']) || in_array($claims['acr'] ?? null, ['mfa', 'http://schemas.openid.net/pape/policies/2007/06/multi-factor'], true);
    }

    /** Only same-site relative paths are accepted as post-login destinations. */
    public static function safeNext(?string $next): string
    {
        $next = (string) $next;

        return ($next !== '' && str_starts_with($next, '/') && ! str_starts_with($next, '//') && ! str_contains($next, '\\')) ? $next : '/';
    }
}
