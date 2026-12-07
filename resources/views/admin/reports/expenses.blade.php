@extends('admin.layout')

@section('title', 'Expenses report')
@section('page-title', 'Expenses report')
@section('page-icon', 'wallet2')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', [
    'action' => route('admin.reports.expenses'),
    'showCompany' => false,
    'showAgent' => false,
])

<div class="row g-3 mb-3">
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Total spend</div>
            <div class="fw-bold fs-4">{{ \App\Models\Expense::money($total) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Billable</div>
            <div class="fw-bold fs-4 text-info">{{ \App\Models\Expense::money($billable) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Not billable</div>
            <div class="fw-bold fs-4">{{ \App\Models\Expense::money($nonBillable) }}</div>
        </div></div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-transparent border-0 pb-0 fw-semibold">By category</div>
    <div class="card-body p-0">
        <table class="table table-sm mb-0 align-middle">
            <thead class="table-light">
                <tr>
                    <th>Category</th>
                    <th class="text-end">Entries</th>
                    <th class="text-end">Amount</th>
                </tr>
            </thead>
            <tbody>
            @forelse($byCategory as $row)
                <tr>
                    <td>{{ $row->category }}</td>
                    <td class="text-end">{{ number_format($row->cnt) }}</td>
                    <td class="text-end fw-semibold">{{ \App\Models\Expense::money($row->total) }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="text-muted text-center py-4">No expenses in this period.</td></tr>
            @endforelse
            </tbody>
            @if($byCategory->isNotEmpty())
            <tfoot>
                <tr class="fw-semibold">
                    <td>Total</td>
                    <td class="text-end">{{ number_format($byCategory->sum('cnt')) }}</td>
                    <td class="text-end">{{ \App\Models\Expense::money($total) }}</td>
                </tr>
            </tfoot>
            @endif
        </table>
    </div>
</div>
@endsection
