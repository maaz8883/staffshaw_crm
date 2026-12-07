@extends('admin.layout')

@section('title', 'Merchant report')
@section('page-title', 'Merchant report')
@section('page-icon', 'credit-card')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', [
    'action' => route('admin.reports.merchants'),
    'showAgent' => true,
])

@php
    $totGross = $merchantRows->sum('gross_total');
    $totRefund = $merchantRows->sum('refunded');
    $totCb = $merchantRows->sum('chargeback');
    $totNet = $merchantRows->sum('net_total');
@endphp

<div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Gross</div>
            <div class="fw-bold fs-5">${{ number_format($totGross, 2) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Refunds</div>
            <div class="fw-bold fs-5 text-danger">${{ number_format($totRefund, 2) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Chargebacks</div>
            <div class="fw-bold fs-5 text-danger">${{ number_format($totCb, 2) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Net</div>
            <div class="fw-bold fs-5">${{ number_format($totNet, 2) }}</div>
        </div></div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-transparent border-0 pb-0 fw-semibold">By merchant</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Merchant</th>
                        <th class="text-end">Sales</th>
                        <th class="text-end">Gross</th>
                        <th class="text-end">Refunds</th>
                        <th class="text-end">Chargebacks</th>
                        <th class="text-end">Net</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($merchantRows as $row)
                    <tr>
                        <td class="fw-semibold">{{ $row['merchant'] }}</td>
                        <td class="text-end">{{ number_format($row['transactions']) }}</td>
                        <td class="text-end">${{ number_format($row['gross_total'], 2) }}</td>
                        <td class="text-end text-danger">
                            ${{ number_format($row['refunded'], 2) }}
                            @if($row['refund_count'] > 0)<span class="text-muted small">({{ $row['refund_count'] }})</span>@endif
                        </td>
                        <td class="text-end text-danger">
                            ${{ number_format($row['chargeback'] ?? 0, 2) }}
                            @if(($row['chargeback_count'] ?? 0) > 0)<span class="text-muted small">({{ $row['chargeback_count'] }})</span>@endif
                        </td>
                        <td class="text-end fw-semibold">${{ number_format($row['net_total'], 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-muted text-center py-4">No merchant data for this period.</td></tr>
                @endforelse
                </tbody>
                @if($merchantRows->isNotEmpty())
                <tfoot>
                    <tr class="fw-semibold">
                        <td>Total</td>
                        <td class="text-end">{{ number_format($merchantRows->sum('transactions')) }}</td>
                        <td class="text-end">${{ number_format($totGross, 2) }}</td>
                        <td class="text-end text-danger">${{ number_format($totRefund, 2) }}</td>
                        <td class="text-end text-danger">${{ number_format($totCb, 2) }}</td>
                        <td class="text-end">${{ number_format($totNet, 2) }}</td>
                    </tr>
                </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>
<p class="text-muted small mt-2 mb-0">Net = Gross − Refunds − Chargebacks</p>
@endsection
