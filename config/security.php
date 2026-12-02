<?php

return [
    // Platform-wide gate for forced 2FA enrollment (operators + tenant require_two_factor). Default off.
    'two_factor_required' => (bool) env('SECURITY_TWO_FACTOR_REQUIRED', false),

    // When false, public Fortify register GET/POST refuse new sign-ups. Default true preserves current behaviour.
    'registration_open' => (bool) env('SECURITY_REGISTRATION_OPEN', true),

    // Comma/space/semicolon-separated domains rejected at public sign-up. Blank = no block list.
    'blocked_signup_email_domains' => (string) env('SECURITY_BLOCKED_SIGNUP_EMAIL_DOMAINS', ''),

    // Comma/space/semicolon-separated domains allowed at public sign-up. Blank = all domains (minus blocked).
    'allowed_signup_email_domains' => (string) env('SECURITY_ALLOWED_SIGNUP_EMAIL_DOMAINS', ''),
];
