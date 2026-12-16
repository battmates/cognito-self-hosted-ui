<?php

namespace App\Http\Controllers;

use App\Services\CognitoIdentityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;
use RuntimeException;

class AuthenticatorController
{
    public function __construct(private CognitoIdentityService $identity) {}

    private function token(Request $request): string
    {
        $token = $request->session()->get('auth.tokens.access_token');
        abort_unless($request->session()->get('auth.status.authenticated')
            && ! $request->session()->get('auth.tokens.social')
            && is_string($token) && $token !== '', 403);

        return $token;
    }

    private function pending(Request $request): ?array
    {
        $state = $request->session()->get('authenticator');
        if (! $state || $state['expires'] <= time() || ! in_array($state['action'], ['enable', 'replace', 'disable'], true) || $state['session'] !== $request->session()->getId()) {
            $request->session()->forget('authenticator');

            return null;
        }

        return $state;
    }

    public function show(Request $request): View
    {
        $token = $this->token($request);
        $state = $this->pending($request);
        $status = null;
        $error = null;
        $uri = $key = null;
        try {
            if (! $state) {
                $status = $this->identity->authenticatorStatus($token);
            } elseif (isset($state['key'])) {
                $key = Crypt::decryptString($state['key']);
                $issuer = rawurlencode(config('sso.staging') ? 'RSL Group Staging' : 'RSL Group');
                $label = rawurlencode(str_replace(':', '-', $state['username']));
                $uri = "otpauth://totp/{$issuer}:{$label}?secret={$key}&issuer={$issuer}&digits=6&period=30";
            }
        } catch (RuntimeException $e) {
            $error = 'Unable to load your authenticator settings. Please sign in again with your RSL password.';
        }

        return view('portal.authenticator', compact('state', 'status', 'error', 'key', 'uri') + [
            'required' => $request->attributes->get('mfa.required', false),
            'enrol' => $request->attributes->get('mfa.enrol', false),
            'authStatus' => $request->session()->get('auth.status'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $token = $this->token($request);
        $action = $request->input('action');
        $session = $request->session();
        $back = to_route('portal.authenticator');
        if ($request->attributes->get('mfa.required') && ($action === 'disable' || $session->get('authenticator.action') === 'disable')) {
            $session->forget('authenticator');

            return $back->withErrors(['mfa' => 'An authenticator app is required for your account.']);
        }
        if ($action === 'cancel') {
            $session->forget('authenticator');

            return $back;
        }

        try {
            if (in_array($action, ['enable', 'replace', 'disable'], true)) {
                $session->forget('authenticator');
                $password = $request->input('current_password');
                if (! is_string($password) || $password === '' || strlen($password) > 1024) {
                    return $back->withErrors(['mfa' => 'Enter your current password.']);
                }
                $status = $this->identity->authenticatorStatus($token);
                abort_unless($status['enabled'] === ($action !== 'enable'), 409);
                $state = [
                    'session' => $session->getId(), 'id' => bin2hex(random_bytes(16)),
                    'action' => $action, 'username' => $status['username'],
                    'replace_email' => $status['email'],
                ];
                // Reauthenticate the signed-in account only. Never run migration or email matching.
                $result = $this->identity->loginWithCognito($state['username'], $password);
                if (isset($result['challenge'])) {
                    $challenge = $result['challenge'];
                    if (! in_array($challenge['name'], ['SOFTWARE_TOKEN_MFA', 'EMAIL_OTP', 'SMS_MFA', 'SELECT_MFA_TYPE'], true)) {
                        return $back->withErrors(['mfa' => 'Complete sign-in again before managing your authenticator.']);
                    }
                    $session->put('authenticator', $state + ['challenge' => $challenge, 'expires' => $challenge['expires_at']]);

                    return $back;
                }
                if ($status['enabled'] || $status['email']) {
                    return $back->withErrors(['mfa' => 'An existing verification code is required. Please sign in again.']);
                }
            } else {
                $state = $this->pending($request);
                if (! $state || $request->input('step') !== $state['id']) {
                    return $back->withErrors(['mfa' => 'This step expired. Please start again.']);
                }
                $code = $request->input('code');
                if (($state['challenge']['name'] ?? '') === 'SELECT_MFA_TYPE') {
                    abort_unless($action === 'challenge', 400);
                    $next = $this->identity->respondToChallenge($state['challenge'], ['code' => $code], []);
                    $challenge = $next['challenge'] ?? null;
                    abort_unless($challenge && $challenge['name'] === $code, 409);
                    $state['challenge'] = $challenge;
                    $state['expires'] = $challenge['expires_at'];
                    $state['id'] = bin2hex(random_bytes(16));
                    $session->put('authenticator', $state);

                    return $back;
                }
                if (! is_string($code) || ! preg_match('/^[0-9]{6}$/D', $code)) {
                    return $back->withErrors(['mfa' => 'Enter a six-digit code.']);
                }
                if ($action === 'verify' && isset($state['key'])) {
                    $this->identity->verifyAuthenticator($token, $code);
                    $session->forget('authenticator');
                    try {
                        $this->identity->setAuthenticator($token, true, $state['replace_email'] ?? false);
                    } catch (RuntimeException $e) {
                        return $back->withErrors(['mfa' => 'Your app was verified but we could not confirm your sign-in preference. Keep the new entry and check your settings before signing out.']);
                    }

                    $session->put('auth.totp_verified', $session->get('auth.status.user.subject'));
                    if ($request->attributes->get('mfa.enrol')) {
                        $journey = $session->get('portal.authorization');
                        if ($journey && $journey['expires_at'] > time()) {
                            $session->put('portal.journeys.'.$journey['request_id'].'.prompt', null);

                            return to_route('portal.login', ['portal_request' => $journey['request_id']]);
                        }

                        return to_route('portal.home')->with('portal.notice', 'Authenticator app enabled.');
                    }

                    return $back->with('portal.notice', 'Authenticator app enabled. Use your new code next time you sign in with your password.');
                }
                abort_unless($action === 'challenge' && isset($state['challenge']), 400);
                $result = $this->identity->respondToChallenge($state['challenge'], ['code' => $code], []);
                $session->forget('authenticator');
            }

            $subject = $session->get('auth.status.user.subject');
            abort_unless($subject && ($result['user']['subject'] ?? null) === $subject, 403);
            if ($state['action'] === 'disable') {
                $this->identity->setAuthenticator($token, false);
                $session->forget('auth.totp_verified');

                return $back->with('portal.notice', 'Authenticator app turned off. Other verification methods are unchanged.');
            }

            $key = $this->identity->associateAuthenticator($token);
            unset($state['challenge']);
            $state['key'] = Crypt::encryptString($key);
            $state['expires'] = time() + 300;
            $state['id'] = bin2hex(random_bytes(16));
            $session->put('authenticator', $state);

            return $back;
        } catch (RuntimeException $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $e;
            }

            return $back->withErrors(['mfa' => $e->getMessage()]);
        }
    }
}
