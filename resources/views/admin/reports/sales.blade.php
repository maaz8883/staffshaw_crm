@extends('admin.layout')

@section('title', 'Sales report')
@section('page-title', 'Sales report')
@section('page-icon', 'cash-stack')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', ['action' => route('admin.reports.sales')])

{{-- Money summary --}}
<div class="row g-3 mb-3">
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Net revenue</div>
                <div class="fw-bold fs-4">${{ number_format($netRevenue, 2) }}</div>
                <div class="text-muted small mt-1">After refunds &amp; chargebacks</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Gross sales</div>
                <div class="fw-bold fs-4">${{ number_format($gross, 2) }}</div>
                <div class="text-muted small mt-1">{{ number_format($salesCount) }} sale{{ $salesCount === 1 ? '' : 's' }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Refunds</div>
                <div class="fw-bold fs-4 text-danger">${{ number_format($refundTotal, 2) }}</div>
                <div class="text-muted small mt-1">{{ number_format($refundCount) }} sale{{ $refundCount === 1 ? '' : 's' }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Chargebacks</div>
                <div class="fw-bold fs-4 text-danger">${{ number_format($chargebackTotal, 2) }}</div>
                <div class="text-muted small mt-1">{{ number_format($chargebackCount) }} sale{{ $chargebackCount === 1 ? '' : 's' }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Received</div>
                <div class="fw-bold fs-4 text-success">${{ number_format($received, 2) }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Outstanding</div>
                <div class="fw-bold fs-4 text-warning">${{ number_format($outstanding, 2) }}</div>
                <div class="text-muted small mt-1">Open balances only</div>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 pb-0 fw-semibold">
                Daily net revenue
            </div>
            <div class="card-body">
                <canvas id="dailyRevenueChart" height="110"></canvas>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 pb-0 fw-semibold">
                Breakdown
            </div>
            <div class="card-body">
                <table class="table table-sm mb-0 align-middle">
                    <tbody>
                        <tr>
                            <td class="text-muted">Front</td>
                            <td class="text-end text-muted small">{{ number_format($frontCount) }}</td>
                            <td class="text-end fw-semibold">${{ number_format($frontRevenue, 2) }}</td>
                        </tr>
                        <tr>
                            <td class="text-muted">Upsell</td>
                            <td class="text-end text-muted small">{{ number_format($upsellCount) }}</td>
                            <td class="text-end fw-semibold">${{ number_format($upsellRevenue, 2) }}</td>
                        </tr>
                        <tr class="border-top">
                            <td class="fw-semibold">Net total</td>
                            <td class="text-end text-muted small">{{ number_format($salesCount) }}</td>
                            <td class="text-end fw-semibold">${{ number_format($netRevenue, 2) }}</td>
                        </tr>
                        @if($pendingApprovalCount > 0)
                        <tr>
                            <td colspan="2" class="text-warning small">Awaiting approval</td>
                            <td class="text-end fw-semibold text-warning">{{ number_format($pendingApprovalCount) }}</td>
                        </tr>
                        @endif
                    </tbody>
                </table>
                <p class="text-muted small mb-0 mt-3">Net = Gross − Refunds − Chargebacks</p>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
    new Chart(document.getElementById('dailyRevenueChart'), {
        type: 'line',
        data: {
            labels: @json($dailyLabels),
            datasets: [{
                label: 'Net revenue ($)',
                data: @json($dailyValues),
                fill: true,
                borderColor: '#2E86C1',
                backgroundColor: 'rgba(46, 134, 193, 0.12)',
                tension: 0.25,
                pointRadius: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: true,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true } }
        }
    });
</script>
@endsection
