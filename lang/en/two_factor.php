<?php

// Two-step login for the admin and provider dashboards (a code by SMS or by e-mail).
return [
    'explain' => 'Edit your details and password here. Below is two-step login: after the password we send a code to your e-mail or mobile, so nobody else gets in even with your password. “Disabled” means you have not switched it on yet; it is optional and recommended.',
    'email_verified' => 'E-mail confirmed.',
    'email_unverified' => 'E-mail not confirmed yet.',
    'phone_verified' => 'Mobile confirmed.',
    'phone_unverified' => 'Mobile not confirmed yet.',
    'password_hint' => 'Leave it empty to keep your password. Changing it asks for the current password.',
    'enabled' => 'On',
    'disabled' => 'Off',
    'code' => 'Code',
    'resend' => 'Send the code again',
    'resent' => 'We sent a new code',
    'too_many' => 'Too many attempts. Wait a minute and try again.',
    'invalid' => 'The code is wrong or has expired.',
    'phone' => 'Mobile number',
    'phone_hint' => 'Used to text you a verification code when you sign in.',
    'phone_taken' => 'This number belongs to another account.',

    'sms' => [
        'title' => 'Verification codes by SMS',
        'description' => 'Receive a temporary code by text message on :phone to confirm it is you when signing in.',
        'no_phone' => 'Add your mobile number in the form above and save it to switch SMS codes on.',
        'login_label' => 'Text a code to your mobile',
        'code_label' => 'Enter the 6-digit code we sent to :phone',
        'enable' => 'Switch on',
        'disable' => 'Switch off',
        'enable_heading' => 'Switch on verification codes by SMS',
        'disable_heading' => 'Switch off verification codes by SMS',
        'enabled_notice' => 'Verification codes by SMS are on',
        'disabled_notice' => 'Verification codes by SMS are off',
        'message' => 'Your dashboard sign-in code from Farahksa: :code. Valid for :minutes minutes. Do not share it.',
    ],
];
