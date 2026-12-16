<?php

namespace App\Services;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class MfaRequirement
{
    public static function required(array $account): bool
    {
        $attrs = array_column($account['UserAttributes'] ?? [], 'Value', 'Name');

        return strtolower($attrs['custom:mfa_required'] ?? 'false') === 'true';
    }

    // Read the canonical account, not the potentially stale claims in the ID token.
    public static function guard(Request $request, bool $newLogin = false): ?RedirectResponse
    {
        $session = $request->session();
        if (! config('sso.mfa_policy') || ! $session->get('auth.status.authenticated')
            || $session->get('auth.tokens.social') || $request->is('logout')) {
            return null;
        }

        $user = $session->get('auth.status.user');
        $directory = app(CognitoDirectory::class);
        try {
            $account = $directory->get($user['username']);
        } catch (RuntimeException) {
            abort(503, 'Unable to check two-step verification. Please try again.');
        }
        if (! $account || empty($user['subject']) || ($directory->attributes($account)['sub'] ?? null) !== $user['subject']
            || empty($account['Enabled'])) {
            return self::restart($request);
        }
        $required = self::required($account);
        $request->attributes->set('mfa.required', $required);
        if (! $required) {
            return null;
        }

        if (in_array('SOFTWARE_TOKEN_MFA', $account['UserMFASettingList'] ?? [], true)) {
            // Another session may have enrolled the factor since this login.
            return $session->get('auth.totp_verified') === $user['subject'] ? null : self::restart($request);
        }

        $session->forget('auth.totp_verified');
        $request->attributes->set('mfa.enrol', true);
        if (! $newLogin && $request->routeIs('portal.authenticator', 'portal.authenticator.update')) {
            return null;
        }

        if (! $newLogin && $request->isMethod('GET') && $request->is('/', 'login', 'oauth2/authorize')
            && $request->hasAny(['client_id', 'redirect_uri', 'response_type'])) {
            $context = app(AuthorizationBroker::class)->capture($request);
            if (($context['prompt'] ?? null) === 'none') {
                $session->forget('portal.authorization');

                return redirect()->away(app(AuthorizationBroker::class)->redirect($context, ['error' => 'interaction_required']));
            }
        }

        return to_route('portal.authenticator');
    }

    private static function restart(Request $request): RedirectResponse
    {
        $request->session()->forget(['auth', 'authenticator', 'portal.challenge']);
        $request->session()->regenerate();

        return to_route('portal.login')->with('portal.error', 'Please sign in again to verify your account.');
    }
}
