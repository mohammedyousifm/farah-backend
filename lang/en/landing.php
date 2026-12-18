<?php

// Public landing page (/).
return [
    'meta_title' => 'Farah | Book your table, lane or court by the hour',
    'meta_description' => 'Farah is a Saudi platform for booking entertainment and game venues by the hour: billiards, bowling, gaming, karting, padel and more. List your venue and take bookings and payments per table, lane and room.',
    'switch_lang' => 'العربية',

    'nav' => [
        'how' => 'How it works',
        'features' => 'Features',
        'sectors' => 'Activities',
        'plans' => 'Plans',
        'app' => 'Customer app',
        'faq' => 'FAQ',
    ],
    'dashboard' => 'Dashboard',
    'sign_in' => 'Sign in',
    'join' => 'List your venue',
    'plans' => [
        'title' => 'Choose the plan that fits your venue',
        'subtitle' => 'Start free, and move up whenever you want more visibility.',
        'free' => 'Free',
        'currency' => 'SAR',
        'days' => ':days days',
        'up_to' => 'up to :count',
        'start_free' => 'Start free',
        'choose' => 'Choose this plan',
        'not_included' => 'Not included',
        'note' => 'Prices exclude VAT. Every account starts on the free plan. A paid plan starts once your account is approved and the payment confirmed, and you can change it later from your dashboard.',
    ],

    'hero' => [
        'badge' => 'A complete platform for managing bookings',
        'cta_join' => 'List your venue for free',
        'cta_how' => 'Explore the features',
    ],

    'how' => [
        'title' => 'Start with Farah in four steps',
        'subtitle' => 'From creating the account to the first booking.',
        'steps' => [
            ['icon' => 'user-plus', 'title' => 'Register', 'body' => 'Create your account and confirm your e-mail and mobile in minutes.'],
            ['icon' => 'document-check', 'title' => 'Enter your business details', 'body' => 'Type your commercial register number and business details; our team reviews them.'],
            ['icon' => 'map-pin', 'title' => 'Add your store', 'body' => 'Set the location, working hours, activities and prices.'],
            ['icon' => 'calendar-days', 'title' => 'Take bookings', 'body' => 'Customers book and pay in the app, and your earnings arrive in regular settlements.'],
        ],
    ],

    'features' => [
        'title' => 'Everything you need to run your venue’s bookings',
        'subtitle' => 'One dashboard for you and your team.',
        'items' => [
            ['icon' => 'calendar-days', 'title' => 'Hourly booking', 'body' => 'Every table, lane or room has its own schedule, and a booked slot closes automatically.'],
            ['icon' => 'clock', 'title' => 'Flexible hours and prices', 'body' => 'Set working hours, the hourly price and the booking length per activity.'],
            ['icon' => 'qr-code', 'title' => 'Arrival check-in', 'body' => 'Scan the booking code when the customer arrives for instant validation.'],
            ['icon' => 'user-group', 'title' => 'Team permissions', 'body' => 'Add your staff and decide what each of them manages.'],
            ['icon' => 'banknotes', 'title' => 'Finance & payouts', 'body' => 'Your balance, your statement and regular settlements to your bank.'],
            ['icon' => 'chart-bar', 'title' => 'Live dashboard', 'body' => 'Today’s bookings, this month’s sales and customer reviews in one place.'],
        ],
    ],

    'sectors' => [
        'title' => 'Activities that fit every kind of venue',
        'subtitle' => 'Pick your activity type, or request a new one after you register.',
        'categories' => '{0} No sub-categories|{1} 1 category|[2,*] :count categories',
        'empty' => 'Activities will be announced soon.',
    ],

    'app' => [
        'title' => 'Run your venue with ease, and serve your customers smarter.',
        'title_accent' => 'smarter.',
        'subtitle' => 'Take your customers’ bookings, organise your schedule and follow your business with ease, all from one platform.',
        'stores_label' => 'The Farah app for your customers',
        'soon' => 'Coming soon',
        'app_store' => 'App Store',
        'google_play' => 'Google Play',
        'download_on' => 'Download on the',
        'get_it_on' => 'Get it on',
        'screenshot_alt' => 'A tour of the Farah app: welcome, sign in, explore, choosing a time, payment and the booking code',
    ],

    'stats' => [
        'label' => 'Farah in numbers',
        'providers' => 'approved providers',
        'venues' => 'bookable venues',
        'sectors' => 'activity types',
        'cities' => 'cities',
    ],

    'faq' => [
        'title' => 'Frequently asked questions',
        'items' => [
            ['q' => 'Is joining Farah free?', 'a' => 'Yes. Registration is free and the free plan has no subscription fee; a commission applies to paid bookings only. Paid plans are optional, for more visibility.'],
            ['q' => 'Who can join as a provider?', 'a' => 'Registered businesses that run entertainment or game venues booked by the hour: billiards halls, bowling centres, gaming lounges, karting tracks, courts and the other activities available on the platform.'],
            ['q' => 'How does a customer book?', 'a' => 'They choose the activity, then the table, lane or room and a free time, and pay in the app. The slot is held for them alone, and they show the booking code on arrival.'],
            ['q' => 'Which documents are required?', 'a' => 'Your commercial register number, your IBAN, a Google Maps link to your place, and an activity licence if your activity needs one. You do not upload the commercial register file.'],
            ['q' => 'Can I record a walk-in customer?', 'a' => 'Yes. Record the walk-in booking from your dashboard and the slot closes in the app at once, so it is never booked twice.'],
            ['q' => 'When do I get paid?', 'a' => 'Funds become available after the booked time is over plus a short hold period, then are transferred to your bank in the settlement cycle.'],
            ['q' => 'Can my team use the account?', 'a' => 'Yes. Add team members with different roles and permissions; each one signs in with their own login.'],
        ],
    ],

    'cta' => [
        'title' => 'Ready to take bookings for your venue?',
        'subtitle' => 'Start with Farah and organise your bookings with ease.',
    ],

    'footer' => [
        'tagline' => 'The platform for booking entertainment and game venues by the hour, for customers and venue owners.',
        'providers' => 'For providers',
        'contact' => 'Contact us',
        'rights' => 'All rights reserved.',
    ],
];
