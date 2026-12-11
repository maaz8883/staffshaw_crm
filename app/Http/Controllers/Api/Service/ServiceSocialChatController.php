<?php

namespace App\Http\Controllers\Api\Service;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Lead;
use App\Models\SocialAccount;
use App\Models\SocialChat;
use App\Models\SocialMessage;
use App\Services\SocialChatAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** CompanyOS side of social chats: what needs a draft, and what a person asked to send. */
class ServiceSocialChatController extends Controller
{
    private const HISTORY = 20;

    /** CompanyOS sends a brand's connected accounts; this replaces what the brand had. */
    public function setAccounts(Request $request): JsonResponse
    {
        $d = $request->validate([
            'brand_id' => 'required|integer|exists:brands,id',
            'accounts' => 'present|array|max:5',
            'accounts.*.account_id' => 'required|string|max:64',
            'accounts.*.platform' => 'required|in:messenger,instagram',
        ]);

        DB::transaction(function () use ($d) {
            SocialAccount::query()->where('brand_id', $d['brand_id'])->delete();
            foreach ($d['accounts'] as $row) {
                SocialAccount::query()->updateOrCreate(
                    ['account_id' => $row['account_id']],
                    ['platform' => $row['platform'], 'brand_id' => $d['brand_id']],
                );
                // Chats that arrived before the account was connected.
                SocialChat::query()->where('account_id', $row['account_id'])->whereNull('brand_id')->update(['brand_id' => $d['brand_id']]);
            }
        });

        return response()->json(['data' => ['accounts' => count($d['accounts'])]]);
    }

    /** Chats whose newest message is from the person and has no draft yet. */
    public function pending(): JsonResponse
    {
        $out = [];
        $chats = SocialChat::query()
            ->where('ai_enabled', true)
            ->where('reply_state', '!=', 'requested')
            ->whereNotNull('brand_id')
            ->where('last_inbound_at', '>', now()->subHours(SocialChat::REPLY_WINDOW_HOURS))
            ->orderBy('last_inbound_at')
            ->limit(200)
            ->get();

        foreach ($chats as $chat) {
            $history = $chat->messages()->orderByDesc('sent_at')->orderByDesc('id')->limit(self::HISTORY)->get();
            $latest = $history->first();
            if (! $latest || $latest->direction !== 'in' || (int) $chat->draft_for_message_id === $latest->id) {
                continue;
            }
            $chat->releaseAutoLimits();
            $out[] = [
                'id' => $chat->id,
                'platform' => $chat->platform,
                'brand_id' => (int) $chat->brand_id,
                'has_lead' => $chat->lead_id !== null,
                'for_message_id' => $latest->id,
                'can_auto' => ! $chat->human_took_over && $chat->auto_replies < SocialChat::MAX_AUTO_REPLIES,
                'disclosed' => $chat->auto_disclosed,
                'history' => $history->reverse()->values()->map(fn (SocialMessage $m) => [
                    'direction' => $m->direction,
                    'text' => $m->text ?? '['.implode(', ', $m->attachments ?? ['attachment']).']',
                    'sent_at' => optional($m->sent_at)->toIso8601String(),
                ]),
            ];
            if (count($out) >= 20) {
                break;
            }
        }

        return response()->json(['data' => $out]);
    }

    public function storeDraft(Request $request, SocialChat $chat): JsonResponse
    {
        $d = $request->validate([
            'for_message_id' => 'required|integer',
            'reply' => 'nullable|string|max:1000',
            'needs_person' => 'required|boolean',
            'note' => 'nullable|string|max:500',
            'summary' => 'nullable|string|max:2000',
            'score' => 'nullable|in:hot,warm,cold',
            'name' => 'nullable|string|max:191',
            'email' => 'nullable|email:rfc|max:191',
            'phone' => 'nullable|string|max:40',
            'auto' => 'nullable|boolean',
        ]);

        $wasWaiting = (bool) $chat->needs_person;
        if ($chat->auto_replies >= SocialChat::MAX_AUTO_REPLIES && ! $d['needs_person']) {
            $d['needs_person'] = true;
            $d['note'] = 'The limit of automatic replies was reached.';
        }

        $chat->fill([
            'draft_for_message_id' => $d['for_message_id'],
            'draft_text' => $d['reply'] ?? null,
            'needs_person' => $d['needs_person'],
            'draft_note' => $d['note'] ?? null,
            'ai_summary' => $d['summary'] ?? $chat->ai_summary,
            'ai_score' => $d['score'] ?? $chat->ai_score,
            'contact_name' => $d['name'] ?? $chat->contact_name,
        ]);

        DB::transaction(function () use ($chat, $d) {
            if (! $chat->lead_id && $chat->brand_id && (! empty($d['email']) || ! empty($d['phone']))) {
                $chat->lead_id = $this->leadFor($chat, $d)->id;
            }
            $chat->save();
            if (! empty($d['auto'])) {
                $this->queueAuto($chat, $d);
            }
        });

        // Once per wait, and after the response so a slow mail server never holds up CompanyOS.
        if ($chat->needs_person && ! $wasWaiting) {
            dispatch(function () use ($chat) {
                try {
                    SocialChatAlert::send($chat->fresh());
                } catch (\Throwable $e) {
                    report($e);
                }
            })->afterResponse();
        }

        return response()->json(['data' => ['lead_id' => $chat->lead_id]]);
    }

