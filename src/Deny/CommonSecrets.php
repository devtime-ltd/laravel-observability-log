<?php

namespace DevtimeLtd\LaravelObservabilityLog\Deny;

class CommonSecrets implements DenyList
{
    private const NAMES = [
        'password', 'passwd', 'pwd', 'passphrase', 'password_confirmation', 'current_password', 'new_password', 'old_password',
        'db_password', 'secret', 'secrets', 'client_secret', 'app_secret', 'api_secret', 'webhook_secret', 'signing_secret',
        'shared_secret', 'consumer_secret', 'token_secret', 'two_factor_secret', 'two_factor_recovery_codes', 'recovery_codes',
        'token', '_token', 'access_token', 'refresh_token', 'id_token', 'auth_token', 'api_token', 'bearer_token', 'csrf_token',
        'xsrf_token', 'remember_token', 'reset_token', 'session_token', 'security_token', 'verification_token', 'oauth_token',
        'personal_access_token', 'api_key', 'app_key', 'access_key', 'secret_key', 'secret_access_key', 'encryption_key',
        'signing_key', 'private_key', 'authorization', 'proxy_authorization', 'cookie', 'cookies', 'set_cookie', 'credentials',
        'jwt', 'otp', 'cvv', 'cvc', 'x_api_key', 'x_auth_token', 'x_access_token', 'x_csrf_token', 'x_xsrf_token', 'x_session_token',
    ];

    // Not in the middle of a word, though a percent-encoded byte may come first.
    private const START = '(?:(?<![A-Za-z0-9])|(?<=%[0-9A-Fa-f][0-9A-Fa-f]))';

    /** Each name as written and with its words run together, as in accessToken. */
    public function fields(): array
    {
        return array_values(array_unique([...self::NAMES, ...str_replace('_', '', self::NAMES)]));
    }

    public function values(): array
    {
        return [
            '/'.self::START.'bearer(?:\s|%20|\+){1,8}[A-Za-z0-9._~+\/|=-]{16}/i',
            '/-----BEGIN [A-Z0-9 ]{0,40}PRIVATE KEY(?: BLOCK)?-----/',
            '/'.self::START.'eyJ[A-Za-z0-9_-]{6,2048}+\.eyJ[A-Za-z0-9_-]{6}/',
            '/'.self::START.'(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{10}/',
            '/'.self::START.'whsec_[A-Za-z0-9+\/]{16}/',
            '/'.self::START.'sk-(?:ant|proj)-[A-Za-z0-9_-]{16}/',
            '/'.self::START.'gh[oprsu]_[A-Za-z0-9]{20}/',
            '/'.self::START.'github_pat_[A-Za-z0-9_]{20}/',
            '/'.self::START.'glpat-[A-Za-z0-9_-]{16}/',
            '/'.self::START.'npm_[A-Za-z0-9]{36}/',
            '/'.self::START.'xox[abeoprs]-[A-Za-z0-9-]{10}/',
            '/'.self::START.'AIza[A-Za-z0-9_-]{35}/',
            '/'.self::START.'(?:AKIA|ASIA)[A-Z0-9]{16}(?![A-Z0-9])/',
        ];
    }

    public function queryParameters(): array
    {
        return [
            'token', '_token', 'access_token', 'refresh_token', 'id_token', 'auth_token', 'api_token', 'oauth_token',
            'oauth_verifier', 'reset_token', 'session_token', 'code', 'code_verifier', 'otp', 'jwt', 'assertion', 'key', 'api_key',
            'apikey', 'api-key', 'access_key', 'secret_key', 'private_key', 'secret', 'client_secret', 'api_secret', 'password',
            'passwd', 'pwd', 'password_confirmation', 'auth', 'authorization', 'signature', 'sig', 'x-amz-signature',
            'x-amz-security-token', 'x-amz-credential', 'x-goog-signature', 'x-goog-credential',
        ];
    }

    public function lines(): array
    {
        return [];
    }
}
