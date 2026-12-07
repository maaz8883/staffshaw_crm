@extends('admin.layout')

@section('title', 'Edit '.ucfirst($type))
@section('page-title', 'Edit '.ucfirst($type))
@section('page-icon', 'pencil-square')

@section('content')
<div class="mb-3">
    <a href="{{ route('admin.disputes.index', ['type' => $type]) }}" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left"></i> Back to list
    </a>
</div>

<div class="row justify-content-center">
    <div class="col-xl-7 col-lg-9">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-transparent fw-semibold">
                Edit {{ $type === 'chargeback' ? 'chargeback' : 'refund' }} — sale #{{ $sale->id }}
            </div>
            <div class="card-body">
                <div class="alert alert-light border small mb-4">
                    <strong>{{ $sale->client_name }}</strong> — {{ $sale->title }}<br>
                    <span class="text-muted">
                        Sale ${{ number_format((float) $sale->amount, 2) }}
                        · {{ $sale->sale_date?->format('d M Y') }}
                        · {{ $sale->brand?->name ?? '—' }}
                    </span>
                </div>

                <form method="POST" action="{{ route('admin.disputes.update', $sale) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="type" value="{{ $type }}">

                    <div class="mb-3">
                        <label class="form-label">Type</label>
                        <input type="text" class="form-control" value="{{ $type === 'chargeback' ? 'Chargeback / Dispute' : 'Refund' }}" disabled>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="amount" class="form-label">Amount ($) <span class="text-danger">*</span></label>
                            <input type="number" name="amount" id="amount" class="form-control @error('amount') is-invalid @enderror"
                                step="0.01" min="0.01" max="{{ number_format((float) $sale->amount, 2, '.', '') }}"
                                value="{{ old('amount', number_format($amount, 2, '.', '')) }}" required>
                            @error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">Max ${{ number_format((float) $sale->amount, 2) }}</div>
                        </div>
                        <div class="col-md-6">
                            <label for="event_date" class="form-label">{{ $type === 'chargeback' ? 'Chargeback' : 'Refund' }} date <span class="text-danger">*</span></label>
                            <input type="date" name="event_date" id="event_date" class="form-control @error('event_date') is-invalid @enderror"
                                value="{{ old('event_date', $eventDate ?? now()->toDateString()) }}" required>
                            @error('event_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <div class="mt-4 d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary px-4">Save changes</button>
                        <a href="{{ route('admin.disputes.index', ['type' => $type]) }}" class="btn btn-outline-secondary">Cancel</a>
                        <a href="{{ route('admin.sales.show', $sale) }}" class="btn btn-outline-secondary ms-auto">View sale</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
