<?php

namespace Tests\Feature;

use App\Services\CognitoIdentityService;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MfaRequirementTest extends TestCase
{
    use RefreshDatabase;

    private bool $enabled = false;

    private bool $required = true;

    private $client;

    private $identity;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sso.mfa_policy' => true, 'sso.management_writes_enabled' => true, 'services.cognito.client_id' => 'shared-client']);
        $this->client = $this->mock(CognitoIdentityProviderClient::class);
        $this->identity = $this->mock(CognitoIdentityService::class);
        $this->client->shouldReceive('adminGetUser')->andReturnUsing(function ($args) {
            $name = $args['Username'];
            $staff = $name === 'staff';

            return new Result(['Username' => $name, 'Enabled' => true, 'UserStatus' => 'CONFIRMED',
                'UserMFASettingList' => ! $staff && $this->enabled ? ['SOFTWARE_TOKEN_MFA'] : [],
                'UserAttributes' => [
                    ['Name' => 'sub', 'Value' => $name.'-id'],
                    ['Name' => 'custom:user_role', 'Value' => $staff ? 'ops_manager' : 'learner'],
                    ['Name' => 'email_verified', 'Value' => 'true'],
                    ['Name' => 'email', 'Value' => $name.'@example.org'],
                    ['Name' => 'custom:mfa_required', 'Value' => ! $staff && $this->required ? 'true' : 'false'],
                ]]);
        });
    }

    private function auth(string $name = 'customer'): array
    {
        return ['user' => ['username' => $name, 'subject' => $name.'-id'], 'tokens' => ['client_id' => 'shared-client',
            'access_token' => 'access', 'id_token' => 'id', 'expires_at' => time() + 3600]];
    }

    private function sessionFor(string $name): array
    {
        $auth = $this->auth($name);

        return ['auth' => ['status' => ['authenticated' => true, 'user' => $auth['user']], 'tokens' => $auth['tokens']]];
    }

    public function test_ops_can_require_and_release_without_removing_the_factor(): void
    {
        $this->required = false;
        $this->withSession($this->sessionFor('staff'))->get('/admin/users?username=customer')->assertOk()->assertSee('Require MFA');
        $this->identity->shouldReceive('loginWithCognito')->twice()->andReturn($this->auth('staff'));
        $this->client->shouldNotReceive('adminDeleteSoftwareToken');
        foreach (['true', 'false'] as $value) {
            $this->client->shouldReceive('adminUpdateUserAttributes')->once()->with(['UserPoolId' => config('services.cognito.user_pool_id'),
                'Username' => 'customer', 'UserAttributes' => [['Name' => 'custom:mfa_required', 'Value' => $value]]]);
            $this->post('/admin/users/authenticator-policy', ['username' => 'customer', 'subject' => 'customer-id', 'required' => $value,
                'verified_identity' => 1, 'current_password' => 'test'])->assertSessionHas('portal.notice')->assertSessionHasNoErrors();
            $this->required = true;
            $this->enabled = true;
        }
    }

    public function test_required_setup_blocks_access_until_verified_and_resumes_the_app(): void
    {
        $this->identity->shouldReceive('login')->once()->andReturn($this->auth());
        $this->identity->shouldReceive('loginWithCognito')->once()->andReturn($this->auth());
        $this->identity->shouldReceive('authenticatorStatus')->andReturn(['username' => 'customer', 'enabled' => false, 'email' => false]);
        $this->identity->shouldReceive('associateAuthenticator')->once()->andReturn('JBSWY3DPEHPK3PXP');
        $this->identity->shouldReceive('verifyAuthenticator')->once()->with('access', '123456');
        $this->identity->shouldReceive('setAuthenticator')->once()->with('access', true, false)->andReturnUsing(function () {
            $this->enabled = true;
        });
        $params = ['client_id' => 'shared-client', 'response_type' => 'code', 'redirect_uri' => 'https://staging.rockschool.io/cognito-login', 'state' => 'abc', 'scope' => 'openid email profile', 'prompt' => 'login',
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 43), true)), '+/', '-_'), '='),
        ];
        $this->post('/login', $params + ['email' => 'customer', 'password' => 'test'])->assertRedirect('/profile/authenticator');
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->get('/')->assertRedirect('/profile/authenticator');
        $this->get('/admin/users')->assertRedirect('/profile/authenticator');
        $this->get('/profile')->assertRedirect('/profile/authenticator');
        $this->assertDatabaseCount('portal_authorization_codes', 0);
        $this->get('/profile/authenticator')->assertSee('Set up an authenticator app to continue');
        $this->post('/profile/authenticator', ['action' => 'enable', 'current_password' => 'test'])->assertSessionHas('authenticator.key');
        $response = $this->post('/profile/authenticator', ['action' => 'verify', 'code' => '123456', 'step' => session('authenticator.id')])->assertSessionHas('auth.totp_verified', 'customer-id');
        $redirect = $this->get($response->headers->get('Location'))->assertRedirect();
        $this->assertStringStartsWith($params['redirect_uri'].'?', $redirect->headers->get('Location'));
        $this->assertDatabaseCount('portal_authorization_codes', 1);
    }

    public function test_required_factor_cannot_be_disabled_even_from_pending_challenge(): void
    {
        $this->enabled = true;
        $this->identity->shouldReceive('authenticatorStatus')->andReturn(['username' => 'customer', 'enabled' => true, 'email' => false]);
        $this->identity->shouldNotReceive('setAuthenticator');
        $this->withSession($this->sessionFor('customer'))->withSession(['auth.totp_verified' => 'customer-id'])->get('/profile/authenticator')
            ->assertSee('Replace authenticator app')->assertDontSee('Turn off authenticator app');
        $this->post('/profile/authenticator', ['action' => 'disable'])->assertSessionHasErrors('mfa');
        $this->withSession(['authenticator.action' => 'disable'])->post('/profile/authenticator', ['action' => 'challenge'])->assertSessionMissing('authenticator')->assertSessionHasErrors('mfa');
    }

    public function test_required_factor_requires_proof_in_this_session(): void
    {
        $this->enabled = true;
        $this->withSession($this->sessionFor('customer'))->get('/profile')->assertRedirect('/login')->assertSessionMissing('auth.status');
    }

    public function test_optional_login_still_works(): void
    {
        $this->required = false;
        $this->identity->shouldReceive('login')->once()->andReturn($this->auth());
        $this->post('/login', ['email' => 'customer', 'password' => 'test'])->assertRedirect('/');
    }
}
