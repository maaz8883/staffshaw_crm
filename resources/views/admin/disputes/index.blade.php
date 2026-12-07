@extends('admin.layout')

@section('title', 'Refunds & Chargebacks')
@section('page-title', 'Refunds & Chargebacks')
@section('page-icon', 'arrow-repeat')

@section('content')
<div class="mb-3 d-flex flex-wrap gap-2 align-items-end justify-content-between">
    <form method="GET" class="d-flex flex-wrap gap-2 align-items-end">
        <div>
            <label class="form-label small text-muted mb-0">Type</label>
            <select name="type" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                <option value="">All</option>
                <option value="refund" @selected(($filters['type'] ?? '') === 'refund')>Refund</option>
                <option value="chargeback" @selected(($filters['type'] ?? '') === 'chargeback')>Chargeback</option>
            </select>
        </div>
        <div>
            <label class="form-label small text-muted mb-0">Month</label>
            <select name="month" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                <option value="">All months</option>
                @foreach(range(1, 12) as $m)
                    <option value="{{ $m }}" @selected((int) ($filters['month'] ?? 0) === $m)>{{ \Carbon\Carbon::create()->month($m)->format('F') }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label small text-muted mb-0">Year</label>
            <select name="year" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                <option value="">All years</option>
                @foreach(range((int) now()->year + 1, 2020, -1) as $y)
                    <option value="{{ $y }}" @selected((int) ($filters['year'] ?? 0) === $y)>{{ $y }}</option>
                @endforeach
            </select>
        </div>
        <a href="{{ route('admin.disputes.index') }}" class="btn btn-outline-secondary btn-sm">Reset</a>
    </form>

    @if($canAdd ?? false)
    <a href="{{ route('admin.disputes.create') }}" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-lg"></i> Add Refund / Chargeback
    </a>
    @endif
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-striped mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Type</th>
                        <th>Event date</th>
                        <th>Amount</th>
                        <th>Sale</th>
                        <th>Client</th>
                        <th>Sale date</th>
                        <th>Brand</th>
                        <th>By</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($entries as $entry)
                    @php
                        $sale = $entry['sale'];
                        $type = $entry['type'];
                    @endphp
                    <tr>
                        <td>
                            @if($type === 'chargeback')
                                <span class="badge bg-dark">Chargeback</span>
                            @else
                                <span class="badge bg-danger">Refund</span>
                            @endif
                        </td>
                        <td>{{ $entry['event_at']?->format('d M Y') ?? '—' }}</td>
                        <td class="text-danger fw-semibold">${{ number_format($entry['amount'], 2) }}</td>
                        <td>
                            <a href="{{ route('admin.sales.show', $sale) }}">#{{ $sale->id }}</a>
                            <div class="small text-muted">{{ \Illuminate\Support\Str::limit($sale->title, 40) }}</div>
                        </td>
                        <td>{{ $sale->client_name }}</td>
                        <td>{{ $sale->sale_date?->format('d M Y') }}</td>
                        <td>{{ $sale->brand?->name ?? '—' }}</td>
                        <td>{{ $entry['by']?->name ?? '—' }}</td>
                        <td class="text-end text-nowrap">
                            <a href="{{ route('admin.sales.show', $sale) }}" class="btn btn-sm btn-outline-secondary">View</a>
                            @if($canAdd ?? false)
                            <a href="{{ route('admin.disputes.edit', ['sale' => $sale, 'type' => $type]) }}"
                               class="btn btn-sm btn-outline-warning">Edit</a>
                            <form action="{{ route('admin.disputes.destroy', $sale) }}" method="POST" class="d-inline js-admin-delete-form"
                                data-swal-title="Remove this {{ $type }}?"
                                data-swal-text="Sale #{{ $sale->id }} will keep — only the {{ $type }} mark is removed.">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="type" value="{{ $type }}">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                            </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="text-center text-muted py-4">No refunds or chargebacks for this filter.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @if($rows->hasPages())
    <div class="card-footer bg-transparent">{{ $rows->links() }}</div>
    @endif
</div>
@endsection
