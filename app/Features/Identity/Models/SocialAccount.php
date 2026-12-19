<?php

declare(strict_types=1);

namespace App\Features\Identity\Models;

use Database\Factories\SocialAccountFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[\Illuminate\Database\Eloquent\Attributes\UseFactory(SocialAccountFactory::class)]
class SocialAccount extends Model
{
    /** @use HasFactory<SocialAccountFactory> */
    use HasFactory, HasUuids;

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    #[\Override]
    protected $table = 'socialite';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'user_id',
        'provider',
        'provider_id',
        'avatar_url',
    ];
}
