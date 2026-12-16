<?php

$csv = fn ($value) => array_values(array_filter(array_map('trim', explode(',', (string) $value))));

return [
    'mfa_policy' => (bool) env('SSO_MFA_POLICY', false),
    'staging' => (bool) env('SSO_STAGING', false),
    'help_url' => env('SSO_HELP_URL'),
    'privacy_policy_url' => env('SSO_PRIVACY_POLICY_URL'),
    'terms_url' => env('SSO_TERMS_URL'),
    'state_ttl_seconds' => (int) env('SSO_STATE_TTL_SECONDS', 900),
    'code_ttl_seconds' => 60,
    'claim_map' => [
        'subject' => 'sub',
        'email' => 'email',
        'first_name' => 'given_name',
        'last_name' => 'family_name',
        'roles' => $csv(env('SSO_CLAIM_ROLES', 'custom:user_role,custom:user_type,cognito:groups')),
    ],
    // Every enabled consumer currently uses this portal's existing Cognito client.
    // Exact callback URLs, not wildcard hosts, are the authorization boundary.
    'consumers' => [
        'cloud' => ['label' => 'Cloud', 'logo' => 'RC', 'description' => "Teaching and learning resources, exams, orders and examiner tools for graded exams.", 'base_url' => env('SSO_CLOUD_URL'), 'callback_urls' => $csv(env('SSO_CLOUD_CALLBACK_URLS')), 'logout_urls' => $csv(env('SSO_CLOUD_LOGOUT_URLS'))],
        'backstage' => [
            'label' => 'Backstage', 'logo' => 'B', 'description' => 'Learning Management System including our RiFF library of e-books, band charts and delivery guides.',
            'base_url' => env('SSO_BACKSTAGE_URL', 'https://staging.rockschool.io'), 'callback_urls' => $csv(env('SSO_BACKSTAGE_CALLBACK_URLS', 'https://staging.rockschool.io/cognito-login')), 'logout_urls' => $csv(env('SSO_BACKSTAGE_LOGOUT_URLS', 'https://staging.rockschool.io/logout')),
        ],
        'guestlist' => [
            'label' => 'Guestlist', 'logo' => 'G', 'description' => 'Booking, timetabling, calendar and more for franchises, schools, tutors and customers.',
            'base_url' => env('SSO_GUESTLIST_URL', 'https://staging.guestlist.rockschool.io'),
            'callback_urls' => $csv(env('SSO_GUESTLIST_CALLBACK_URLS', 'https://staging.guestlist.rockschool.io/cognito/callback')),
            'logout_urls' => $csv(env('SSO_GUESTLIST_LOGOUT_URLS', 'https://staging.guestlist.rockschool.io/logout')),
        ],
        'musicteacher' => ['label' => 'MusicTeacher', 'description' => 'A teacher-first registry designed to help students make confident choices and help teachers stand out with clear trust signals.', 'base_url' => env('SSO_MUSICTEACHER_URL'), 'callback_urls' => $csv(env('SSO_MUSICTEACHER_CALLBACK_URLS')), 'logout_urls' => $csv(env('SSO_MUSICTEACHER_LOGOUT_URLS'))],
        'greenroom' => [
            'label' => 'Greenroom',
            'description' => 'Staff and examiner training for RSL, Rockschool and partner organisations.',
            'base_url' => env('SSO_GREENROOM_URL'),
            'callback_urls' => $csv(env('SSO_GREENROOM_CALLBACK_URLS')),
            'logout_urls' => $csv(env('SSO_GREENROOM_LOGOUT_URLS')),
        ],
        'spotlight' => ['label' => 'Spotlight', 'base_url' => env('SSO_SPOTLIGHT_URL'), 'callback_urls' => $csv(env('SSO_SPOTLIGHT_CALLBACK_URLS')), 'logout_urls' => $csv(env('SSO_SPOTLIGHT_LOGOUT_URLS'))],
        // Authorized return URLs only: no application card or sign-in branding.
        'other_platforms' => [
            'callback_urls' => $csv(env('OTHER_PLATFORM_CALLBACK')),
            'logout_urls' => $csv(env('OTHER_PLATFORM_SIGNOUT')),
        ],
    ],
    'management_roles' => ['admin', 'administrator', 'ops_manager'],
    'admin_role_attributes' => $csv(env('COGNITO_ADMIN_ROLE_ATTRIBUTES', 'custom:user_role,custom:user_type')),
    'management_writes_enabled' => (bool) env('COGNITO_MANAGEMENT_WRITES_ENABLED', true),
];
