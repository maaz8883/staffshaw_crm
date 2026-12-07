@extends('admin.layout')

@section('title', 'Year report')
@section('page-title', 'Year report')
@section('page-icon', 'calendar3')

@section('content')
@include('admin.reports._subnav')

<form method="get" action="{{ route('admin.reports.year') }}" class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-6 col-md-auto">
                <label class="form-label small text-muted mb-0">Year</label>
                <select name="year" class="form-select form-select-sm" style="min-width:110px" onchange="this.form.submit()">
                    @foreach(range((int) now()->year + 1, 2020, -1) as $y)
                        <option value="{{ $y }}" @selected((int) $year === $y)>{{ $y }}</option>
                    @endforeach
                </select>
            </div>
            @if($canViewOrgReports && !($singleCompany ?? false) && $companies->isNotEmpty())
            <div class="col-12 col-md-auto">
                <label class="form-label small text-muted mb-0">Company</label>
                <select name="company_id" class="form-select form-select-sm" style="min-width:160px" onchange="this.form.submit()">
                    <option value="">All companies</option>
                    @foreach($companies as $c)
                        <option value="{{ $c->id }}" @selected(($filters['company_id'] ?? '') == $c->id)>{{ $c->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            @if($teams->count() > 1)
            <div class="col-12 col-md-auto">
                <label class="form-label small text-muted mb-0">Team</label>
                <select name="team_id" class="form-select form-select-sm js-select2" data-width="180px" style="width:180px" onchange="this.form.submit()">
                    <option value="">All teams</option>
                    @foreach($teams as $t)
                        <option value="{{ $t->id }}" @selected(($filters['team_id'] ?? '') == $t->id)>{{ $t->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="col-auto">
                <a href="{{ route('admin.reports.year', ['year' => $year]) }}" class="btn btn-outline-secondary btn-sm">Reset</a>
            </div>
        </div>
        <div class="text-muted small mt-2 mb-0">Full year <strong>{{ $year }}</strong> · net = after refunds &amp; chargebacks</div>
    </div>
</form>

{{-- Annual KPIs --}}
<div class="row g-3 mb-3">
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Net revenue</div>
            <div class="fw-bold fs-4">${{ number_format($totals['net'], 2) }}</div>
            <div class="text-muted small mt-1">{{ number_format($totals['sales_count']) }} sales</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Gross</div>
            <div class="fw-bold fs-4">${{ number_format($totals['gross'], 2) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Refunds</div>
            <div class="fw-bold fs-4 text-danger">${{ number_format($totals['refunds'], 2) }}</div>
            <div class="text-muted small mt-1">{{ number_format($totals['refund_count']) }} sales</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Chargebacks</div>
            <div class="fw-bold fs-4 text-danger">${{ number_format($totals['chargebacks'], 2) }}</div>
            <div class="text-muted small mt-1">{{ number_format($totals['chargeback_count']) }} sales</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Received</div>
            <div class="fw-bold fs-4 text-success">${{ number_format($totals['received'], 2) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Front / Upsell</div>
            <div class="fw-bold fs-5">${{ number_format($totals['front'], 0) }} <span class="text-muted">/</span> ${{ number_format($totals['upsell'], 0) }}</div>
            @if($totals['pending_count'] > 0)
                <div class="text-warning small mt-1">{{ number_format($totals['pending_count']) }} awaiting approval</div>
            @endif
        </div></div>
    </div>
</div>

@if($bestMonth)
<div class="row g-3 mb-3">
    <div class="col-md-6">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3 d-flex justify-content-between align-items-center">
            <div>
                <div class="text-muted small">Best month</div>
                <div class="fw-semibold">{{ $bestMonth['full_label'] }}</div>
            </div>
            <div class="text-end">
                <div class="fw-bold text-success">${{ number_format($bestMonth['net'], 2) }}</div>
                <div class="text-muted small">{{ number_format($bestMonth['sales_count']) }} sales</div>
            </div>
        </div></div>
    </div>
    <div class="col-md-6">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3 d-flex justify-content-between align-items-center">
            <div>
                <div class="text-muted small">Softest month{{ ($worstMonth['sales_count'] ?? 0) === 0 ? ' (with sales)' : '' }}</div>
                <div class="fw-semibold">{{ $worstMonth['full_label'] ?? '—' }}</div>
            </div>
            <div class="text-end">
                <div class="fw-bold">${{ number_format($worstMonth['net'] ?? 0, 2) }}</div>
                <div class="text-muted small">{{ number_format($worstMonth['sales_count'] ?? 0) }} sales</div>
            </div>
        </div></div>
    </div>
</div>
@endif

{{-- Charts --}}
<div class="row g-3 mb-3">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 pb-0 fw-semibold">Monthly net revenue · {{ $year }}</div>
            <div class="card-body">
                <canvas id="yearNetChart" height="120"></canvas>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 pb-0 fw-semibold">Front vs Upsell</div>
            <div class="card-body">
                <canvas id="yearMixChart" height="120"></canvas>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm mb-3">
    <div class="card-header bg-transparent border-0 pb-0 fw-semibold">Refunds &amp; chargebacks by month</div>
    <div class="card-body">
        <canvas id="yearDisputeChart" height="80"></canvas>
    </div>
</div>

{{-- Month table --}}
<div class="card border-0 shadow-sm">
    <div class="card-header bg-transparent border-0 pb-0 fw-semibold">Month-by-month</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Month</th>
                        <th class="text-end">Sales</th>
                        <th class="text-end">Gross</th>
                        <th class="text-end">Refunds</th>
                        <th class="text-end">Chargebacks</th>
                        <th class="text-end">Net</th>
                        <th class="text-end">Received</th>
                        <th class="text-end">Front</th>
                        <th class="text-end">Upsell</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                @foreach($months as $row)
                    <tr class="{{ $row['sales_count'] === 0 && $row['refunds'] == 0 && $row['chargebacks'] == 0 ? 'text-muted' : '' }}">
                        <td class="fw-semibold">{{ $row['full_label'] }}</td>
                        <td class="text-end">{{ number_format($row['sales_count']) }}</td>
                        <td class="text-end">${{ number_format($row['gross'], 2) }}</td>
                        <td class="text-end text-danger">
                            ${{ number_format($row['refunds'], 2) }}
                            @if($row['refund_count'] > 0)<span class="small text-muted">({{ $row['refund_count'] }})</span>@endif
                        </td>
                        <td class="text-end text-danger">
                            ${{ number_format($row['chargebacks'], 2) }}
                            @if($row['chargeback_count'] > 0)<span class="small text-muted">({{ $row['chargeback_count'] }})</span>@endif
                        </td>
                        <td class="text-end fw-semibold">${{ number_format($row['net'], 2) }}</td>
                        <td class="text-end">${{ number_format($row['received'], 2) }}</td>
                        <td class="text-end">${{ number_format($row['front'], 2) }}</td>
                        <td class="text-end">${{ number_format($row['upsell'], 2) }}</td>
                        <td class="text-end">
                            <a class="btn btn-sm btn-outline-secondary py-0"
                               href="{{ route('admin.reports.sales', ['year' => $year, 'month' => $row['month']]) }}">Open</a>
                        </td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot>
                    <tr class="fw-semibold">
                        <td>Total {{ $year }}</td>
                        <td class="text-end">{{ number_format($totals['sales_count']) }}</td>
                        <td class="text-end">${{ number_format($totals['gross'], 2) }}</td>
                        <td class="text-end text-danger">${{ number_format($totals['refunds'], 2) }}</td>
                        <td class="text-end text-danger">${{ number_format($totals['chargebacks'], 2) }}</td>
                        <td class="text-end">${{ number_format($totals['net'], 2) }}</td>
                        <td class="text-end">${{ number_format($totals['received'], 2) }}</td>
                        <td class="text-end">${{ number_format($totals['front'], 2) }}</td>
                        <td class="text-end">${{ number_format($totals['upsell'], 2) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
    const labels = @json($chartLabels);

    new Chart(document.getElementById('yearNetChart'), {
        type: 'bar',
        data: {
            labels,
            datasets: [{
                label: 'Net revenue ($)',
                data: @json($chartNet),
                backgroundColor: 'rgba(46, 134, 193, 0.7)',
                borderColor: '#2E86C1',
                borderWidth: 1
            }]
        },
        options: {
            responsive: true,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true } }
        }
    });

    new Chart(document.getElementById('yearMixChart'), {
        type: 'bar',
        data: {
            labels,
            datasets: [
                {
                    label: 'Front',
                    data: @json($chartFront),
                    backgroundColor: 'rgba(99, 102, 241, 0.75)',
                    stack: 'mix'
                },
                {
                    label: 'Upsell',
                    data: @json($chartUpsell),
                    backgroundColor: 'rgba(34, 197, 94, 0.75)',
                    stack: 'mix'
                }
            ]
        },
        options: {
            responsive: true,
            plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } } },
            scales: {
                x: { stacked: true },
                y: { stacked: true, beginAtZero: true }
            }
        }
    });

    new Chart(document.getElementById('yearDisputeChart'), {
        type: 'line',
        data: {
            labels,
            datasets: [
                {
                    label: 'Refunds',
                    data: @json($chartRefunds),
                    borderColor: '#ef4444',
                    backgroundColor: 'rgba(239, 68, 68, 0.12)',
                    fill: true,
                    tension: 0.25,
                    pointRadius: 3
                },
                {
                    label: 'Chargebacks',
                    data: @json($chartChargebacks),
                    borderColor: '#7f1d1d',
                    backgroundColor: 'rgba(127, 29, 29, 0.08)',
                    fill: true,
                    tension: 0.25,
                    pointRadius: 3
                }
            ]
        },
        options: {
            responsive: true,
            plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } } },
            scales: { y: { beginAtZero: true } }
        }
    });
</script>
@endsection
