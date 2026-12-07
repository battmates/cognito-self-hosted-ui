<?php

namespace Tests\Feature;

use App\Services\CognitoDirectory;
use App\Services\CognitoIdentityService;
use App\Services\LegacyMigrationService;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\Result;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CognitoIdentityTest extends TestCase
{
    private string $privateKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cognito.region' => 'eu-west-2', 'services.cognito.user_pool_id' => 'test-pool', 'services.cognito.client_id' => 'test-client', 'services.cognito.client_secret' => 'test-secret', 'services.cognito.domain' => 'auth.example.com']);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->andThrow(new AwsException('Missing', new Command('AdminGetUser'), ['code' => 'UserNotFoundException']))->byDefault();
        $client->shouldReceive('listUsers')->andReturn(new Result(['Users' => []]))->byDefault();
        $client->shouldReceive('describeUserPool')->andReturn(new Result)->byDefault();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $this->privateKey);
        $details = openssl_pkey_get_details($key);
        Cache::put('cognito.jwks.eu-west-2.test-pool', ['keys' => [['kty' => 'RSA', 'alg' => 'RS256', 'kid' => 'test-key', 'n' => JWT::urlsafeB64Encode($details['rsa']['n']), 'e' => JWT::urlsafeB64Encode($details['rsa']['e'])]]]);
    }

    private function token(array $overrides = []): string
    {
        return JWT::encode(array_merge(['iss' => 'https://cognito-idp.eu-west-2.amazonaws.com/test-pool', 'aud' => 'test-client', 'token_use' => 'id', 'sub' => 'subject-1', 'cognito:username' => 'canonical-user', 'email' => 'test@example.com', 'custom:user_role' => 'administrator', 'iat' => time(), 'exp' => time() + 3600], $overrides), $this->privateKey, 'RS256', 'test-key');
    }

    public function test_duplicate_username_registration_error_is_attached_to_username_instead_of_email(): void
    {
        Http::fake(['*' => Http::response(['__type' => 'com.amazon.cognito#UsernameExistsException'], 400)]);

        $this->from('/register')->post('/register', [
            'username' => 'existing-user', 'email' => 'new@example.com',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
            'first_name' => 'New', 'last_name' => 'User', 'accept_policies' => '1',
        ])->assertRedirect('/register')
            ->assertSessionHasErrors(['username' => 'This username is already taken. Please choose another username.'])
            ->assertSessionDoesntHaveErrors('email');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['Username'] === 'existing-user');
    }

    public function test_confirmation_explains_an_email_already_verified_on_another_account(): void
    {
        Http::fake(['*' => Http::response(['__type' => 'AliasExistsException'], 400)]);

        $this->post('/register/confirm', ['username' => 'new-user', 'email' => 'existing@example.com', 'code' => '123456', 'portal_request' => 'direct'])
            ->assertSessionHasErrors(['code' => 'This email address is already in use. Please sign in to your existing account or reset your password.']);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->header('X-Amz-Target')[0] === 'AWSCognitoIdentityProviderService.ConfirmSignUp' && ! isset($request['ForceAliasCreation']));
    }

    public function test_login_passes_application_context_to_legacy_provider_selection(): void
    {
        config(['migration.enabled' => true]);
        $context = ['consumer' => 'musicteacher', 'portal_request' => 'test-journey'];
        $this->mock(LegacyMigrationService::class)->shouldReceive('resolve')->once()
            ->with('test@example.com', 'Password123!', $context)->andReturn('wp_123');
        Http::fake(['*' => Http::response(['ChallengeName' => 'SOFTWARE_TOKEN_MFA', 'Session' => 'challenge-session'])]);

        $result = app(CognitoIdentityService::class)->login('test@example.com', 'Password123!', $context);

        $this->assertSame('SOFTWARE_TOKEN_MFA', $result['challenge']['name']);
        Http::assertSent(fn ($request) => $request['AuthParameters']['USERNAME'] === 'wp_123');
    }

    public function test_completed_migration_signs_in_directly_with_the_new_password(): void
    {
        config(['migration.enabled' => true]);
        $this->mock(LegacyMigrationService::class)->shouldNotReceive('resolve');
        Http::fake(['*' => Http::response(['AuthenticationResult' => ['IdToken' => $this->token(), 'AccessToken' => 'access', 'ExpiresIn' => 3600]])]);

        $result = app(CognitoIdentityService::class)->loginWithCognito('canonical-user', 'NewPassword123!');

        $this->assertSame('canonical-user', $result['tokens']['refresh_username']);
        Http::assertSent(fn ($request) => $request['AuthParameters']['PASSWORD'] === 'NewPassword123!');
        Http::assertSentCount(1);
    }

    public function test_password_auth_validates_token_and_uses_canonical_username_for_refresh(): void
    {
        Http::fake(['*' => Http::response(['AuthenticationResult' => ['IdToken' => $this->token(), 'AccessToken' => 'access', 'RefreshToken' => 'refresh', 'ExpiresIn' => 3600]])]);
        $identity = app(CognitoIdentityService::class);
        $result = $identity->login('test@example.com', 'Password123!');
        $this->assertSame('canonical-user', $result['tokens']['refresh_username']);
        $this->assertTrue($result['user']['is_admin']);
        $identity->refresh($result['tokens']);
        Http::assertSent(fn ($request) => $request['AuthFlow'] === 'REFRESH_TOKEN_AUTH' && $request['AuthParameters']['SECRET_HASH'] === base64_encode(hash_hmac('sha256', 'canonical-user'.'test-client', 'test-secret', true)));
    }

    public function test_forgot_password_checks_directory_before_wordpress_lookup_and_requests_reset_for_migrated_user(): void
    {
        config(['migration.password_recovery_enabled' => true]);
        $directory = $this->mock(CognitoDirectory::class);
        $directory->shouldReceive('resolvePasswordResetUsername')->once()->with('missing@example.com')->andReturn(null);
        $directory->shouldReceive('resolvePasswordResetUsername')->once()->with('wordpress-user')->andReturn('wordpress-user');
        $this->mock(LegacyMigrationService::class)->shouldReceive('recoverForPasswordReset')->once()
            ->with('missing@example.com')->andReturn('wordpress-user');
        Http::fake(['*' => Http::response([], 200)]);

        app(CognitoIdentityService::class)->startForgotPassword('missing@example.com');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->header('X-Amz-Target')[0] === 'AWSCognitoIdentityProviderService.ForgotPassword'
            && $request['Username'] === 'wordpress-user'
            && $request['SecretHash'] === base64_encode(hash_hmac('sha256', 'wordpress-usertest-client', 'test-secret', true)));
    }

    public function test_forgot_password_does_not_call_legacy_lookup_for_an_existing_cognito_user_or_other_errors(): void
    {
        $this->mock(CognitoDirectory::class)->shouldReceive('resolvePasswordResetUsername')->with('person@example.com')->once()->andReturn('canonical-user');
        $this->mock(LegacyMigrationService::class)->shouldNotReceive('recoverForPasswordReset');
        Http::fake(['*' => Http::response(['message' => 'Cognito is unavailable.'], 500, ['x-amzn-errortype' => 'InternalErrorException'])]);

        $this->expectExceptionMessage('The account service returned an error while trying to send a password reset code.');
        app(CognitoIdentityService::class)->startForgotPassword('person@example.com');
    }

    public function test_social_only_accounts_cannot_request_or_confirm_a_password_reset(): void
    {
        config(['migration.password_recovery_enabled' => true]);
        $this->mock(LegacyMigrationService::class)->shouldNotReceive('recoverForPasswordReset');
        $client = app(CognitoIdentityProviderClient::class);
        $client->shouldReceive('listUsers')->twice()->andReturn(new Result(['Users' => [
            ['Username' => 'microsoft_123', 'UserStatus' => 'EXTERNAL_PROVIDER'],
        ]]));
        $message = 'This account uses social sign-in. Continue with Microsoft, or register with this email address to create a password account.';

        $this->from('/forgot-password')->post('/forgot-password', ['email' => 'person@example.com'])
            ->assertSessionHasErrors(['email' => $message]);
        $this->post('/reset-password', [
            'email' => 'person@example.com', 'code' => '123456', 'password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!',
        ])->assertStatus(422)->assertSee($message);
        Http::assertNothingSent();
    }

    public function test_reset_uses_the_native_account_when_social_sign_in_shares_its_email(): void
    {
        app(CognitoIdentityProviderClient::class)->shouldReceive('listUsers')->once()->andReturn(new Result(['Users' => [
            ['Username' => 'google_123', 'UserStatus' => 'EXTERNAL_PROVIDER'],
            ['Username' => 'person', 'UserStatus' => 'CONFIRMED'],
        ]]));
        Http::fake(['*' => Http::response([])]);

        $this->assertSame('person', app(CognitoIdentityService::class)->startForgotPassword('person@example.com'));
        Http::assertSent(fn ($request) => $request['Username'] === 'person');
    }

    public function test_registration_rejects_whitespace_and_a_weak_password_before_contacting_cognito(): void
    {
        $this->from('/register')->post('/register', [
            'username' => 'new user', 'email' => 'new@example.com',
            'password' => 'weak', 'password_confirmation' => 'weak',
            'first_name' => 'New', 'last_name' => 'User', 'accept_policies' => '1',
        ])->assertSessionHasErrors([
            'username' => 'Choose a username without spaces or other whitespace.',
            'password' => 'Please choose a stronger password that meets all the requirements shown above.',
        ]);
        Http::assertNothingSent();
    }

    #[DataProvider('invalidRegistrationUsernames')]
    public function test_registration_routes_local_username_errors_to_the_username_field(string $username, string $message): void
    {
        $this->from('/register')->post('/register', [
            'username' => $username, 'email' => 'new@example.com',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
            'first_name' => 'New', 'last_name' => 'User', 'accept_policies' => '1',
        ])->assertSessionHasErrors(['username' => $message])
            ->assertSessionDoesntHaveErrors('email');
        Http::assertNothingSent();
    }

    public static function invalidRegistrationUsernames(): array
    {
        return [
            'email' => ['new@example.com', 'Choose a username and enter your email address in the Email field.'],
            'empty' => ['', 'Enter a username.'],
            'too long' => [str_repeat('a', 65), 'Choose a username with 64 characters or fewer.'],
        ];
    }

    public function test_username_rejected_by_cognito_is_reported_on_the_username_field(): void
    {
        Http::fake(['*' => Http::response([
            '__type' => 'InvalidParameterException',
            'message' => 'Username cannot be of phone number format, since user pool is configured for phone number alias.',
        ], 400)]);

        $this->from('/register')->post('/register', [
            'username' => '+441234567890', 'email' => 'new@example.com',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
            'first_name' => 'New', 'last_name' => 'User', 'accept_policies' => '1',
        ])->assertSessionHasErrors(['username' => 'Choose a username that isn’t a phone number.'])
            ->assertSessionDoesntHaveErrors('email');
    }

    #[DataProvider('invalidClaims')]
    public function test_wrong_token_claims_are_rejected(array $claims): void
    {
        Http::fake(['*' => Http::response(['AuthenticationResult' => ['IdToken' => $this->token($claims), 'AccessToken' => 'access', 'ExpiresIn' => 3600]])]);
        $this->expectException(\Exception::class);
        app(CognitoIdentityService::class)->login('user', 'password');
    }

    public static function invalidClaims(): array
    {
        return [[['aud' => 'other-client']], [['iss' => 'https://attacker.example']], [['token_use' => 'access']], [['exp' => 1]]];
    }

    public function test_mfa_challenge_is_completed_without_storing_password(): void
    {
        Http::fakeSequence()->push(['ChallengeName' => 'SOFTWARE_TOKEN_MFA', 'Session' => 'challenge-session', 'ChallengeParameters' => ['USERNAME' => 'canonical-user']])->push(['AuthenticationResult' => ['IdToken' => $this->token(), 'AccessToken' => 'access', 'ExpiresIn' => 3600]]);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'Password123!', 'portal_request' => 'direct'])->assertRedirect(route('portal.challenge', ['portal_request' => 'direct']))->assertSessionMissing('auth.status')->assertSessionMissing('_old_input.password');
        $this->get('/challenge')->assertOk()->assertSee('authenticator app');
        $this->post('/challenge', ['code' => '123456', 'portal_request' => 'direct'])->assertRedirect(route('portal.home'))->assertSessionHas('auth.status.authenticated', true)->assertSessionMissing('portal.challenge');
        Http::assertSent(fn ($request) => $request->header('X-Amz-Target')[0] === 'AWSCognitoIdentityProviderService.RespondToAuthChallenge' && $request['ChallengeResponses']['SOFTWARE_TOKEN_MFA_CODE'] === '123456');
    }

    public function test_social_redirect_normalizes_domain_and_uses_pkce_and_nonce(): void
    {
        $result = app(CognitoIdentityService::class)->buildSocialLoginUrl('google');
        parse_str(parse_url($result['url'], PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://auth.example.com/oauth2/authorize?', $result['url']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame($result['nonce'], $query['nonce']);
        $this->assertSame(JWT::urlsafeB64Encode(hash('sha256', $result['verifier'], true)), $query['code_challenge']);
    }

    public function test_social_callback_requires_session_bound_unexpired_state_before_token_exchange(): void
    {
        $this->withSession(['portal.social_auth' => ['state' => 'expected', 'expires_at' => time() + 300]])->get('/callback?state=wrong&code=code')->assertRedirect()->assertSessionHas('portal.error')->assertSessionMissing('portal.social_auth');
        Http::assertNothingSent();
    }

    public function test_social_exchange_rejects_nonce_mismatch(): void
    {
        Http::fake(['*' => Http::response(['id_token' => $this->token(['nonce' => 'wrong']), 'access_token' => 'access', 'expires_in' => 3600])]);
        $this->expectExceptionMessage('social sign-in response could not be verified');
        app(CognitoIdentityService::class)->exchangeAuthorizationCode('code', [], ['nonce' => 'expected', 'verifier' => 'verifier']);
    }

    public function test_failed_logout_still_invalidates_local_session(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $this->withSession(['auth' => ['status' => ['authenticated' => true, 'user' => []], 'tokens' => ['access_token' => 'access', 'expires_at' => time() + 3600]]])->post('/logout')->assertRedirect(route('portal.home'))->assertSessionMissing('auth');
    }

    public function test_valid_social_callback_creates_portal_session_and_cannot_be_replayed(): void
    {
        $this->get('/login/google?portal_request=direct')->assertRedirect();
        $social = session('portal.social_auth');
        Http::fake(['*' => Http::response(['id_token' => $this->token(['nonce' => $social['nonce']]), 'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_in' => 3600])]);
        $this->get('/callback?'.http_build_query(['state' => $social['state'], 'code' => 'social-code']))->assertRedirect(route('portal.home'))->assertSessionHas('auth.status.authenticated', true)->assertSessionMissing('portal.social_auth');
        $this->get('/callback?'.http_build_query(['state' => $social['state'], 'code' => 'social-code']))->assertRedirect()->assertSessionHas('portal.error');
        Http::assertSentCount(1);
    }

    public function test_temporary_password_challenge_requires_and_sends_new_account_details(): void
    {
        Http::fakeSequence()->push(['ChallengeName' => 'NEW_PASSWORD_REQUIRED', 'Session' => 'challenge-session', 'ChallengeParameters' => ['USERNAME' => 'canonical-user', 'requiredAttributes' => '["userAttributes.given_name","userAttributes.family_name"]']])->push(['AuthenticationResult' => ['IdToken' => $this->token(), 'AccessToken' => 'access', 'ExpiresIn' => 3600]]);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'Temporary123!', 'portal_request' => 'direct'])->assertRedirect();
        $this->get('/challenge?portal_request=direct')->assertOk()->assertSee('Choose your password');
        $this->post('/challenge', ['portal_request' => 'direct', 'password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!', 'given_name' => 'Example', 'family_name' => 'User'])->assertRedirect(route('portal.home'))->assertSessionHas('auth.status.authenticated', true);
        Http::assertSent(fn ($request) => ($request['ChallengeResponses']['NEW_PASSWORD'] ?? null) === 'NewPassword123!' && $request['ChallengeResponses']['userAttributes.given_name'] === 'Example');
    }
}
