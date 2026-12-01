<?php

declare(strict_types=1);

return [
    'features' => [
        'native_capture' => (bool) env('COMMUNICATIONS_NATIVE_CAPTURE', true),
        'auto_capture' => (bool) env('COMMUNICATIONS_AUTO_CAPTURE', true),
        'auto_capture_allowlist' => [],
        'auto_capture_denylist' => [],
        'auto_capture_families' => [],
        'auto_capture_triggers' => [],
        'auto_capture_ignored_channels' => [],
    ],

    'fencing' => [
        'attempt_metadata_key' => env('COMMUNICATIONS_FENCING_METADATA_KEY', 'digest_mail_fence'),
    ],

    'redaction' => [
        'sensitive_substrings' => [
            'credential',
            'guest_claim',
            'claim_capability',
            'claim-capability',
            'verifier_hash',
        ],
        'exact_keys' => [
            'x-guest-credential',
            'guest_credential',
            'i360_guest',
            'x-claim-capability',
            'guest_claim_capability',
            'i360_guest_claim',
        ],
    ],
];