    /** Auto mode: queue the draft only if nothing changed since the AI read the chat. */
    private function queueAuto(SocialChat $chat, array $d): void
    {
        $latest = $chat->messages()->orderByDesc('sent_at')->orderByDesc('id')->first();
        if (empty($d['reply']) || $d['needs_person'] || ! $latest || $latest->id !== (int) $d['for_message_id']) {
            return;
        }
        SocialChat::query()
            ->whereKey($chat->id)
            ->where('ai_enabled', true)
            ->where('human_took_over', false)
            ->where('auto_replies', '<', SocialChat::MAX_AUTO_REPLIES)
            ->where('reply_state', '!=', 'requested')
            ->update([
                'reply_text' => $d['reply'],
                'reply_by' => null,
                'reply_state' => 'requested',
                'reply_error' => null,
                'reply_requested_at' => now(),
                'auto_disclosed' => true,
                'auto_replies' => DB::raw('auto_replies + 1'),
            ]);
    }

    /** The person gave contact details: find this brand's recent lead, or create one (channel SMM). */
    private function leadFor(SocialChat $chat, array $d): Lead
    {
        $email = ! empty($d['email']) ? strtolower(trim($d['email'])) : null;
        $phone = ! empty($d['phone']) ? trim($d['phone']) : null;

        $existing = Lead::query()
            ->where('brand_id', $chat->brand_id)
            ->where('created_at', '>=', now()->subDays(30))
            ->where(fn ($q) => $email ? $q->where('email', $email) : $q->where('phone', $phone))
            ->latest('id')
            ->first();
        if ($existing) {
            return $existing;
        }

        return Lead::query()->create([
            'name' => $chat->contact_name ?: ($email ?: $phone),
            'email' => $email,
            'phone' => $phone,
            'brand_id' => $chat->brand_id,
            'team_id' => Brand::find($chat->brand_id)?->teams()->orderBy('teams.id')->value('teams.id'),
            'source' => 'social_media',
            'status' => 'new_lead',
            'channel' => 'smm',
            'notes' => trim("From a {$chat->platform} chat.\n".($d['summary'] ?? '')),
        ]);
    }

    /** Replies a person approved and that are not sent yet. */
    public function outbox(): JsonResponse
    {
        $rows = SocialChat::query()->where('reply_state', 'requested')->orderBy('reply_requested_at')->limit(50)->get();

        return response()->json(['data' => $rows->map(fn (SocialChat $c) => [
            'id' => $c->id,
            'account_id' => $c->account_id,
            'contact_id' => $c->contact_id,
            'text' => $c->reply_text,
            'requested_at' => optional($c->reply_requested_at)->toIso8601String(),
            'last_inbound_at' => optional($c->last_inbound_at)->toIso8601String(),
        ])]);
    }

    public function sendResult(Request $request, SocialChat $chat): JsonResponse
    {
        $d = $request->validate([
            'sent' => 'required|boolean',
            'message_id' => 'nullable|string|max:191',
            'error' => 'nullable|string|max:500',
        ]);
        if ($chat->reply_state !== 'requested') {
            return response()->json(['data' => ['state' => $chat->reply_state]]);
        }

        if ($d['sent']) {
            if (! empty($d['message_id'])) {
                // Store it now; Meta's echo of the same id is then ignored.
                SocialChat::touchFor(SocialMessage::query()->firstOrCreate(['message_id' => $d['message_id']], [
                    'platform' => $chat->platform,
                    'account_id' => $chat->account_id,
                    'contact_id' => $chat->contact_id,
                    'direction' => 'out',
                    'text' => $chat->reply_text,
                    'sent_at' => now(),
                ]));
            }
            $chat->refresh()->update(['reply_state' => 'sent', 'reply_error' => null, 'draft_text' => null, 'draft_note' => null, 'needs_person' => false]);
        } else {
            $chat->update(['reply_state' => 'failed', 'reply_error' => $d['error'] ?? 'Unknown error']);
        }

        return response()->json(['data' => ['state' => $chat->reply_state]]);
    }
}
