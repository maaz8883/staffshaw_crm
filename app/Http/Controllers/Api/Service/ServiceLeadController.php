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
 * add an activity note and optionally set the follow-up date (action key).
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
            'created_at' => optional($l->created_at)->toIso8601String(),
        ];
    }
}
