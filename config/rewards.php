<?php

declare(strict_types=1);

return [

    'outcomes' => [
        'event_checkin',
        'event_submission',
        'signup',
        'event_registration',
        'event_save',
        'event_going',
        'institution_follow',
        'person_follow',
        'series_follow',
        'reference_follow',
        'saved_search_created',
        'referral_qualified',
    ],

    'moderated_outcomes' => ['event_submission'],

    'recipient_types' => ['user'],

    'payouts' => [
        'methods' => ['bank_transfer'],
        'operation_lease_seconds' => 300,
    ],

];
