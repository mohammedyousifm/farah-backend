<?php

// Provider dashboard texts added with the QA fixes (store, schedule, check-in, team, e-mail).
return [
    'labels' => [
        'activity' => 'activity',
        'activities' => 'activities',
        'resource' => 'table / resource',
        'resources' => 'tables / resources',
        'media' => 'photo or video',
        'medias' => 'photos and videos',
        'orders' => 'orders',
        'actions' => 'Actions',
    ],

    'schedule' => [
        'outside_title' => 'Bookings on this day outside the current working hours',
        'outside_hint' => 'These bookings are confirmed and keep their original time, but the grid cannot show them because the working hours changed after they were made.',
        'resource_off' => 'Switched off',
        'unblock_all' => 'Reopen all consecutive closed slots with it',
        'block_hint' => 'Number of consecutive slots to close from this time. A slot is :minutes minutes.',
    ],

    'venue' => [
        'phone' => 'Store phone',
        'phone_hint' => 'The number customers call: a mobile (05XXXXXXXX), a landline (011XXXXXXX) or a unified number (9200XXXXX).',
        'point_hint' => 'The map point is required before the store is sent for review. Paste a Google Maps link above to fill it, or type it.',
        'no_location' => 'Set the store location first: open "Edit", then "Location", and paste a valid Google Maps link or type the coordinates.',
        'edit_published_hint' => 'Your store is live and stays visible and bookable while and after you edit it. A change of name, city, address or map point is saved at once and reported to the Farah team.',
        'edit_rejected_hint' => 'After saving, the store is sent to the Farah team for review again.',
        'saved' => [
            'saved' => 'Changes saved. Your store is still live and taking bookings.',
            'flagged' => 'Changes saved and your store is still live. The Farah team was told about the change to the store\'s main details.',
            'resubmitted' => 'Changes saved and the store was sent to the Farah team for review again.',
        ],
        'fields' => [
            'name_ar' => 'store name',
            'name_en' => 'store name',
            'city_id' => 'city',
            'address' => 'address',
            'lat' => 'map location',
            'lng' => 'map location',
        ],
        'admin_edited_label' => 'Edited since approval',
        'admin_edited' => 'The owner changed after approval: :fields (last edit :date). The store is still live; check the details, then press "Edits seen".',
        'admin_edits_seen' => 'Edits seen',
        'admin_edits_seen_hint' => 'Removes the "edited since approval" marker. If the new details are not acceptable, suspend the store instead.',
        'off_grid_title' => 'Note: :count upcoming booking(s) outside the new hours or slots',
        'off_grid_body' => 'These bookings stay confirmed at their original time and their time will not be sold again. Contact the customers if needed:',
    ],

    'activity' => [
        'slot_change_warning' => 'Note: this activity has :count upcoming booking(s) on the current length. They keep their original time and it will not be sold again, but the new slots may not line up with them.',
        'slot_changed_title' => 'Booking length changed',
        'slot_changed_body' => 'You have :count upcoming booking(s) on the previous length. They keep their original time, show on the schedule, and their time will not be sold to anyone else.',
    ],

    'resource' => [
        'off_warning' => 'Note: this table has :count upcoming booking(s). Switching it off only stops new bookings; current ones stay valid.',
        'off_title' => 'Table switched off with upcoming bookings',
        'off_body' => 'It has :count upcoming booking(s) that stay valid and show on the schedule marked "switched off". No new bookings will be taken on it.',
    ],

    'verify' => [
        'change_email' => 'Correct the e-mail address',
        'change_email_hint' => 'If you mistyped your e-mail at sign-up, enter the right one and your account password and we will send the link there.',
        'change_email_submit' => 'Save and send the link',
        'password' => 'Account password',
        'wrong_password' => 'The password is not correct.',
        'email_changed' => 'E-mail changed; the confirmation link was sent to :email',
    ],

    'checkin' => [
        'too_early' => 'This booking is on :date at :time. Check-in opens at most :minutes minutes before the start.',
        'undo' => 'Undo check-in',
        'undo_confirm' => 'Undo the check-in of this booking?',
        'undo_hint' => 'Undo the check-in of :customer for :time and set the booking back to "confirmed"?',
        'undone' => 'Check-in undone; the booking is "confirmed" again.',
        'undo_closed' => 'Cannot undo: a check-in can only be undone within :minutes minutes.',
    ],

    'register' => [
        'terms' => 'I agree to the <a href=":terms" target="_blank" rel="noopener" style="text-decoration:underline">Terms and Conditions</a> and the <a href=":privacy" target="_blank" rel="noopener" style="text-decoration:underline">Privacy Policy</a>',
        'terms_required' => 'You must accept the Terms and Conditions and the Privacy Policy to create the account.',
    ],

    'team' => [
        'phone_belongs_to_other' => 'This mobile number belongs to another Farah account. Leave the mobile empty and add the member by e-mail only.',
        'email_is_customer' => 'This e-mail belongs to a customer account in the Farah app and cannot be added to the team directly. Use another e-mail for the staff member.',
    ],

    'documents' => [
        'required_hint' => 'Required from you now: :types. Upload them with "Upload document" to complete your request.',
        'deleted' => 'Document deleted',
        'delete_hint' => 'The document and its file are deleted for good.',
    ],

    'onboarding' => [
        'step_venue' => 'Add your store and its activities and send it for review',
        'resubmit' => 'Resubmit request',
        'resubmit_hint' => 'Your request is sent to the Farah team for review again.',
        'resubmitted' => 'Your request was resubmitted and is now with the Farah team.',
        'rejected_ready' => 'After fixing the reason for rejection, press "Resubmit request" so the Farah team reviews it again.',
    ],

    'media' => [
        'video_url' => 'Paste an image link (ending in jpg, png, webp or gif) or a video link from YouTube, Vimeo or an mp4 file.',
    ],

    'validation' => [
        'store_phone' => 'Enter a valid number: mobile 05XXXXXXXX, a landline such as 0114001234, or a unified number 9200XXXXX or 800XXXXXXX.',
        'cr_format' => 'The commercial register number is 10 valid digits (as on the certificate).',
        'cr_taken' => 'This commercial register number is already registered to another business. Sign in with its account or contact us.',
        'cr_duplicate_admin' => 'Warning: the same register number belongs to another business: :name (no. :id). Check before approving.',
        'vat_format' => 'The VAT number is 15 digits and starts with 3.',
        'person_name' => 'Enter the full name (at least three letters).',
        'latin_name' => 'Write the English name in Latin letters.',
        'website' => 'Enter the full website link starting with https:// (or leave it empty).',
        'price_min' => 'The lowest hourly price is 1 SAR.',
        'file_type' => 'This file type is not accepted. Accepted types: :types.',
    ],

    'mail' => [
        'greeting' => 'Hello :name,',
        'action' => 'Open the dashboard',
        'footer' => 'This is an automated message from Farah about your business account.',
        'salutation' => 'The Farah team',
    ],
];
