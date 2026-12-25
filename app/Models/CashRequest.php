<?php

namespace App\Models;

use App\Enums\CashRequestStatus;
use App\Enums\PaymentMethod;
use Database\Factories\CashRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

/**
 * Money paid straight to the event owner, in cash or to their UPI ID, that the owner confirms.
 * `user_id` is the member it counts for, `requested_by` who created it, `utr` the UPI reference,
 * `screenshot` the payment screenshot (both optional).
 * Becomes a contribution once approved.
 */
#[Fillable([
    'event_id', 'user_id', 'requested_by', 'amount', 'method', 'utr', 'screenshot', 'note', 'status',
    'reviewed_by', 'reviewed_at', 'rejection_reason',
])]
class CashRequest extends Model
{
    /** @use HasFactory<CashRequestFactory> */
    use HasFactory;

    /**
     * Screenshots show bank details, so they stay private and are only reached through expiring links.
     */
    public const SCREENSHOT_DISK = 'local';

    private const SCREENSHOT_LINK_MINUTES = 60;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'method' => PaymentMethod::class,
            'status' => CashRequestStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * The member the cash counts for.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @return HasOne<Contribution, $this>
     */
    public function contribution(): HasOne
    {
        return $this->hasOne(Contribution::class);
    }

    public function screenshotUrl(): ?string
    {
        return $this->screenshot === null ? null : Storage::disk(self::SCREENSHOT_DISK)
            ->temporaryUrl($this->screenshot, now()->addMinutes(self::SCREENSHOT_LINK_MINUTES));
    }

    public function isPending(): bool
    {
        return $this->status === CashRequestStatus::Pending;
    }
}
