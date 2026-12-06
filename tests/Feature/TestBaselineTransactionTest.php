<?php

declare(strict_types=1);

use Tests\Support\Database\TestBaselineProbe;

it('restores the committed baseline before every transactional test', function (string $marker): void {
    TestBaselineProbe::verifyAndMutate($marker, 1);
})->with(['transaction one', 'transaction two']);
