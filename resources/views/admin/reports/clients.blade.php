@extends('admin.layout')

@section('title', 'Clients report')
@section('page-title', 'Clients report')
@section('page-icon', 'people-fill')

@section('content')
@include('admin.reports._subnav')
@include('admin.reports._filters', [
    'action' => route('admin.reports.clients'),
    'showCompany' => false,
    'showAgent' => false,
])

<div class="row g-3 mb-3">
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">New clients</div>
            <div class="fw-bold fs-4">{{ number_format($newClients) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-4">
        <div class="card border-0 shadow-sm h-100"><div class="card-body py-3">
            <div class="text-muted small">Active clients</div>
            <div class="fw-bold fs-4">{{ number_format($activeClients) }}</div>
            <div class="text-muted small mt-1">All time</div>
        </div></div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-transparent border-0 pb-0 fw-semibold">Top clients by net revenue (period)</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Client</th>
                        <th>Email</th>
                        <th class="text-end">Net revenue</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($topClients as $i => $client)
                    <tr>
                        <td class="text-muted">{{ $i + 1 }}</td>
                        <td>
                            <a href="{{ route('admin.clients.show', $client) }}" class="fw-semibold text-decoration-none">{{ $client->name }}</a>
                        </td>
                        <td class="text-muted">{{ $client->email ?: '—' }}</td>
                        <td class="text-end fw-semibold">${{ number_format((float) ($client->period_revenue ?? 0), 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-muted text-center py-4">No clients with sales in this period.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
