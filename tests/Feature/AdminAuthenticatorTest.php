<?php

namespace Tests\Feature;

use App\Services\CognitoIdentityService;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Result;
use Aws\SesV2\SesV2Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminAuthenticatorTest extends TestCase
{
    public static function cases(): array
    {
        return [
            'admin' => ['administrator', 'learner', 'ok'],
            'ops with own code' => ['ops_manager', 'parent', 'challenge'],
            'admin assisting ops' => ['administrator', 'ops_manager', 'ok'],
            'ops against admin' => ['ops_manager', 'administrator', 'denied'],
            'ops against ops' => ['ops_manager', 'ops_manager', 'denied'],
            'own account' => ['administrator', 'administrator', 'self'],
            'social' => ['administrator', 'learner', 'external'],
            'different identity' => ['administrator', 'learner', 'changed'],
            'unverified email' => ['administrator', 'learner', 'unverified'],
            'no factor' => ['administrator', 'learner', 'inactive'],
            'missing confirmation' => ['ops_manager', 'learner', 'unchecked'],
            'wrong operator' => ['ops_manager', 'learner', 'wrong'],
            'reset failed' => ['administrator', 'learner', 'failure'],
        ];
    }

    #[DataProvider('cases')]
    public function test_reset(string $role, string $targetRole, string $case): void
    {
        config(['sso.management_writes_enabled' => true]);
        $user = fn ($name, $type) => ['Enabled' => true, 'Username' => $name, 'UserStatus' => 'CONFIRMED',
            'UserMFASettingList' => ['SOFTWARE_TOKEN_MFA'], 'UserAttributes' => [
                ['Name' => 'sub', 'Value' => $name.'-id'], ['Name' => 'custom:user_role', 'Value' => $type],
                ['Name' => 'email_verified', 'Value' => $case === 'unverified' ? 'false' : 'true'],
                ['Name' => 'email', 'Value' => $name.'@example.org'],
            ]];
        $actor = $user('staff', $role);
        if ($case !== 'challenge') {
            unset($actor['UserMFASettingList']);
        }
        $target = $user('customer', $targetRole);
        if ($case === 'external') {
            $target['UserStatus'] = 'EXTERNAL_PROVIDER';
        }
        if ($case === 'inactive') {
            unset($target['UserMFASettingList']);
        }
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->andReturnUsing(fn ($args) => new Result($args['Username'] === 'staff' ? $actor : $target));
        $identity = $this->mock(CognitoIdentityService::class);
        $this->mock(SesV2Client::class)->shouldNotReceive('sendEmail');
        $allowed = in_array($case, ['ok', 'challenge', 'failure']);
        if ($allowed || $case === 'wrong') {
            $success = ['user' => ['subject' => $case === 'wrong' ? 'someone' : 'staff-id']];
            $identity->shouldReceive('loginWithCognito')->once()->with('staff', 'test')->andReturn(
                $case === 'challenge' ? ['challenge' => ['name' => 'SOFTWARE_TOKEN_MFA']] : $success);
            if ($case === 'challenge') {
                $identity->shouldReceive('respondToChallenge')->once()->with(['name' => 'SOFTWARE_TOKEN_MFA'], ['code' => '123456'], [])->andReturn($success);
            }
        }
        if ($allowed) {
            $delete = $client->shouldReceive('adminDeleteSoftwareToken')->once()->with(['UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => 'customer']);
            if ($case === 'failure') {
                $delete->andThrow(new \RuntimeException);
            }
        }
        $this->withSession(['auth' => ['status' => ['authenticated' => true, 'user' => ['username' => 'staff', 'subject' => 'staff-id', 'is_admin' => true]], 'tokens' => ['expires_at' => time() + 3600]]]);
        if ($case === 'challenge') {
            $this->get('/admin/users?username=customer')->assertOk()->assertSee('Confirm authenticator reset')->assertSee('Your own authenticator code')->assertDontSee('We’ll notify');
        }
        $response = $this->post('/admin/users/authenticator-reset', [
            'username' => $case === 'self' ? 'staff' : 'customer', 'subject' => $case === 'changed' ? 'old' : 'customer-id',
            'verified_identity' => $case !== 'unchecked', 'current_password' => 'test', 'operator_code' => '123456',
        ]);
        if (in_array($case, ['unchecked', 'wrong', 'failure'])) {
            $response->assertSessionHasErrors('reset')->assertSessionMissing('portal.notice');
        } elseif ($allowed) {
            $response->assertRedirect()->assertSessionHas('portal.notice', 'Authenticator app reset successfully.')->assertSessionHasNoErrors();
        } else {
            $response->assertForbidden();
        }
    }
}
