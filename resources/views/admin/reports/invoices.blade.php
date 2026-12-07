@extends('admin.layout')

@section('title', 'Invoices & payments')
@section('page-title', 'Invoices & payments')
@section('page-icon', 'receipt')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', [
    'action' => route('admin.reports.invoices'),
    'showCompany' => false,
    'showTeam' => false,
    'showAgent' => false,
])

@php $org = $canViewOrgReports ?? false; @endphp
<div class="row g-3 mb-3">
    @if($org)
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">AR issued</div>
            <div class="fw-bold fs-4">${{ number_format($arIssued, 2) }}</div>
            <div class="text-muted small mt-1">{{ number_format($standaloneCount) }} invoice{{ $standaloneCount === 1 ? '' : 's' }}</div>
        </div></div>
    </div>
    @endif
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">{{ $org ? 'Open AR' : 'Open sale balance' }}</div>
            <div class="fw-bold fs-4 text-warning">${{ number_format($arOpen, 2) }}</div>
        </div></div>
    </div>
    @if($org)
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Overdue AR</div>
            <div class="fw-bold fs-4 text-danger">${{ number_format($arOverdue, 2) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">AR payments</div>
            <div class="fw-bold fs-4 text-success">${{ number_format($paymentsInPeriod, 2) }}</div>
        </div></div>
    </div>
    @endif
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Sale receipts</div>
            <div class="fw-bold fs-4">${{ number_format($saleReceiptsTotal, 2) }}</div>
            <div class="text-muted small mt-1">{{ number_format($saleReceiptsCount) }} receipt{{ $saleReceiptsCount === 1 ? '' : 's' }}</div>
        </div></div>
    </div>
</div>

<p class="text-muted small mb-0">
    <strong>AR</strong> = standalone invoices (not linked to a sale).
    <strong>Sale receipts</strong> = payment receipts created on approved sales.
</p>
@endsection
