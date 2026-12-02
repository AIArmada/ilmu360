<?php

declare(strict_types=1);

namespace App\Platform\Time;

use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Carbon;

final class ResetPresentationTimeState
{
    public function handle(): void
    {
        FilamentTimezone::set();
        Carbon::setLocale((string) config('app.locale'));
    }
}
