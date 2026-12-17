<?php

// "My account" and verification codes in the admin and provider dashboards.
return [
    'title' => 'Two-step login',
    'details' => 'My details',
    'password' => 'Password',
    'email_unverified' => 'E-mail not confirmed yet.',
    'phone_unverified' => 'Mobile not confirmed yet.',
    'phone' => 'Mobile number',
    'phone_taken' => 'This number belongs to another account.',
    'email_taken' => 'This e-mail belongs to another account.',
    'no_phone' => 'Add your mobile number in “My details” first.',

    'channel' => 'Where should we send your codes?',
    'channels' => ['email' => 'E-mail', 'sms' => 'SMS', 'both' => 'Both'],
    'both_hint' => 'The same code goes to your e-mail and mobile.',
    'login' => 'Ask for a code at every sign-in',
    'login_hint' => 'Nobody else gets in, even if they know your password.',

    'confirm_title' => 'Confirm the change',
    'confirm' => 'Confirm',
    'expired' => 'Time ran out and the change was not saved. Save again.',
    'and' => 'and',
    'code' => 'Code',
    'one_time' => 'One-time code',
    'by' => ['email' => 'Code by e-mail', 'sms' => 'Code by text message', 'both' => 'Code by e-mail and text message'],
    'enter' => 'Check :to and enter the six-digit code.',
    'code_sent' => 'Code sent to :to',
    'code_new' => 'Code sent to the new :to',
    'resend' => 'Send the code again',
    'resent' => 'We sent a new code',
    'too_many' => 'The code could not be sent. Wait a minute and ask again.',
    'invalid' => 'The code is wrong or has expired.',
    'mail_note' => 'Valid for :minutes minutes. Do not share it. If you did not ask for it, change your password.',
];
