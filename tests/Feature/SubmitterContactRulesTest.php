<?php

declare(strict_types=1);

use App\Features\Events\Support\SubmitterContactRules;

it('accepts valid submitter phone formats', function (string $phone) {
    expect(SubmitterContactRules::isValidPhone($phone))->toBeTrue();
})->with([
    'international' => '+60123456789',
    'international spaced' => '+60 12-345 6789',
    'local mobile' => '0123456789',
    'local dashed' => '012-3456789',
    'landline' => '03-12345678',
    'parenthesised area code' => '(03) 1234 5678',
    'singapore' => '+65 8123 4567',
    'shortest' => '1234567',
]);

it('rejects invalid submitter phone formats', function (mixed $phone) {
    expect(SubmitterContactRules::isValidPhone($phone))->toBeFalse();
})->with([
    'empty' => '',
    'blank' => '   ',
    'null' => null,
    'letters' => 'abcdefg',
    'mixed letters' => '0123-abc',
    'too few digits' => '123456',
    'too many digits' => '1234567890123456',
    'too long' => '+60123456789012345678',
    'double plus' => '++60123456789',
    'plus only' => '+',
    'separators only' => '--()--',
    'trailing separator' => '0123456789-',
]);

it('validates submitter email formats', function (mixed $email, bool $valid) {
    expect(SubmitterContactRules::isValidEmail($email))->toBe($valid);
})->with([
    'simple' => ['guest@example.com', true],
    'plus addressing' => ['guest+majlis@example.com', true],
    'subdomain' => ['guest@mail.example.coop', true],
    'missing domain' => ['guest@', false],
    'missing at' => ['guest.example.com', false],
    'single label domain' => ['guest@mail', true],
    'double dot domain' => ['guest@example..com', false],
    'spaces' => ['gue st@example.com', false],
    'empty' => ['', false],
    'null' => [null, false],
]);
