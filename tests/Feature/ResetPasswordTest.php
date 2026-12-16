<?php

namespace Tests\Feature;

use App\Services\CognitoDirectory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResetPasswordTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cognito.region' => 'eu-west-2', 'services.cognito.client_id' => 'test-client']);
        $directory = $this->mock(CognitoDirectory::class);
        $directory->shouldReceive('resolvePasswordResetUsername')->andReturnUsing(fn ($identifier) => $identifier)->byDefault();
        $directory->shouldReceive('migrationPasswordPolicy')->andReturn([
            'minimum_length' => 12, 'uppercase' => true, 'lowercase' => true, 'numbers' => true, 'symbols' => true,
        ]);
    }

    private function input(array $overrides = []): array
    {
        return array_replace([
            'email' => 'person@example.com', 'code' => '123456',
            'password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!',
        ], $overrides);
    }

    private function assertRetained(array $input, string $errorField): void
    {
        $response = $this->post('/reset-password', $input);
        $response->assertStatus(422)->assertViewIs('portal.index')
            ->assertViewHas('errors', fn ($errors) => $errors->has($errorField))
            ->assertHeader('Cache-Control', 'no-store, private');
        foreach ($input as $value) {
            $response->assertSee('value="'.e($value).'"', false);
        }
        $response->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation')
            ->assertSessionMissing('_old_input.code');
    }

    public function test_reset_page_shows_the_pool_password_requirements(): void
    {
        $this->get('/reset-password')->assertOk()->assertSee('Choose a strong password')
            ->assertSee('At least 12 characters')->assertSee('An uppercase letter')
            ->assertSee('A lowercase letter')->assertSee('A number')->assertSee('A symbol');
    }

    #[DataProvider('weakPasswords')]
    public function test_weak_password_keeps_every_field_without_calling_cognito(string $password): void
    {
        $this->assertRetained($this->input(['password' => $password, 'password_confirmation' => $password]), 'password');
        Http::assertNothingSent();
    }

    public static function weakPasswords(): array
    {
        return [['weak'], ['lowercase123!'], ['UPPERCASE123!'], ['WithoutNumbers!'], ['WithoutSymbols123'], ['Password123中文'], ['Password123！'], ['Password123£'], [' Password123!'], ['Password123! ']];
    }

    public function test_unicode_is_preserved_with_each_cognito_symbol(): void
    {
        Http::fake(['*' => Http::response([])]);
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach (array_map('chr', range(33, 126)) as $symbol) {
            if (ctype_alnum($symbol)) {
                continue;
            }
            $password = 'Password123中文'.$symbol;
            $this->post('/reset-password', $this->input(['password' => $password, 'password_confirmation' => $password]))
                ->assertRedirect();
            Http::assertSent(fn ($request) => $request['Password'] === $password);
        }
    }

    public function test_mismatched_confirmation_keeps_both_entered_passwords(): void
    {
        $this->assertRetained($this->input(['password_confirmation' => 'DifferentPassword123!']), 'password');
        Http::assertNothingSent();
    }

    public function test_cognito_policy_error_is_attached_to_password_and_keeps_all_fields(): void
    {
        Http::fake(['*' => Http::response(['__type' => 'InvalidPasswordException'], 400)]);
        $this->assertRetained($this->input(), 'password');
        Http::assertSentCount(1);
    }

    public function test_invalid_reset_code_keeps_all_fields(): void
    {
        Http::fake(['*' => Http::response(['__type' => 'CodeMismatchException'], 400)]);
        $this->assertRetained($this->input(), 'code');
    }

    public function test_successful_reset_still_redirects_to_sign_in(): void
    {
        Http::fake(['*' => Http::response([])]);
        $this->post('/reset-password', $this->input())->assertRedirect()
            ->assertSessionHas('portal.notice', 'Password updated successfully. Please sign in.');
        Http::assertSent(fn ($request) => $request->header('X-Amz-Target')[0] === 'AWSCognitoIdentityProviderService.ConfirmForgotPassword'
            && $request['Password'] === 'NewPassword123!' && $request['ConfirmationCode'] === '123456');
    }

    private function journey(int $seconds): string
    {
        $id = str_repeat('a', 32);
        $context = ['request_id' => $id, 'consumer' => 'cloud', 'expires_at' => time() + $seconds];
        $this->withSession(['portal.journeys' => [$id => $context], 'portal.authorization' => $context]);

        return $id;
    }

    public function test_expired_application_request_allows_reset_without_resuming_redirect(): void
    {
        Http::fake(['*' => Http::response([])]);
        $id = $this->journey(-1);
        $this->post('/reset-password', $this->input(['portal_request' => $id]))
            ->assertRedirect(route('portal.login', ['portal_request' => 'direct', 'email' => 'person@example.com']))
            ->assertSessionMissing('portal.authorization')
            ->assertSessionHas('portal.notice', fn ($notice) => str_contains($notice, 'return to the application'));
        Http::assertSent(fn ($request) => str_ends_with($request->header('X-Amz-Target')[0], '.ConfirmForgotPassword'));
    }

    public function test_expired_request_still_requires_a_valid_reset_code(): void
    {
        Http::fake(['*' => Http::response(['__type' => 'CodeMismatchException'], 400)]);
        $this->post('/reset-password', $this->input(['portal_request' => $this->journey(-1)]))
            ->assertStatus(422)->assertViewHas('errors', fn ($errors) => $errors->has('code'))
            ->assertViewHas('portalContext', fn ($context) => $context['portal_request'] === 'direct');
    }

    public function test_valid_request_is_preserved_after_reset(): void
    {
        Http::fake(['*' => Http::response([])]);
        $id = $this->journey(300);
        $this->post('/reset-password', $this->input(['portal_request' => $id]))
            ->assertRedirect(route('portal.login', ['portal_request' => $id, 'email' => 'person@example.com']));
    }

    public function test_expired_request_only_falls_back_to_direct_for_recovery_pages(): void
    {
        $id = $this->journey(-1);
        foreach (['forgot-password', 'reset-password'] as $page) {
            $this->get('/'.$page.'?portal_request='.$id)->assertOk()->assertSessionMissing('portal.authorization');
        }
        $this->get('/login?portal_request='.$id)->assertStatus(400);
    }
}
