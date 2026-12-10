<?php

namespace App\Services;

use App\Exceptions\CognitoException;
use App\Exceptions\MigrationPasswordRequiredException;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class CognitoDirectory
{
    public function __construct(private readonly CognitoIdentityProviderClient $client) {}

    public function get(string $username): ?array
    {
        try {
            return $this->client->adminGetUser(['UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => $username])->toArray();
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() === 'UserNotFoundException') {
                return null;
            }
            throw new RuntimeException('The user directory is unavailable. Please try again.');
        }
    }

    public function search(string $field = 'email', string $query = '', ?string $cursor = null, bool $exact = false): array
    {
        if (! in_array($field, ['email', 'username', 'preferred_username', 'given_name', 'family_name', 'sub'], true)) {
            throw new RuntimeException('Unsupported search field.');
        }
        $input = ['UserPoolId' => config('services.cognito.user_pool_id'), 'Limit' => 30];
        if ($query !== '') {
            $input['Filter'] = $field.($exact ? ' = ' : ' ^= ').'"'.addcslashes($query, '\\"').'"';
        }
        if ($cursor) {
            $input['PaginationToken'] = $cursor;
        }
        try {
            if ($field === 'email' && $query !== '' && ! $exact) {
                return $this->searchEmailContains($query, $cursor);
            }

            return $this->client->listUsers($input)->toArray();
        } catch (AwsException) {
            throw new RuntimeException('The user search could not be completed. Please try again.');
        }
    }

    private function searchEmailContains(string $query, ?string $cursor): array
    {
        $users = [];
        // Cognito only supports exact/prefix filters. Scan bounded batches for
        // substring matches, preserving the source cursor without skipping users.
        for ($batch = 0; $batch < 10; $batch++) {
            $input = ['UserPoolId' => config('services.cognito.user_pool_id'), 'Limit' => 30 - count($users)];
            if ($cursor) {
                $input['PaginationToken'] = $cursor;
            }
            $page = $this->client->listUsers($input)->toArray();
            foreach ($page['Users'] ?? [] as $user) {
                $email = $this->attributes($user)['email'] ?? '';
                if (mb_stripos($email, $query) !== false) {
                    $users[] = $user;
                }
            }
            $cursor = $page['PaginationToken'] ?? null;
            if (! $cursor || count($users) >= 30) {
                break;
            }
        }

        return ['Users' => $users, 'PaginationToken' => $cursor];
    }

    public function attributes(array $user): array
    {
        return array_column($user['UserAttributes'] ?? $user['Attributes'] ?? [], 'Value', 'Name');
    }

    public function roles(): array
    {
        $poolId = (string) config('services.cognito.user_pool_id');

        return Cache::remember('cognito.directory.roles.'.sha1($poolId), now()->addMinutes(10), function () use ($poolId): array {
            $roles = [];
            $cursor = null;
            do {
                $input = ['UserPoolId' => $poolId, 'Limit' => 60];
                if ($cursor) {
                    $input['PaginationToken'] = $cursor;
                }
                $page = $this->client->listUsers($input)->toArray();
                foreach ($page['Users'] ?? [] as $user) {
                    $role = trim((string) ($this->attributes($user)['custom:user_role'] ?? ''));
                    if ($role !== '') {
                        $roles[] = $role;
                    }
                }
                $cursor = $page['PaginationToken'] ?? null;
            } while ($cursor);

            $roles = array_values(array_unique($roles, SORT_STRING));
            natcasesort($roles);

            return array_values($roles);
        });
    }

    public function isAdministrator(array $user): bool
    {
        if (! ($user['Enabled'] ?? false) || ! in_array($user['UserStatus'] ?? '', ['CONFIRMED', 'EXTERNAL_PROVIDER'], true)) {
            return false;
        }
        $attributes = $this->attributes($user);
        foreach (config('sso.admin_role_attributes') as $name) {
            if (in_array(strtolower(trim($attributes[$name] ?? '')), config('sso.management_roles'), true)) {
                return true;
            }
        }

        return false;
    }

    public static function canManagePasswords(array $user): bool
    {
        if (! ($user['Enabled'] ?? false) || ! in_array($user['UserStatus'] ?? '', ['CONFIRMED', 'EXTERNAL_PROVIDER'], true)) {
            return false;
        }
        $attributes = array_column($user['UserAttributes'] ?? [], 'Value', 'Name');
        foreach (config('sso.admin_role_attributes') as $name) {
            if (in_array(strtolower(trim((string) ($attributes[$name] ?? ''))), ['admin', 'administrator'], true)) {
                return true;
            }
        }

        return false;
    }

    public function hasIdentity(string $identifier): bool
    {
        return $this->resolveUsername($identifier) !== null;
    }

    public function resolveUsername(string $identifier, ?string $expectedEmail = null): ?string
    {
        if ($user = $this->get($identifier)) {
            if ($expectedEmail !== null && strcasecmp($this->attributes($user)['email'] ?? '', $expectedEmail) !== 0) {
                return null;
            }

            return $user['Username'] ?? $identifier;
        }
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $page = $this->search('email', strtolower($identifier), null, true);
        } else {
            $page = $this->search('preferred_username', $identifier, null, true);
        }

        if (count($page['Users'] ?? []) > 1 || ! empty($page['PaginationToken'])) {
            throw new RuntimeException('More than one account matches this identifier. Please contact support.');
        }

        $user = $page['Users'][0] ?? null;
        if ($user && $expectedEmail !== null && strcasecmp($this->attributes($user)['email'] ?? '', $expectedEmail) !== 0) {
            return null;
        }

        return $user['Username'] ?? null;
    }

    public static function federatedProvider(array $user): ?string
    {
        $attributes = array_column($user['UserAttributes'] ?? $user['Attributes'] ?? [], 'Value', 'Name');
        $identities = json_decode($attributes['identities'] ?? '[]', true);
        foreach (is_array($identities) ? $identities : [] as $identity) {
            if (isset($identity['providerName'], $identity['userId'])
                && strcasecmp($user['Username'], $identity['providerName'].'_'.$identity['userId']) === 0) {
                return $identity['providerName'];
            }
        }

        return ($user['UserStatus'] ?? '') === 'EXTERNAL_PROVIDER'
            ? explode('_', $user['Username'], 2)[0]
            : null;
    }

    public function resolvePasswordResetUsername(string $identifier): ?string
    {
        $matches = [];
        if ($user = $this->get($identifier)) {
            if (self::federatedProvider($user) === null) {
                return $user['Username'];
            }
            $matches[$user['Username']] = $user;
        }

        $field = filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'preferred_username';
        $query = $field === 'email' ? strtolower($identifier) : $identifier;
        if ($matches === [] || $field === 'email') {
            $cursor = null;
            do {
                $page = $this->search($field, $query, $cursor, true);
                foreach ($page['Users'] ?? [] as $user) {
                    $matches[$user['Username']] ??= $user;
                }
                $cursor = $page['PaginationToken'] ?? null;
            } while ($cursor);
        }

        $native = array_values(array_filter($matches, fn ($user) => self::federatedProvider($user) === null));
        if (count($native) > 1) {
            throw new RuntimeException('More than one password account matches this email or username. Enter your account’s exact username to reset its password.');
        }
        if ($native !== []) {
            return $native[0]['Username'];
        }
        if ($matches === []) {
            return null;
        }

        $labels = [];
        foreach (config('services.cognito.social_providers', []) as $provider) {
            $labels[strtolower($provider['identity_provider'])] = $provider['label'];
        }
        $providers = array_unique(array_filter(array_map(fn ($user) => $labels[strtolower(self::federatedProvider($user))] ?? null, $matches)));
        $method = $providers === [] ? 'your existing social sign-in provider' : implode(' or ', $providers);

        throw new RuntimeException('This account uses social sign-in. Continue with '.$method.', or register with this email address to create a password account.');
    }

    /** Only account creation may allocate a new name; existing-account flows use resolveUsername. */
    public function createWithUniqueUsername(string $base, callable $create): string
    {
        for ($attempt = 1; $attempt <= 100; $attempt++) {
            $suffix = $attempt === 1 ? '' : '_'.$attempt;
            $username = mb_substr($base, 0, 128 - strlen($suffix)).$suffix;
            if ($this->hasIdentity($username)) {
                continue;
            }
            try {
                $create($username);

                return $username;
            } catch (AwsException|CognitoException $exception) {
                $type = $exception instanceof AwsException ? $exception->getAwsErrorCode() : $exception->awsType;
                if (preg_match('/(?:^|[#.])UsernameExistsException(?::.*)?$/', (string) $type)) {
                    continue;
                }
                throw $exception;
            }
        }

        throw new RuntimeException('A unique username could not be created. Please contact support.');
    }

    public function manage(string $username, string $action, array $input = []): void
    {
        $this->assertWritesEnabled();
        if ($action === 'verify_email') {
            $this->verifyEmail($username, $input);

            return;
        }
        $operation = match ($action) {
            'confirm' => 'adminConfirmSignUp', 'enable' => 'adminEnableUser', 'disable' => 'adminDisableUser',
            'sign_out' => 'adminUserGlobalSignOut', 'set_password' => 'adminSetUserPassword',
            'delete' => 'adminDeleteUser',
            default => throw new RuntimeException('Unsupported user management action.'),
        };
        if ($action === 'confirm') {
            $target = $this->get($username);
            if (($target['UserStatus'] ?? null) === 'FORCE_CHANGE_PASSWORD') {
                throw new RuntimeException('This account needs a new password, not sign-up confirmation. The user must sign in with their temporary password and choose a new one, or a full administrator can set a permanent password.');
            }
            if (! $target || ($target['UserStatus'] ?? null) !== 'UNCONFIRMED') {
                throw new RuntimeException('Only an unconfirmed registration can be confirmed with this action.');
            }
        }
        if ($action === 'delete') {
            $target = $this->get($username);
            if (! $target) {
                throw new RuntimeException('This user no longer exists.');
            }
            $actor = $input['actor_username'] ?? '';
            if (! is_string($actor) || $actor === '' || strcasecmp($target['Username'], $actor) === 0) {
                throw new RuntimeException('You cannot delete your own account.');
            }
            $subject = $this->attributes($target)['sub'] ?? '';
            if ($target['Username'] !== $username || ($input['delete_confirmation'] ?? null) !== $username || $subject === '' || ($input['user_subject'] ?? null) !== $subject) {
                throw new RuntimeException('The account or deletion confirmation has changed. Reopen the profile and type its exact username to confirm.');
            }
        }
        $parameters = ['UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => $username];
        if ($action === 'set_password') {
            $actorUsername = $input['actor_username'] ?? null;
            $actor = is_string($actorUsername) && $actorUsername !== '' ? $this->get($actorUsername) : null;
            if (! $actor || ! self::canManagePasswords($actor)) {
                throw new RuntimeException('Only a full administrator can set user passwords.');
            }
            $parameters['Password'] = $input['password'];
            $parameters['Permanent'] = ! ($input['temporary'] ?? false);
        }
        $this->call($operation, $parameters, [
            'InvalidPasswordException' => 'The password does not meet the pool password policy.',
            'UserNotFoundException' => 'This user no longer exists.',
            'NotAuthorizedException' => 'This action is not available for the user’s current status.',
        ]);
    }

    private function verifyEmail(string $username, array $input): void
    {
        $actorUsername = $input['actor_username'] ?? null;
        $actor = is_string($actorUsername) && $actorUsername !== '' ? $this->get($actorUsername) : null;
        if (! $actor || ! $this->isAdministrator($actor)) {
            throw new RuntimeException('Administrator or Ops access is required to verify an email address.');
        }

        $target = $this->get($username);
        if ($target === null) {
            throw new RuntimeException('This user no longer exists.');
        }
        $attributes = $this->attributes($target);
        $email = $attributes['email'] ?? '';
        $subject = $attributes['sub'] ?? '';
        if (($target['Username'] ?? null) !== $username || $subject === '' || ($input['user_subject'] ?? null) !== $subject
            || ! filter_var($email, FILTER_VALIDATE_EMAIL) || ($input['verification_email'] ?? null) !== $email) {
            throw new RuntimeException('The account or email address has changed. Refresh the user and confirm the current address.');
        }
        if (($attributes['email_verified'] ?? null) === 'true') {
            return;
        }

        $this->call('adminUpdateUserAttributes', [
            'UserPoolId' => config('services.cognito.user_pool_id'),
            'Username' => $target['Username'],
            'UserAttributes' => [['Name' => 'email_verified', 'Value' => 'true']],
        ], [
            'AliasExistsException' => 'This email address is already in use by another sign-in account.',
            'UserNotFoundException' => 'This user no longer exists.',
        ]);
    }

    public function updateAttributes(string $username, array $attributes, string $actorRole): void
    {
        $this->assertWritesEnabled();
        $allowed = ['email', 'given_name', 'family_name', 'phone_number', 'custom:user_role'];
        $attributes = array_filter($attributes, fn ($value, $name) => in_array($name, $allowed, true) && is_string($value), ARRAY_FILTER_USE_BOTH);
        $this->assertRoleAuthority($actorRole, $attributes['custom:user_role'] ?? null);
        $this->call('adminUpdateUserAttributes', ['UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => $username,
            'UserAttributes' => collect($attributes)->map(fn ($value, $name) => ['Name' => $name, 'Value' => $value])->values()->all()]);
    }

    public function createUser(array $input, string $actorRole): string
    {
        $this->assertWritesEnabled();
        $this->assertRoleAuthority($actorRole, $input['role'] ?? null);
        $attributes = collect(['email' => $input['email'], 'given_name' => $input['given_name'] ?? null, 'family_name' => $input['family_name'] ?? null,
            'phone_number' => $input['phone_number'] ?? null, 'custom:user_role' => $input['role'] ?? null])->filter(fn ($value) => is_string($value) && $value !== '')
            ->map(fn ($value, $name) => ['Name' => $name, 'Value' => $value])->values()->all();
        $username = $input['username'];
        try {
            $this->client->adminCreateUser([
                'UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => $username, 'TemporaryPassword' => $input['password'],
                'MessageAction' => 'SUPPRESS', 'ForceAliasCreation' => false, 'UserAttributes' => $attributes,
            ]);
        } catch (AwsException $exception) {
            throw new RuntimeException(match ($exception->getAwsErrorCode()) {
                'UsernameExistsException' => 'This username is already taken. Please choose another username.',
                'AccessDeniedException' => 'The portal’s AWS credentials do not allow this action.',
                'AliasExistsException' => 'This email address is already in use. Please use the existing account.',
                default => 'The user could not be created. Please try again.',
            });
        }
        if (! ($input['temporary'] ?? false)) {
            $this->call('adminSetUserPassword', ['UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => $username, 'Password' => $input['password'], 'Permanent' => true]);
        }

        return $username;
    }

    private function assertWritesEnabled(): void
    {
        if (! config('sso.management_writes_enabled')) {
            throw new RuntimeException('User management is currently read-only. Writes must be enabled by the portal operator.');
        }
    }

    private function assertRoleAuthority(string $actorRole, ?string $assignedRole): void
    {
        if (in_array(strtolower(trim((string) $assignedRole)), ['admin', 'administrator'], true) && ! in_array(strtolower(trim($actorRole)), ['admin', 'administrator'], true)) {
            throw new RuntimeException('Only an administrator can assign an admin or administrator role.');
        }
    }

    private function call(string $operation, array $parameters, array $errorMessages = []): void
    {
        try {
            $this->client->$operation($parameters);
        } catch (AwsException $e) {
            throw new RuntimeException($errorMessages[$e->getAwsErrorCode()] ?? match ($e->getAwsErrorCode()) {
                'AccessDeniedException' => 'The portal’s AWS credentials do not allow this action.',
                default => 'The user update could not be completed. Refresh the user and try again.',
            });
        }
    }

    public function provision(array $identity, string $password): string
    {
        if (! config('migration.enabled') || ! config('sso.management_writes_enabled')) {
            throw new RuntimeException('Migration writes are disabled.');
        }

        return $this->createMigratedUser($identity, $password, 'Account migration could not be completed. Please contact support.');
    }

    public function provisionForPasswordRecovery(array $identity): string
    {
        if (! config('migration.password_recovery_enabled')) {
            throw new RuntimeException('Legacy password recovery is disabled.');
        }
        // The user proves control of the destination address by completing the
        // Cognito reset challenge; no legacy password or role is transferred.
        $password = bin2hex(random_bytes(32)).'Aa!';

        return $this->createMigratedUser($identity, $password, 'Legacy password recovery could not be completed. Please contact support.');
    }

    public function migrationPasswordPolicy(): array
    {
        $poolId = (string) config('services.cognito.user_pool_id');
        $policy = [];
        if ($poolId !== '') {
            try {
                $key = 'portal.migration.password-policy.'.hash('sha256', config('services.cognito.region').':'.$poolId);
                $policy = Cache::remember($key, 300, fn () => $this->client->describeUserPool([
                    'UserPoolId' => $poolId,
                ])['UserPool']['Policies']['PasswordPolicy'] ?? []);
            } catch (AwsException $exception) {
                Log::error('portal.migration.password_policy.unavailable', ['aws_error' => $exception->getAwsErrorCode()]);
            }
        }

        return [
            'minimum_length' => max(8, (int) ($policy['MinimumLength'] ?? 8)),
            'uppercase' => (bool) ($policy['RequireUppercase'] ?? true),
            'lowercase' => (bool) ($policy['RequireLowercase'] ?? true),
            'numbers' => (bool) ($policy['RequireNumbers'] ?? true),
            'symbols' => (bool) ($policy['RequireSymbols'] ?? true),
        ];
    }

    private function createMigratedUser(array $identity, string $password, string $failureMessage): string
    {
        // A username collision belongs to another account; an existing email
        // still blocks provisioning so migration can never replace that account.
        if ($this->hasIdentity($identity['email'])) {
            throw new RuntimeException('An account already exists. Sign in to it or contact support.');
        }
        $username = $this->migrationUsername($identity);
        try {
            $username = $this->createWithUniqueUsername($username, function (string $candidate) use ($identity, $password, &$username) {
                $username = $candidate;
                $attributes = [
                    ['Name' => 'email', 'Value' => $identity['email']],
                    ['Name' => 'email_verified', 'Value' => 'true'],
                    ['Name' => 'given_name', 'Value' => $identity['given_name']],
                    ['Name' => 'family_name', 'Value' => $identity['family_name']],
                ];
                // Do not attach a taken legacy alias to the newly suffixed account.
                $preferred = $identity['preferred_username'] ?? '';
                if ($preferred !== '' && ($preferred === $candidate || ! $this->hasIdentity($preferred))) {
                    $attributes[] = ['Name' => 'preferred_username', 'Value' => $preferred];
                }
                $this->client->adminCreateUser([
                    'UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => $candidate,
                    'TemporaryPassword' => $password, 'MessageAction' => 'SUPPRESS', 'ForceAliasCreation' => false,
                    'UserAttributes' => $attributes,
                ]);
            });
        } catch (AwsException $exception) {
            throw $this->migrationFailure($exception, 'AdminCreateUser', $username, $failureMessage);
        }
        // Password setting is deliberately outside the retry callback: creation
        // has succeeded and a partial failure must never create another account.
        try {
            $this->client->adminSetUserPassword([
                'UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => $username,
                'Password' => $password, 'Permanent' => true,
            ]);
        } catch (AwsException $exception) {
            throw $this->migrationFailure($exception, 'AdminSetUserPassword', $username, $failureMessage);
        }

        return $username;
    }

    private function migrationFailure(AwsException $exception, string $operation, string $username, string $fallback): RuntimeException
    {
        // Never log the exception or request: they can contain passwords and attributes.
        Log::error('portal.migration.failed', [
            'operation' => $operation,
            'aws_error' => $exception->getAwsErrorCode(),
            'aws_request_id' => $exception->getAwsRequestId(),
            'username_hash' => hash('sha256', $username),
            'account_created' => $operation === 'AdminSetUserPassword',
        ]);

        // A failure after creation requires reconciliation, regardless of its cause.
        if ($operation === 'AdminSetUserPassword') {
            return new RuntimeException($fallback);
        }
        $code = $exception->getAwsErrorCode();
        $invalidTemporaryPassword = $code === 'InvalidParameterException'
            && preg_match('/\bvalue at [\'"]temporaryPassword[\'"]/i', (string) $exception->getAwsErrorMessage()) === 1;
        if ($code === 'InvalidPasswordException' || $invalidTemporaryPassword) {
            return new MigrationPasswordRequiredException;
        }

        return new RuntimeException(match ($code) {
            'AccessDeniedException', 'NotAuthorizedException' => 'The portal’s AWS credentials do not allow account migration. Please contact support.',
            default => $fallback,
        });
    }

    private function migrationUsername(array $identity): string
    {
        if (! filter_var($identity['username'], FILTER_VALIDATE_EMAIL)) {
            return $identity['username'];
        }

        $parts = [];
        foreach (['given_name', 'family_name'] as $attribute) {
            $part = preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($identity[$attribute])));
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        // Reserve space for numeric suffixes within Cognito's username limit.
        return substr(implode('.', $parts) ?: 'user', 0, 120);
    }
}
