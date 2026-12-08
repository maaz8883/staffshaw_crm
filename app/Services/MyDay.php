<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadAiSuggestion;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * "My day": what a salesperson should do today with their own open leads, most urgent first.
 * Read-only; built from CRM data alone (follow-up dates, last contact, AI score, the call the
 * AI assistant booked, its hand-offs, and "After the call" suggestions waiting for them).
 * Each lead appears in one section only. Days are Pakistan days.
 */
class MyDay
{
    public const TZ = 'Asia/Karachi';

    public const QUIET_DAYS = 5;

    /** Section key => title, in the order they are shown. */
    public const SECTIONS = [
        'calls' => 'Calls today',
        'confirm' => 'Confirm your call notes',
        'waiting' => 'Waiting on you',
        'follow_ups' => 'Follow-ups due',
        'call_first' => 'Call first',
        'quiet' => 'Gone quiet',
    ];

    /**
     * @return array{date: string, open: int, sections: array<string, array{title: string, hint: string, items: Collection}>, total: int}
     */
    public function build(int $userId, ?CarbonInterface $now = null): array
    {
        $now = Carbon::instance($now ?? now());
        $today = $now->copy()->setTimezone(self::TZ)->toDateString();

        $leads = Lead::query()
            ->with('brand:id,name')
            ->where('assigned_to', $userId)
            ->whereNotIn('status', ['customer', 'lost'])
            ->get();
        $used = [];
        $take = function (Collection $rows) use (&$used) {
            $rows = $rows->reject(fn (Lead $l) => isset($used[$l->id]))->values();
            foreach ($rows as $l) {
                $used[$l->id] = true;
            }

            return $rows;
        };
        $pktDate = fn ($dt) => $dt ? Carbon::parse($dt)->setTimezone(self::TZ)->toDateString() : null;

        // 1. A call the AI assistant booked for today (not long over).
        $calls = $take($leads
            ->filter(fn (Lead $l) => $l->ai_meeting_at && $pktDate($l->ai_meeting_at) === $today && $l->ai_meeting_at->gt($now->copy()->subHours(2)))
            ->sortBy(fn (Lead $l) => $l->ai_meeting_at->timestamp));

        // 2. "After the call" suggestions waiting for Apply.
        $pendingIds = Schema::hasTable('lead_ai_suggestions')
            ? LeadAiSuggestion::query()->whereIn('lead_id', $leads->pluck('id'))->where('state', LeadAiSuggestion::STATE_PENDING)->pluck('lead_id')->flip()
            : collect();
        $confirm = $take($leads->filter(fn (Lead $l) => $pendingIds->has($l->id)));

        // 3. The AI assistant handed the lead to a person.
        $waiting = $take($leads->filter(fn (Lead $l) => $l->ai_stage === 'handoff'));

        // 4. Follow-ups due today or overdue, most overdue first.
        $followUps = $take($leads
            ->filter(fn (Lead $l) => $l->follow_up_at && $l->follow_up_at->toDateString() <= $today)
            ->sortBy(fn (Lead $l) => $l->follow_up_at->toDateString()));

        // 5. Hot / very interested, then new leads nobody has contacted (newest first).
        $hot = fn (Lead $l) => $l->ai_score === 'hot' || (int) $l->ai_interest >= 70;
        $untouched = fn (Lead $l) => $l->status === 'new_lead' && ! $l->last_contact_at;
        $callFirst = $take($leads
            ->filter(fn (Lead $l) => $hot($l) || $untouched($l))
            ->sortBy([
                fn (Lead $a, Lead $b) => (int) $hot($b) <=> (int) $hot($a),
                fn (Lead $a, Lead $b) => (int) $b->ai_interest <=> (int) $a->ai_interest,
                fn (Lead $a, Lead $b) => ($b->created_at?->timestamp ?? 0) <=> ($a->created_at?->timestamp ?? 0),
            ]));

        // 6. No contact for QUIET_DAYS days (or never, and older than that). Longest first.
        $quietFrom = Carbon::parse($today)->subDays(self::QUIET_DAYS)->toDateString();
        $lastTouch = fn (Lead $l) => $l->last_contact_at?->toDateString() ?? $pktDate($l->created_at);
        $quiet = $take($leads
            ->filter(fn (Lead $l) => ($lastTouch($l) ?? $today) <= $quietFrom)
            ->sortBy(fn (Lead $l) => $lastTouch($l)));

        $why = [
            'calls' => fn (Lead $l) => $l->ai_meeting_at->copy()->setTimezone(self::TZ)->format('h:i A').' PKT ('
                .$l->ai_meeting_at->copy()->setTimezone('America/New_York')->format('h:i A').' New York)'
                .($l->ai_meeting_note ? ' — '.$l->ai_meeting_note : ''),
            'confirm' => fn (Lead $l) => 'AI wrote up your note — open the lead and press Apply',
            'waiting' => fn (Lead $l) => $l->ai_next_step ?: 'The AI assistant needs a person to take over',
            'follow_ups' => function (Lead $l) use ($today) {
                $late = (int) Carbon::parse($l->follow_up_at->toDateString())->diffInDays(Carbon::parse($today));

                return $late > 0 ? $late.' day'.($late === 1 ? '' : 's').' overdue' : 'due today';
            },
            'call_first' => fn (Lead $l) => $hot($l)
                ? 'Hot'.($l->ai_interest !== null ? ', interest '.$l->ai_interest.'/100' : '')
                : 'New, not contacted yet',
            'quiet' => function (Lead $l) use ($lastTouch, $today) {
                $days = (int) Carbon::parse($lastTouch($l))->diffInDays(Carbon::parse($today));

                return $l->last_contact_at ? "Last contact {$days} days ago" : "Never contacted ({$days} days old)";
            },
        ];
        $hints = [
            'calls' => 'Booked by the AI assistant. Read the lead page before the call.',
            'confirm' => 'After your note, the AI suggested a clean note, follow-up and email.',
            'waiting' => 'The AI assistant stopped and asked for a salesperson.',
            'follow_ups' => 'Follow-up date is today or already passed.',
            'call_first' => 'Hot leads first, then new leads nobody has called.',
            'quiet' => 'No contact for '.self::QUIET_DAYS.'+ days. Check in or close them.',
        ];

        $rows = ['calls' => $calls, 'confirm' => $confirm, 'waiting' => $waiting, 'follow_ups' => $followUps, 'call_first' => $callFirst, 'quiet' => $quiet];
        $sections = [];
        foreach (self::SECTIONS as $key => $title) {
            $sections[$key] = [
                'title' => $title,
                'hint' => $hints[$key],
                'items' => $rows[$key]->map(fn (Lead $l) => [
                    'lead' => $l,
                    'why' => $why[$key]($l),
                ])->values(),
            ];
        }

        return [
            'date' => $today,
            'open' => $leads->count(),
            'sections' => $sections,
            'total' => collect($rows)->sum(fn (Collection $c) => $c->count()),
        ];
    }
}
