<?php

namespace App\Http\Controllers\Api\Service;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Lead;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * GET /api/v1/service/leads/stats — where leads came from, for the CompanyOS leads dashboard.
 *
 * Dates are calendar days in `tz` (default Asia/Karachi). The CRM stores timestamps in UTC,
 * so a PKT day is 19:00 UTC the day before → 19:00 UTC; the range is converted before querying.
 */
class ServiceLeadStatsController extends Controller
{
    private const MAX_RANGE_DAYS = 93;

    private const OPEN_STATUSES_EXCLUDED = ['customer', 'lost'];

    public function __invoke(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'tz' => 'nullable|timezone',
            'brand_id' => 'nullable|integer|min:1',
            'channel' => 'nullable|string|max:20',
        ]);
        if ($validator->fails()) {
            return $this->error('VALIDATION_FAILED', 'Invalid query parameters.', 422, $validator->errors()->toArray());
        }

        $tz = $request->query('tz', 'Asia/Karachi');
        $from = CarbonImmutable::createFromFormat('Y-m-d', $request->query('from'), $tz)->startOfDay();
        $to = CarbonImmutable::createFromFormat('Y-m-d', $request->query('to'), $tz)->startOfDay();
        if ($from->diffInDays($to) + 1 > self::MAX_RANGE_DAYS) {
            return $this->error('RANGE_TOO_LONG', 'The range can be at most '.self::MAX_RANGE_DAYS.' days.', 422);
        }

        $startUtc = $from->utc();
        $endUtc = $to->endOfDay()->utc();
        $todayTz = Carbon::now($tz)->toDateString();

        $scope = function ($q) use ($request) {
            $q->when($request->query('brand_id'), fn ($q, $v) => $q->where('brand_id', (int) $v))
                ->when($request->query('channel'), function ($q, $v) {
                    $v === 'unknown' ? $q->whereNull('channel') : $q->where('channel', $v);
                });
        };
        $inRange = fn () => Lead::query()->whereBetween('created_at', [$startUtc, $endUtc])->tap($scope);

        $rows = $inRange()->get(['id', 'brand_id', 'channel', 'campaign', 'status', 'created_at']);

        $brandNames = Brand::query()->whereIn('id', $rows->pluck('brand_id')->filter()->unique())->pluck('name', 'id');

        // Every day in the range, zero-filled, in the requested timezone.
        $byDay = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $byDay[$d->toDateString()] = 0;
        }
        $byChannel = [];
        $byStatus = [];
        $byBrand = [];
        $campaigns = [];

        foreach ($rows as $lead) {
            $day = $lead->created_at->copy()->setTimezone($tz)->toDateString();
            if (isset($byDay[$day])) {
                $byDay[$day]++;
            }
            $channel = $lead->channel ?: 'unknown';
            $byChannel[$channel] = ($byChannel[$channel] ?? 0) + 1;
            $byStatus[$lead->status] = ($byStatus[$lead->status] ?? 0) + 1;

            $bKey = $lead->brand_id ?: 0;
            $byBrand[$bKey] ??= [
                'brand_id' => $lead->brand_id ? (int) $lead->brand_id : null,
                'brand_name' => $lead->brand_id ? ($brandNames[$lead->brand_id] ?? 'Brand #'.$lead->brand_id) : null,
                'count' => 0,
                'by_channel' => [],
            ];
            $byBrand[$bKey]['count']++;
            $byBrand[$bKey]['by_channel'][$channel] = ($byBrand[$bKey]['by_channel'][$channel] ?? 0) + 1;

            if ($lead->campaign) {
                $cKey = $channel.'|'.$lead->campaign;
                $campaigns[$cKey] ??= ['campaign' => $lead->campaign, 'channel' => $channel, 'count' => 0];
                $campaigns[$cKey]['count']++;
            }
        }

        arsort($byChannel);
        usort($byBrand, fn ($a, $b) => $b['count'] <=> $a['count']);
        usort($campaigns, fn ($a, $b) => $b['count'] <=> $a['count']);

        // New leads in the range nobody has touched yet: still "new", no contact date, no activity.
        $notContacted = $inRange()
            ->where('status', 'new_lead')
            ->whereNull('last_contact_at')
            ->whereDoesntHave('activities')
            ->count();

        $followUpsDue = Lead::query()->tap($scope)
            ->whereNotNull('follow_up_at')
            ->whereDate('follow_up_at', '<=', $todayTz)
            ->whereNotIn('status', self::OPEN_STATUSES_EXCLUDED)
            ->count();

        $recent = $inRange()->with(['brand:id,name', 'team:id,name'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get()
            ->map(fn (Lead $l) => [
                'id' => $l->id,
                'name' => $l->name,
                'brand' => $l->brand?->name,
                'team' => $l->team?->name,
                'channel' => $l->channel,
                'platform' => is_array($l->tracking) ? ($l->tracking['platform'] ?? null) : null,
                'campaign' => $l->campaign,
                'status' => $l->status,
                'contacted' => $l->last_contact_at !== null || $l->status !== 'new_lead',
                'created_at' => optional($l->created_at)->toIso8601String(),
            ]);

        return response()->json([
            'data' => [
                'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'timezone' => $tz],
                'total' => $rows->count(),
                'by_channel' => (object) $byChannel,
                'by_status' => (object) $byStatus,
                'by_brand' => array_map(fn ($b) => ['by_channel' => (object) $b['by_channel']] + $b, array_values($byBrand)),
                'by_day' => collect($byDay)->map(fn ($c, $d) => ['date' => $d, 'count' => $c])->values(),
                'top_campaigns' => array_slice(array_values($campaigns), 0, 8),
                'not_contacted' => $notContacted,
                'follow_ups_due' => $followUpsDue,
                'recent' => $recent,
            ],
        ]);
    }

    private function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        return response()->json(['error' => array_filter([
            'code' => $code,
            'message' => $message,
            'details' => $details,
        ])], $status);
    }
}
