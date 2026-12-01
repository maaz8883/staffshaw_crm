<?php

namespace App\Http\Controllers\Api\Intake;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Support\LeadChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/v1/intake/lead — brand websites send form submissions here (server to server).
 * Auth: "X-Brand-Key: <key>" (one key per brand, from `php artisan brand:lead-key`).
 *
 * The same email on the same brand within 30 days is not a new lead: the submission is
 * added as a note on the existing lead instead.
 */
class LeadIntakeController extends Controller
{
    private const DUPLICATE_WINDOW_DAYS = 30;

    private const PER_IP_PER_HOUR = 10;

    public function store(Request $request): JsonResponse
    {
        $brand = $this->brandFromKey($request);
        if (! $brand) {
            return $this->error('UNAUTHORIZED', 'Invalid or missing brand key.', 401);
        }

        $validator = Validator::make($request->all(), [
            'form' => 'nullable|string|max:60',
            'name' => 'nullable|string|max:191',
            'email' => 'required|email:rfc|max:191',
            'phone' => 'nullable|string|max:40',
            'company' => 'nullable|string|max:191',
            'service' => 'nullable|string|max:191',
            'budget' => 'nullable|string|max:100',
            'message' => 'nullable|string|max:5000',
            'fields' => 'nullable|array|max:60',
            'fields.*' => 'nullable',
            'tracking' => 'nullable|array|max:40',
            'tracking.*' => 'nullable|string|max:1000',
            'honeypot' => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return $this->error('VALIDATION_FAILED', 'Invalid lead data.', 422, $validator->errors()->toArray());
        }
        $d = $validator->validated();

        // Bots fill hidden fields. Say "accepted" so they don't retry, but keep nothing.
        if (! empty($d['honeypot'])) {
            Log::info('Lead intake: honeypot hit', ['brand_id' => $brand->id]);

            return response()->json(['data' => ['accepted' => true]], 202);
        }

        $tracking = array_filter($d['tracking'] ?? [], fn ($v) => $v !== null && $v !== '');
        $ip = (string) ($tracking['ip'] ?? '');
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            $key = 'lead-intake:'.$brand->id.':'.$ip;
            $count = Cache::increment($key);
            if ($count === 1) {
                Cache::put($key, 1, now()->addHour());
            }
            if ($count > self::PER_IP_PER_HOUR) {
                return $this->error('RATE_LIMITED', 'Too many submissions from this visitor.', 429);
            }
        }

        $email = strtolower(trim($d['email']));
        $origin = LeadChannel::derive($tracking);
        $tracking['platform'] = $origin['platform'];
        $notes = $this->notes($d, $tracking);

        $existing = Lead::query()
            ->where('brand_id', $brand->id)
            ->where('email', $email)
            ->where('created_at', '>=', now()->subDays(self::DUPLICATE_WINDOW_DAYS))
            ->latest('id')
            ->first();

        if ($existing) {
            LeadActivity::query()->create([
                'lead_id' => $existing->id,
                'user_id' => null,
                'type' => LeadActivity::TYPE_NOTE,
                'body' => "New website form submission".(! empty($d['form']) ? " ({$d['form']})" : '').":\n".$notes,
            ]);

            return response()->json(['data' => ['lead_id' => $existing->id, 'duplicate' => true]], 200);
        }

        $teamId = $brand->teams()->orderBy('teams.id')->value('teams.id');

        $lead = DB::transaction(fn () => Lead::query()->create([
            'name' => trim((string) ($d['name'] ?? '')) ?: $email,
            'email' => $email,
            'phone' => $d['phone'] ?? null,
            'company' => $d['company'] ?? null,
            'city' => $tracking['city'] ?? null,
            'country' => $tracking['country'] ?? null,
            'brand_id' => $brand->id,
            'team_id' => $teamId,
            'source' => $origin['channel'] === 'smm' ? 'social_media' : 'website',
            'status' => 'new_lead',
            'channel' => $origin['channel'],
            'campaign' => $origin['campaign'],
            'tracking' => $tracking,
            'notes' => $notes,
        ]));

        return response()->json(['data' => [
            'lead_id' => $lead->id,
            'duplicate' => false,
            'channel' => $origin['channel'],
            'campaign' => $origin['campaign'],
        ]], 201);
    }

    private function brandFromKey(Request $request): ?Brand
    {
        $key = trim((string) $request->header('X-Brand-Key', ''));
        if (strlen($key) < 20) {
            return null;
        }

        return Brand::query()->where('lead_key_hash', hash('sha256', $key))->first();
    }

    /** Human-readable notes for the CRM: the message first, then every other answer on the form. */
    private function notes(array $d, array $tracking): string
    {
        $lines = [];
        if (! empty($d['message'])) {
            $lines[] = trim($d['message']);
            $lines[] = '';
        }
        foreach (['service' => 'Service', 'budget' => 'Budget', 'form' => 'Form'] as $k => $label) {
            if (! empty($d[$k])) {
                $lines[] = "{$label}: {$d[$k]}";
            }
        }
        foreach (($d['fields'] ?? []) as $k => $v) {
            if (is_array($v)) {
                $v = implode(', ', array_map('strval', $v));
            }
            $v = trim((string) $v);
            if ($v !== '') {
                $lines[] = ucfirst(str_replace(['_', '-'], ' ', (string) $k)).': '.mb_substr($v, 0, 1000);
            }
        }
        if (! empty($tracking['page_url'])) {
            $lines[] = 'Page: '.$tracking['page_url'];
        }

        return mb_substr(trim(implode("\n", $lines)), 0, 10000);
    }

    private function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        return response()->json(['error' => array_filter(['code' => $code, 'message' => $message, 'details' => $details])], $status);
    }
}
