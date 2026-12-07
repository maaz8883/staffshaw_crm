<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Team;
use App\Models\TeamTarget;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CrmOverview
{
    public function snapshot(?User $user): array
    {
        if (! $user || ! Schema::hasTable('expenses')) {
            return ['ready' => false];
        }

        if (! $user->hasRole([Role::ADMIN, Role::MANAGER])) {
            return [
                'ready' => true,
                'limited' => true,
            ];
        }

        // Most "invoices" here are sale receipts. Track collections on sales (Amount − Received).
        // Standalone AR is rare — fold overdue AR into the Overdue slice only.
        $collectable = Sale::query()
            ->where('approval_status', Sale::APPROVAL_APPROVED)
            ->where('is_draft', false)
            ->where('is_refunded', false)
            ->where('is_chargeback', false)
            ->where('status', 'completed');

        $salesTotal = (clone $collectable)->count();
        $paidSales = (clone $collectable)->whereColumn('received_amount', '>=', 'amount')->count();
        $withBalance = (clone $collectable)->whereColumn('received_amount', '<', 'amount');
        $balanceCount = (clone $withBalance)->count();
        $saleOutstanding = (float) (clone $withBalance)->sum(DB::raw('amount - received_amount'));

        // Open balance older than 30 days → Overdue (sales have no invoice due date).
        $overdueCutoff = now()->subDays(30)->toDateString();
        $overdueSales = (clone $withBalance)->whereDate('sale_date', '<', $overdueCutoff)->count();
        $openSales = max(0, $balanceCount - $overdueSales);

        $arOpen = Invoice::query()
            ->where('status', Invoice::STATUS_ISSUED)
            ->whereNull('sale_id')
            ->where('sale_balance', '>', 0);
        $arOutstanding = (float) (clone $arOpen)->sum('sale_balance');
        $arOverdue = (clone $arOpen)->whereDate('due_date', '<', today())->count();
        $arOpenNotOverdue = max(0, (clone $arOpen)->count() - $arOverdue);

        $paidCount = $paidSales;
        $openCount = $openSales + $arOpenNotOverdue;
        $overdueCount = $overdueSales + $arOverdue;
        $outstanding = round($saleOutstanding + $arOutstanding, 2);

        $leadTotal = Lead::query()->count();
        $converted = Lead::query()->where('status', 'customer')->count();
        $activeLeads = max(0, $leadTotal - $converted);

        $month = now()->month;
        $year = now()->year;
        \App\Support\TargetCarryForward::ensureMonth($month, $year);
        $monthSales = Sale::query()
            ->towardRevenue()
            ->whereMonth('sale_date', $month)
            ->whereYear('sale_date', $year);
        $monthRevenue = Sale::sumNet($monthSales);
        $monthTarget = (float) TeamTarget::query()->where('month', $month)->where('year', $year)->sum('target_amount');
        $frontRevenue = Sale::sumNet((clone $monthSales)->where('sale_type', Sale::TYPE_FRONT));
        $upsellRevenue = Sale::sumNet((clone $monthSales)->where('sale_type', Sale::TYPE_UPSELL));

        $today = now()->toDateString();
        $todaySales = Sale::query()->towardRevenue()->whereDate('sale_date', $today);
        $todayBooked = Sale::sumNet($todaySales);
        $todayReceived = round((float) (clone $todaySales)->sum('received_amount'), 2);

        $pendingQ = Sale::query()
            ->where('approval_status', Sale::APPROVAL_PENDING)
            ->where('is_draft', false);
        $pendingCount = (clone $pendingQ)->count();
        $pendingAmount = round((float) (clone $pendingQ)->sum('amount'), 2);

        $refundsMtdQ = Sale::query()
            ->where('is_refunded', true)
            ->whereMonth('refunded_at', $month)
            ->whereYear('refunded_at', $year);
        $refundsMtd = round((float) (clone $refundsMtdQ)->sum(DB::raw('COALESCE(refunded_amount, amount)')), 2);
        $refundsMtdCount = (clone $refundsMtdQ)->count();

        $chargebacksMtdQ = Sale::query()
            ->where('is_chargeback', true)
            ->whereMonth('chargeback_at', $month)
            ->whereYear('chargeback_at', $year);
        $chargebacksMtd = round((float) (clone $chargebacksMtdQ)->sum(DB::raw('COALESCE(chargeback_amount, amount)')), 2);
        $chargebacksMtdCount = (clone $chargebacksMtdQ)->count();

        $overdueTop = (clone $withBalance)
            ->whereDate('sale_date', '<', $overdueCutoff)
            ->with('user:id,name')
            ->orderByRaw('(amount - received_amount) desc')
            ->limit(5)
            ->get(['id', 'title', 'client_name', 'amount', 'received_amount', 'sale_date', 'user_id']);

        $trendStart = now()->subMonths(5)->startOfMonth();
        $trendRows = Sale::query()
            ->towardRevenue()
            ->where('sale_date', '>=', $trendStart->toDateString())
            ->toBase()
            ->select(DB::raw('YEAR(sale_date) as y'), DB::raw('MONTH(sale_date) as m'), DB::raw('SUM('.Sale::netAmountSql().') as total'))
            ->groupBy(DB::raw('YEAR(sale_date)'), DB::raw('MONTH(sale_date)'))
            ->get()
            ->keyBy(fn ($row) => $row->y . '-' . $row->m);
        $revenueLabels = [];
        $revenueValues = [];
        for ($i = 5; $i >= 0; $i--) {
            $point = now()->subMonths($i);
            $revenueLabels[] = $point->format('M');
            $key = $point->year . '-' . $point->month;
            $revenueValues[] = round((float) ($trendRows[$key]->total ?? 0), 2);
        }

        $recentSales = Sale::query()
            ->with('user:id,name')
            ->where('approval_status', Sale::APPROVAL_APPROVED)
            ->latest('sale_date')
            ->limit(5)
            ->get(['id', 'title', 'client_name', 'amount', 'status', 'sale_date', 'user_id']);
        $teams = Team::query()->sales()->with(['teamHead', 'leaders'])->whereNull('parent_team_id')->orderBy('name')->get();
        $teamCards = [];
        foreach ($teams as $team) {
            $target = (float) TeamTarget::query()
                ->where('team_id', $team->id)
                ->where('month', $month)
                ->where('year', $year)
                ->value('target_amount');
            $achieved = Sale::sumNet(
                Sale::query()
                    ->towardRevenue()
                    ->where('team_id', $team->id)
                    ->whereMonth('sale_date', $month)
                    ->whereYear('sale_date', $year)
            );
            $teamCards[] = [
                'name' => $team->name,
                'lead' => $team->headNames() ?: null,
                'target' => $target,
                'achieved' => $achieved,
                'percent' => $target > 0 ? round(($achieved / $target) * 100, 1) : 0,
            ];
        }
        usort($teamCards, fn ($a, $b) => $b['achieved'] <=> $a['achieved']);

        $leadCounts = Lead::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'ready' => true,
            'limited' => false,
            // KPI: sales still owing money (AR rare — included only in $ outstanding).
            'open_invoices' => $balanceCount,
            'invoice_total' => $salesTotal,
            'outstanding' => $outstanding,
            'converted' => $converted,
            'lead_total' => $leadTotal,
            'active_leads' => $activeLeads,
            'month_revenue' => $monthRevenue,
            'month_target' => $monthTarget,
            'month_label' => Carbon::createFromDate($year, $month, 1)->format('F'),
            'target_percent' => $monthTarget > 0 ? round(min(100, ($monthRevenue / $monthTarget) * 100), 1) : 0,
            'revenue_labels' => $revenueLabels,
            'revenue_values' => $revenueValues,
            'lead_counts' => $leadCounts,
            'invoice_chart' => [
                'labels' => ['Paid', 'Open', 'Overdue'],
                'values' => [$paidCount, $openCount, $overdueCount],
            ],
            'front_revenue' => $frontRevenue,
            'upsell_revenue' => $upsellRevenue,
            'today_booked' => $todayBooked,
            'today_received' => $todayReceived,
            'pending_count' => $pendingCount,
            'pending_amount' => $pendingAmount,
            'refunds_mtd' => $refundsMtd,
            'refunds_mtd_count' => $refundsMtdCount,
            'chargebacks_mtd' => $chargebacksMtd,
            'chargebacks_mtd_count' => $chargebacksMtdCount,
            'overdue_top' => $overdueTop,
            'team_cards' => array_slice($teamCards, 0, 6),
            'recent_sales' => $recentSales,
        ];
    }
}
