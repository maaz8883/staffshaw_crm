<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Team;
use App\Models\UserActivityLog;
use App\Services\ActivityLogger;
use App\Support\AuthScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Dedicated list + add UI for sale refunds and chargebacks (disputes).
 */
class SaleDisputeController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeView();

        $type = $request->get('type', '');
        $month = $request->filled('month') ? (int) $request->month : null;
        $year = $request->filled('year') ? (int) $request->year : (int) now()->year;

        $query = $this->scopedSales()
            ->with(['user', 'brand', 'team', 'refundedBy', 'chargebackBy'])
            ->where(function (Builder $q) {
                $q->where('is_refunded', true)->orWhere('is_chargeback', true);
            });

        if ($type === 'refund') {
            $query->where('is_refunded', true);
        } elseif ($type === 'chargeback') {
            $query->where('is_chargeback', true);
        }

        // Filter by when the refund/chargeback happened (not sale_date).
        if ($year) {
            $query->where(function (Builder $q) use ($year, $month, $type) {
                if ($type === 'refund') {
                    $q->whereYear('refunded_at', $year);
                    if ($month) {
                        $q->whereMonth('refunded_at', $month);
                    }
                } elseif ($type === 'chargeback') {
                    $q->whereYear('chargeback_at', $year);
                    if ($month) {
                        $q->whereMonth('chargeback_at', $month);
                    }
                } else {
                    $q->where(function (Builder $inner) use ($year, $month) {
                        $inner->where(function (Builder $r) use ($year, $month) {
                            $r->where('is_refunded', true)->whereYear('refunded_at', $year);
                            if ($month) {
                                $r->whereMonth('refunded_at', $month);
                            }
                        })->orWhere(function (Builder $c) use ($year, $month) {
                            $c->where('is_chargeback', true)->whereYear('chargeback_at', $year);
                            if ($month) {
                                $c->whereMonth('chargeback_at', $month);
                            }
                        });
                    });
                }
            });
        }

        $rows = $query
            ->orderByRaw('COALESCE(chargeback_at, refunded_at, updated_at) DESC')
            ->paginate(25)
            ->withQueryString();

        return view('admin.disputes.index', [
            'rows' => $rows,
            'filters' => [
                'type' => $type,
                'month' => $month,
                'year' => $year,
            ],
            'canAdd' => $this->canAdd(),
        ]);
    }

    public function create(): View
    {
        abort_unless($this->canAdd(), 403);

        return view('admin.disputes.create', [
            'brands' => AuthScope::brandsForDropdown(),
        ]);
    }

    public function searchSales(Request $request): JsonResponse
    {
        abort_unless($this->canAdd(), 403);

        $request->validate([
            'q' => 'nullable|string|max:120',
            'brand_id' => 'nullable|integer',
            'month' => 'nullable|integer|min:1|max:12',
            'year' => 'nullable|integer|min:2000|max:2100',
            'type' => 'nullable|in:refund,chargeback',
        ]);

        $query = $this->scopedSales()
            ->with(['brand:id,name', 'user:id,name'])
            ->where('approval_status', Sale::APPROVAL_APPROVED)
            ->where('is_draft', false);

        // Prefer sales not already marked for the chosen type.
        if ($request->get('type') === 'refund') {
            $query->where('is_refunded', false);
        } elseif ($request->get('type') === 'chargeback') {
            $query->where('is_chargeback', false);
        }

        if ($request->filled('q')) {
            $q = trim((string) $request->q);
            $query->where(function (Builder $inner) use ($q) {
                $inner->where('client_name', 'like', "%{$q}%")
                    ->orWhere('title', 'like', "%{$q}%")
                    ->orWhere('client_email', 'like', "%{$q}%")
                    ->orWhere('sales_agent_name', 'like', "%{$q}%");
                if (ctype_digit($q)) {
                    $inner->orWhere('id', (int) $q);
                }
            });
        }

        if ($request->filled('brand_id')) {
            $query->where('brand_id', (int) $request->brand_id);
        }
        if ($request->filled('month')) {
            $query->whereMonth('sale_date', (int) $request->month);
        }
        if ($request->filled('year')) {
            $query->whereYear('sale_date', (int) $request->year);
        }

        $sales = $query->orderByDesc('sale_date')->limit(40)->get();

        return response()->json([
            'results' => $sales->map(fn (Sale $s) => [
                'id' => $s->id,
                'text' => '#'.$s->id.' · '.$s->client_name.' · '.$s->title
                    .' · $'.number_format((float) $s->amount, 2)
                    .' · '.$s->sale_date?->format('d M Y')
                    .' · '.($s->brand?->name ?? '—'),
                'amount' => (float) $s->amount,
                'received' => (float) $s->received_amount,
                'sale_date' => $s->sale_date?->toDateString(),
                'client' => $s->client_name,
                'title' => $s->title,
                'brand' => $s->brand?->name,
                'agent' => $s->user?->name ?: $s->sales_agent_name,
                'is_refunded' => (bool) $s->is_refunded,
                'is_chargeback' => (bool) $s->is_chargeback,
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->canAdd(), 403);

        $validated = $request->validate([
            'sale_id' => ['required', 'integer', 'exists:sales,id'],
            'type' => ['required', 'in:refund,chargeback'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'event_date' => ['required', 'date'],
        ]);

        $sale = $this->scopedSales()->whereKey($validated['sale_id'])->firstOrFail();
        abort_unless($this->canToggle($sale), 403);

        $max = round((float) $sale->amount, 2);
        $amount = round((float) $validated['amount'], 2);
        if ($amount > $max) {
            return back()->withInput()->withErrors([
                'amount' => 'Amount cannot exceed the sale total ($'.number_format($max, 2).').',
            ]);
        }

        $eventAt = Carbon::parse($validated['event_date'])->startOfDay();

        if ($validated['type'] === 'refund') {
            if ($sale->is_refunded) {
                return back()->withInput()->withErrors(['sale_id' => 'This sale is already marked as refunded.']);
            }

            $prev = $sale->status === Sale::STATUS_CHARGEBACK
                ? ($sale->status_before_chargeback ?? 'completed')
                : $sale->status;
            if (! in_array($prev, Sale::STATUSES, true)) {
                $prev = 'completed';
            }

            $sale->update([
                'is_refunded' => true,
                'refunded_at' => $eventAt,
                'refunded_by' => Auth::id(),
                'refunded_amount' => $amount,
                'status_before_refund' => $prev,
                'status' => Sale::STATUS_REFUNDED,
            ]);

            ActivityLogger::log(
                Auth::user(),
                UserActivityLog::TYPE_SALE_REFUNDED,
                "Marked sale as refunded: {$sale->title} (refund \$".number_format($amount, 2).' on '.$eventAt->format('d M Y').')'
            );

            return redirect()
                ->route('admin.disputes.index', ['type' => 'refund'])
                ->with('success', 'Refund recorded on sale #'.$sale->id.'.');
        }

        if ($sale->is_chargeback) {
            return back()->withInput()->withErrors(['sale_id' => 'This sale is already marked as chargeback.']);
        }

        $prev = $sale->status === Sale::STATUS_REFUNDED
            ? ($sale->status_before_refund ?? 'completed')
            : $sale->status;
        if (! in_array($prev, Sale::STATUSES, true)) {
            $prev = 'completed';
        }

        $sale->update([
            'is_chargeback' => true,
            'chargeback_at' => $eventAt,
            'chargeback_by' => Auth::id(),
            'chargeback_amount' => $amount,
            'status_before_chargeback' => $prev,
            'status' => Sale::STATUS_CHARGEBACK,
        ]);

        ActivityLogger::log(
            Auth::user(),
            UserActivityLog::TYPE_SALE_CHARGEBACK,
            "Marked sale as chargeback: {$sale->title} (chargeback \$".number_format($amount, 2).' on '.$eventAt->format('d M Y').')'
        );

        return redirect()
            ->route('admin.disputes.index', ['type' => 'chargeback'])
            ->with('success', 'Chargeback recorded on sale #'.$sale->id.'.');
    }

    private function authorizeView(): void
    {
        $user = Auth::user();
        abort_unless($user && $user->hasRole([
            Role::ADMIN,
            Role::MANAGER,
            Role::AGENT,
            Role::PROJECT_MANAGER,
            Role::FINANCE,
        ]), 403);
    }

    private function canAdd(): bool
    {
        $user = Auth::user();
        if (! $user || $user->hasRole([Role::FINANCE, Role::PROJECT_MANAGER])) {
            return false;
        }
        if ($user->hasRole([Role::ADMIN, Role::MANAGER])) {
            return true;
        }

        // Team lead / sub-team head (usually Agent role) — same people who can approve.
        return Team::headedBy($user->id)->exists()
            || \App\Models\SubTeamHead::where('user_id', $user->id)->exists();
    }

    private function canToggle(Sale $sale): bool
    {
        $user = Auth::user();
        if ($user->hasRole([Role::ADMIN, Role::MANAGER])) {
            return true;
        }
        if ($sale->team_id && Team::headedBy($user->id)->where('id', $sale->team_id)->exists()) {
            return true;
        }
        if ((int) $sale->user_id === (int) $user->id) {
            return false;
        }
        $subTeamHeadIds = \App\Models\SubTeamHead::where('user_id', $user->id)->pluck('id');
        if ($subTeamHeadIds->isEmpty()) {
            return false;
        }
        $saleUser = \App\Models\User::find($sale->user_id);

        return $saleUser && $subTeamHeadIds->contains((int) $saleUser->sub_team_head_id);
    }

    private function scopedSales(): Builder
    {
        $user = Auth::user();
        $query = Sale::query()->where('is_draft', false);

        if (AuthScope::seesAllMoney()) {
            return $query;
        }

        if ($user->hasRole(Role::PROJECT_MANAGER)) {
            return $query->whereIn('team_id', $user->approvedTeamIdsWithSubTeams());
        }

        if (Team::headedBy($user->id)->exists()) {
            return $query->whereIn('team_id', Team::headedBy($user->id)->pluck('id'));
        }

        $subTeamHeadIds = \App\Models\SubTeamHead::where('user_id', $user->id)->pluck('id');
        if ($subTeamHeadIds->isNotEmpty()) {
            $memberIds = \App\Models\User::whereIn('sub_team_head_id', $subTeamHeadIds)
                ->pluck('id')->push($user->id)->unique()->values()->all();

            return $query->where(function (Builder $q) use ($memberIds, $user) {
                $q->whereIn('user_id', $memberIds);
                if ($user->team_id) {
                    $q->orWhere(function (Builder $q2) use ($user) {
                        $q2->whereNull('user_id')->where('team_id', $user->team_id);
                    });
                }
            });
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where('user_id', $user->id);
            if ($user->team_id) {
                $q->orWhere(function (Builder $q2) use ($user) {
                    $q2->whereNull('user_id')->where('team_id', $user->team_id);
                });
            }
        });
    }
}
