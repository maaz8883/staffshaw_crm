@extends('admin.layout')

@section('title', 'Team report')
@section('page-title', 'Team report')
@section('page-icon', 'people')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', [
    'action' => route('admin.reports.team'),
    'showAgent' => false,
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
            <div class="text-muted small">Refunds</div>
            <div class="fw-bold fs-4 text-danger">${{ number_format($summaryRefunds, 2) }}</div>
        </div></div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 pb-0 fw-semibold">Net revenue by team</div>
            <div class="card-body">
                <canvas id="teamRevenueChart" height="120"></canvas>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 pb-0 fw-semibold">Breakdown</div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height: 420px;">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Team</th>
                                <th class="text-end">Sales</th>
                                <th class="text-end">Refunds</th>
                                <th class="text-end">Net</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($revenueByTeam as $row)
                            <tr>
                                <td class="fw-semibold">{{ $row['team']->name }}</td>
                                <td class="text-end">{{ number_format($row['count']) }}</td>
                                <td class="text-end text-danger">${{ number_format($row['refunds'], 2) }}</td>
                                <td class="text-end fw-semibold">${{ number_format($row['revenue'], 2) }}</td>
                            </tr>
                            @empty
                            <tr><td colspan="4" class="text-muted text-center py-3">No sales in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
    const ctx = document.getElementById('teamRevenueChart');
    if (ctx) {
        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: @json($teamChartLabels),
                datasets: [{
                    label: 'Net revenue ($)',
                    data: @json($teamChartValues),
                    backgroundColor: 'rgba(46, 134, 193, 0.65)',
                    borderColor: '#2E86C1',
                    borderWidth: 1
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: true,
                plugins: { legend: { display: false } },
                scales: {
                    y: { beginAtZero: true },
                    x: { ticks: { maxRotation: 45, minRotation: 0 } }
                }
            }
        });
    }
</script>
@endsection
