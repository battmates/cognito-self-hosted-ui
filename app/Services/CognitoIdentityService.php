<?php

namespace App\Services;

use App\Exceptions\CognitoException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class CognitoIdentityService
{
    public const EMAIL_AS_USERNAME_MESSAGE = 'Choose a username and enter your email address in the Email field.';

    public function __construct(
        private readonly HttpFactory $http,
    ) {}

    public function login(string $username, string $password, array $context = []): array
    {
        app(LoginProgress::class)->report('cognito', 'Checking your single sign-on account.', 12);
        if (config('migration.enabled')) {
            $username = app(LegacyMigrationService::class)->resolve($username, $password, $context);
        } else {
            $username = app(CognitoDirectory::class)->resolveUsername($username) ?? $username;
        }

        return $this->loginWithCognito($username, $password, $context);
    }

    public function loginWithCognito(string $username, string $password, array $context = []): array
    {
        app(LoginProgress::class)->report('authenticate', 'Verifying your sign-in and preparing secure access.', 92);
        $payload = $this->call('InitiateAuth', [
            'AuthFlow' => config('services.cognito.auth_flow', 'USER_PASSWORD_AUTH'),
            'ClientId' => config('services.cognito.client_id'),
            'AuthParameters' => array_filter([
                'USERNAME' => $username,
                'PASSWORD' => $password,
                'SECRET_HASH' => $this->secretHash($username),
            ]),
        ]);

        return $this->authenticationResult($payload, $context, $username);
    }

    public function respondToChallenge(array $challenge, array $input, array $context): array
    {
        $name = $challenge['name'];
        if ($name === 'SELECT_MFA_TYPE' && ! in_array($input['code'] ?? null, $challenge['choices'] ?? [], true)) {
            throw new RuntimeException('Choose an available verification method.');
        }
        $field = match ($name) {
            'SELECT_MFA_TYPE' => 'ANSWER',
            'SMS_MFA' => 'SMS_MFA_CODE',
            'SOFTWARE_TOKEN_MFA' => 'SOFTWARE_TOKEN_MFA_CODE',
            'EMAIL_OTP' => 'EMAIL_OTP_CODE',
            'NEW_PASSWORD_REQUIRED' => 'NEW_PASSWORD',
            default => throw new RuntimeException('This account needs an authentication step that is not yet supported. Please contact support.'),
        };
        $responses = array_filter(['USERNAME' => $challenge['username'], 'SECRET_HASH' => $this->secretHash($challenge['username'])]);
        $responses[$field] = $name === 'NEW_PASSWORD_REQUIRED' ? $input['password'] : $input['code'];
        if ($name === 'NEW_PASSWORD_REQUIRED') {
            foreach ($challenge['required_attributes'] ?? [] as $attribute) {
                if (! in_array($attribute, ['given_name', 'family_name', 'email'], true) || empty($input[$attribute])) {
                    throw new RuntimeException('Please complete all required account details.');
                }
                $responses['userAttributes.'.$attribute] = $input[$attribute];
            }
        }

        return $this->authenticationResult($this->call('RespondToAuthChallenge', [
            'ClientId' => config('services.cognito.client_id'), 'ChallengeName' => $name,
            'Session' => $challenge['session'], 'ChallengeResponses' => $responses,
        ]), $context, $challenge['username']);
    }

    private function authenticationResult(array $payload, array $context, string $username): array
    {
        if (! empty($payload['ChallengeName'])) {
            if (! in_array($payload['ChallengeName'], ['SMS_MFA', 'SOFTWARE_TOKEN_MFA', 'EMAIL_OTP', 'SELECT_MFA_TYPE', 'NEW_PASSWORD_REQUIRED'], true)) {
                throw new RuntimeException('This account needs an authentication step that is not yet supported. Please contact support.');
            }
            $choices = [];
            if ($payload['ChallengeName'] === 'SELECT_MFA_TYPE') {
                $offered = json_decode($payload['ChallengeParameters']['MFAS_CAN_CHOOSE'] ?? '[]', true);
                $choices = array_values(array_intersect(['SOFTWARE_TOKEN_MFA'], is_array($offered) ? $offered : []));
                if (! $choices) {
                    throw new RuntimeException('No supported verification method is available. Please contact support.');
                }
            }
            $required = json_decode($payload['ChallengeParameters']['requiredAttributes'] ?? '[]', true) ?: [];

            return ['challenge' => [
                'name' => $payload['ChallengeName'], 'session' => $payload['Session'],
                'username' => $payload['ChallengeParameters']['USER_ID_FOR_SRP'] ?? $payload['ChallengeParameters']['USERNAME'] ?? $username,
                'choices' => $choices,
                'required_attributes' => array_map(fn ($value) => str_replace('userAttributes.', '', $value), $required),
                'expires_at' => time() + 180,
            ]];
        }
        $result = $payload['AuthenticationResult'] ?? [];

        return $this->sessionResult([
            'id_token' => $result['IdToken'] ?? '', 'access_token' => $result['AccessToken'] ?? '',
            'refresh_token' => $result['RefreshToken'] ?? null, 'expires_in' => $result['ExpiresIn'] ?? 0,
            'token_type' => $result['TokenType'] ?? 'Bearer',
        ], $context, $this->validateIdToken($result['IdToken'] ?? ''));
    }

    private function sessionResult(array $tokens, array $context, array $claims): array
    {
        if (empty($tokens['access_token']) || empty($claims['exp']) || empty($claims['sub'])) {
            throw new RuntimeException('Cognito did not return a usable sign-in response.');
        }
        $tokens['expires_at'] = min((int) $claims['exp'], time() + (int) $tokens['expires_in']);
        $tokens['client_id'] = $claims['aud'];
        $tokens['refresh_username'] = $claims['cognito:username'] ?? $claims['sub'];

        return ['tokens' => $tokens, 'user' => $this->buildSessionUser($claims, $context)];
    }

    public function refresh(array $tokens): array
    {
        if (empty($tokens['refresh_token']) || empty($tokens['refresh_username'])) {
            throw new RuntimeException('Please sign in again.');
        }
        $payload = $this->call('InitiateAuth', [
            'AuthFlow' => 'REFRESH_TOKEN_AUTH', 'ClientId' => config('services.cognito.client_id'),
            'AuthParameters' => array_filter([
                'REFRESH_TOKEN' => $tokens['refresh_token'],
                'SECRET_HASH' => $this->secretHash($tokens['refresh_username']),
            ]),
        ]);
        $result = $this->authenticationResult($payload, [], $tokens['refresh_username']);
        if (! empty($tokens['social'])) {
            $result['tokens']['social'] = true;
            $result['tokens']['provider'] = $tokens['provider'] ?? null;
        }
        $result['tokens']['refresh_token'] = $result['tokens']['refresh_token'] ?? $tokens['refresh_token'];

        return $result;
    }

    public function socialProviders(): array
    {
        $providers = config('services.cognito.social_providers', []);

        return array_values(array_filter($providers, function ($provider): bool {
            return is_array($provider)
                && ($provider['enabled'] ?? false)
                && is_string($provider['slug'] ?? null)
                && is_string($provider['label'] ?? null)
                && is_string($provider['identity_provider'] ?? null);
        }));
    }

    public function buildSocialLoginUrl(string $providerSlug, array $context = []): array
    {
        $provider = collect($this->socialProviders())
            ->first(fn (array $candidate) => $candidate['slug'] === $providerSlug);

        if (! is_array($provider)) {
            throw new RuntimeException('That social sign-in provider is not available.');
        }

        $domain = $this->domain();
        $clientId = (string) config('services.cognito.client_id');
        $redirectUri = (string) config('services.cognito.redirect_uri');

        if ($domain === '' || $clientId === '' || $redirectUri === '') {
            throw new RuntimeException('Cognito social sign-in is not configured correctly.');
        }

        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));

        $url = $domain.'/oauth2/authorize?'.http_build_query([
            'identity_provider' => $provider['identity_provider'],
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'client_id' => $clientId,
            'scope' => implode(' ', config('services.cognito.scopes', ['openid', 'email', 'profile'])),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);

        return [
            'provider' => $provider['label'],
            'nonce' => $nonce,
            'verifier' => $verifier,
            'state' => $state,
            'url' => $url,
        ];
    }

    public function exchangeAuthorizationCode(string $code, array $context = [], array $social = []): array
    {
        $domain = $this->domain();
        $clientId = (string) config('services.cognito.client_id');
        $redirectUri = (string) config('services.cognito.redirect_uri');

        if ($domain === '' || $clientId === '' || $redirectUri === '') {
            throw new RuntimeException('Cognito social sign-in is not configured correctly.');
        }

        $payload = [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code' => $code,
            'code_verifier' => $social['verifier'] ?? '',
        ];

        $clientSecret = config('services.cognito.client_secret');
        if (is_string($clientSecret) && $clientSecret !== '') {
            $payload['client_secret'] = $clientSecret;
        }

        $response = $this->http
            ->timeout(15)->connectTimeout(5)
            ->asForm()
            ->acceptJson()
            ->post($domain.'/oauth2/token', $payload);

        if ($response->failed()) {
            $message = $response->json('error_description')
                ?: $response->json('error')
                ?: 'Cognito token exchange failed.';

            throw new RuntimeException(is_string($message) ? $message : 'Cognito token exchange failed.');
        }

        $result = $response->json();
        if (! is_array($result) || empty($result['id_token'])) {
            throw new RuntimeException('Cognito did not return a usable social sign-in response.');
        }

        $tokens = [
            'id_token' => $result['id_token'],
            'access_token' => $result['access_token'] ?? null,
            'refresh_token' => $result['refresh_token'] ?? null,
            'expires_in' => $result['expires_in'] ?? null,
            'token_type' => $result['token_type'] ?? null,
        ];

        $claims = $this->validateIdToken($tokens['id_token']);
        if (empty($social['nonce']) || ! hash_equals($social['nonce'], (string) ($claims['nonce'] ?? ''))) {
            throw new RuntimeException('The social sign-in response could not be verified.');
        }

        $result = $this->sessionResult($tokens, $context, $claims);
        $result['tokens']['social'] = true;
        $result['tokens']['provider'] = $social['provider'] ?? null;

        return $result;
    }

    public function register(array $input): array
    {
        $attributes = array_values(array_filter([
            ['Name' => 'email', 'Value' => $input['email']],
            ! empty($input['first_name']) ? ['Name' => 'given_name', 'Value' => $input['first_name']] : null,
            ! empty($input['last_name']) ? ['Name' => 'family_name', 'Value' => $input['last_name']] : null,
        ]));

        $payload = $this->call('SignUp', [
            'ClientId' => config('services.cognito.client_id'),
            'Username' => $input['username'],
            'Password' => $input['password'],
            'SecretHash' => $this->secretHash($input['username']),
            'UserAttributes' => $attributes,
        ]);

        return [
            'username' => $input['username'],
            'email' => $input['email'],
            'confirmed' => (bool) ($payload['UserConfirmed'] ?? false),
        ];
    }

    public function confirmRegistration(string $username, string $code): void
    {
        $username = app(CognitoDirectory::class)->resolveUsername($username) ?? $username;
        $this->call('ConfirmSignUp', [
            'ClientId' => config('services.cognito.client_id'),
            'Username' => $username,
            'ConfirmationCode' => $code,
            'SecretHash' => $this->secretHash($username),
        ]);
    }

    public function resendConfirmation(string $username): void
    {
        $username = app(CognitoDirectory::class)->resolveUsername($username) ?? $username;
        $this->call('ResendConfirmationCode', [
            'ClientId' => config('services.cognito.client_id'),
            'Username' => $username,
            'SecretHash' => $this->secretHash($username),
        ]);
    }

    public function startForgotPassword(string $identifier): string
    {
        $directory = app(CognitoDirectory::class);
        $username = $directory->resolvePasswordResetUsername($identifier);
        if ($username === null && config('migration.password_recovery_enabled')) {
            $recovered = app(LegacyMigrationService::class)->recoverForPasswordReset($identifier);
            $username = $recovered === null ? null : $directory->resolvePasswordResetUsername($recovered);
        }
        if ($username === null) {
            throw new RuntimeException('No account was found for that email or username.');
        }
        $this->forgotPassword($username);

        return $username;
    }

    public function confirmForgotPassword(string $email, string $code, string $password): void
    {
        $username = app(CognitoDirectory::class)->resolvePasswordResetUsername($email);
        if ($username === null) {
            throw new RuntimeException('No account was found for that email or username.');
        }
        $this->call('ConfirmForgotPassword', [
            'ClientId' => config('services.cognito.client_id'),
            'Username' => $username,
            'ConfirmationCode' => $code,
            'Password' => $password,
            'SecretHash' => $this->secretHash($username),
        ]);
    }

    public function logout(?string $accessToken): void
    {
        if (! is_string($accessToken) || $accessToken === '') {
            return;
        }

        try {
            $this->call('GlobalSignOut', [
                'AccessToken' => $accessToken,
            ]);
        } catch (\Throwable) {
            // Local logout should still succeed if Cognito global sign-out fails.
        }
    }

    public function updateOwnProfile(string $accessToken, array $input): void
    {
        $this->call('UpdateUserAttributes', [
            'AccessToken' => $accessToken,
            'UserAttributes' => [
                ['Name' => 'given_name', 'Value' => $input['given_name']],
                ['Name' => 'family_name', 'Value' => $input['family_name']],
            ],
        ]);
    }

    public function changeOwnPassword(string $accessToken, string $currentPassword, string $password): void
    {
        $this->call('ChangePassword', [
            'AccessToken' => $accessToken,
            'PreviousPassword' => $currentPassword,
            'ProposedPassword' => $password,
        ]);
    }

    public function buildSessionUser(array $claims, array $context = []): array
    {
        $claimMap = config('sso.claim_map', []);
        $roles = [];

        foreach ($claimMap['roles'] ?? [] as $roleClaim) {
            $value = Arr::get($claims, $roleClaim);

            if (is_array($value)) {
                $roles = [...$roles, ...$value];
            } elseif (is_string($value) && $value !== '') {
                $roles[] = $value;
            }
        }

        $firstName = Arr::get($claims, $claimMap['first_name'] ?? 'given_name');
        $lastName = Arr::get($claims, $claimMap['last_name'] ?? 'family_name');

        return [
            'username' => $claims['cognito:username'] ?? null,
            'subject' => Arr::get($claims, $claimMap['subject'] ?? 'sub'),
            'email' => Arr::get($claims, $claimMap['email'] ?? 'email'),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'name' => trim(implode(' ', array_filter([$firstName, $lastName]))) ?: Arr::get($claims, 'name'),
            'user_role' => Arr::get($claims, 'custom:user_role'),
            'roles' => array_values(array_unique($roles)),
            'is_admin' => collect(config('sso.admin_role_attributes'))->contains(fn ($name) => in_array(strtolower(trim((string) ($claims[$name] ?? ''))), config('sso.management_roles'), true)),
            'consumer' => $context['consumer'] ?? null,
            'origin' => $context['origin'] ?? null,
            'redirect_to' => $context['redirect_to'] ?? null,
            'signed_in_at' => now()->toIso8601String(),
        ];
    }

    public function authenticatorStatus(string $token): array
    {
        $user = $this->call('GetUser', ['AccessToken' => $token]);
        if (empty($user['Username']) || CognitoDirectory::federatedProvider($user) !== null) {
            throw new RuntimeException('Sign in with your RSL password to manage an authenticator.');
        }

        return [
            'username' => $user['Username'],
            'enabled' => in_array('SOFTWARE_TOKEN_MFA', $user['UserMFASettingList'] ?? [], true),
            'email' => in_array('EMAIL_OTP', $user['UserMFASettingList'] ?? [], true),
        ];
    }

    public function associateAuthenticator(string $token): string
    {
        $key = $this->call('AssociateSoftwareToken', ['AccessToken' => $token])['SecretCode'] ?? '';
        if (! preg_match('/^[A-Z2-7]{16,}$/Di', $key)) {
            throw new RuntimeException('Unable to create a setup key. Please try again.');
        }

        return strtoupper($key);
    }

    public function verifyAuthenticator(string $token, string $code): void
    {
        $result = $this->call('VerifySoftwareToken', ['AccessToken' => $token, 'UserCode' => $code]);
        if (($result['Status'] ?? null) !== 'SUCCESS') {
            throw new RuntimeException('Enter the latest six-digit code from your new authenticator app.');
        }
    }

    public function setAuthenticator(string $token, bool $enabled, bool $replaceEmail = false): void
    {
        $settings = [
            'AccessToken' => $token,
            'SoftwareTokenMfaSettings' => ['Enabled' => $enabled, 'PreferredMfa' => $enabled],
        ];
        if ($enabled && $replaceEmail) {
            $settings['EmailMfaSettings'] = ['Enabled' => false, 'PreferredMfa' => false];
        }
        $this->call('SetUserMFAPreference', $settings);
    }

    private function call(string $target, array $payload): array
    {
        $operation = ($payload['AuthFlow'] ?? null) === 'REFRESH_TOKEN_AUTH' ? 'RefreshToken' : $target;
        $action = match ($operation) {
            'SignUp' => 'create your account',
            'ConfirmSignUp' => 'confirm your account',
            'ResendConfirmationCode' => 'resend your confirmation code',
            'ForgotPassword' => 'send a password reset code',
            'ConfirmForgotPassword' => 'reset your password',
            'RefreshToken' => 'refresh your sign-in',
            'ChangePassword' => 'change your password',
            'UpdateUserAttributes' => 'update your account details',
            'GetUser', 'SetUserMFAPreference', 'VerifySoftwareToken', 'AssociateSoftwareToken' => 'manage your authenticator app',
            'GlobalSignOut' => 'sign you out',
            default => 'sign you in',
        };

        try {
            $response = $this->http
                ->timeout(15)->connectTimeout(5)
                ->acceptJson()
                ->withHeaders([
                    'Content-Type' => 'application/x-amz-json-1.1',
                    'X-Amz-Target' => sprintf('AWSCognitoIdentityProviderService.%s', $target),
                ])
                ->post(sprintf('https://cognito-idp.%s.amazonaws.com/', config('services.cognito.region')), $payload);
        } catch (ConnectionException) {
            Log::warning('portal.cognito.connection_failed', ['operation' => $target]);

            throw new CognitoException('ConnectionException', 'We couldn’t reach the account service to '.$action.'. Please try again shortly.');
        }

        if ($response->failed()) {
            $errorType = (string) ($response->header('x-amzn-errortype') ?: $response->json('__type') ?: '');
            $detail = strtolower((string) $response->json('message'));
            if ($target === 'SignUp' && str_contains($errorType, 'InvalidParameterException') && preg_match('/\buser\s?name\b/', $detail)) {
                $message = match (true) {
                    str_contains($detail, 'email format') => self::EMAIL_AS_USERNAME_MESSAGE,
                    str_contains($detail, 'phone number format') => 'Choose a username that isn’t a phone number.',
                    default => 'This username can’t be used. Please choose another username.',
                };

                throw new CognitoException($errorType, $message, 'username');
            }
            if ($response->serverError()) {
                Log::warning('portal.cognito.request_failed', ['operation' => $target, 'status' => $response->status()]);
            }

            throw new CognitoException($errorType, $this->mapErrorMessage($errorType, $operation, $detail, $action));
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function forgotPassword(string $username): void
    {
        $this->call('ForgotPassword', [
            'ClientId' => config('services.cognito.client_id'),
            'Username' => $username,
            'SecretHash' => $this->secretHash($username),
        ]);
    }

    private function mapErrorMessage(string $errorType, string $target, string $detail, string $action): string
    {
        return match (true) {
            str_contains($errorType, 'NotAuthorizedException') && str_contains($detail, 'password attempts exceeded') => 'Too many password attempts. Wait 15 minutes before trying again.',
            str_contains($errorType, 'NotAuthorizedException') && str_contains($detail, 'user is disabled') => 'This account is disabled. Please contact support.',
            str_contains($errorType, 'PasswordResetRequiredException') => 'You need to reset your password before signing in. Select Forgot password to request a code.',
            str_contains($errorType, 'NotAuthorizedException') && str_contains($detail, 'secret hash') => 'The account service couldn’t verify this portal’s connection. Please contact support.',
            str_contains($errorType, 'NotAuthorizedException') && $target === 'RespondToAuthChallenge' => 'Your sign-in verification has expired or could not be accepted. Start signing in again.',
            str_contains($errorType, 'NotAuthorizedException') && in_array($target, ['InitiateAuth', 'ChangePassword'], true) => 'Incorrect email, username, or password.',
            str_contains($errorType, 'UsernameExistsException') => 'This username is already taken. Please choose another username.',
            str_contains($errorType, 'AliasExistsException') => 'This email address is already in use. Please sign in to your existing account or reset your password.',
            str_contains($errorType, 'UserNotConfirmedException') => 'This account is not confirmed yet.',
            $target === 'VerifySoftwareToken' && (str_contains($errorType, 'CodeMismatchException') || str_contains($errorType, 'EnableSoftwareTokenMFAException')) => 'Check the time on your device and enter the latest code from your new authenticator app.',
            str_contains($errorType, 'CodeMismatchException') => 'The confirmation code is invalid.',
            str_contains($errorType, 'ExpiredCodeException') => 'The confirmation code has expired.',
            str_contains($errorType, 'InvalidPasswordException') => in_array($target, ['SignUp', 'ConfirmForgotPassword'], true)
                ? 'Please choose a stronger password that meets all the requirements shown above.'
                : 'Please choose a stronger password that meets the single sign-on password requirements.',
            str_contains($errorType, 'PasswordHistoryPolicyViolationException') => 'You’ve used that password before. Choose a different password.',
            str_contains($errorType, 'TooManyRequestsException'), str_contains($errorType, 'TooManyFailedAttemptsException'), str_contains($errorType, 'LimitExceededException') => 'Too many attempts. Wait a few minutes before trying again.',
            str_contains($errorType, 'UserNotFoundException') => 'No account was found for that email or username.',
            str_contains($errorType, 'InvalidParameterException') && $target === 'ForgotPassword' && str_contains($detail, 'verified') => 'This account doesn’t have a verified email address or phone number available for password recovery. Please contact support.',
            str_contains($errorType, 'CodeDeliveryFailureException') => 'We couldn’t send your verification code. Please try again shortly or contact support.',
            str_contains($errorType, 'InternalErrorException') => 'The account service returned an error while trying to '.$action.'. Please try again shortly.',
            default => 'The account service couldn’t '.$action.'. If this keeps happening, please contact support.',
        };
    }

    private function validateIdToken(string $idToken): array
    {
        $segments = explode('.', $idToken);
        if (count($segments) !== 3) {
            throw new RuntimeException('Invalid Cognito ID token.');
        }

        $headers = json_decode(JWT::urlsafeB64Decode($segments[0]), true);
        $kid = $headers['kid'] ?? null;

        if (! is_string($kid) || $kid === '') {
            throw new RuntimeException('Missing Cognito signing key.');
        }

        $keys = JWK::parseKeySet($this->getJwks());
        if (! isset($keys[$kid])) {
            Cache::forget($this->jwksCacheKey());
            $keys = JWK::parseKeySet($this->getJwks());
        }
        $key = $keys[$kid] ?? null;

        if (! $key instanceof Key) {
            throw new RuntimeException('Unable to match Cognito signing key.');
        }

        try {
            $claims = (array) JWT::decode($idToken, $key);
        } catch (\Throwable) {
            throw new RuntimeException('The sign-in token could not be verified. Please sign in again.');
        }
        $issuer = sprintf(
            'https://cognito-idp.%s.amazonaws.com/%s',
            config('services.cognito.region'),
            config('services.cognito.user_pool_id'),
        );

        if (($claims['token_use'] ?? null) !== 'id') {
            throw new RuntimeException('Unexpected token_use in Cognito ID token.');
        }

        if (($claims['aud'] ?? null) !== config('services.cognito.client_id')) {
            throw new RuntimeException('Cognito audience mismatch.');
        }

        if (($claims['iss'] ?? null) !== $issuer) {
            throw new RuntimeException('Cognito issuer mismatch.');
        }

        return $claims;
    }

    private function getJwks(): array
    {
        return Cache::remember($this->jwksCacheKey(), now()->addHours(6), function (): array {
            $payload = $this->http
                ->timeout(15)->connectTimeout(5)
                ->acceptJson()
                ->get(sprintf(
                    'https://cognito-idp.%s.amazonaws.com/%s/.well-known/jwks.json',
                    config('services.cognito.region'),
                    config('services.cognito.user_pool_id'),
                ))
                ->throw()
                ->json();

            if (! is_array($payload) || ! isset($payload['keys'])) {
                throw new RuntimeException('Unable to load Cognito JWKS.');
            }

            return $payload;
        });
    }

    private function jwksCacheKey(): string
    {
        return 'cognito.jwks.'.config('services.cognito.region').'.'.config('services.cognito.user_pool_id');
    }

    private function domain(): string
    {
        $domain = rtrim((string) config('services.cognito.domain'), '/');

        return $domain === '' ? '' : 'https://'.preg_replace('#^https?://#', '', $domain);
    }

    private function secretHash(string $username): ?string
    {
        $clientSecret = config('services.cognito.client_secret');
        $clientId = config('services.cognito.client_id');

        if (! is_string($clientSecret) || $clientSecret === '' || ! is_string($clientId) || $clientId === '') {
            return null;
        }

        return base64_encode(hash_hmac('sha256', $username.$clientId, $clientSecret, true));
    }
}
