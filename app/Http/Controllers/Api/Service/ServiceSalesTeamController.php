<?php

namespace App\Http\Controllers\Api\Service;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * GET /api/v1/service/sales-team?tz=Asia/Karachi&days=90
 *
 * Everyone who can be given leads (active Agents and Managers), with their teams, the brands
 * those teams sell, today's workload and recent results. CompanyOS uses this to decide who
 * gets a new lead; the CRM stays the only place leads are stored.
 *
 * "Today" is the calendar day in `tz`. Open = any status except customer / lost.
 */
class ServiceSalesTeamController extends Controller
{
    private const CLOSED = ['customer', 'lost'];

    private const ROLES = [Role::AGENT, Role::MANAGER];

    public function __invoke(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'tz' => 'nullable|timezone',
            'days' => 'nullable|integer|min:7|max:365',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => [
                'code' => 'VALIDATION_FAILED',
                'message' => 'Invalid query parameters.',
                'details' => $validator->errors()->toArray(),
            ]], 422);
        }

        $tz = $request->query('tz', 'Asia/Karachi');
        $days = (int) $request->query('days', 90);
        $appTz = config('app.timezone', 'UTC');
        $todayLocal = Carbon::now($tz)->startOfDay();
        $todayStart = $todayLocal->copy()->setTimezone($appTz);
        $windowStart = $todayLocal->copy()->subDays($days)->setTimezone($appTz);

        $users = User::query()
            ->with('role:id,name')
            ->where('account_status', User::ACCOUNT_ACTIVE)
            ->whereHas('role', fn ($q) => $q->whereIn('name', self::ROLES))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role_id', 'team_id', 'sub_team_id']);

        $ids = $users->pluck('id')->all();
        if ($ids === []) {
            return response()->json(['data' => [], 'meta' => ['today' => $todayLocal->toDateString(), 'timezone' => $tz, 'days' => $days]]);
        }

        // Teams: home team, sub-team, and the parent of either (sub-team agents sell the parent's brands).
        $teamIds = $users->flatMap(fn (User $u) => [$u->team_id, $u->sub_team_id])->filter()->unique()->values();
        $teams = DB::table('teams')->whereIn('id', $teamIds)->get(['id', 'name', 'parent_team_id'])->keyBy('id');
        $parentIds = $teams->pluck('parent_team_id')->filter()->unique();
        $allTeamIds = $teamIds->merge($parentIds)->unique()->values();
        $brandsByTeam = DB::table('brand_team')->whereIn('team_id', $allTeamIds)->get(['team_id', 'brand_id'])
            ->groupBy('team_id')->map(fn ($rows) => $rows->pluck('brand_id')->map(fn ($id) => (int) $id)->all());

        $open = $this->countBy(DB::table('leads')->whereIn('assigned_to', $ids)->whereNotIn('status', self::CLOSED));
        $hotOpen = $this->countBy(DB::table('leads')->whereIn('assigned_to', $ids)->whereNotIn('status', self::CLOSED)->where('ai_score', 'hot'));
        $newToday = $this->countBy(DB::table('leads')->whereIn('assigned_to', $ids)->where('created_at', '>=', $todayStart));
        $overdue = $this->countBy(DB::table('leads')->whereIn('assigned_to', $ids)->whereNotIn('status', self::CLOSED)
            ->whereNotNull('follow_up_at')->where('follow_up_at', '<', $todayLocal->toDateString()));
        $assigned = $this->countBy(DB::table('leads')->whereIn('assigned_to', $ids)->where('created_at', '>=', $windowStart));
        $won = $this->countBy(DB::table('leads')->whereIn('assigned_to', $ids)->where('created_at', '>=', $windowStart)->where('status', 'customer'));

        $sales = DB::table('sales')
            ->whereIn('user_id', $ids)
            ->where('is_draft', false)
            ->where('approval_status', Sale::APPROVAL_APPROVED)
            ->where('is_refunded', false)
            ->where('sale_date', '>=', $todayLocal->copy()->subDays($days)->toDateString())
            ->groupBy('user_id')
            ->get(['user_id', DB::raw('COUNT(*) as n'), DB::raw('SUM(amount) as total'), DB::raw('MAX(amount) as biggest')])
            ->keyBy('user_id');

        $data = $users->map(function (User $u) use ($teams, $brandsByTeam, $open, $hotOpen, $newToday, $overdue, $assigned, $won, $sales) {
            $own = collect([$u->team_id, $u->sub_team_id])->filter()->unique();
            $withParents = $own->merge($own->map(fn ($id) => $teams[$id]->parent_team_id ?? null)->filter())->unique();
            $brandIds = $withParents->flatMap(fn ($id) => $brandsByTeam[$id] ?? [])->unique()->sort()->values();
            $s = $sales[$u->id] ?? null;

            return [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role?->name,
                'team' => $u->team_id && isset($teams[$u->team_id]) ? ['id' => (int) $u->team_id, 'name' => $teams[$u->team_id]->name] : null,
                'team_ids' => $withParents->map(fn ($id) => (int) $id)->values(),
                'brand_ids' => $brandIds,
                'load' => [
                    'open_leads' => $open[$u->id] ?? 0,
                    'hot_open_leads' => $hotOpen[$u->id] ?? 0,
                    'new_today' => $newToday[$u->id] ?? 0,
                    'overdue_follow_ups' => $overdue[$u->id] ?? 0,
                ],
                'performance' => [
                    'leads_assigned' => $assigned[$u->id] ?? 0,
                    'leads_won' => $won[$u->id] ?? 0,
                    'sales_count' => $s ? (int) $s->n : 0,
                    'sales_amount' => $s ? round((float) $s->total, 2) : 0,
                    'biggest_sale' => $s ? round((float) $s->biggest, 2) : 0,
                ],
            ];
        })->values();

        return response()->json(['data' => $data, 'meta' => ['today' => $todayLocal->toDateString(), 'timezone' => $tz, 'days' => $days]]);
    }

    /** user id → count */
    private function countBy($query): array
    {
        return $query->groupBy('assigned_to')
            ->get(['assigned_to', DB::raw('COUNT(*) as n')])
            ->mapWithKeys(fn ($r) => [(int) $r->assigned_to => (int) $r->n])
            ->all();
    }
}
