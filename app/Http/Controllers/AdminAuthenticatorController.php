<?php

namespace App\Http\Controllers;

use App\Services\CognitoDirectory;
use App\Services\CognitoIdentityService;
use App\Services\MfaRequirement;
use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminAuthenticatorController extends Controller
{
    public static function enabled(array $user): bool
    {
        return in_array('SOFTWARE_TOKEN_MFA', $user['UserMFASettingList'] ?? [], true);
    }

    public static function eligible(array $actor, array $target): bool
    {
        $attributes = array_column($target['UserAttributes'] ?? $target['Attributes'] ?? [], 'Value', 'Name');
        if (! CognitoDirectory::canManagePasswords($actor)) {
            foreach (config('sso.admin_role_attributes') as $field) {
                if (in_array(strtolower(trim($attributes[$field] ?? '')), config('sso.management_roles'), true)) {
                    return false;
                }
            }
        }

        return config('sso.management_writes_enabled')
            && ! empty($actor['Username']) && ! empty($target['Username'])
            && strcasecmp($actor['Username'], $target['Username']) !== 0
            && ! CognitoDirectory::federatedProvider($actor)
            && ! CognitoDirectory::federatedProvider($target)
            && ! empty($attributes['sub'])
            && ($attributes['email_verified'] ?? '') === 'true'
            && filter_var($attributes['email'] ?? '', FILTER_VALIDATE_EMAIL);
    }

    public function __invoke(Request $request, CognitoDirectory $directory, CognitoIdentityService $identity,
        CognitoIdentityProviderClient $client)
    {
        $policy = $request->routeIs('portal.admin.users.authenticator-policy');
        $value = $request->input('required');
        abort_if($policy && (! config('sso.mfa_policy') || ! in_array($value, ['true', 'false'], true)), 403);
        $actor = $request->attributes->get('portal.actor');
        $operator = $directory->attributes($actor)['sub'] ?? null;
        $name = $request->input('username');
        $subject = $request->input('subject');
        abort_unless($operator && $operator === $request->session()->get('auth.status.user.subject')
            && is_string($name) && is_string($subject) && $subject !== $operator, 403);

        $back = redirect()->route('portal.admin.users', ['username' => $name]);
        $audit = Log::build(['driver' => 'single', 'path' => storage_path('logs/mfa-resets.log')]);
        $context = ['operator' => $operator, 'target' => $subject, 'username' => $name];
        if ($policy) {
            $context['required'] = $value;
        }
        $audit->info($policy ? 'MFA requirement change requested' : 'Authenticator reset requested', $context);
        $target = $directory->get($name);
        abort_unless($target && self::eligible($actor, $target) && ($policy ? MfaRequirement::required($target) !== ($value === 'true') : self::enabled($target))
            && $target['Username'] === $name && $directory->attributes($target)['sub'] === $subject, 403);

        $password = $request->input('current_password');
        if (! $request->boolean('verified_identity') || ! is_string($password) || $password === '') {
            return $back->withErrors(['reset' => 'Verify the customer’s identity and enter your own password.']);
        }

        try {
            $result = $identity->loginWithCognito($actor['Username'], $password);
            if (($result['challenge']['name'] ?? '') === 'SELECT_MFA_TYPE') {
                $result = $identity->respondToChallenge($result['challenge'], ['code' => 'SOFTWARE_TOKEN_MFA'], []);
            }
            if (self::enabled($actor) && ($result['challenge']['name'] ?? '') !== 'SOFTWARE_TOKEN_MFA') {
                throw new \RuntimeException('Expected operator challenge.');
            }
            $code = $request->input('operator_code');
            if (($result['challenge']['name'] ?? '') === 'SOFTWARE_TOKEN_MFA' && is_string($code) && preg_match('/^[0-9]{6}$/D', $code)) {
                $result = $identity->respondToChallenge($result['challenge'], ['code' => $code], []);
            }
        } catch (Throwable) {
            $result = [];
        }
        if (($result['user']['subject'] ?? null) !== $operator || isset($result['challenge'])) {
            $audit->warning('Operator verification failed', $context);

            return $back->withErrors(['reset' => 'Could not verify your sign-in. Check your own password and authenticator code.']);
        }

        $fresh = $directory->get($actor['Username']);
        $current = $directory->get($name);
        abort_unless($fresh && $directory->isAdministrator($fresh) && ($directory->attributes($fresh)['sub'] ?? null) === $operator
            && $current && self::eligible($fresh, $current) && ($policy ? MfaRequirement::required($current) !== ($value === 'true') : self::enabled($current))
            && $current['Username'] === $name && $directory->attributes($current)['sub'] === $subject
            && $directory->attributes($current)['email'] === $directory->attributes($target)['email'], 403);

        if ($policy) {
            try {
                $client->adminUpdateUserAttributes([
                    'UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => $name,
                    'UserAttributes' => [['Name' => 'custom:mfa_required', 'Value' => $value]],
                ]);
            } catch (Throwable) {
                $audit->error('MFA requirement update unconfirmed', $context);

                return $back->withErrors(['reset' => 'Could not confirm the MFA requirement change. Check the account before retrying.']);
            }
            $audit->info('MFA requirement changed', $context);

            return $back->with('portal.notice', $value === 'true' ? 'Authenticator app now required.' : 'Authenticator app now optional. Existing enrolment is unchanged.');
        }

        try {
            $client->adminDeleteSoftwareToken(['UserPoolId' => config('services.cognito.user_pool_id'), 'Username' => $name]);
        } catch (Throwable) {
            $audit->error('Authenticator reset unconfirmed', $context);

            return $back->withErrors(['reset' => 'Cognito could not confirm the reset. Check the account before retrying.']);
        }
        $audit->info('Authenticator removed', $context);

        return $back->with('portal.notice', 'Authenticator app reset successfully.');
    }
}
