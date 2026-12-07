@extends('admin.layout')

@section('title', 'Agents report')
@section('page-title', 'Agents report')
@section('page-icon', 'person-badge')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', [
    'action' => route('admin.reports.user'),
])

<div class="row g-3 mb-3">
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Net revenue</div>
            <div class="fw-bold fs-4">${{ number_format($summaryNet, 2) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Sales</div>
            <div class="fw-bold fs-4">{{ number_format($summarySales) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Agents with sales</div>
            <div class="fw-bold fs-4">{{ number_format($userRows->count()) }}</div>
        </div></div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-transparent border-0 pb-0 fw-semibold">Agent leaderboard (net revenue)</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Agent</th>
                        <th>Team</th>
                        @unless($singleCompany ?? false)<th>Company</th>@endunless
                        <th class="text-end">Sales</th>
                        <th class="text-end">Net revenue</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($userRows as $i => $row)
                    <tr>
                        <td class="text-muted">{{ $i + 1 }}</td>
                        <td class="fw-semibold">{{ $row['user']->name }}</td>
                        <td class="text-muted small">{{ $row['user']->team?->name ?? '—' }}</td>
                        @unless($singleCompany ?? false)
                        <td class="text-muted small">{{ $row['user']->company?->name ?? '—' }}</td>
                        @endunless
                        <td class="text-end">{{ number_format($row['count']) }}</td>
                        <td class="text-end fw-semibold">${{ number_format($row['revenue'], 2) }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="{{ ($singleCompany ?? false) ? 5 : 6 }}" class="text-muted text-center py-4">No sales in this period.</td></tr>
                    @endforelse
                </tbody>
                @if($userRows->isNotEmpty())
                <tfoot>
                    <tr class="fw-semibold">
                        <td colspan="{{ ($singleCompany ?? false) ? 4 : 5 }}">Total</td>
                        <td class="text-end">{{ number_format($summarySales) }}</td>
                        <td class="text-end">${{ number_format($summaryNet, 2) }}</td>
                    </tr>
                </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>
@endsection
