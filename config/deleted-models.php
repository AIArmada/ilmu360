<?php

declare(strict_types=1);

use Spatie\DeletedModels\Models\DeletedModel;

return [
    'model' => DeletedModel::class,

    'prune_after_days' => 365,
];
