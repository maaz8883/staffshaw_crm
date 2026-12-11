<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialChat extends Model
{
    /** Meta allows a free reply for this long after the person's last message. */
    public const REPLY_WINDOW_HOURS = 24;

    /** After this many automatic replies in one day (Pakistan time) a person has to look at the chat. */
    public const MAX_AUTO_REPLIES = 15;

    /** After a person stepped in, automatic replies come back once staff have been quiet this long. */
    public const TAKEOVER_QUIET_HOURS = 3;

    protected $guarded = ['id'];

    protected $casts = [
        'ai_enabled' => 'boolean',
        'human_took_over' => 'boolean',
        'auto_disclosed' => 'boolean',
        'needs_person' => 'boolean',
        'last_message_at' => 'datetime',
        'last_inbound_at' => 'datetime',
        'reply_requested_at' => 'datetime',
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function messages(): Builder
    {
        return SocialMessage::query()
            ->where('platform', $this->platform)
            ->where('account_id', $this->account_id)
            ->where('contact_id', $this->contact_id);
    }

    /** Lifts the automatic-reply blocks that have run out: yesterday's count, and an old takeover. */
    public function releaseAutoLimits(): void
    {
        $today = now('Asia/Karachi')->startOfDay();
        if ($this->auto_replies > 0 && ($this->reply_requested_at === null || $this->reply_requested_at->lt($today))) {
            $this->auto_replies = 0;
        }

        if ($this->human_took_over) {
            $quietSince = now()->subHours(self::TAKEOVER_QUIET_HOURS);
            // A reply queued in the CRM counts too, even before it is sent.
            $recent = ($this->reply_requested_at !== null && $this->reply_requested_at->gt($quietSince))
                || $this->messages()->where('direction', 'out')->where('sent_at', '>', $quietSince)->exists();
            $this->human_took_over = $recent;
        }

        if ($this->isDirty()) {
            $this->save();
        }
    }

    public function replyWindowOpen(): bool
    {
        return $this->last_inbound_at !== null && $this->last_inbound_at->gt(now()->subHours(self::REPLY_WINDOW_HOURS));
    }

    /** Which brand a Page / Instagram account belongs to (connected in CompanyOS brand settings). */
    public static function brandForAccount(string $accountId): ?int
    {
        $brand = SocialAccount::query()->where('account_id', $accountId)->value('brand_id');

        return $brand ? (int) $brand : null;
    }

    /** Called for every stored message: keeps the chat's brand and times current. */
    public static function touchFor(SocialMessage $message): self
    {
        $chat = self::query()->firstOrCreate(
            ['platform' => $message->platform, 'account_id' => $message->account_id, 'contact_id' => $message->contact_id],
            ['brand_id' => self::brandForAccount($message->account_id)],
        );
        $at = $message->sent_at ?? now();
        if ($chat->last_message_at === null || $at->gte($chat->last_message_at)) {
            $chat->last_message_at = $at;
        }
        if ($message->direction === 'in' && ($chat->last_inbound_at === null || $at->gt($chat->last_inbound_at))) {
            $chat->last_inbound_at = $at;
        }
        $chat->brand_id ??= self::brandForAccount($message->account_id);
        // An outgoing message we did not queue was typed by a person in the Meta inbox.
        if ($message->direction === 'out' && ! ($chat->reply_state === 'requested' && $chat->reply_text === $message->text)) {
            $chat->human_took_over = true;
        }
        $chat->save();

        return $chat;
    }
}
