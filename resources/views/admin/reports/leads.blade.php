@extends('admin.layout')

@section('title', 'Leads report')
@section('page-title', 'Leads report')
@section('page-icon', 'funnel')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', [
    'action' => route('admin.reports.leads'),
    'showCompany' => false,
    'showAgent' => true,
])

<div class="row g-3 mb-3">
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">New leads</div>
            <div class="fw-bold fs-4">{{ number_format($total) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Converted</div>
            <div class="fw-bold fs-4 text-success">{{ number_format($converted) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Conversion rate</div>
            <div class="fw-bold fs-4">{{ $conversionRate }}%</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Open pipeline value</div>
            <div class="fw-bold fs-4">${{ number_format($pipelineValue, 2) }}</div>
        </div></div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 pb-0 fw-semibold">By status</div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0 align-middle">
                    <thead class="table-light"><tr><th>Status</th><th class="text-end">Count</th></tr></thead>
                    <tbody>
                    @forelse($byStatus as $status => $count)
                        <tr>
                            <td>{{ \App\Models\Lead::STATUS_LABELS[$status] ?? $status }}</td>
                            <td class="text-end">{{ number_format($count) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="2" class="text-muted text-center py-4">No leads in this period.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 pb-0 fw-semibold">By source</div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0 align-middle">
                    <thead class="table-light"><tr><th>Source</th><th class="text-end">Count</th></tr></thead>
                    <tbody>
                    @forelse($bySource as $row)
                        <tr>
                            <td class="text-capitalize">{{ str_replace('_', ' ', $row->src) }}</td>
                            <td class="text-end">{{ number_format($row->cnt) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="2" class="text-muted text-center py-4">No leads in this period.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
