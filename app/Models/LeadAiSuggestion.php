<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CompanyOS's suggestion after a salesperson's note ("After the call"). See the migration
 * 2026_12_08_100000_create_lead_ai_suggestions_table and docs/companyos-service-api.md.
 */
class LeadAiSuggestion extends Model
{
    public const STATE_PENDING = 'pending';

    public const STATE_APPLIED = 'applied';

    public const STATE_DISMISSED = 'dismissed';

    public const EMAIL_NONE = 'none';

    public const EMAIL_REQUESTED = 'requested';

    public const EMAIL_SENT = 'sent';

    public const EMAIL_FAILED = 'failed';

    /** Statuses the suggestion may set (customer is set by converting the lead, not here). */
    public const STATUSES = ['contacted', 'follow_up', 'proposal', 'lost'];

    protected $fillable = [
        'lead_id',
        'source_activity_id',
        'for_user_id',
        'note',
        'follow_up_at',
        'status',
        'email_subject',
        'email_body',
        'can_email',
        'why',
        'state',
        'email_state',
        'email_error',
        'decided_by',
        'decided_at',
        'email_requested_at',
        'email_sent_at',
        'applied_activity_id',
        'email_activity_id',
    ];

    protected $casts = [
        'follow_up_at' => 'date',
        'can_email' => 'boolean',
        'decided_at' => 'datetime',
        'email_requested_at' => 'datetime',
        'email_sent_at' => 'datetime',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Still worth showing on the lead page: not decided yet, or its email is on the way / failed. */
    public function isOpen(): bool
    {
        return $this->state === self::STATE_PENDING
            || in_array($this->email_state, [self::EMAIL_REQUESTED, self::EMAIL_FAILED], true);
    }
}
