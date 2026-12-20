<?php

namespace App\Features\DonationChannels\Models;

use App\Features\DonationChannels\Actions\InitializeDonationChannelStatusAction;
use App\Features\DonationChannels\Api\DonationChannelWorkflow;
use App\Features\DonationChannels\Api\Enums\DonationChannelStatus;
use App\Models\User;
use App\Platform\Auditing\AuditsModelChanges;
use App\Platform\Models\MorphModelResolver;
use Carbon\CarbonImmutable;
use Database\Factories\DonationChannelFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property DonationChannelStatus $status
 * @property CarbonImmutable|null $inactive_at
 */
#[\Illuminate\Database\Eloquent\Attributes\UseFactory(DonationChannelFactory::class)]
class DonationChannel extends Model implements AuditableContract, HasMedia
{
    /** @use HasFactory<DonationChannelFactory> */
    use AuditsModelChanges, HasFactory, HasUuids, InteractsWithMedia;

    #[\Override]
    protected $table = 'donation_channels';

    #[\Override]
    public $incrementing = false;

    #[\Override]
    protected $keyType = 'string';

    /**
     * @var list<string>
     */
    #[\Override]
    protected $hidden = [
        'account_number',
        'iban',
        'duitnow_value',
        'reference_note',
    ];

    /**
     * @var list<string>
     */
    #[\Override]
    protected $fillable = [
        'donatable_type',
        'donatable_id',
        'label',
        'recipient',
        'method',
        'currency',
        'bank_code',
        'bank_name',
        'account_number',
        'iban',
        'swift_bic',
        'routing_code',
        'duitnow_type',
        'duitnow_value',
        'ewallet_provider',
        'ewallet_handle',
        'ewallet_qr_payload',
        'verified_by',
        'is_default',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'account_number' => 'encrypted',
            'iban' => 'encrypted',
            'status' => DonationChannelStatus::class,
            'verified_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'inactive_at' => 'immutable_datetime',
            'last_state_change_at' => 'immutable_datetime',
            'duitnow_value' => 'encrypted',
            'is_default' => 'boolean',
        ];
    }

    public function transitionStatus(DonationChannelStatus $status): static
    {
        app(DonationChannelWorkflow::class)->transition((string) $this->getKey(), $status->value);

        return $this->refresh();
    }

    public function verify(?Model $verifier = null): static
    {
        app(DonationChannelWorkflow::class)->transition(
            (string) $this->getKey(),
            DonationChannelStatus::Verified->value,
            $verifier?->getKey() ?? auth()->id(),
        );

        return $this->refresh();
    }

    public function reject(): static
    {
        return $this->transitionStatus(DonationChannelStatus::Rejected);
    }

    public function deactivate(): static
    {
        return $this->transitionStatus(DonationChannelStatus::Inactive);
    }

    #[\Override]
    protected static function booted(): void
    {
        static::creating(static function (self $channel): void {
            app(InitializeDonationChannelStatusAction::class)->handle($channel);
        });
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function donatable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function reports(): MorphMany
    {
        return $this->morphMany(MorphModelResolver::resolve('report'), 'reportable');
    }

    public function getAccountNameAttribute(): string
    {
        return $this->recipient;
    }

    public function getMethodDisplayAttribute(): string
    {
        return match ($this->method) {
            'bank_account' => 'Bank Account',
            'duitnow' => 'DuitNow Transfer',
            'ewallet' => 'E-Wallet',
            default => $this->method,
        };
    }

    public function getPaymentDetailsAttribute(): string
    {
        return match ($this->method) {
            'bank_account' => "{$this->bank_name} - ".($this->iban ?: $this->account_number).($this->routing_code ? " (Routing: {$this->routing_code})" : ''),
            'duitnow' => "{$this->duitnow_type}: {$this->duitnow_value}",
            'ewallet' => "{$this->ewallet_provider}: {$this->ewallet_handle}",
            default => '',
        };
    }

    #[\Override]
    public function getTable(): string
    {
        return $this->table ?? throw new \LogicException('A table must be configured for donation_channels.');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('qr')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->performOnCollections('qr')
            ->fit(Fit::Max, 1080, 1080)
            ->format('webp');
    }
}
