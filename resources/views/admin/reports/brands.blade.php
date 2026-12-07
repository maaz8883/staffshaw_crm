@extends('admin.layout')

@section('title', 'Brand report')
@section('page-title', 'Brand report')
@section('page-icon', 'tags')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', [
    'action' => route('admin.reports.brands'),
    'showAgent' => true,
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
            <div class="text-muted small">Received</div>
            <div class="fw-bold fs-4 text-success">${{ number_format($summaryReceived, 2) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Sales</div>
            <div class="fw-bold fs-4">{{ number_format($summarySales) }}</div>
        </div></div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-transparent border-0 pb-0 fw-semibold">By brand (net revenue)</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Brand</th>
                        <th class="text-end">Sales</th>
                        <th class="text-end">Net revenue</th>
                        <th class="text-end">Received</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($brandRows as $row)
                    <tr>
                        <td class="fw-semibold">{{ $row['brand']->name }}</td>
                        <td class="text-end">{{ number_format($row['count']) }}</td>
                        <td class="text-end fw-semibold">${{ number_format($row['revenue'], 2) }}</td>
                        <td class="text-end">${{ number_format($row['received'], 2) }}</td>
                    </tr>
                @empty
                    @if($unassignedCount === 0)
                    <tr><td colspan="4" class="text-muted text-center py-4">No brand data.</td></tr>
                    @endif
                @endforelse
                @if($unassignedCount > 0)
                    <tr class="text-muted">
                        <td>No brand</td>
                        <td class="text-end">{{ number_format($unassignedCount) }}</td>
                        <td class="text-end">${{ number_format($unassignedRevenue, 2) }}</td>
                        <td class="text-end">${{ number_format($unassignedReceived ?? 0, 2) }}</td>
                    </tr>
                @endif
                </tbody>
                @if($summarySales > 0)
                <tfoot>
                    <tr class="fw-semibold">
                        <td>Total</td>
                        <td class="text-end">{{ number_format($summarySales) }}</td>
                        <td class="text-end">${{ number_format($summaryNet, 2) }}</td>
                        <td class="text-end">${{ number_format($summaryReceived, 2) }}</td>
                    </tr>
                </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>
@endsection
