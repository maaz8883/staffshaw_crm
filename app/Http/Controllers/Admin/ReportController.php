<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Client;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Lead;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Team;
use App\Models\User;
use App\Support\AuthScope;
use App\Support\CompanyContext;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ReportController extends Controller
{
    private function isTeamHead(): bool
    {
        return Team::headedBy(Auth::id())->exists();
    }

    private function isAgent(): bool
    {
        return Auth::user()->hasRole('Agent') && ! $this->isTeamHead();
    }

    private function canViewOrgReports(): bool
    {
        return AuthScope::seesAllMoney(); // Admin, Manager, Finance
    }

    /** Admin / Manager / Team Lead only — regular agents use Sales Performance. */
    private function authorizeReportsAccess(): void
    {
        if ($this->canViewOrgReports() || $this->isTeamHead()) {
            return;
        }

        abort(403, 'Reports are available to admins, managers, and team leads.');
    }

    /** @return Collection<int, int> */
    private function headedTeamIds(): Collection
    {
        return Team::headedBy(Auth::id())->active()->pluck('id');
    }

    /** Same visibility rules as {@see SaleController::baseQuery()}. */
    private function salesBaseQuery(): Builder
    {
        $user = Auth::user();
        $query = Sale::query()->select('sales.*');

        if (AuthScope::seesAllMoney()) {
            // all
        } elseif ($this->isTeamHead()) {
            $query->whereIn('team_id', $this->headedTeamIds());
        } else {
            $query->where('user_id', $user->id);
        }

        return $query;
    }

    private function applySaleFilters(Builder $query, Request $request): void
    {
        if ($request->filled('company_id') && $this->canViewOrgReports()) {
            $query->where('company_id', $request->integer('company_id'));
        }
        if ($request->filled('team_id')) {
            $teamId = $request->integer('team_id');
            if ($this->isTeamHead() && ! $this->canViewOrgReports() && ! $this->headedTeamIds()->contains($teamId)) {
                abort(403, 'You can only view reports for your own team.');
            }
            $query->where('team_id', $teamId);
        }
        if ($request->filled('user_id') && ! $this->isAgent()) {
            $query->where('user_id', $request->integer('user_id'));
        }
    }

    private function validateReportRequest(Request $request): void
    {
        $request->validate([
            'month' => 'nullable|integer|min:1|max:12',
            'year' => 'nullable|integer|min:2000|max:2100',
            'date_from' => 'nullable|date',
            'date_to' => [
                'nullable',
                'date',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    if (! $value || ! $request->filled('date_from')) {
                        return;
                    }
                    if (Carbon::parse($value)->startOfDay()->lt(Carbon::parse($request->date_from)->startOfDay())) {
                        $fail('The end date must be on or after the start date.');
                    }
                },
            ],
            'company_id' => 'nullable|exists:companies,id',
            'team_id' => 'nullable|exists:teams,id',
            'user_id' => 'nullable|exists:users,id',
        ]);
    }

    /**
     * @return array{
     *     dateFrom: Carbon,
     *     dateTo: Carbon,
     *     salesInPeriod: Builder,
     *     approvedInPeriod: Builder,
     *     approvedCompleted: Builder,
     *     teams: Collection,
     *     users: Collection,
     *     companies: Collection,
     *     isAgent: bool,
     *     filters: array
     * }
     */
    private function prepareSalesContext(Request $request): array
    {
        $this->authorizeReportsAccess();
        $this->validateReportRequest($request);

        // Month/year (default: current) drive the period; From/To can still narrow within that month.
        $month = $request->filled('month') ? (int) $request->month : (int) now()->month;
        $year = $request->filled('year') ? (int) $request->year : (int) now()->year;
        $monthStart = Carbon::create($year, $month, 1)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();

        if ($request->filled('date_from') || $request->filled('date_to')) {
            $dateFrom = $request->filled('date_from')
                ? Carbon::parse($request->date_from)->startOfDay()
                : $monthStart->copy();
            $dateTo = $request->filled('date_to')
                ? Carbon::parse($request->date_to)->endOfDay()
                : $monthEnd->copy();
        } else {
            $dateFrom = $monthStart->copy();
            $dateTo = $monthEnd->copy();
        }

        $salesQ = $this->salesBaseQuery();
        $this->applySaleFilters($salesQ, $request);

        $salesInPeriod = (clone $salesQ)->whereBetween('sale_date', [
            $dateFrom->toDateString(),
            $dateTo->toDateString(),
        ]);

        $approvedInPeriod = (clone $salesInPeriod)->where('approval_status', Sale::APPROVAL_APPROVED);
        // Include refunded/chargeback sales; revenue sums use Sale::sumNet() / netAmountSql().
        $approvedCompleted = (clone $approvedInPeriod)->where(function ($q) {
            $q->where('status', 'completed')
                ->orWhere('is_refunded', true)
                ->orWhere('is_chargeback', true)
                ->orWhere('status', Sale::STATUS_REFUNDED)
                ->orWhere('status', Sale::STATUS_CHARGEBACK);
        });

        $teams = $this->isTeamHead() && ! $this->canViewOrgReports()
            ? Team::query()->whereIn('id', $this->headedTeamIds())->orderBy('name')->get()
            : AuthScope::teamsForDropdown();

        return [
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'salesInPeriod' => $salesInPeriod,
            'approvedInPeriod' => $approvedInPeriod,
            'approvedCompleted' => $approvedCompleted,
            'teams' => $teams,
            'users' => $this->isAgent() ? collect() : AuthScope::usersForDropdown(),
            'companies' => $this->canViewOrgReports() ? Company::query()->orderBy('name')->get() : collect(),
            'isAgent' => $this->isAgent(),
            'isTeamHead' => $this->isTeamHead(),
            'canViewOrgReports' => $this->canViewOrgReports(),
            'filters' => array_merge(
                $request->only(['date_from', 'date_to', 'company_id', 'team_id', 'user_id']),
                ['month' => $month, 'year' => $year]
            ),
        ];
    }

    public function index(): View
    {
        $this->authorizeReportsAccess();

        $from = now()->startOfMonth()->toDateString();
        $to = now()->endOfMonth()->toDateString();

        $approvedSales = $this->salesBaseQuery()
            ->towardRevenue()
            ->whereBetween('sale_date', [$from, $to]);

        $leadQ = Lead::query()->whereNotIn('status', ['customer', 'lost']);
        if ($this->isAgent()) {
            $leadQ->where('assigned_to', Auth::id());
        } elseif ($this->isTeamHead() && ! $this->canViewOrgReports()) {
            $leadQ->whereIn('team_id', $this->headedTeamIds());
        }

        $openAr = 0.0;
        if ($this->canViewOrgReports()) {
            $openAr = (float) Invoice::query()
                ->whereNull('sale_id')
                ->where('status', Invoice::STATUS_ISSUED)
                ->where('sale_balance', '>', 0)
                ->sum('sale_balance');
        } else {
            $saleIds = $this->salesBaseQuery()->pluck('id');
            $openAr = (float) Sale::query()
                ->whereIn('id', $saleIds->isEmpty() ? [0] : $saleIds)
                ->where('approval_status', Sale::APPROVAL_APPROVED)
                ->where('is_refunded', false)
                ->where('is_chargeback', false)
                ->whereRaw('(amount - received_amount) > 0')
                ->selectRaw('COALESCE(SUM(amount - received_amount), 0) as outstanding')
                ->value('outstanding');
        }

        $refundsMtd = (float) $this->salesBaseQuery()
            ->where(function ($q) {
                $q->where('is_refunded', true)->orWhere('status', Sale::STATUS_REFUNDED);
            })
            ->whereBetween('refunded_at', [$from, $to])
            ->sum(DB::raw('COALESCE(refunded_amount, amount)'));

        return view('admin.reports.hub', [
            'monthLabel' => now()->format('F Y'),
            'isTeamHead' => $this->isTeamHead(),
            'canViewOrgReports' => $this->canViewOrgReports(),
            'kpis' => [
                'revenue' => Sale::sumNet($approvedSales),
                'received' => (float) (clone $approvedSales)->sum('received_amount'),
                'refunds' => round($refundsMtd, 2),
                'open_ar' => (float) $openAr,
                'active_leads' => (clone $leadQ)->count(),
            ],
        ]);
    }

    public function company(Request $request): View|\Illuminate\Http\RedirectResponse
    {
        $this->authorizeReportsAccess();

        if (! $this->canViewOrgReports() || CompanyContext::single()) {
            return redirect()->route('admin.reports.index');
        }

        $ctx = $this->prepareSalesContext($request);
        $salesInPeriod = $ctx['salesInPeriod'];

        $companyQuery = Company::query()->orderBy('name')->withCount(['teams', 'users']);
        if (AuthScope::isAgent()) {
            $companyQuery->where('id', Auth::user()->company_id);
        }
        $companies = $companyQuery->get();

        $companyRows = $companies->map(function (Company $company) use ($salesInPeriod) {
            $sq = (clone $salesInPeriod)->where('company_id', $company->id);
            $toward = (clone $sq)->where(function ($q) {
                $q->where('status', 'completed')
                    ->orWhere('is_refunded', true)
                    ->orWhere('is_chargeback', true)
                    ->orWhere('status', Sale::STATUS_REFUNDED)
                    ->orWhere('status', Sale::STATUS_CHARGEBACK);
            })->where('approval_status', Sale::APPROVAL_APPROVED);

            return [
                'company' => $company,
                'revenue' => Sale::sumNet($toward),
                'sales_count' => (clone $toward)->count(),
                'pending_approval' => (clone $sq)->where('approval_status', Sale::APPROVAL_PENDING)->count(),
            ];
        })->filter(fn ($r) => $r['sales_count'] > 0 || $r['pending_approval'] > 0)
            ->sortByDesc('revenue')
            ->values();

        return view('admin.reports.company', array_merge($ctx, [
            'companyRows' => $companyRows,
            'summaryNet' => round((float) $companyRows->sum('revenue'), 2),
            'summarySales' => (int) $companyRows->sum('sales_count'),
        ]));
    }

    public function team(Request $request): View
    {
        $ctx = $this->prepareSalesContext($request);
        $approvedCompleted = $ctx['approvedCompleted'];
        $salesInPeriod = $ctx['salesInPeriod'];

        $teams = $ctx['teams'];

        $revenueByTeam = $teams->map(function (Team $team) use ($approvedCompleted, $salesInPeriod) {
            $base = (clone $approvedCompleted)->where('team_id', $team->id);
            $refunds = (clone $salesInPeriod)
                ->where('team_id', $team->id)
                ->where(function ($q) {
                    $q->where('is_refunded', true)->orWhere('status', Sale::STATUS_REFUNDED);
                });

            return [
                'team' => $team,
                'revenue' => Sale::sumNet($base),
                'count' => (clone $base)->count(),
                'refunds' => round((float) (clone $refunds)->sum(DB::raw('COALESCE(refunded_amount, amount)')), 2),
            ];
        })->filter(fn ($r) => $r['count'] > 0 || $r['refunds'] > 0)
            ->sortByDesc('revenue')
            ->values();

        $teamLabels = $revenueByTeam->map(fn ($r) => $r['team']->name)->values()->all();
        $teamValues = $revenueByTeam->map(fn ($r) => round($r['revenue'], 2))->values()->all();

        return view('admin.reports.team', array_merge($ctx, [
            'revenueByTeam' => $revenueByTeam,
            'teamChartLabels' => $teamLabels,
            'teamChartValues' => $teamValues,
            'summaryNet' => round((float) $revenueByTeam->sum('revenue'), 2),
            'summarySales' => (int) $revenueByTeam->sum('count'),
            'summaryRefunds' => round((float) $revenueByTeam->sum('refunds'), 2),
        ]));
    }

    public function sales(Request $request): View
    {
        $ctx = $this->prepareSalesContext($request);
        $salesInPeriod = $ctx['salesInPeriod'];
        $approvedCompleted = $ctx['approvedCompleted'];
        $dateFrom = $ctx['dateFrom'];
        $dateTo = $ctx['dateTo'];

        $gross = round((float) (clone $approvedCompleted)->sum('amount'), 2);
        $netRevenue = Sale::sumNet($approvedCompleted);
        $received = round((float) (clone $approvedCompleted)->sum('received_amount'), 2);

        $refundQuery = (clone $salesInPeriod)->where(function ($q) {
            $q->where('is_refunded', true)->orWhere('status', Sale::STATUS_REFUNDED);
        });
        $chargebackQuery = (clone $salesInPeriod)->where(function ($q) {
            $q->where('is_chargeback', true)->orWhere('status', Sale::STATUS_CHARGEBACK);
        });
        $refundTotal = round((float) (clone $refundQuery)->sum(DB::raw('COALESCE(refunded_amount, amount)')), 2);
        $chargebackTotal = round((float) (clone $chargebackQuery)->sum(DB::raw('COALESCE(chargeback_amount, amount)')), 2);
        $refundCount = (clone $refundQuery)->count();
        $chargebackCount = (clone $chargebackQuery)->count();

        $openOutstanding = round((float) (clone $approvedCompleted)
            ->where('is_refunded', false)
            ->where('is_chargeback', false)
            ->whereColumn('received_amount', '<', 'amount')
            ->sum(DB::raw('amount - received_amount')), 2);

        $salesCount = (clone $approvedCompleted)->count();
        $pendingApprovalCount = (clone $salesInPeriod)->where('approval_status', Sale::APPROVAL_PENDING)->count();
        $frontRevenue = Sale::sumNet((clone $approvedCompleted)->where('sale_type', Sale::TYPE_FRONT));
        $upsellRevenue = Sale::sumNet((clone $approvedCompleted)->where('sale_type', Sale::TYPE_UPSELL));
        $frontCount = (clone $approvedCompleted)->where('sale_type', Sale::TYPE_FRONT)->count();
        $upsellCount = (clone $approvedCompleted)->where('sale_type', Sale::TYPE_UPSELL)->count();

        $dailyRows = (clone $approvedCompleted)
            ->toBase()
            ->select(DB::raw('DATE(sale_date) as d'), DB::raw('SUM('.Sale::netAmountSql().') as total'))
            ->groupBy(DB::raw('DATE(sale_date)'))
            ->orderBy('d')
            ->pluck('total', 'd');

        $dailyLabels = [];
        $dailyValues = [];
        foreach (CarbonPeriod::create($dateFrom->toDateString(), $dateTo->toDateString()) as $date) {
            $key = $date->format('Y-m-d');
            $dailyLabels[] = $date->format('M j');
            $dailyValues[] = round((float) ($dailyRows[$key] ?? 0), 2);
        }

        return view('admin.reports.sales', array_merge($ctx, [
            'gross' => $gross,
            'netRevenue' => $netRevenue,
            'received' => $received,
            'outstanding' => $openOutstanding,
            'refundTotal' => $refundTotal,
            'refundCount' => $refundCount,
            'chargebackTotal' => $chargebackTotal,
            'chargebackCount' => $chargebackCount,
            'salesCount' => $salesCount,
            'pendingApprovalCount' => $pendingApprovalCount,
            'frontRevenue' => $frontRevenue,
            'upsellRevenue' => $upsellRevenue,
            'frontCount' => $frontCount,
            'upsellCount' => $upsellCount,
            'dailyLabels' => $dailyLabels,
            'dailyValues' => $dailyValues,
        ]));
    }

    public function user(Request $request): View
    {
        $ctx = $this->prepareSalesContext($request);
        $approvedCompleted = $ctx['approvedCompleted'];

        $agg = (clone $approvedCompleted)
            ->toBase()
            ->select(DB::raw('user_id'), DB::raw('SUM('.Sale::netAmountSql().') as revenue'), DB::raw('COUNT(*) as cnt'))
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $userList = AuthScope::usersForDropdown();
        $userList->load(['team', 'company']);

        $userRows = $userList->map(function (User $u) use ($agg) {
            $a = $agg->get($u->id);

            return [
                'user' => $u,
                'revenue' => $a ? (float) $a->revenue : 0.0,
                'count' => $a ? (int) $a->cnt : 0,
            ];
        })->filter(fn ($r) => $r['count'] > 0)
            ->sortByDesc('revenue')
            ->values();

        return view('admin.reports.user', array_merge($ctx, [
            'userRows' => $userRows,
            'summaryNet' => round((float) $userRows->sum('revenue'), 2),
            'summarySales' => (int) $userRows->sum('count'),
        ]));
    }

    public function brands(Request $request): View
    {
        $ctx = $this->prepareSalesContext($request);
        $approvedCompleted = $ctx['approvedCompleted'];

        $agg = (clone $approvedCompleted)
            ->toBase()
            ->select('brand_id', DB::raw('SUM('.Sale::netAmountSql().') as revenue'), DB::raw('SUM(received_amount) as received'), DB::raw('COUNT(*) as cnt'))
            ->groupBy('brand_id')
            ->get()
            ->keyBy('brand_id');

        $brands = Brand::query()->orderBy('name')->get(['id', 'name']);
        $brandRows = $brands->map(function (Brand $brand) use ($agg) {
            $a = $agg->get($brand->id);

            return [
                'brand' => $brand,
                'revenue' => $a ? (float) $a->revenue : 0.0,
                'received' => $a ? (float) $a->received : 0.0,
                'count' => $a ? (int) $a->cnt : 0,
            ];
        })->filter(fn ($r) => $r['count'] > 0)
            ->sortByDesc('revenue')
            ->values();

        $unassigned = $agg->get(null) ?? $agg->get('');
        $unassignedRevenue = $unassigned ? (float) $unassigned->revenue : 0.0;
        $unassignedReceived = $unassigned ? (float) $unassigned->received : 0.0;
        $unassignedCount = $unassigned ? (int) $unassigned->cnt : 0;

        return view('admin.reports.brands', array_merge($ctx, [
            'brandRows' => $brandRows,
            'unassignedRevenue' => $unassignedRevenue,
            'unassignedReceived' => $unassignedReceived,
            'unassignedCount' => $unassignedCount,
            'summaryNet' => round($brandRows->sum('revenue') + $unassignedRevenue, 2),
            'summaryReceived' => round($brandRows->sum('received') + $unassignedReceived, 2),
            'summarySales' => (int) ($brandRows->sum('count') + $unassignedCount),
        ]));
    }

    public function merchants(Request $request): View
    {
        $ctx = $this->prepareSalesContext($request);
        $salesInPeriod = $ctx['salesInPeriod'];
        $approvedCompleted = $ctx['approvedCompleted'];

        // Group by raw merchant column (ONLY_FULL_GROUP_BY safe). Label empty in PHP.
        $labelMerchant = static function (?string $merchant): string {
            $name = trim((string) $merchant);

            return $name !== '' ? $name : '— Unassigned —';
        };

        $base = (clone $approvedCompleted)
            ->toBase()
            ->select([
                'merchant',
                DB::raw('COUNT(*) as transactions'),
                DB::raw('SUM(amount) as gross_total'),
            ])
            ->groupBy('merchant')
            ->orderByDesc('gross_total')
            ->get();

        $refundRows = (clone $salesInPeriod)
            ->where(function ($q) {
                $q->where('is_refunded', true)->orWhere('status', Sale::STATUS_REFUNDED);
            })
            ->toBase()
            ->select([
                'merchant',
                DB::raw('COUNT(*) as refund_count'),
                DB::raw('SUM(COALESCE(refunded_amount, amount)) as refunded_total'),
            ])
            ->groupBy('merchant')
            ->get();

        $chargebackRows = (clone $salesInPeriod)
            ->where(function ($q) {
                $q->where('is_chargeback', true)->orWhere('status', Sale::STATUS_CHARGEBACK);
            })
            ->toBase()
            ->select([
                'merchant',
                DB::raw('COUNT(*) as chargeback_count'),
                DB::raw('SUM(COALESCE(chargeback_amount, amount)) as chargeback_total'),
            ])
            ->groupBy('merchant')
            ->get();

        // Merge null / blank / whitespace-only merchant keys into one "Unassigned" row.
        $merged = [];
        foreach ($base as $row) {
            $name = $labelMerchant($row->merchant ?? null);
            if (! isset($merged[$name])) {
                $merged[$name] = [
                    'merchant' => $name,
                    'transactions' => 0,
                    'gross_total' => 0.0,
                    'refunded' => 0.0,
                    'refund_count' => 0,
                    'chargeback' => 0.0,
                    'chargeback_count' => 0,
                ];
            }
            $merged[$name]['transactions'] += (int) $row->transactions;
            $merged[$name]['gross_total'] += (float) $row->gross_total;
        }
        foreach ($refundRows as $row) {
            $name = $labelMerchant($row->merchant ?? null);
            if (! isset($merged[$name])) {
                $merged[$name] = [
                    'merchant' => $name,
                    'transactions' => 0,
                    'gross_total' => 0.0,
                    'refunded' => 0.0,
                    'refund_count' => 0,
                    'chargeback' => 0.0,
                    'chargeback_count' => 0,
                ];
            }
            $merged[$name]['refunded'] += (float) $row->refunded_total;
            $merged[$name]['refund_count'] += (int) $row->refund_count;
        }
        foreach ($chargebackRows as $row) {
            $name = $labelMerchant($row->merchant ?? null);
            if (! isset($merged[$name])) {
                $merged[$name] = [
                    'merchant' => $name,
                    'transactions' => 0,
                    'gross_total' => 0.0,
                    'refunded' => 0.0,
                    'refund_count' => 0,
                    'chargeback' => 0.0,
                    'chargeback_count' => 0,
                ];
            }
            $merged[$name]['chargeback'] += (float) $row->chargeback_total;
            $merged[$name]['chargeback_count'] += (int) $row->chargeback_count;
        }

        $merchantRows = collect($merged)->map(function (array $row) {
            $gross = round($row['gross_total'], 2);
            $refunded = round($row['refunded'], 2);
            $chargeback = round($row['chargeback'], 2);

            return [
                'merchant' => $row['merchant'],
                'transactions' => $row['transactions'],
                'gross_total' => $gross,
                'refunded' => $refunded,
                'refund_count' => $row['refund_count'],
                'chargeback' => $chargeback,
                'chargeback_count' => $row['chargeback_count'],
                'net_total' => round($gross - $refunded - $chargeback, 2),
            ];
        })->sortByDesc('gross_total')->values();

        return view('admin.reports.merchants', array_merge($ctx, [
            'merchantRows' => $merchantRows,
        ]));
    }

    public function leads(Request $request): View
    {
        abort_if(AuthScope::isFinance(), 403, 'The leads report is for sales roles.');
        $ctx = $this->prepareSalesContext($request);
        $dateFrom = $ctx['dateFrom'];
        $dateTo = $ctx['dateTo'];

        $query = Lead::query()->whereBetween('created_at', [$dateFrom, $dateTo]);
        if ($request->filled('team_id')) {
            $query->where('team_id', $request->integer('team_id'));
        }
        if ($request->filled('user_id') && ! $this->isAgent()) {
            $query->where('assigned_to', $request->integer('user_id'));
        }
        if ($this->isAgent()) {
            $query->where('assigned_to', Auth::id());
        } elseif ($this->isTeamHead() && ! $this->canViewOrgReports()) {
            $query->whereIn('team_id', $this->headedTeamIds());
        }

        $total = (clone $query)->count();
        $converted = (clone $query)->where('status', 'customer')->count();
        $pipelineValue = (float) (clone $query)->whereNotIn('status', ['customer', 'lost'])->sum('lead_value');

        $byStatus = collect(Lead::STATUSES)->mapWithKeys(function (string $status) use ($query) {
            return [$status => (clone $query)->where('status', $status)->count()];
        });

        $bySource = (clone $query)
            ->toBase()
            ->select(DB::raw("COALESCE(NULLIF(source, ''), 'other') as src"), DB::raw('COUNT(*) as cnt'))
            ->groupBy('src')
            ->orderByDesc('cnt')
            ->get();

        return view('admin.reports.leads', array_merge($ctx, [
            'total' => $total,
            'converted' => $converted,
            'conversionRate' => $total > 0 ? round(($converted / $total) * 100, 1) : 0,
            'pipelineValue' => $pipelineValue,
            'byStatus' => $byStatus,
            'bySource' => $bySource,
        ]));
    }

    public function clients(Request $request): View
    {
        $ctx = $this->prepareSalesContext($request);
        $dateFrom = $ctx['dateFrom'];
        $dateTo = $ctx['dateTo'];
        $teamScope = $this->isTeamHead() && ! $this->canViewOrgReports()
            ? $this->headedTeamIds()
            : null;

        $clientQ = Client::query()->whereBetween('created_at', [$dateFrom, $dateTo]);
        if ($teamScope) {
            $clientQ->whereIn('team_id', $teamScope);
        }
        if ($request->filled('team_id')) {
            $teamId = $request->integer('team_id');
            if ($teamScope && ! $teamScope->contains($teamId)) {
                abort(403);
            }
            $clientQ->where('team_id', $teamId);
        }

        $activeQ = Client::query()->where('is_active', true);
        if ($teamScope) {
            $activeQ->whereIn('team_id', $teamScope);
        }

        $topQ = Client::query();
        if ($teamScope) {
            $topQ->whereIn('team_id', $teamScope);
        }

        $periodRevenueSub = Sale::query()
            ->selectRaw('COALESCE(SUM('.Sale::netAmountSql().'), 0)')
            ->whereColumn('sales.client_id', 'clients.id')
            ->towardRevenue()
            ->whereBetween('sale_date', [$dateFrom->toDateString(), $dateTo->toDateString()]);
        if ($teamScope) {
            $periodRevenueSub->whereIn('team_id', $teamScope);
        }
        $topClients = $topQ
            ->addSelect(['period_revenue' => $periodRevenueSub])
            ->orderByDesc('period_revenue')
            ->limit(15)
            ->get();

        return view('admin.reports.clients', array_merge($ctx, [
            'newClients' => (clone $clientQ)->count(),
            'activeClients' => $activeQ->count(),
            'topClients' => $topClients,
        ]));
    }

    public function invoices(Request $request): View
    {
        $ctx = $this->prepareSalesContext($request);
        $dateFrom = $ctx['dateFrom'];
        $dateTo = $ctx['dateTo'];
        $teamScoped = $this->isTeamHead() && ! $this->canViewOrgReports();
        $saleIds = $teamScoped
            ? $this->salesBaseQuery()->pluck('id')
            : null;

        $standalone = Invoice::query()
            ->whereNull('sale_id')
            ->where('status', '!=', Invoice::STATUS_VOID)
            ->whereBetween('issued_at', [$dateFrom->toDateString(), $dateTo->toDateString()]);

        $receipts = Invoice::query()
            ->whereNotNull('sale_id')
            ->where('status', '!=', Invoice::STATUS_VOID)
            ->whereBetween('issued_at', [$dateFrom->toDateString(), $dateTo->toDateString()]);

        if ($teamScoped) {
            $standalone->whereRaw('1 = 0'); // team leads do not see org AR invoices
            $receipts->whereIn('sale_id', $saleIds->isEmpty() ? [0] : $saleIds);
        }

        $arIssued = (float) (clone $standalone)->sum('amount');
        $arOpenQ = Invoice::query()
            ->whereNull('sale_id')
            ->where('status', Invoice::STATUS_ISSUED)
            ->where('sale_balance', '>', 0);
        $arOverdueQ = (clone $arOpenQ)->whereDate('due_date', '<', today());
        if ($teamScoped) {
            $arOpen = (float) Sale::query()
                ->whereIn('id', $saleIds->isEmpty() ? [0] : $saleIds)
                ->where('approval_status', Sale::APPROVAL_APPROVED)
                ->where('is_refunded', false)
                ->where('is_chargeback', false)
                ->whereColumn('received_amount', '<', 'amount')
                ->sum(DB::raw('amount - received_amount'));
            $arOverdue = 0.0;
            $paymentsInPeriod = 0.0;
        } else {
            $arOpen = (float) $arOpenQ->sum('sale_balance');
            $arOverdue = (float) $arOverdueQ->sum('sale_balance');
            $paymentsInPeriod = (float) InvoicePayment::query()
                ->whereBetween('paid_at', [$dateFrom->toDateString(), $dateTo->toDateString()])
                ->sum('amount');
        }

        return view('admin.reports.invoices', array_merge($ctx, [
            'arIssued' => $arIssued,
            'arOpen' => $arOpen,
            'arOverdue' => $arOverdue,
            'paymentsInPeriod' => $paymentsInPeriod,
            'saleReceiptsTotal' => (float) (clone $receipts)->sum('amount'),
            'saleReceiptsCount' => (clone $receipts)->count(),
            'standaloneCount' => (clone $standalone)->count(),
        ]));
    }

    public function expenses(Request $request): View
    {
        abort_unless(Auth::user()?->hasRole([Role::ADMIN, Role::FINANCE]), 403);

        $ctx = $this->prepareSalesContext($request);
        $dateFrom = $ctx['dateFrom'];
        $dateTo = $ctx['dateTo'];

        $query = Expense::query()->whereBetween('expense_date', [
            $dateFrom->toDateString(),
            $dateTo->toDateString(),
        ]);
        if ($request->filled('team_id')) {
            $query->where('team_id', $request->integer('team_id'));
        }

        $total = (float) (clone $query)->sum('amount');
        $billable = (float) (clone $query)->where('is_billable', true)->sum('amount');
        $nonBillable = (float) (clone $query)->where('is_billable', false)->sum('amount');

        $byCategory = (clone $query)
            ->toBase()
            ->select('category', DB::raw('SUM(amount) as total'), DB::raw('COUNT(*) as cnt'))
            ->groupBy('category')
            ->orderByDesc('total')
            ->get();

        return view('admin.reports.expenses', array_merge($ctx, [
            'total' => $total,
            'billable' => $billable,
            'nonBillable' => $nonBillable,
            'byCategory' => $byCategory,
            'showAgent' => false,
        ]));
    }

    /** Full-year professional report: month-by-month KPIs + charts. */
    public function year(Request $request): View
    {
        $this->authorizeReportsAccess();

        $year = (int) ($request->input('year') ?: now()->year);
        $year = max(2020, min((int) now()->year + 1, $year));

        $salesQ = $this->salesBaseQuery();
        $this->applySaleFilters($salesQ, $request);

        $netSql = Sale::netAmountSql('sales');
        $toward = (clone $salesQ)->towardRevenue()->whereYear('sale_date', $year);

        $monthlySales = (clone $toward)
            ->toBase()
            ->select([
                DB::raw('MONTH(sale_date) as m'),
                DB::raw('COUNT(*) as sales_count'),
                DB::raw('SUM(amount) as gross'),
                DB::raw("SUM({$netSql}) as net"),
                DB::raw('SUM(received_amount) as received'),
                DB::raw("SUM(CASE WHEN sale_type = '".Sale::TYPE_FRONT."' THEN {$netSql} ELSE 0 END) as front_net"),
                DB::raw("SUM(CASE WHEN sale_type = '".Sale::TYPE_UPSELL."' THEN {$netSql} ELSE 0 END) as upsell_net"),
            ])
            ->groupBy(DB::raw('MONTH(sale_date)'))
            ->get()
            ->keyBy('m');

        $monthlyRefunds = (clone $salesQ)
            ->where(function ($q) {
                $q->where('is_refunded', true)->orWhere('status', Sale::STATUS_REFUNDED);
            })
            ->whereYear('refunded_at', $year)
            ->toBase()
            ->select([
                DB::raw('MONTH(refunded_at) as m'),
                DB::raw('COUNT(*) as refund_count'),
                DB::raw('SUM(COALESCE(refunded_amount, amount)) as refund_total'),
            ])
            ->groupBy(DB::raw('MONTH(refunded_at)'))
            ->get()
            ->keyBy('m');

        $monthlyChargebacks = (clone $salesQ)
            ->where(function ($q) {
                $q->where('is_chargeback', true)->orWhere('status', Sale::STATUS_CHARGEBACK);
            })
            ->whereYear('chargeback_at', $year)
            ->toBase()
            ->select([
                DB::raw('MONTH(chargeback_at) as m'),
                DB::raw('COUNT(*) as chargeback_count'),
                DB::raw('SUM(COALESCE(chargeback_amount, amount)) as chargeback_total'),
            ])
            ->groupBy(DB::raw('MONTH(chargeback_at)'))
            ->get()
            ->keyBy('m');

        $months = collect();
        $chartLabels = [];
        $chartNet = [];
        $chartFront = [];
        $chartUpsell = [];
        $chartRefunds = [];
        $chartChargebacks = [];

        for ($m = 1; $m <= 12; $m++) {
            $s = $monthlySales->get($m);
            $r = $monthlyRefunds->get($m);
            $c = $monthlyChargebacks->get($m);
            $label = Carbon::create($year, $m, 1)->format('M');

            $row = [
                'month' => $m,
                'label' => $label,
                'full_label' => Carbon::create($year, $m, 1)->format('F'),
                'sales_count' => $s ? (int) $s->sales_count : 0,
                'gross' => $s ? round((float) $s->gross, 2) : 0.0,
                'net' => $s ? round((float) $s->net, 2) : 0.0,
                'received' => $s ? round((float) $s->received, 2) : 0.0,
                'front' => $s ? round((float) $s->front_net, 2) : 0.0,
                'upsell' => $s ? round((float) $s->upsell_net, 2) : 0.0,
                'refunds' => $r ? round((float) $r->refund_total, 2) : 0.0,
                'refund_count' => $r ? (int) $r->refund_count : 0,
                'chargebacks' => $c ? round((float) $c->chargeback_total, 2) : 0.0,
                'chargeback_count' => $c ? (int) $c->chargeback_count : 0,
            ];
            $months->push($row);

            $chartLabels[] = $label;
            $chartNet[] = $row['net'];
            $chartFront[] = $row['front'];
            $chartUpsell[] = $row['upsell'];
            $chartRefunds[] = $row['refunds'];
            $chartChargebacks[] = $row['chargebacks'];
        }

        $pendingCount = (clone $salesQ)
            ->where('approval_status', Sale::APPROVAL_PENDING)
            ->where('is_draft', false)
            ->whereYear('sale_date', $year)
            ->count();

        $bestMonth = $months->sortByDesc('net')->first();
        $worstMonth = $months->filter(fn ($r) => $r['sales_count'] > 0)->sortBy('net')->first()
            ?? $months->sortBy('net')->first();

        $totals = [
            'sales_count' => (int) $months->sum('sales_count'),
            'gross' => round((float) $months->sum('gross'), 2),
            'net' => round((float) $months->sum('net'), 2),
            'received' => round((float) $months->sum('received'), 2),
            'front' => round((float) $months->sum('front'), 2),
            'upsell' => round((float) $months->sum('upsell'), 2),
            'refunds' => round((float) $months->sum('refunds'), 2),
            'refund_count' => (int) $months->sum('refund_count'),
            'chargebacks' => round((float) $months->sum('chargebacks'), 2),
            'chargeback_count' => (int) $months->sum('chargeback_count'),
            'pending_count' => $pendingCount,
        ];

        return view('admin.reports.year', [
            'year' => $year,
            'months' => $months,
            'totals' => $totals,
            'bestMonth' => $bestMonth,
            'worstMonth' => $worstMonth,
            'chartLabels' => $chartLabels,
            'chartNet' => $chartNet,
            'chartFront' => $chartFront,
            'chartUpsell' => $chartUpsell,
            'chartRefunds' => $chartRefunds,
            'chartChargebacks' => $chartChargebacks,
            'teams' => $this->isTeamHead() && ! $this->canViewOrgReports()
                ? Team::query()->whereIn('id', $this->headedTeamIds())->orderBy('name')->get()
                : AuthScope::teamsForDropdown(),
            'companies' => $this->canViewOrgReports() ? Company::query()->orderBy('name')->get() : collect(),
            'filters' => $request->only(['year', 'company_id', 'team_id']),
            'canViewOrgReports' => $this->canViewOrgReports(),
            'singleCompany' => CompanyContext::single(),
            'isAgent' => $this->isAgent(),
        ]);
    }
}
