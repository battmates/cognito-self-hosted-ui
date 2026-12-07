<?php

namespace Tests\Feature;

use App\Exceptions\CognitoException;
use App\Services\CognitoDirectory;
use App\Services\CognitoIdentityService;
use App\Services\LegacyMigrationService;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\Result;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CognitoUsernameTest extends TestCase
{
    public static function signupStatuses(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('signupStatuses')]
    public function test_signup_keeps_the_chosen_username_and_carries_it_to_the_next_step(bool $confirmed): void
    {
        $directory = Mockery::mock(CognitoDirectory::class);
        $directory->shouldNotReceive('createWithUniqueUsername');
        $directory->shouldReceive('migrationPasswordPolicy')->andReturn([
            'minimum_length' => 8, 'uppercase' => true, 'lowercase' => true, 'numbers' => true, 'symbols' => true,
        ]);
        $this->instance(CognitoDirectory::class, $directory);
        Http::fake(['*' => Http::response(['UserConfirmed' => $confirmed])]);

        $this->post('/register', [
            'username' => 'person', 'email' => 'new@example.com', 'first_name' => 'New', 'last_name' => 'Person',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!', 'accept_policies' => '1',
        ])->assertRedirectContains(($confirmed ? 'email' : 'username').'=person');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['Username'] === 'person');
    }

    public static function existingAccountOperations(): array
    {
        return [['login', 'InitiateAuth'], ['confirm', 'ConfirmSignUp'], ['resend', 'ResendConfirmationCode'],
            ['forgot', 'ForgotPassword'], ['reset', 'ConfirmForgotPassword']];
    }

    #[DataProvider('existingAccountOperations')]
    public function test_existing_account_operations_resolve_aliases_even_with_migration_disabled(string $operation, string $target): void
    {
        config(['services.cognito.client_id' => 'client', 'services.cognito.client_secret' => 'secret']);
        $directory = $this->mock(CognitoDirectory::class);
        $method = in_array($operation, ['forgot', 'reset'], true) ? 'resolvePasswordResetUsername' : 'resolveUsername';
        $directory->shouldReceive($method)->once()->with('legacy-alias')->andReturn('person_2');
        $directory->shouldNotReceive('createWithUniqueUsername');
        Http::fake(['*' => Http::response(['ChallengeName' => 'SMS_MFA', 'Session' => 'challenge'])]);
        $identity = app(CognitoIdentityService::class);

        match ($operation) {
            'login' => $identity->login('legacy-alias', 'Password123!'),
            'confirm' => $identity->confirmRegistration('legacy-alias', '123456'),
            'resend' => $identity->resendConfirmation('legacy-alias'),
            'forgot' => $this->assertSame('person_2', $identity->startForgotPassword('legacy-alias')),
            'reset' => $identity->confirmForgotPassword('legacy-alias', '123456', 'Password123!'),
        };

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($target, $operation) {
            $input = $operation === 'login' ? $request['AuthParameters'] : $request->data();

            return $request->header('X-Amz-Target')[0] === 'AWSCognitoIdentityProviderService.'.$target
                && ($input['USERNAME'] ?? $input['Username']) === 'person_2'
                && ($input['SECRET_HASH'] ?? $input['SecretHash']) === base64_encode(hash_hmac('sha256', 'person_2client', 'secret', true));
        });
    }

    public function test_recovery_redirect_and_code_confirmation_keep_the_generated_username(): void
    {
        config(['migration.password_recovery_enabled' => true]);
        $directory = $this->mock(CognitoDirectory::class);
        $directory->shouldReceive('resolvePasswordResetUsername')->with('legacy-alias')->once()->andReturn(null);
        $directory->shouldReceive('resolvePasswordResetUsername')->with('person_2')->twice()->andReturn('person_2');
        $directory->shouldReceive('migrationPasswordPolicy')->andReturn(['minimum_length' => 8, 'uppercase' => false, 'lowercase' => false, 'numbers' => false, 'symbols' => false]);
        $this->mock(LegacyMigrationService::class)->shouldReceive('recoverForPasswordReset')->once()->with('legacy-alias')->andReturn('person_2');
        Http::fake(['*' => Http::response([])]);

        $response = $this->post('/forgot-password', ['email' => 'legacy-alias']);
        $response->assertRedirectContains('email=person_2');
        $this->get($response->headers->get('Location'))->assertOk()->assertSee('value="person_2"', false);
        $this->post('/reset-password', ['email' => 'person_2', 'code' => '123456', 'password' => 'Password123!', 'password_confirmation' => 'Password123!'])->assertRedirect();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->header('X-Amz-Target')[0] === 'AWSCognitoIdentityProviderService.ConfirmForgotPassword' && $request['Username'] === 'person_2');
    }

    public static function creationPaths(): array
    {
        return [['migration'], ['recovery']];
    }

    #[DataProvider('creationPaths')]
    public function test_migration_creation_paths_suffix_normal_usernames_and_set_only_the_new_accounts_password(string $path): void
    {
        config(['migration.enabled' => true, 'migration.password_recovery_enabled' => true, 'sso.management_writes_enabled' => true]);
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $directory = Mockery::mock(CognitoDirectory::class, [$client])->makePartial();
        $directory->shouldReceive('hasIdentity')->with('person@example.com')->andReturn(false);
        $directory->shouldReceive('hasIdentity')->with('person')->andReturn(true);
        $directory->shouldReceive('hasIdentity')->with('person_2')->andReturn(false);
        $directory->shouldReceive('hasIdentity')->with('person_3')->andReturn(false);
        $client->shouldReceive('adminCreateUser')->once()->with(Mockery::on(fn ($input) => $input['Username'] === 'person_2'))
            ->andThrow(new AwsException('Taken concurrently', new Command('AdminCreateUser'), ['code' => 'UsernameExistsException']));
        $client->shouldReceive('adminCreateUser')->once()->with(Mockery::on(function ($input) {
            $attributes = array_column($input['UserAttributes'], 'Value', 'Name');

            return $input['Username'] === 'person_3' && $input['ForceAliasCreation'] === false && ! isset($attributes['preferred_username']);
        }))->andReturn(new Result);
        $client->shouldReceive('adminSetUserPassword')->once()->with(Mockery::on(fn ($input) => $input['Username'] === 'person_3' && $input['Permanent']))->andReturn(new Result);
        $identity = ['username' => 'person', 'email' => 'person@example.com', 'given_name' => 'Some', 'family_name' => 'Person', 'preferred_username' => 'person'];

        $username = match ($path) {
            'migration' => $directory->provision($identity, 'Password123!'),
            'recovery' => $directory->provisionForPasswordRecovery($identity),
        };
        $this->assertSame('person_3', $username);
    }

    public function test_username_collision_does_not_reuse_an_unrelated_legacy_account(): void
    {
        $client = $this->mock(CognitoIdentityProviderClient::class);
        $client->shouldReceive('adminGetUser')->once()->andReturn(new Result(['Username' => 'person', 'UserAttributes' => [['Name' => 'email', 'Value' => 'someone-else@example.com']]]));
        $this->assertNull((new CognitoDirectory($client))->resolveUsername('person', 'person@example.com'));
    }

    public function test_long_unicode_username_reserves_space_for_suffix_without_splitting_characters(): void
    {
        $directory = Mockery::mock(CognitoDirectory::class)->makePartial();
        $base = str_repeat('é', 128);
        $directory->shouldReceive('hasIdentity')->once()->with($base)->andReturn(true);
        $directory->shouldReceive('hasIdentity')->once()->with(str_repeat('é', 126).'_2')->andReturn(false);
        $created = null;
        $username = $directory->createWithUniqueUsername($base, function ($candidate) use (&$created) {
            $created = $candidate;
        });
        $this->assertSame($created, $username);
        $this->assertSame(128, mb_strlen($username));
        $this->assertTrue(mb_check_encoding($username, 'UTF-8'));
    }

    public function test_email_alias_conflicts_are_never_retried_during_creation(): void
    {
        $directory = Mockery::mock(CognitoDirectory::class)->makePartial();
        $directory->shouldReceive('hasIdentity')->once()->with('person')->andReturn(false);
        $this->expectException(CognitoException::class);
        $directory->createWithUniqueUsername('person', function () {
            throw new CognitoException('AliasExistsException', 'Email already in use.');
        });
    }

    public function test_exhausted_candidates_never_create_an_account(): void
    {
        $directory = Mockery::mock(CognitoDirectory::class)->makePartial();
        $directory->shouldReceive('hasIdentity')->times(100)->andReturn(true);
        $this->expectExceptionMessage('A unique username could not be created.');
        $directory->createWithUniqueUsername('person', fn () => $this->fail('All usernames are taken.'));
    }
}
