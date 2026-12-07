@extends('admin.layout')

@section('title', 'Add Refund / Chargeback')
@section('page-title', 'Add Refund / Chargeback')
@section('page-icon', 'plus-circle')

@section('content')
<div class="mb-3">
    <a href="{{ route('admin.disputes.index') }}" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left"></i> Back to list
    </a>
</div>

<div class="row justify-content-center">
    <div class="col-xl-8 col-lg-10">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-transparent fw-semibold">Record refund or chargeback on an existing sale</div>
            <div class="card-body">
                <form method="POST" action="{{ route('admin.disputes.store') }}" id="dispute-form">
                    @csrf

                    <div class="mb-4">
                        <label class="form-label fw-semibold">Type <span class="text-danger">*</span></label>
                        <div class="d-flex flex-wrap gap-4">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="type" id="type-refund" value="refund"
                                    {{ old('type', 'refund') === 'refund' ? 'checked' : '' }}>
                                <label class="form-check-label" for="type-refund">Refund</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="type" id="type-chargeback" value="chargeback"
                                    {{ old('type') === 'chargeback' ? 'checked' : '' }}>
                                <label class="form-check-label" for="type-chargeback">Chargeback / Dispute</label>
                            </div>
                        </div>
                        @error('type')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                    </div>

                    <div class="border rounded-3 p-3 mb-4">
                        <div class="fw-semibold mb-3">Find sale</div>

                        <div class="row g-3 align-items-end mb-3">
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1" for="sale-q">Search</label>
                                <input type="text" id="sale-q" class="form-control"
                                    placeholder="Client, title, email, or sale #">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted mb-1" for="sale-brand">Brand</label>
                                <select id="sale-brand" class="form-select">
                                    <option value="">All brands</option>
                                    @foreach($brands as $brand)
                                        <option value="{{ $brand->id }}">{{ $brand->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-sm-4 col-md-3">
                                <label class="form-label small text-muted mb-1" for="sale-month">Sale month</label>
                                <select id="sale-month" class="form-select">
                                    <option value="">Any month</option>
                                    @foreach(range(1, 12) as $m)
                                        <option value="{{ $m }}">{{ \Carbon\Carbon::create()->month($m)->format('F') }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-sm-4 col-md-3">
                                <label class="form-label small text-muted mb-1" for="sale-year">Sale year</label>
                                <select id="sale-year" class="form-select">
                                    <option value="">Any year</option>
                                    @foreach(range((int) now()->year, 2020, -1) as $y)
                                        <option value="{{ $y }}">{{ $y }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-sm-4 col-md-3">
                                <button type="button" id="btn-search-sales" class="btn btn-outline-primary w-100">
                                    <i class="bi bi-search"></i> Search
                                </button>
                            </div>
                        </div>

                        <label class="form-label" for="sale_id">Sale <span class="text-danger">*</span></label>
                        <select name="sale_id" id="sale_id" class="form-select @error('sale_id') is-invalid @enderror" required>
                            <option value="">Search above, then pick a sale…</option>
                        </select>
                        @error('sale_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        <div id="sale-preview" class="alert alert-light border mt-3 mb-0 py-2 small d-none"></div>
                    </div>

                    <div class="row g-3 mb-2">
                        <div class="col-md-6">
                            <label for="amount" class="form-label">Amount ($) <span class="text-danger">*</span></label>
                            <input type="number" name="amount" id="amount" class="form-control @error('amount') is-invalid @enderror"
                                step="0.01" min="0.01" value="{{ old('amount') }}" required>
                            @error('amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text" id="amount-hint">Select a sale to see max amount.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="event_date" class="form-label">Refund / dispute date <span class="text-danger">*</span></label>
                            <input type="date" name="event_date" id="event_date" class="form-control @error('event_date') is-invalid @enderror"
                                value="{{ old('event_date', now()->toDateString()) }}" required>
                            @error('event_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">When it happened — not the original sale date.</div>
                        </div>
                    </div>

                    <div class="mt-4 d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary px-4">Save</button>
                        <a href="{{ route('admin.disputes.index') }}" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>

        <p class="text-muted small mt-3 mb-0">
            Tip: pick the existing sale, then set type, amount, and the date the refund/dispute happened.
            This marks that sale — it does not create a new one.
        </p>
    </div>
</div>
@endsection

@section('scripts')
<script>
$(function () {
    var searchUrl = @json(route('admin.disputes.search-sales'));
    var $sale = $('#sale_id');
    var resultsById = {};

    function selectedType() {
        return $('input[name="type"]:checked').val() || 'refund';
    }

    function loadSales() {
        $.getJSON(searchUrl, {
            q: $('#sale-q').val(),
            brand_id: $('#sale-brand').val(),
            month: $('#sale-month').val(),
            year: $('#sale-year').val(),
            type: selectedType()
        }).done(function (res) {
            var prev = $sale.val();
            $sale.empty().append($('<option value="">').text('Select a sale…'));
            resultsById = {};
            (res.results || []).forEach(function (row) {
                resultsById[row.id] = row;
                $sale.append($('<option>').val(row.id).text(row.text));
            });
            if (prev && resultsById[prev]) {
                $sale.val(prev);
            }
            if (!(res.results || []).length) {
                $sale.append($('<option disabled>').text('No matching sales — try different filters'));
            }
            updatePreview();
        });
    }

    function updatePreview() {
        var row = resultsById[$sale.val()];
        var $preview = $('#sale-preview');
        if (!row) {
            $preview.addClass('d-none').empty();
            $('#amount-hint').text('Select a sale to see max amount.');
            return;
        }
        $preview.removeClass('d-none').html(
            '<div><strong>' + row.client + '</strong> — ' + row.title + '</div>' +
            '<div class="text-muted">Sale $' + row.amount.toFixed(2) +
            ' · Received $' + row.received.toFixed(2) +
            ' · ' + (row.brand || '—') +
            ' · Agent: ' + (row.agent || '—') +
            ' · ' + (row.sale_date || '') + '</div>'
        );
        $('#amount-hint').text('Max $' + row.amount.toFixed(2) + ' (sale total). Suggested: $' + (row.received > 0 ? row.received : row.amount).toFixed(2));
        if (!$('#amount').val()) {
            $('#amount').val((row.received > 0 ? row.received : row.amount).toFixed(2));
        }
    }

    $('#btn-search-sales').on('click', loadSales);
    $('#sale-q').on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            loadSales();
        }
    });
    $('#sale-brand, #sale-month, #sale-year').on('change', loadSales);
    $('input[name="type"]').on('change', function () {
        $sale.val('');
        $('#amount').val('');
        loadSales();
    });
    $sale.on('change', function () {
        $('#amount').val('');
        updatePreview();
    });

    loadSales();
});
</script>
@endsection
