<?php

namespace App\Http\Controllers\Api\Service;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * One lead in detail (read key), and the single write CompanyOS may do on a lead:
 * add an activity note and optionally set the follow-up date, and record the AI sales
 * assistant's view of the lead (action key).
 * Writes only happen after a person approves the agent's proposal in CompanyOS.
 */
class ServiceLeadController extends Controller
{
    /** GET /api/v1/service/leads/{lead} */
    public function show(Lead $lead): JsonResponse
    {
        $lead->load(['team:id,name', 'brand:id,name', 'assignedUser:id,name,email', 'activities' => fn ($q) => $q->limit(10)]);

        return response()->json(['data' => $this->present($lead)]);
    }

    /**
     * POST /api/v1/service/actions/leads/{lead}/activity
     * Body: { body, type?: note|follow_up|contact, follow_up_at?: YYYY-MM-DD, actor_email?, reference? }
     * Mirrors Admin\LeadController::storeActivity.
     */
    public function addActivity(Request $request, Lead $lead): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'body' => 'required|string|max:2000',
            'type' => 'nullable|in:note,follow_up,contact',
            'follow_up_at' => 'nullable|date_format:Y-m-d',
            'actor_email' => 'nullable|email|max:191',
            'reference' => 'nullable|string|max:64',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => [
                'code' => 'VALIDATION_FAILED',
                'message' => 'Invalid request body.',
                'details' => $validator->errors()->toArray(),
            ]], 422);
        }
        $data = $validator->validated();

        // Same reference twice (e.g. a retry after a timeout) must not add a second note.
        if (! empty($data['reference'])) {
            $marker = '[ref:'.$data['reference'].']';
            $existing = LeadActivity::query()->where('lead_id', $lead->id)->where('body', 'like', '%'.$marker)->first();
            if ($existing) {
                return response()->json(['data' => ['activity_id' => $existing->id, 'duplicate' => true]]);
            }
        }

        $actorId = ! empty($data['actor_email'])
            ? User::query()->where('email', $data['actor_email'])->value('id')
            : null;

        $body = trim($data['body']).(! empty($data['reference']) ? "\n[ref:{$data['reference']}]" : '');
        $type = $data['type'] ?? LeadActivity::TYPE_NOTE;

        $activity = DB::transaction(function () use ($lead, $actorId, $type, $body, $data) {
            $activity = LeadActivity::query()->create([
                'lead_id' => $lead->id,
                'user_id' => $actorId,
                'type' => $type,
                'body' => $body,
            ]);

            $updates = [];
            if (! empty($data['follow_up_at'])) {
                $updates['follow_up_at'] = $data['follow_up_at'];
            }
            if ($type === LeadActivity::TYPE_CONTACT) {
                $updates['last_contact_at'] = now()->toDateString();
            }
            if ($updates !== []) {
                $lead->update($updates);
            }

            return $activity;
        });

        return response()->json(['data' => [
            'activity_id' => $activity->id,
            'duplicate' => false,
            'lead' => $this->present($lead->fresh(['team:id,name', 'brand:id,name', 'assignedUser:id,name,email'])),
        ]], 201);
    }

    private function present(Lead $l): array
    {
        return [
            'id' => $l->id,
            'name' => $l->name,
            'company' => $l->company,
            'position' => $l->position,
            'email' => $l->email,
            'phone' => $l->phone,
            'website' => $l->website,
            'city' => $l->city,
            'country' => $l->country,
            'source' => $l->source,
            'channel' => $l->channel,
            'campaign' => $l->campaign,
            'page_url' => is_array($l->tracking) ? ($l->tracking['page_url'] ?? $l->tracking['landing_page'] ?? null) : null,
            'status' => $l->status,
            'lead_value' => $l->lead_value !== null ? (float) $l->lead_value : null,
            'tags' => $l->tags,
            'notes' => $l->notes,
            'follow_up_at' => optional($l->follow_up_at)->toDateString(),
            'last_contact_at' => optional($l->last_contact_at)->toDateString(),
            'assigned_to' => $l->assignedUser ? ['id' => $l->assignedUser->id, 'name' => $l->assignedUser->name, 'email' => $l->assignedUser->email] : null,
            'team' => $l->team ? ['id' => $l->team->id, 'name' => $l->team->name] : null,
            'brand' => $l->brand ? ['id' => $l->brand->id, 'name' => $l->brand->name] : null,
            'recent_activities' => $l->relationLoaded('activities')
                ? $l->activities->map(fn (LeadActivity $a) => [
                    'type' => $a->type,
                    'body' => $a->body,
                    'created_at' => optional($a->created_at)->toIso8601String(),
                ])->values()
                : [],
            'ai' => [
                'score' => $l->ai_score,
                'interest' => $l->ai_interest,
                'stage' => $l->ai_stage,
                'summary' => $l->ai_summary,
                'next_step' => $l->ai_next_step,
                'meeting_at' => optional($l->ai_meeting_at)->toIso8601String(),
                'meeting_note' => $l->ai_meeting_note,
                'updated_at' => optional($l->ai_updated_at)->toIso8601String(),
            ],
            'created_at' => optional($l->created_at)->toIso8601String(),
        ];
    }

    /**
     * POST /api/v1/service/actions/leads
     * A new lead that emailed a brand's inbox directly (no website form). CompanyOS classifies
     * the email first; only genuine enquiries arrive here.
     * Body: { brand_id, name?, email, phone?, subject?, message }
     * An existing lead of the same brand with that email is returned instead of a duplicate
     * (the email is added to its timeline).
     */
    public function storeFromEmail(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'brand_id' => 'required|integer|exists:brands,id',
            'name' => 'nullable|string|max:191',
            'email' => 'required|email|max:191',
            'phone' => 'nullable|string|max:50',
            'subject' => 'nullable|string|max:255',
            'message' => 'required|string|max:5000',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => [
                'code' => 'VALIDATION_FAILED',
                'message' => 'Invalid request body.',
                'details' => $validator->errors()->toArray(),
            ]], 422);
        }
        $d = $validator->validated();
        $email = strtolower(trim($d['email']));
        $notes = trim('Emailed the brand inbox directly.'.(! empty($d['subject']) ? "\nSubject: {$d['subject']}" : '')."\n\n".$d['message']);

        $existing = Lead::query()->where('brand_id', $d['brand_id'])->where('email', $email)->latest('id')->first();
        if ($existing) {
            LeadActivity::query()->create([
                'lead_id' => $existing->id,
                'user_id' => null,
                'type' => LeadActivity::TYPE_NOTE,
                'body' => mb_substr("New email to the brand inbox:\n".$notes, 0, 2000),
            ]);

            return response()->json(['data' => ['lead_id' => $existing->id, 'duplicate' => true]], 200);
        }

        $brand = \App\Models\Brand::query()->findOrFail($d['brand_id']);
        $lead = DB::transaction(fn () => Lead::query()->create([
            'name' => trim((string) ($d['name'] ?? '')) ?: $email,
            'email' => $email,
            'phone' => $d['phone'] ?? null,
            'brand_id' => $brand->id,
            'team_id' => $brand->teams()->orderBy('teams.id')->value('teams.id'),
            'source' => 'email',
            'status' => 'new_lead',
            'channel' => 'email',
            'notes' => $notes,
        ]));

        return response()->json(['data' => ['lead_id' => $lead->id, 'duplicate' => false]], 201);
    }

    /**
     * POST /api/v1/service/actions/leads/{lead}/assign
     * CompanyOS's lead assignment: give the lead to a salesperson and note why on its timeline.
     * Body: { user_id, reason?, only_if_unassigned?: bool (default true), actor_email? }
     * A lead someone already owns is never taken away unless only_if_unassigned is false
     * (a manager chose to move it); then 409 ALREADY_ASSIGNED is returned instead.
     */
    public function assign(Request $request, Lead $lead): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer',
            'reason' => 'nullable|string|max:500',
            'only_if_unassigned' => 'nullable|boolean',
            'actor_email' => 'nullable|email|max:191',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => [
                'code' => 'VALIDATION_FAILED',
                'message' => 'Invalid request body.',
                'details' => $validator->errors()->toArray(),
            ]], 422);
        }
        $d = $validator->validated();

        $user = User::query()->find($d['user_id']);
        if (! $user || $user->account_status !== User::ACCOUNT_ACTIVE) {
            return response()->json(['error' => ['code' => 'USER_NOT_AVAILABLE', 'message' => 'That user does not exist or is not active.']], 422);
        }

        $present = fn () => $this->present($lead->fresh(['team:id,name', 'brand:id,name', 'assignedUser:id,name,email']));

        if ((int) $lead->assigned_to === (int) $user->id) {
            return response()->json(['data' => ['duplicate' => true, 'lead' => $present()]]);
        }

        $onlyIfUnassigned = $d['only_if_unassigned'] ?? true;
        if ($lead->assigned_to && $onlyIfUnassigned) {
            $current = User::query()->find($lead->assigned_to, ['id', 'name']);

            return response()->json(['error' => [
                'code' => 'ALREADY_ASSIGNED',
                'message' => 'This lead already belongs to '.($current?->name ?? 'someone else').'.',
                'details' => ['assigned_to' => $current ? ['id' => $current->id, 'name' => $current->name] : null],
            ]], 409);
        }

        $actorId = ! empty($d['actor_email']) ? User::query()->where('email', $d['actor_email'])->value('id') : null;
        $from = $lead->assigned_to ? User::query()->whereKey($lead->assigned_to)->value('name') : null;
        $note = ($from ? "Moved from {$from} to {$user->name}" : "Assigned to {$user->name}").' by CompanyOS.'
            .(! empty($d['reason']) ? "\nWhy: ".trim($d['reason']) : '');

        DB::transaction(function () use ($lead, $user, $actorId, $note) {
            $lead->update(['assigned_to' => $user->id]);
            LeadActivity::query()->create([
                'lead_id' => $lead->id,
                'user_id' => $actorId,
                'type' => LeadActivity::TYPE_NOTE,
                'body' => mb_substr($note, 0, 2000),
            ]);
        });

        return response()->json(['data' => ['duplicate' => false, 'lead' => $present()]]);
    }

    /**
     * POST /api/v1/service/actions/leads/{lead}/ai-insight
     * What the CompanyOS AI sales assistant learned from its email conversation with the lead.
     * Body: { score: hot|warm|cold, interest: 0-100, stage, summary, next_step?, meeting_at?: ISO-8601,
     *         meeting_note?, status?: contacted|follow_up }
     * status only moves a lead forward from new_lead/contacted; a salesperson's own status is never overwritten.
     */
    public function aiInsight(Request $request, Lead $lead): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'score' => 'required|in:'.implode(',', Lead::AI_SCORES),
            'interest' => 'required|integer|min:0|max:100',
            'stage' => 'required|in:'.implode(',', Lead::AI_STAGES),
            'summary' => 'required|string|max:2000',
            'next_step' => 'nullable|string|max:255',
            'meeting_at' => 'nullable|date',
            'meeting_note' => 'nullable|string|max:255',
            'status' => 'nullable|in:contacted,follow_up',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => [
                'code' => 'VALIDATION_FAILED',
                'message' => 'Invalid request body.',
                'details' => $validator->errors()->toArray(),
            ]], 422);
        }
        $d = $validator->validated();

        $meetingAt = ! empty($d['meeting_at']) ? \Carbon\Carbon::parse($d['meeting_at'])->utc() : null;
        $updates = [
            'ai_score' => $d['score'],
            'ai_interest' => $d['interest'],
            'ai_stage' => $d['stage'],
            'ai_summary' => $d['summary'],
            'ai_next_step' => $d['next_step'] ?? null,
            'ai_meeting_at' => $meetingAt,
            'ai_meeting_note' => $d['meeting_note'] ?? null,
            'ai_updated_at' => now(),
        ];
        if (! empty($d['status']) && in_array($lead->status, ['new_lead', 'contacted'], true) && $lead->status !== $d['status']) {
            $updates['status'] = $d['status'];
        }
        if ($meetingAt) {
            // The meeting day becomes the follow-up date, so it shows in the CRM's follow-up views.
            $updates['follow_up_at'] = $meetingAt->copy()->setTimezone('Asia/Karachi')->toDateString();
        }
        $lead->update($updates);

        return response()->json(['data' => $this->present($lead->fresh(['team:id,name', 'brand:id,name', 'assignedUser:id,name,email']))]);
    }
}
