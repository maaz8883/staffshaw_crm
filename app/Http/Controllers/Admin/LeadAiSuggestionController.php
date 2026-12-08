<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadAiSuggestion;
use App\Support\AuthScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The salesperson's answer to a CompanyOS "After the call" suggestion on the lead page.
 * apply: add the (edited) note, set follow-up date and status.
 * apply_send: the same, and ask CompanyOS to email the lead from the brand inbox.
 * send: email only (e.g. again after a failure). dismiss: do nothing.
 */
class LeadAiSuggestionController extends Controller
{
    public function decide(Request $request, Lead $lead, LeadAiSuggestion $suggestion): RedirectResponse
    {
        if (! AuthScope::canAccessLead($lead) || (int) $suggestion->lead_id !== (int) $lead->id) {
            abort(403);
        }

        $action = $request->input('action');
        $validated = $request->validate([
            'action' => 'required|in:apply,apply_send,send,dismiss',
            'note' => 'required_if:action,apply,apply_send|nullable|string|max:2000',
            'follow_up_at' => 'nullable|date',
            'status' => 'nullable|in:'.implode(',', LeadAiSuggestion::STATUSES),
            'email_subject' => 'required_if:action,apply_send,send|nullable|string|max:255',
            'email_body' => 'required_if:action,apply_send,send|nullable|string|max:10000',
        ]);

        $applies = in_array($action, ['apply', 'apply_send'], true);
        $sends = in_array($action, ['apply_send', 'send'], true);

        if ($applies && $suggestion->state !== LeadAiSuggestion::STATE_PENDING) {
            return back()->with('error', 'This suggestion was already handled.');
        }
        if ($action === 'dismiss' && $suggestion->state !== LeadAiSuggestion::STATE_PENDING) {
            return back();
        }
        if ($sends) {
            if (! $suggestion->can_email || ! $lead->email) {
                return back()->with('error', 'This email cannot be sent: the lead has no email address or the brand has no inbox in CompanyOS.');
            }
            if (in_array($suggestion->email_state, [LeadAiSuggestion::EMAIL_REQUESTED, LeadAiSuggestion::EMAIL_SENT], true)) {
                return back()->with('error', 'This email is already on its way.');
            }
        }

        DB::transaction(function () use ($lead, $suggestion, $validated, $action, $applies, $sends) {
            $changes = [];
            if ($applies) {
                $activity = LeadActivity::query()->create([
                    'lead_id' => $lead->id,
                    'user_id' => auth()->id(),
                    'type' => LeadActivity::TYPE_CONTACT,
                    'body' => trim($validated['note']),
                ]);
                $changes['applied_activity_id'] = $activity->id;
                $leadUpdates = ['last_contact_at' => now()->toDateString()];
                if (! empty($validated['follow_up_at'])) {
                    $leadUpdates['follow_up_at'] = $validated['follow_up_at'];
                }
                if (! empty($validated['status']) && ! in_array($lead->status, ['customer'], true)) {
                    $leadUpdates['status'] = $validated['status'];
                }
                $lead->update($leadUpdates);

                $changes += [
                    'state' => LeadAiSuggestion::STATE_APPLIED,
                    'note' => trim($validated['note']),
                    'follow_up_at' => $validated['follow_up_at'] ?? null,
                    'status' => $validated['status'] ?? null,
                ];
            }
            if ($action === 'dismiss') {
                $changes['state'] = LeadAiSuggestion::STATE_DISMISSED;
            }
            if ($sends) {
                $changes += [
                    'email_subject' => trim($validated['email_subject']),
                    'email_body' => trim($validated['email_body']),
                    'email_state' => LeadAiSuggestion::EMAIL_REQUESTED,
                    'email_error' => null,
                    'email_requested_at' => now(),
                ];
            }
            $suggestion->update($changes + ['decided_by' => auth()->id(), 'decided_at' => now()]);
        });

        $message = match ($action) {
            'apply' => 'Saved: note, follow-up and status updated.',
            'apply_send' => 'Saved. The email goes out from the brand inbox within a couple of minutes.',
            'send' => 'The email goes out from the brand inbox within a couple of minutes.',
            default => 'Suggestion dismissed.',
        };

        return back()->with('success', $message);
    }
}
