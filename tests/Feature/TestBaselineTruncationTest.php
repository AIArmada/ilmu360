<?php

declare(strict_types=1);

use Tests\Support\Database\TestBaselineProbe;

it('restores the committed baseline after truncation', function (string $marker): void {
    TestBaselineProbe::verifyAndMutate($marker, 0);
})->with(['committed one', 'committed two']);
