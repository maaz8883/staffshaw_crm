@extends('admin.layout')

@section('title', 'Company report')
@section('page-title', 'Company report')
@section('page-icon', 'buildings')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', [
    'action' => route('admin.reports.company'),
    'showCompany' => false,
    'showTeam' => false,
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
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-transparent border-0 pb-0 fw-semibold">By company</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Company</th>
                        <th class="text-end">Sales</th>
                        <th class="text-end">Pending approval</th>
                        <th class="text-end">Net revenue</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($companyRows as $row)
                    <tr>
                        <td class="fw-semibold">{{ $row['company']->name }}</td>
                        <td class="text-end">{{ number_format($row['sales_count']) }}</td>
                        <td class="text-end {{ $row['pending_approval'] > 0 ? 'text-warning fw-semibold' : 'text-muted' }}">
                            {{ number_format($row['pending_approval']) }}
                        </td>
                        <td class="text-end fw-semibold">${{ number_format($row['revenue'], 2) }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="4" class="text-muted text-center py-4">No sales in this period.</td></tr>
                    @endforelse
                </tbody>
                @if($companyRows->isNotEmpty())
                <tfoot>
                    <tr class="fw-semibold">
                        <td>Total</td>
                        <td class="text-end">{{ number_format($summarySales) }}</td>
                        <td></td>
                        <td class="text-end">${{ number_format($summaryNet, 2) }}</td>
                    </tr>
                </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>
@endsection
