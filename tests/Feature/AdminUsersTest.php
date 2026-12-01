<?php

namespace Tests\Feature;

use App\Services\CognitoDirectory;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\Result;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminUsersTest extends TestCase
{
    private function adminSession(): array
    {
        return ['auth' => ['status' => ['authenticated' => true, 'user' => ['username' => 'admin-user', 'is_admin' => true]], 'tokens' => ['expires_at' => time() + 3600]]];
    }

    private function actor(string $role = 'administrator'): array
    {
        return ['Username' => 'admin-user', 'Enabled' => true, 'UserStatus' => 'CONFIRMED',
            'UserAttributes' => [['Name' => 'custom:user_role', 'Value' => $role]]];
    }

    public function test_creation_rejects_a_taken_username_without_retrying_or_setting_a_password(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->once()->with(\Mockery::on(fn ($input) => $input['Username'] === 'admin-user'))
            ->andReturn(new Result($this->actor()));
        $client->shouldReceive('adminCreateUser')->once()->with(\Mockery::on(fn ($input) => $input['Username'] === 'taken-user'))
            ->andThrow(new AwsException('Taken', new Command('AdminCreateUser'), ['code' => 'UsernameExistsException']));
        $client->shouldNotReceive('adminSetUserPassword');

        $this->withSession($this->adminSession())->from('/admin/users')->post('/admin/users/create', [
            'username' => 'taken-user', 'email' => 'new@example.com',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
        ])->assertRedirect('/admin/users')->assertSessionHasErrorsIn('createUser', [
            'create' => 'This username is already taken. Please choose another username.',
        ]);
    }

    public function test_failed_confirmation_returns_to_the_profile_even_after_a_roles_lookup(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn($this->actor());
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldReceive('roles')->andReturn(['administrator']);
            $mock->shouldReceive('manage')->once()->andThrow(new \RuntimeException('This account needs a new password, not sign-up confirmation.'));
        });
        $this->withSession($this->adminSession())->getJson('/admin/roles')->assertOk();
        $this->post('/admin/users', ['username' => 'johandroskie', 'action' => 'confirm', 'confirm_action' => 1])
            ->assertRedirect(route('portal.admin.users', ['username' => 'johandroskie']))
            ->assertSessionHasErrors(['action' => 'This account needs a new password, not sign-up confirmation.']);
    }

    public function test_invalid_row_action_returns_to_the_list_instead_of_a_background_endpoint(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->andReturn($this->actor());
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldNotReceive('manage');
        });
        $session = $this->adminSession();$session['_previous']['url'] = route('portal.admin.roles');
        $this->withSession($session)->post('/admin/users', ['username' => 'target', 'action' => 'confirm', 'return_to' => 'list', 'field' => 'email', 'q' => 'johan'])
            ->assertRedirect(route('portal.admin.users', ['field' => 'email', 'q' => 'johan']))->assertSessionHasErrors('confirm_action');
    }

    public function test_failed_email_verification_does_not_open_the_create_user_dialog(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->andReturn($this->actor());
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldReceive('manage')->once()->andThrow(new \RuntimeException('This user no longer exists.'));
            $mock->shouldReceive('search')->once()->andReturn(['Users' => []]);
        });

        $this->withSession($this->adminSession())->followingRedirects()->post('/admin/users', [
            'username' => 'target', 'action' => 'verify_email', 'confirm_action' => 1,
            'user_subject' => '3f9c02d5-79f6-4130-8cca-00ac47fbab20', 'verification_email' => 'target@example.com',
            'return_to' => 'list',
        ])->assertOk()->assertSee('This user no longer exists.')
            ->assertDontSee("document.getElementById('create-user-modal')?.showModal()", false);
    }

    #[DataProvider('confirmationStatuses')]
    public function test_confirmation_only_calls_cognito_for_an_unconfirmed_registration(string $status, bool $allowed): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->once()->andReturn(new Result(['Username' => 'target', 'UserStatus' => $status]));
        if ($allowed) {
            $client->shouldReceive('adminConfirmSignUp')->once()->andReturn(new Result);
        } else {
            $client->shouldNotReceive('adminConfirmSignUp');
            $this->expectException(\RuntimeException::class);
        }
        (new CognitoDirectory($client))->manage('target', 'confirm');
    }

    public static function confirmationStatuses(): array
    {
        return [['UNCONFIRMED', true], ['FORCE_CHANGE_PASSWORD', false], ['CONFIRMED', false], ['EXTERNAL_PROVIDER', false]];
    }

    public function test_profile_explains_forced_password_change_and_roles_fetch_preserves_the_previous_page(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn($this->actor());
            $mock->shouldReceive('get')->with('target')->andReturn(['Username' => 'target', 'Enabled' => true, 'UserStatus' => 'FORCE_CHANGE_PASSWORD']);
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldReceive('attributes')->andReturn([]);
            $mock->shouldReceive('roles')->andReturn([]);
        });
        $url = route('portal.admin.users', ['username' => 'target']);
        $this->withSession($this->adminSession())->get($url)->assertOk()
            ->assertSee('waiting for a new password')->assertDontSee('value="confirm"', false)
            ->assertSee("'X-Requested-With': 'XMLHttpRequest'", false);
        $this->get('/admin/roles', ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])->assertOk()->assertSessionHas('_previous.url', $url);
    }

    #[DataProvider('passwordManagementRoles')]
    public function test_only_full_administrators_see_and_can_use_password_management(string $role, bool $allowed): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($p) => $p['Username'] === 'admin-user'))->andReturn(new Result($this->actor($role)));
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($p) => $p['Username'] === 'target'))->andReturn(new Result([
            'Username' => 'target', 'Enabled' => true, 'UserStatus' => 'CONFIRMED', 'UserAttributes' => [],
        ]));
        $client->shouldNotReceive('adminResetUserPassword');
        $client->shouldReceive('listUsers')->once()->andReturn(new Result(['Users' => []]));
        if ($allowed) {
            $client->shouldReceive('adminSetUserPassword')->once()->with(\Mockery::on(fn ($p) => $p['Username'] === 'target' && $p['Permanent'] === true));
        } else {
            $client->shouldNotReceive('adminSetUserPassword');
        }

        $list = $this->withSession($this->adminSession())->get('/admin/users')->assertOk()
            ->assertDontSee('data-row-action="reset_password"', false);
        if ($allowed) {
            $list->assertSee('data-row-action="set_password"', false)->assertSee('data-row-password-fields', false);
        } else {
            $list->assertDontSee('data-row-action="set_password"', false)->assertDontSee('<div data-row-password-fields', false);
        }
        $page = $this->withSession($this->adminSession())->get('/admin/users?username=target')->assertOk()
            ->assertDontSee('value="reset_password"', false)->assertDontSee('Send password reset');
        if ($allowed) {
            $page->assertSee('value="set_password"', false)->assertSee('id="admin-password-fields"', false);
        } else {
            $page->assertDontSee('value="set_password"', false)->assertDontSee('id="admin-password-fields"', false);
        }
        $this->withSession($this->adminSession())->postJson('/admin/users', ['username' => 'target', 'action' => 'reset_password', 'confirm_action' => 1])->assertUnprocessable()->assertJsonValidationErrors('action');
        $result = $this->withSession($this->adminSession())->postJson('/admin/users', [
            'username' => 'target', 'action' => 'set_password', 'confirm_action' => 1,
            'password' => 'TestPassword123!', 'password_confirmation' => 'TestPassword123!',
        ]);
        $allowed ? $result->assertRedirect() : $result->assertForbidden();
    }

    public static function passwordManagementRoles(): array
    {
        return [['administrator', true], ['admin', true], ['ops_manager', false]];
    }

    #[DataProvider('emailVerificationCases')]
    public function test_admin_email_verification_checks_role_and_current_email(string $role, string $confirmedEmail, int $status): void
    {
        config(['sso.management_writes_enabled' => true]);
        $subject = '3f9c02d5-79f6-4130-8cca-00ac47fbab20';
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($p) => $p['Username'] === 'admin-user'))
            ->andReturn(new Result($this->actor($role)));
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($p) => $p['Username'] === 'target'))
            ->andReturn(new Result(['Username' => 'target', 'Enabled' => true, 'UserStatus' => 'CONFIRMED', 'UserAttributes' => [
                ['Name' => 'sub', 'Value' => $subject],
                ['Name' => 'email', 'Value' => 'target@example.com'],
                ['Name' => 'email_verified', 'Value' => 'false'],
            ]]));
        if ($status === 302) {
            $client->shouldReceive('adminUpdateUserAttributes')->once()->with(\Mockery::on(fn ($p) => $p['Username'] === 'target'
                && $p['UserAttributes'] === [['Name' => 'email_verified', 'Value' => 'true']]))->andReturn(new Result);
            $this->withSession($this->adminSession())->get('/admin/users?username=target')->assertOk()
                ->assertSee('value="verify_email"', false)->assertSee('name="verification_email" value="target@example.com"', false);
        } else {
            $client->shouldNotReceive('adminUpdateUserAttributes');
        }
        $response = $this->withSession($this->adminSession())->postJson('/admin/users', [
            'username' => 'target', 'action' => 'verify_email', 'confirm_action' => 1,
            'user_subject' => $subject, 'verification_email' => $confirmedEmail,
        ])->assertStatus($status);
        if ($status === 302) {
            $response->assertSessionHas('portal.notice', 'Email address marked as verified.');
        }
        if ($status === 422) {
            $response->assertJsonValidationErrors('action');
        }
    }

    public static function emailVerificationCases(): array
    {
        return [
            'full admin' => ['administrator', 'target@example.com', 302],
            'ops' => ['ops_manager', 'target@example.com', 302],
            'regular user' => ['basic', 'target@example.com', 403],
            'stale email' => ['ops_manager', 'old@example.com', 422],
        ];
    }

    public function test_password_management_rechecks_a_downgraded_actor_before_the_sdk_write(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->twice()->andReturn(new Result($this->actor()), new Result($this->actor('ops_manager')));
        $client->shouldNotReceive('adminSetUserPassword');
        $this->withSession($this->adminSession())->postJson('/admin/users', [
            'username' => 'target', 'action' => 'set_password', 'confirm_action' => 1,
            'password' => 'TestPassword123!', 'password_confirmation' => 'TestPassword123!',
        ])->assertUnprocessable()->assertJsonValidationErrors('action');
    }

    public function test_the_directory_rejects_the_removed_reset_email_action(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldNotReceive('adminResetUserPassword');
        $this->expectExceptionMessage('Unsupported user management action.');
        (new CognitoDirectory($client))->manage('target', 'reset_password');
    }

    public function test_the_directory_requires_an_authorized_actor_for_password_changes(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldNotReceive('adminSetUserPassword');
        $this->expectExceptionMessage('Only a full administrator can set user passwords.');
        (new CognitoDirectory($client))->manage('target', 'set_password', ['password' => 'TestPassword123!']);
    }

    public function test_anonymous_visitors_are_sent_to_login(): void
    {
        $this->get('/admin/users')->assertRedirect(route('portal.login'));
    }

    public function test_stale_admin_claim_cannot_authorize_directory_access(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->once()->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->once()->andReturn(false);
            $mock->shouldNotReceive('search');
        });
        $this->withSession($this->adminSession())->get('/admin/users')->assertForbidden();
    }

    public function test_directory_outage_fails_closed(): void
    {
        $this->mock(CognitoDirectory::class)->shouldReceive('get')->andThrow(new \RuntimeException('unavailable'));
        $this->withSession($this->adminSession())->get('/admin/users')->assertStatus(503);
    }

    public function test_profile_shows_attributes_without_loading_the_list_and_preserves_search_filters(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $user = ['Username' => 'target', 'Enabled' => true, 'UserStatus' => 'CONFIRMED', 'Attributes' => [['Name' => 'email', 'Value' => 'target@example.com']]];
            $mock->shouldNotReceive('search');
            $mock->shouldReceive('get')->with('target')->andReturn($user);
            $mock->shouldReceive('attributes')->andReturn(['given_name' => 'Alex', 'family_name' => 'Example', 'custom:test' => '<script>alert(1)</script>']);
        });
        $this->withSession($this->adminSession())->get('/admin/users?field=email&q=target&username=target')
            ->assertOk()->assertViewIs('portal.admin-user')->assertSee('Read-only mode')->assertSee('CONFIRMED')
            ->assertSee('Alex Example')->assertSee('User name: target')->assertSee('Back to users')->assertSee('href="'.e(route('portal.admin.users', ['field' => 'email', 'q' => 'target'])).'"', false)
            ->assertDontSee('admin-search-form')->assertDontSee('<table', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('@hidden');
    }

    public function test_read_only_switch_blocks_sdk_mutations_even_outside_controller(): void
    {
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldNotReceive('adminSetUserPassword');
        $this->expectExceptionMessage('User management is currently read-only');
        (new CognitoDirectory($client))->manage('target', 'set_password', ['password' => 'ExamplePassword123!']);
    }

    public function test_directory_admin_roles_are_exact_and_disabled_users_are_denied(): void
    {
        $directory = new CognitoDirectory($this->mock(CognitoIdentityProviderClient::class));
        $user = ['Enabled' => true, 'UserStatus' => 'CONFIRMED', 'UserAttributes' => [['Name' => 'custom:user_role', 'Value' => 'administrator']]];
        $this->assertTrue($directory->isAdministrator($user));
        $user['Enabled'] = false;
        $this->assertFalse($directory->isAdministrator($user));
        $user['Enabled'] = true;
        $user['UserAttributes'][0]['Value'] = 'not-administrator';
        $this->assertFalse($directory->isAdministrator($user));
    }

    public function test_role_endpoint_returns_the_roles_discovered_from_the_pool(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldReceive('roles')->once()->andReturn(['administrator', 'ops_manager', 'tutor']);
        });

        $this->withSession($this->adminSession())->getJson('/admin/roles')->assertOk()
            ->assertJson(['roles' => ['administrator', 'ops_manager', 'tutor']]);
    }

    public function test_new_role_choice_is_used_for_user_creation_and_attribute_editing(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->twice()->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->twice()->andReturn(true);
            $mock->shouldReceive('attributes')->with(['Enabled' => true])->twice()->andReturn([]);
            $mock->shouldReceive('createUser')->once()->with(\Mockery::on(fn ($input) => $input['role'] === 'tutor' && $input['new_role'] === 'tutor'), '')->andReturn('new-user');
            $mock->shouldReceive('updateAttributes')->once()->with('target', \Mockery::on(fn ($attributes) => $attributes['custom:user_role'] === 'tutor'), '')->andReturnNull();
        });

        $this->withSession($this->adminSession())->post('/admin/users/create', [
            'username' => 'new-user', 'email' => 'new@example.test', 'password' => 'Password123!', 'password_confirmation' => 'Password123!',
            'role' => '__new__', 'new_role' => 'tutor',
        ])->assertRedirect(route('portal.admin.users', ['username' => 'new-user']));
        $this->withSession($this->adminSession())->post('/admin/users/attributes', [
            'username' => 'target', 'role' => '__new__', 'new_role' => 'tutor',
        ])->assertSessionHas('portal.notice', 'User attributes updated successfully.');
    }

    #[DataProvider('roleAssignmentCases')]
    public function test_role_assignment_uses_current_directory_role(string $action, string $sessionRole, string $currentRole, string $assignedRole, bool $allowed): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->once()->with(\Mockery::on(fn ($input) => $input['Username'] === 'admin-user'))->andReturn(new Result([
            'Username' => 'admin-user', 'Enabled' => true, 'UserStatus' => 'CONFIRMED',
            'UserAttributes' => [['Name' => 'custom:user_role', 'Value' => $currentRole]],
        ]));
        if ($allowed) {
            $operation = $action === 'create' ? 'adminCreateUser' : 'adminUpdateUserAttributes';
            $client->shouldReceive($operation)->once()->with(\Mockery::on(fn ($input) => $input['Username'] === 'target'
                && in_array(['Name' => 'custom:user_role', 'Value' => $assignedRole], $input['UserAttributes'], true)))->andReturn(new Result);
        } else {
            $client->shouldNotReceive('adminCreateUser');
            $client->shouldNotReceive('adminSetUserPassword');
            $client->shouldNotReceive('adminUpdateUserAttributes');
        }
        $session = $this->adminSession();
        $session['auth']['status']['user']['user_role'] = $sessionRole;
        $response = $this->withSession($session)->postJson('/admin/users/'.$action, [
            'username' => 'target', 'email' => 'target@example.test', 'role' => $assignedRole,
            'password' => 'Password123!', 'password_confirmation' => 'Password123!', 'temporary' => true,
            // Submitted values must not override the middleware's verified actor.
            'portal.actor' => ['UserAttributes' => [['Name' => 'custom:user_role', 'Value' => 'administrator']]],
        ]);
        if ($allowed) {
            $response->assertRedirect()->assertSessionHas('portal.notice');
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors($action === 'create' ? 'create' : 'attributes');
        }
    }

    public static function roleAssignmentCases(): array
    {
        $cases = [];
        foreach (['create', 'attributes'] as $action) {
            foreach (['admin', 'administrator'] as $role) {
                $cases[$action.' downgrade blocks '.$role] = [$action, 'administrator', 'ops_manager', $role, false];
            }
            $cases[$action.' promotion permits administrator'] = [$action, 'ops_manager', 'administrator', 'administrator', true];
            $cases[$action.' operations manager permits tutor'] = [$action, 'administrator', 'ops_manager', 'tutor', true];
        }

        return $cases;
    }

    public function test_admin_action_requires_confirmation_and_self_disable_is_blocked(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldNotReceive('manage');
        });
        $this->withSession($this->adminSession())->post('/admin/users', ['username' => 'target', 'action' => 'disable'])->assertSessionHasErrors('confirm_action');
        $this->withSession($this->adminSession())->post('/admin/users', ['username' => 'admin-user', 'action' => 'disable', 'confirm_action' => 1])->assertSessionHasErrors('action');
    }

    public function test_approved_password_action_uses_only_the_expected_sdk_operation(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->once()->andReturn(new Result($this->actor()));
        $client->shouldReceive('adminSetUserPassword')->once()->with(\Mockery::on(fn ($input) => $input['Username'] === 'target' && $input['Password'] === 'TestPassword123!' && $input['Permanent'] === false));
        (new CognitoDirectory($client))->manage('target', 'set_password', ['password' => 'TestPassword123!', 'temporary' => true, 'actor_username' => 'admin-user']);
    }

    #[DataProvider('directoryWriteErrors')]
    public function test_management_actions_preserve_their_aws_error_messages(string $code, string $message): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->once()->andReturn(new Result($this->actor()));
        $client->shouldReceive('adminSetUserPassword')->once()
            ->andThrow(new AwsException('AWS failure', new Command('AdminSetUserPassword'), ['code' => $code]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        (new CognitoDirectory($client))->manage('target', 'set_password', ['password' => 'TestPassword123!', 'actor_username' => 'admin-user']);
    }

    #[DataProvider('directoryWriteErrors')]
    public function test_attribute_updates_keep_their_existing_aws_error_messages(string $code, string $message): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminUpdateUserAttributes')->once()
            ->andThrow(new AwsException('AWS failure', new Command('AdminUpdateUserAttributes'), ['code' => $code]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($code === 'AccessDeniedException' ? $message : 'The user update could not be completed. Refresh the user and try again.');
        (new CognitoDirectory($client))->updateAttributes('target', ['given_name' => 'Alex'], 'administrator');
    }

    public static function directoryWriteErrors(): array
    {
        return [
            ['InvalidPasswordException', 'The password does not meet the pool password policy.'],
            ['UserNotFoundException', 'This user no longer exists.'],
            ['AccessDeniedException', 'The portal’s AWS credentials do not allow this action.'],
            ['NotAuthorizedException', 'This action is not available for the user’s current status.'],
            ['InternalErrorException', 'The user update could not be completed. Refresh the user and try again.'],
        ];
    }

    public function test_live_search_returns_filtered_rows_and_load_more_without_the_page_layout(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->once()->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->once()->andReturn(true);
            $mock->shouldReceive('search')->with('username', 'target', null, false)->once()->andReturn([
                'Users' => [['Username' => 'target-user', 'Enabled' => true, 'UserStatus' => 'CONFIRMED', 'Attributes' => [['Name' => 'email', 'Value' => 'target@example.com']]]],
                'PaginationToken' => 'next-page',
            ]);
            $mock->shouldNotReceive('manage');
        });
        $response = $this->withSession($this->adminSession())->getJson('/admin/users?field=username&q=target')->assertOk()->assertJsonPath('count', 1)->assertJsonPath('has_more', true)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringContainsString('target-user', $response->json('html'));
        $this->assertStringContainsString('data-cursor="next-page"', $response->json('html'));
        $this->assertStringContainsString('Load more', $response->json('html'));
        $response->assertJsonPath('cursor', 'next-page');
        $this->assertStringContainsString('data-user-row="target-user"', $response->json('rows'));
        $this->assertStringContainsString('field=username&amp;q=target&amp;username=target-user', $response->json('rows'));
        $this->assertStringNotContainsString('Next page', $response->json('html'));
        $this->assertStringNotContainsString('<html', $response->json('html'));
        $this->assertStringNotContainsString('Manage account', $response->json('html'));
    }

    public function test_clearing_the_live_search_returns_an_unfiltered_page(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldReceive('search')->with('email', '', null, false)->once()->andReturn(['Users' => []]);
        });
        $this->withSession($this->adminSession())->getJson('/admin/users?field=email&q=')->assertOk()->assertJsonPath('count', 0)->assertJsonPath('has_more', false);
    }

    public function test_full_email_uses_exact_search_and_returns_every_matching_account(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->once()->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->once()->andReturn(true);
            $mock->shouldReceive('search')->with('email', 'target@example.com', null, true)->once()->andReturn([
                'Users' => [
                    ['Username' => 'target-user', 'Enabled' => true],
                    ['Username' => 'google_target', 'Enabled' => true],
                ],
            ]);
        });

        $response = $this->withSession($this->adminSession())->getJson('/admin/users?field=email&q=target%40example.com')
            ->assertOk()->assertJsonPath('count', 2)->assertJsonPath('has_more', false);
        $this->assertStringContainsString('data-user-row="target-user"', $response->json('rows'));
        $this->assertStringContainsString('data-user-row="google_target"', $response->json('rows'));
    }

    public function test_live_search_returns_json_when_the_session_expires_or_directory_fails(): void
    {
        $this->getJson('/admin/users?q=target')->assertUnauthorized()->assertJsonPath('message', 'Your session expired. Please sign in again.');
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldReceive('search')->andThrow(new \RuntimeException('Directory unavailable.'));
        });
        $this->withSession($this->adminSession())->getJson('/admin/users?q=target')->assertStatus(503)->assertJsonPath('message', 'Directory unavailable.');
    }

    public function test_non_admins_cannot_search_or_write_when_management_is_enabled(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->andReturn(false);
            $mock->shouldNotReceive('search');
            $mock->shouldNotReceive('manage');
        });
        $this->withSession($this->adminSession())->getJson('/admin/users?q=target')->assertForbidden();
        $this->withSession($this->adminSession())->post('/admin/users', ['username' => 'target', 'action' => 'enable', 'confirm_action' => 1])->assertForbidden();
        $this->withSession($this->adminSession())->post('/admin/users', $this->deleteInput())->assertForbidden();
    }

    public function test_enabled_management_renders_active_controls_and_applies_authorized_changes(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($input) => $input['Username'] === 'admin-user'))->andReturn(new Result([
            'Username' => 'admin-user', 'Enabled' => true, 'UserStatus' => 'CONFIRMED',
            'UserAttributes' => [['Name' => 'custom:user_role', 'Value' => 'administrator']],
        ]));
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($input) => $input['Username'] === 'target'))->andReturn(new Result(['Username' => 'target', 'Enabled' => false, 'UserStatus' => 'CONFIRMED']));
        $client->shouldNotReceive('listUsers');
        $client->shouldReceive('adminEnableUser')->once()->with(\Mockery::on(fn ($input) => $input['Username'] === 'target'))->andReturn(new Result);
        $this->withSession($this->adminSession())->get('/admin/users?username=target')->assertOk()->assertDontSee('Read-only mode')->assertDontSee('<fieldset disabled', false)->assertSee('Apply action')->assertSee('Delete user')->assertSee('Type <strong>target</strong> to confirm', false);
        $this->withSession($this->adminSession())->post('/admin/users', ['username' => 'target', 'action' => 'enable', 'confirm_action' => 1, 'field' => 'username', 'q' => 'tar'])->assertRedirect(route('portal.admin.users', ['field' => 'username', 'q' => 'tar', 'username' => 'target']))->assertSessionHas('portal.notice', 'User updated successfully.');
    }

    public function test_load_more_uses_the_same_filters_and_returns_only_the_next_batch(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldReceive('search')->with('username', 'target', 'opaque-next-batch', false)->once()->andReturn([
                'Users' => [['Username' => 'target-two', 'Enabled' => true, 'UserStatus' => 'CONFIRMED']],
            ]);
        });
        $response = $this->withSession($this->adminSession())->getJson('/admin/users?field=username&q=target&cursor=opaque-next-batch')
            ->assertOk()->assertJsonPath('cursor', null)->assertJsonPath('count', 1)->assertJsonPath('has_more', false);
        $this->assertStringContainsString('data-user-row="target-two"', $response->json('rows'));
        $this->assertStringNotContainsString('cursor=', $response->json('rows'));
        $this->assertStringNotContainsString('data-load-more', $response->json('html'));
    }

    public function test_empty_batch_keeps_load_more_when_the_directory_has_another_cursor(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldReceive('search')->with('email', '', null, false)->andReturn(['Users' => [], 'PaginationToken' => 'next']);
        });
        $this->withSession($this->adminSession())->get('/admin/users')->assertOk()->assertSee('Load more')->assertDontSee('Next page');
        $this->withSession($this->adminSession())->getJson('/admin/users')->assertOk()->assertJsonPath('count', 0)->assertJsonPath('has_more', true)->assertJsonPath('cursor', 'next');
    }

    public function test_missing_profile_returns_not_found_without_listing_users(): void
    {
        $this->mock(CognitoDirectory::class, function ($mock) {
            $mock->shouldReceive('get')->with('admin-user')->andReturn(['Enabled' => true]);
            $mock->shouldReceive('isAdministrator')->andReturn(true);
            $mock->shouldReceive('get')->with('missing')->andReturn(null);
            $mock->shouldNotReceive('search');
        });
        $this->withSession($this->adminSession())->get('/admin/users?username=missing')->assertNotFound();
    }

    private function deleteInput(array $overrides = []): array
    {
        return array_replace([
            'username' => 'target', 'action' => 'delete', 'confirm_action' => 1,
            'delete_confirmation' => 'target', 'user_subject' => '123e4567-e89b-42d3-a456-426614174000',
        ], $overrides);
    }

    private function adminClient(): CognitoIdentityProviderClient
    {
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($input) => $input['Username'] === 'admin-user'))->andReturn(new Result([
            'Username' => 'admin-user', 'Enabled' => true, 'UserStatus' => 'CONFIRMED',
            'UserAttributes' => [['Name' => 'custom:user_role', 'Value' => 'administrator']],
        ]));

        return $client;
    }

    public function test_delete_requires_exact_username_subject_and_action_confirmation(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->adminClient();
        $client->shouldNotReceive('adminDeleteUser');
        foreach ([['delete_confirmation' => null], ['delete_confirmation' => 'TARGET'], ['user_subject' => null], ['confirm_action' => 0]] as $invalid) {
            $this->withSession($this->adminSession())->post('/admin/users', $this->deleteInput($invalid))->assertSessionHasErrors(array_key_first($invalid));
        }
    }

    public function test_confirmed_delete_calls_sdk_once_and_returns_to_the_filtered_list(): void
    {
        config(['sso.management_writes_enabled' => true]);
        Log::spy();
        $client = $this->adminClient();
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($input) => $input['Username'] === 'target'))->once()->andReturn(new Result([
            'Username' => 'target', 'UserAttributes' => [['Name' => 'sub', 'Value' => $this->deleteInput()['user_subject']]],
        ]));
        $client->shouldReceive('adminDeleteUser')->once()->with(['UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => 'target'])->andReturn(new Result);
        $this->withSession($this->adminSession())->post('/admin/users', $this->deleteInput(['field' => 'username', 'q' => 'tar', 'cursor' => 'old-batch', 'actor_username' => 'forged']))
            ->assertRedirect(route('portal.admin.users', ['field' => 'username', 'q' => 'tar']))->assertSessionHas('portal.notice', 'User deleted successfully.');
        Log::shouldHaveReceived('notice')->with('portal.user_management', ['actor' => 'admin-user', 'target' => 'target', 'action' => 'delete', 'outcome' => 'succeeded'])->once();
    }

    public function test_delete_cannot_target_the_signed_in_admin_even_via_an_alias(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->adminClient();
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($input) => $input['Username'] === 'admin@example.com'))->andReturn(new Result(['Username' => 'ADMIN-USER']));
        $client->shouldNotReceive('adminDeleteUser');
        $this->withSession($this->adminSession())->post('/admin/users', $this->deleteInput(['username' => 'admin-user', 'delete_confirmation' => 'admin-user']))->assertSessionHasErrors('action');
        $this->withSession($this->adminSession())->post('/admin/users', $this->deleteInput(['username' => 'admin@example.com', 'delete_confirmation' => 'admin@example.com']))->assertSessionHasErrors(['action' => 'You cannot delete your own account.']);
        $this->withSession($this->adminSession())->get('/admin/users?username=admin-user')->assertOk()->assertSee('You cannot delete your own account.');
    }

    public function test_delete_rejects_an_account_recreated_since_its_profile_was_opened(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->adminClient();
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($input) => $input['Username'] === 'target'))->andReturn(new Result([
            'Username' => 'target', 'UserAttributes' => [['Name' => 'sub', 'Value' => '123e4567-e89b-42d3-a456-426614174001']],
        ]));
        $client->shouldNotReceive('adminDeleteUser');
        $this->withSession($this->adminSession())->post('/admin/users', $this->deleteInput())->assertSessionHasErrors('action')->assertSessionMissing('portal.notice');
    }

    public function test_read_only_switch_blocks_deletion_in_the_service(): void
    {
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldNotReceive('adminDeleteUser');
        $this->expectExceptionMessage('User management is currently read-only');
        (new CognitoDirectory($client))->manage('target', 'delete', $this->deleteInput(['actor_username' => 'admin-user']));
    }

    public function test_failed_sdk_deletion_reports_an_error_without_success_notice(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->adminClient();
        $client->shouldReceive('adminGetUser')->with(\Mockery::on(fn ($input) => $input['Username'] === 'target'))->andReturn(new Result([
            'Username' => 'target', 'UserAttributes' => [['Name' => 'sub', 'Value' => $this->deleteInput()['user_subject']]],
        ]));
        $client->shouldReceive('adminDeleteUser')->once()->andThrow(new AwsException('Denied', new Command('AdminDeleteUser'), ['code' => 'AccessDeniedException']));
        $this->withSession($this->adminSession())->post('/admin/users', $this->deleteInput())->assertSessionHasErrors('action')->assertSessionMissing('portal.notice');
    }

    public function test_confirmed_row_action_returns_to_the_filtered_list(): void
    {
        config(['sso.management_writes_enabled' => true]);
        $client = $this->adminClient();
        $client->shouldReceive('adminDisableUser')->once()->with(\Mockery::on(fn ($input) => $input['Username'] === 'target'))->andReturn(new Result);
        $this->withSession($this->adminSession())->post('/admin/users', [
            'username' => 'target', 'action' => 'disable', 'confirm_action' => 1,
            'return_to' => 'list', 'field' => 'email', 'q' => '@domain.com',
        ])->assertRedirect(route('portal.admin.users', ['field' => 'email', 'q' => '@domain.com']))->assertSessionHas('portal.notice', 'User updated successfully.');
    }

    public function test_row_actions_cannot_supply_an_arbitrary_return_destination(): void
    {
        $client = $this->adminClient();
        $client->shouldNotReceive('adminDisableUser');
        $this->withSession($this->adminSession())->post('/admin/users', [
            'username' => 'target', 'action' => 'disable', 'confirm_action' => 1, 'return_to' => 'https://other.example',
        ])->assertSessionHasErrors('return_to');
    }
}
