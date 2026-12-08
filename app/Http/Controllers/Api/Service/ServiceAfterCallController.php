<?php

namespace App\Http\Controllers\Api\Service;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadAiSuggestion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * "After the call" for CompanyOS:
 *  - reads the notes salespeople log on leads (read key),
 *  - stores its suggestion for the lead page (action key),
 *  - picks up the emails salespeople asked it to send, and reports the result (read / action key).
 * The CRM never changes a lead from a suggestion on its own: only the salesperson's Apply does.
 */
class ServiceAfterCallController extends Controller
{
    /**
     * GET /api/v1/service/lead-activities?after=ID&limit=50 — notes people wrote (not system ones), oldest first.
     * after=latest returns no rows, only the newest id (a consumer's starting point: "from now on").
     */
    public function activities(Request $request): JsonResponse
    {
        if ($request->query('after') === 'latest') {
            return response()->json(['data' => [], 'meta' => ['next_after' => (int) LeadActivity::query()->max('id'), 'has_more' => false]]);
        }
        $validator = Validator::make($request->query(), [
            'after' => 'nullable|integer|min:0',
            'limit' => 'nullable|integer|min:1|max:200',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $after = (int) $request->query('after', 0);
        $limit = (int) $request->query('limit', 50);

        $rows = LeadActivity::query()
            ->with(['user:id,name,email', 'lead:id,name,status,assigned_to'])
            ->where('id', '>', $after)
            ->whereNotNull('user_id')
            // Not the notes that came from a suggestion itself (Apply, email sent).
            ->whereNotIn('id', LeadAiSuggestion::query()->whereNotNull('applied_activity_id')->select('applied_activity_id'))
            ->whereNotIn('id', LeadAiSuggestion::query()->whereNotNull('email_activity_id')->select('email_activity_id'))
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn (LeadActivity $a) => [
                'id' => $a->id,
                'lead_id' => $a->lead_id,
                'lead_status' => $a->lead?->status,
                'lead_assigned_to' => $a->lead?->assigned_to,
                'type' => $a->type,
                'body' => $a->body,
                'user' => $a->user ? ['id' => $a->user->id, 'name' => $a->user->name, 'email' => $a->user->email] : null,
                'created_at' => optional($a->created_at)->toIso8601String(),
            ])->values(),
            'meta' => ['next_after' => $rows->last()?->id ?? $after, 'has_more' => $hasMore],
        ]);
    }

    /**
     * POST /api/v1/service/actions/leads/{lead}/suggestions
     * Body: { source_activity_id, for_user_id?, note, follow_up_at?: Y-m-d, status?, email_subject?, email_body?, can_email?, why? }
     * One suggestion per source note: the same note again returns the existing one (duplicate: true).
     */
    public function storeSuggestion(Request $request, Lead $lead): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'source_activity_id' => 'required|integer|min:1',
            'for_user_id' => 'nullable|integer|min:1',
            'note' => 'required|string|max:2000',
            'follow_up_at' => 'nullable|date_format:Y-m-d',
            'status' => 'nullable|in:'.implode(',', LeadAiSuggestion::STATUSES),
            'email_subject' => 'nullable|string|max:255',
            'email_body' => 'nullable|string|max:10000',
            'can_email' => 'nullable|boolean',
            'why' => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $d = $validator->validated();

        $existing = LeadAiSuggestion::query()->where('source_activity_id', $d['source_activity_id'])->first();
        if ($existing) {
            return response()->json(['data' => ['suggestion_id' => $existing->id, 'duplicate' => true]]);
        }

        $hasEmail = ! empty($d['email_subject']) && ! empty($d['email_body']);
        $suggestion = DB::transaction(function () use ($lead, $d, $hasEmail) {
            // A newer note replaces an older suggestion nobody acted on.
            LeadAiSuggestion::query()->where('lead_id', $lead->id)->where('state', LeadAiSuggestion::STATE_PENDING)
                ->update(['state' => LeadAiSuggestion::STATE_DISMISSED, 'decided_at' => now()]);

            return LeadAiSuggestion::query()->create([
                'lead_id' => $lead->id,
                'source_activity_id' => $d['source_activity_id'],
                'for_user_id' => $d['for_user_id'] ?? null,
                'note' => trim($d['note']),
                'follow_up_at' => $d['follow_up_at'] ?? null,
                'status' => $d['status'] ?? null,
                'email_subject' => $hasEmail ? trim($d['email_subject']) : null,
                'email_body' => $hasEmail ? trim($d['email_body']) : null,
                'can_email' => $hasEmail && ($d['can_email'] ?? false) && (bool) $lead->email,
                'why' => $d['why'] ?? null,
            ]);
        });

        return response()->json(['data' => ['suggestion_id' => $suggestion->id, 'duplicate' => false]], 201);
    }

    /** GET /api/v1/service/suggestions/outbox — emails salespeople asked CompanyOS to send. */
    public function outbox(): JsonResponse
    {
        $rows = LeadAiSuggestion::query()
            ->with(['lead:id,name,email,brand_id', 'decidedBy:id,name,email'])
            ->where('email_state', LeadAiSuggestion::EMAIL_REQUESTED)
            ->orderBy('email_requested_at')
            ->limit(50)
            ->get();

        return response()->json(['data' => $rows->map(fn (LeadAiSuggestion $s) => [
            'id' => $s->id,
            'lead' => $s->lead ? ['id' => $s->lead->id, 'name' => $s->lead->name, 'email' => $s->lead->email, 'brand_id' => $s->lead->brand_id] : null,
            'subject' => $s->email_subject,
            'body' => $s->email_body,
            'sender' => $s->decidedBy ? ['id' => $s->decidedBy->id, 'name' => $s->decidedBy->name, 'email' => $s->decidedBy->email] : null,
            'requested_at' => optional($s->email_requested_at)->toIso8601String(),
        ])->values()]);
    }

    /** POST /api/v1/service/actions/suggestions/{suggestion}/email-result  Body: { sent: bool, error? } */
    public function emailResult(Request $request, LeadAiSuggestion $suggestion): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'sent' => 'required|boolean',
            'error' => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }
        $d = $validator->validated();

        if ($suggestion->email_state === LeadAiSuggestion::EMAIL_SENT) {
            return response()->json(['data' => ['duplicate' => true]]);
        }
        if ($suggestion->email_state !== LeadAiSuggestion::EMAIL_REQUESTED) {
            return response()->json(['error' => ['code' => 'NOT_REQUESTED', 'message' => 'Nobody asked to send this email.']], 409);
        }

        DB::transaction(function () use ($suggestion, $d) {
            if ($d['sent']) {
                $suggestion->update(['email_state' => LeadAiSuggestion::EMAIL_SENT, 'email_sent_at' => now(), 'email_error' => null]);
                $activity = LeadActivity::query()->create([
                    'lead_id' => $suggestion->lead_id,
                    'user_id' => $suggestion->decided_by,
                    'type' => LeadActivity::TYPE_CONTACT,
                    'body' => mb_substr("Follow-up email sent from the brand inbox (via CompanyOS).\nSubject: {$suggestion->email_subject}\n\n{$suggestion->email_body}", 0, 2000),
                ]);
                $suggestion->update(['email_activity_id' => $activity->id]);
                Lead::query()->whereKey($suggestion->lead_id)->update(['last_contact_at' => now()->toDateString()]);
            } else {
                $suggestion->update(['email_state' => LeadAiSuggestion::EMAIL_FAILED, 'email_error' => mb_substr($d['error'] ?? 'Sending failed.', 0, 500)]);
            }
        });

        return response()->json(['data' => ['duplicate' => false, 'email_state' => $suggestion->fresh()->email_state]]);
    }

    private function invalid(array $details): JsonResponse
    {
        return response()->json(['error' => ['code' => 'VALIDATION_FAILED', 'message' => 'Invalid request.', 'details' => $details]], 422);
    }
}
