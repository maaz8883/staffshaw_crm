@extends('admin.layout')

@section('title', 'Sale Details')
@section('page-title', 'Sale Details')
@section('page-icon', 'cash-stack')

@section('content')
<div class="mb-3">
    @if($canEdit ?? false)
    <a href="{{ route('admin.sales.edit', $sale) }}" class="btn btn-outline-warning btn-sm">
        {{ $sale->approval_status === \App\Models\Sale::APPROVAL_REJECTED ? 'Edit & Resubmit' : 'Edit' }}
    </a>
    @endif
    @if($canDelete ?? false)
    <form action="{{ route('admin.sales.destroy', $sale) }}" method="POST" class="d-inline js-admin-delete-form"
          data-swal-title="Delete this sale?">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
    </form>
    @endif
    <a href="{{ route('admin.sales.index') }}" class="btn btn-outline-secondary btn-sm">Back</a>
    @if($canDecide ?? false)
        {{-- Pending sale: approver (Admin / Manager / Team Head) decides here too --}}
        <form action="{{ route('admin.sales.approve', $sale) }}" method="POST" class="d-inline">
            @csrf
            <button type="submit" class="btn btn-success btn-sm"><i class="bi bi-check2-circle"></i> Approve</button>
        </form>
        <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#rejectSaleModal">
            <i class="bi bi-x-circle"></i> Reject
        </button>
    @endif
</div>

@if($canDecide ?? false)
<div class="modal fade" id="rejectSaleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('admin.sales.reject', $sale) }}" class="modal-content">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title">Reject sale</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label for="reject_note" class="form-label">Reason for rejection <span class="text-danger">*</span></label>
                <textarea name="approval_note" id="reject_note" class="form-control" rows="3" required maxlength="500"
                    placeholder="Explain why this sale is being rejected..."></textarea>
                <div class="form-text">The agent sees this reason and can edit and resubmit the sale.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger">Reject sale</button>
            </div>
        </form>
    </div>
</div>
@endif

@if($sale->approval_status === \App\Models\Sale::APPROVAL_REJECTED && ($canEdit ?? false))
<div class="alert alert-warning py-2">
    This sale was rejected. Fix the details and save to re-submit for approval.
    @if($sale->approval_note)
        <div class="small mt-1"><strong>Reason:</strong> {{ $sale->approval_note }}</div>
    @endif
</div>
@endif

<div class="card">
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-6">
                <small class="text-muted d-block">Title</small>
                <strong>{{ $sale->title }}</strong>
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Status</small>
                @php
                    $colors = ['completed'=>'success','pending'=>'warning','cancelled'=>'danger',\App\Models\Sale::STATUS_REFUNDED=>'dark',\App\Models\Sale::STATUS_CHARGEBACK=>'dark'];
                @endphp
                <span class="badge bg-{{ $colors[$sale->status] ?? 'secondary' }}">{{ $sale->statusLabel() }}</span>
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Approval</small>
                @php
                    $ac = ['approved'=>'success','rejected'=>'danger','pending_approval'=>'warning'];
                    $al = ['approved'=>'Approved','rejected'=>'Rejected','pending_approval'=>'Pending Approval'];
                @endphp
                <span class="badge bg-{{ $ac[$sale->approval_status] ?? 'secondary' }}">
                    {{ $al[$sale->approval_status] ?? $sale->approval_status }}
                </span>
                @if($sale->approvedBy)
                    <span class="text-muted small ms-2">by {{ $sale->approvedBy->name }}
                        {{ $sale->approved_at?->format('d M Y') }}</span>
                @endif
            </div>
            @if($sale->approval_note)
            <div class="col-12">
                <small class="text-muted d-block">Rejection Reason</small>
                <div class="alert alert-danger py-2 mb-0">{{ $sale->approval_note }}</div>
            </div>
            @endif
            <div class="col-md-6">
                <small class="text-muted d-block">Sale type</small>
                @php $tc = ['front'=>'primary','upsell'=>'info']; @endphp
                <span class="badge bg-{{ $tc[$sale->sale_type ?? 'front'] ?? 'secondary' }}">{{ $sale->saleTypeLabel() }}</span>
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Service</small>
                @if($sale->service_category)
                    <span class="badge bg-{{ $sale->service_category === 'design' ? 'warning' : 'secondary' }}">{{ $sale->serviceCategoryLabel() }}</span>
                @else
                    —
                @endif
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Brand</small>
                {{ $sale->brand?->name ?? '-' }}
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Client Name</small>
                @if($sale->client_id)
                    <a href="{{ route('admin.clients.show', $sale->client_id) }}">{{ $sale->client_name }}</a>
                @else
                    {{ $sale->client_name }}
                @endif
            </div>



            <!-- for email -->
            <div class="col-md-6">
                <small class="text-muted d-block">Client Email</small>
           {{ $sale->client_email }}

            </div>
            <!-- for phone -->
            <div class="col-md-6">
                <small class="text-muted d-block">Client Phone</small>
             {{ $sale->client_phone }}
            </div>


            
            <div class="col-md-6">
                <small class="text-muted d-block">Amount (Total)</small>
                <span class="fw-bold fs-5 {{ ($sale->is_refunded || $sale->is_chargeback) ? 'text-danger' : 'text-success' }}">${{ number_format($sale->amount, 2) }}</span>
                @if($sale->is_refunded)
                    <span class="badge bg-danger ms-2">Refunded ${{ number_format((float) ($sale->refunded_amount ?? $sale->amount), 2) }}</span>
                    @if($sale->refunded_at)
                        <span class="text-muted small ms-1">on {{ $sale->refunded_at->format('d M Y') }}</span>
                    @endif
                    @if($sale->refundedBy)
                        <span class="text-muted small">· {{ $sale->refundedBy->name }}</span>
                    @endif
                @endif
                @if($sale->is_chargeback)
                    <span class="badge bg-dark ms-2">Chargeback ${{ number_format((float) ($sale->chargeback_amount ?? $sale->amount), 2) }}</span>
                    @if($sale->chargeback_at)
                        <span class="text-muted small ms-1">on {{ $sale->chargeback_at->format('d M Y') }}</span>
                    @endif
                    @if($sale->chargebackBy)
                        <span class="text-muted small">· {{ $sale->chargebackBy->name }}</span>
                    @endif
                @endif
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Received Amount</small>
                <span class="fw-bold">${{ number_format($sale->received_amount, 2) }}</span>
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Remaining Amount</small>
                @php $remaining = $sale->remainingAmount(); @endphp
                <span class="fw-bold {{ $remaining > 0 ? 'text-warning' : 'text-success' }}">${{ number_format($remaining, 2) }}</span>
            </div>
            @if($canToggleRefund ?? false)
            <div class="col-md-6">
                <small class="text-muted d-block mb-1">Refund (admin / team lead)</small>
                <form action="{{ route('admin.sales.toggle-refund', $sale) }}" method="POST" class="js-refund-toggle-form"
                    data-refunded="{{ $sale->is_refunded ? '1' : '0' }}"
                    data-max="{{ number_format((float) $sale->amount, 2, '.', '') }}"
                    data-default="{{ number_format((float) ($sale->received_amount > 0 ? $sale->received_amount : $sale->amount), 2, '.', '') }}">
                    @csrf
                    @if(! $sale->is_refunded)
                    <div class="input-group input-group-sm mb-2" style="max-width:220px">
                        <span class="input-group-text">$</span>
                        <input type="number" name="refunded_amount" class="form-control" step="0.01" min="0.01"
                            max="{{ number_format((float) $sale->amount, 2, '.', '') }}"
                            value="{{ number_format((float) ($sale->received_amount > 0 ? $sale->received_amount : $sale->amount), 2, '.', '') }}"
                            placeholder="Refund amount" required>
                    </div>
                    <div class="mb-2" style="max-width:220px">
                        <label for="refunded_at" class="form-label small text-muted mb-0">Refund date</label>
                        <input type="date" name="refunded_at" id="refunded_at" class="form-control form-control-sm"
                            value="{{ now()->toDateString() }}" required>
                    </div>
                    <div class="form-text mb-2">Max ${{ number_format((float) $sale->amount, 2) }} (sale total)</div>
                    @endif
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input js-refund-switch" type="checkbox" role="switch" id="refund-switch"
                            {{ $sale->is_refunded ? 'checked' : '' }}>
                        <label class="form-check-label" for="refund-switch">
                            {{ $sale->is_refunded ? 'Revert refund' : 'Mark as refunded' }}
                        </label>
                    </div>
                </form>
            </div>
            @endif
            @if($canToggleChargeback ?? false)
            <div class="col-md-6">
                <small class="text-muted d-block mb-1">Chargeback (admin / team lead)</small>
                <form action="{{ route('admin.sales.toggle-chargeback', $sale) }}" method="POST" class="js-chargeback-toggle-form"
                    data-chargeback="{{ $sale->is_chargeback ? '1' : '0' }}"
                    data-max="{{ number_format((float) $sale->amount, 2, '.', '') }}"
                    data-default="{{ number_format((float) ($sale->received_amount > 0 ? $sale->received_amount : $sale->amount), 2, '.', '') }}">
                    @csrf
                    @if(! $sale->is_chargeback)
                    <div class="input-group input-group-sm mb-2" style="max-width:220px">
                        <span class="input-group-text">$</span>
                        <input type="number" name="chargeback_amount" class="form-control" step="0.01" min="0.01"
                            max="{{ number_format((float) $sale->amount, 2, '.', '') }}"
                            value="{{ number_format((float) ($sale->received_amount > 0 ? $sale->received_amount : $sale->amount), 2, '.', '') }}"
                            placeholder="Chargeback amount" required>
                    </div>
                    <div class="mb-2" style="max-width:220px">
                        <label for="chargeback_at" class="form-label small text-muted mb-0">Chargeback / dispute date</label>
                        <input type="date" name="chargeback_at" id="chargeback_at" class="form-control form-control-sm"
                            value="{{ now()->toDateString() }}" required>
                    </div>
                    <div class="form-text mb-2">Max ${{ number_format((float) $sale->amount, 2) }} (sale total)</div>
                    @endif
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input js-chargeback-switch" type="checkbox" role="switch" id="chargeback-switch"
                            {{ $sale->is_chargeback ? 'checked' : '' }}>
                        <label class="form-check-label" for="chargeback-switch">
                            {{ $sale->is_chargeback ? 'Revert chargeback' : 'Mark as chargeback' }}
                        </label>
                    </div>
                </form>
            </div>
            @endif
            <div class="col-md-6">
                <small class="text-muted d-block">Sale Date</small>
                {{ $sale->sale_date->format('d M Y') }}
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Agent</small>
                @if($sale->user)
                    {{ $sale->user->name }}
                @elseif($sale->sales_agent_name)
                    {{ $sale->sales_agent_name }}
                    <span class="badge bg-secondary" title="Imported name — person not linked in CRM">Former</span>
                    @if($canEdit ?? false)
                        <a href="{{ route('admin.sales.edit', $sale) }}" class="small ms-1">Link CRM user</a>
                    @endif
                @else
                    <span class="badge bg-warning text-dark">Unassigned</span>
                    @if($canEdit ?? false)
                        <a href="{{ route('admin.sales.edit', $sale) }}" class="small ms-1">Assign agent</a>
                    @endif
                @endif
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Account Manager</small>
                @if($sale->accountManager)
                    {{ $sale->accountManager->name }}
                @elseif($sale->account_manager_name)
                    {{ $sale->account_manager_name }}
                    <span class="badge bg-secondary">Former</span>
                @else
                    —
                @endif
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Project Manager</small>
                @if($sale->projectManager)
                    {{ $sale->projectManager->name }}
                @elseif($sale->project_manager_name)
                    {{ $sale->project_manager_name }}
                    <span class="badge bg-secondary">Former</span>
                @else
                    —
                @endif
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Merchant</small>
                {{ $sale->merchant ?: '—' }}
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">PPC</small>
                {{ $sale->is_ppc ? 'Yes' : 'No' }}
            </div>
            <div class="col-md-6">
                <small class="text-muted d-block">Team</small>
                {{ $sale->team?->name ?? '-' }}
            </div>
            @unless($singleCompany)
            <div class="col-md-6">
                <small class="text-muted d-block">Company</small>
                {{ $sale->company?->name ?? '-' }}
            </div>
            @endunless
            <div class="col-md-6">
                <small class="text-muted d-block">Created</small>
                {{ $sale->created_at->format('d M Y, h:i A') }}
            </div>
            <div class="col-12">
                <small class="text-muted d-block">Notes</small>
                {{ $sale->notes ?: '-' }}
            </div>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-receipt"></i> Payment Receipts</span>
        <small class="text-muted">Records money received against this sale (not a standalone AR invoice)</small>
    </div>
    <div class="card-body">
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <small class="text-muted d-block">Sale Total</small>
                <strong>${{ number_format($sale->amount, 2) }}</strong>
            </div>
            <div class="col-md-4">
                <small class="text-muted d-block">Received</small>
                <strong>${{ number_format($sale->received_amount, 2) }}</strong>
            </div>
            <div class="col-md-4">
                <small class="text-muted d-block">Remaining</small>
                <strong class="{{ $sale->remainingAmount() > 0 ? 'text-warning' : 'text-success' }}">${{ number_format($sale->remainingAmount(), 2) }}</strong>
            </div>
        </div>

        @if($invoices->isNotEmpty())
        <div class="table-responsive mb-3">
            <table class="table table-sm table-bordered mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Receipt #</th>
                        <th>Date</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($invoices as $invoice)
                    <tr>
                        <td>{{ $invoice->invoice_number }}</td>
                        <td>{{ $invoice->issued_at->format('d M Y') }}</td>
                        <td>${{ number_format($invoice->amount, 2) }}</td>
                        <td>
                            <span class="badge bg-{{ $invoice->isVoid() ? 'secondary' : 'success' }}">{{ $invoice->statusLabel() }}</span>
                        </td>
                        <td class="text-end">
                            <a href="{{ route('admin.invoices.show', $invoice) }}" class="btn btn-sm btn-outline-info">View</a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @else
        <p class="text-muted mb-3">No payment receipts recorded for this sale yet.</p>
        @endif

        @if($canGenerateInvoice)
        <form method="POST" action="{{ route('admin.invoices.store', $sale) }}" class="row g-2 align-items-end border-top pt-3">
            @csrf
            <div class="col-md-4">
                <label for="invoice_amount" class="form-label mb-1">Payment Amount ($)</label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text">$</span>
                    <input type="number" name="amount" id="invoice_amount" class="form-control"
                        step="0.01" min="0.01" max="{{ number_format($invoiceMaxAmount, 2, '.', '') }}"
                        value="{{ number_format($invoiceMaxAmount, 2, '.', '') }}" required>
                </div>
                <div class="form-text">Maximum: ${{ number_format($invoiceMaxAmount, 2) }} (sale balance remaining)</div>
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="bi bi-receipt"></i> Record Payment Receipt
                </button>
            </div>
        </form>
        @elseif(! $sale->isApproved())
        <p class="text-muted mb-0 border-top pt-3"><i class="bi bi-info-circle"></i> Payment receipts can only be recorded after the sale is approved.</p>
        @elseif($sale->is_refunded || $sale->status === \App\Models\Sale::STATUS_REFUNDED)
        <p class="text-muted mb-0 border-top pt-3"><i class="bi bi-info-circle"></i> Payments cannot be recorded for refunded sales.</p>
        @elseif($sale->is_chargeback || $sale->status === \App\Models\Sale::STATUS_CHARGEBACK)
        <p class="text-muted mb-0 border-top pt-3"><i class="bi bi-info-circle"></i> Payments cannot be recorded for chargeback sales.</p>
        @elseif($billableRemaining <= 0 || $sale->remainingAmount() <= 0)
        <p class="text-muted mb-0 border-top pt-3"><i class="bi bi-info-circle"></i> Sale amount is fully received.</p>
        @endif
    </div>
</div>

{{-- Client brief forms: project details, not needed by Finance --}}
@if(config('brief.show_on_sale') && ! auth()->user()->hasRole('Finance'))
<div class="card">
    <div class="card-body">
        <div class="row g-3">
            @if(($briefForms ?? collect())->isNotEmpty())
            <div class="col-12">
                <small class="text-muted d-block mb-2">Brief Forms</small>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Brief Form</th>
                                <th>Link</th>
                                <th style="width:160px">Document</th>
                                <th style="width:120px">Status</th>
                                <th style="width:120px">Answers</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($briefForms as $index => $form)
                            <tr>
                                <td>{{ $form['name'] }}</td>
                                <td>
                                    <a href="{{ $form['url'] }}" target="_blank" rel="noopener">{{ $form['url'] }}</a>
                                </td>
                                <td>
                                    @if($form['downloadUrl'])
                                        <a href="{{ $form['downloadUrl'] }}" class="btn btn-sm btn-success">Download</a>
                                    @else
                                        <span class="text-muted small">No document</span>
                                    @endif
                                </td>
                                <td>
                                    @if(($form['submissionStatus'] ?? 'pending') === 'submitted')
                                        <span class="badge bg-success">Submitted</span>
                                        @if(!empty($form['submittedAt']))
                                            <div class="small text-muted mt-1">{{ $form['submittedAt']->format('d M Y, h:i A') }}</div>
                                        @endif
                                    @else
                                        <span class="badge bg-secondary">Pending</span>
                                    @endif
                                </td>
                                <td>
                                    @if(!empty($form['submission']))
                                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#briefAnswersModal{{ $index }}">
                                            View
                                        </button>
                                    @else
                                        <span class="text-muted small">—</span>
                                    @endif
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            @foreach($briefForms as $index => $form)
                @if(!empty($form['submission']))
                <div class="modal fade" id="briefAnswersModal{{ $index }}" tabindex="-1" aria-labelledby="briefAnswersModalLabel{{ $index }}" aria-hidden="true">
                    <div class="modal-dialog modal-lg modal-dialog-scrollable">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title" id="briefAnswersModalLabel{{ $index }}">{{ $form['name'] }} — Brief Answers</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                @include('admin.sales._brief_submission_display', [
                                    'displayBlocks' => $form['displayBlocks'] ?? [],
                                ])

                                @if(!empty($form['submission']->attachments))
                                    <hr>
                                    <h6 class="mb-2">Attachments</h6>
                                    <ul class="mb-0">
                                        @foreach($form['submission']->attachments as $attachment)
                                            <li>
                                                @if(!empty($attachment['public_url']))
                                                    <a href="{{ $attachment['public_url'] }}" target="_blank" rel="noopener">
                                                        {{ $attachment['original_name'] ?? 'Download file' }}
                                                    </a>
                                                @else
                                                    {{ $attachment['original_name'] ?? 'File' }}
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
                @endif
            @endforeach
            @elseif($sale->brand)
            <div class="col-12">
                <small class="text-muted d-block">Brief Forms</small>
                <span class="text-muted">No brief forms configured for this brand.</span>
            </div>
            @endif
        </div>
    </div>
</div>
@endif
@endsection

@section('scripts')
<script>
$(function () {
    $(document).on('change', '.js-refund-switch', function () {
        var input = this;
        var form = $(input).closest('form')[0];
        if (!form) return;

        var wasRefunded = form.getAttribute('data-refunded') === '1';
        if (wasRefunded) {
            // Turning off → confirm revert
            if (window.Swal) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Revert refund?',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, revert'
                }).then(function (r) {
                    if (r.isConfirmed) form.submit();
                    else input.checked = true;
                });
            } else if (confirm('Revert refund?')) {
                form.submit();
            } else {
                input.checked = true;
            }
            return;
        }

        var amountInput = form.querySelector('input[name="refunded_amount"]');
        var dateInput = form.querySelector('input[name="refunded_at"]');
        var amount = amountInput ? parseFloat(amountInput.value) : NaN;
        var max = parseFloat(form.getAttribute('data-max') || '0');
        if (!amount || amount <= 0 || amount > max) {
            if (window.Swal) {
                Swal.fire({ icon: 'error', title: 'Enter a valid refund amount', text: 'Between $0.01 and $' + max.toFixed(2) });
            } else {
                alert('Enter a valid refund amount (max $' + max.toFixed(2) + ')');
            }
            input.checked = false;
            return;
        }
        if (!dateInput || !dateInput.value) {
            if (window.Swal) Swal.fire({ icon: 'error', title: 'Select the refund date' });
            else alert('Select the refund date');
            input.checked = false;
            return;
        }
        form.submit();
    });

    $(document).on('change', '.js-chargeback-switch', function () {
        var input = this;
        var form = $(input).closest('form')[0];
        if (!form) return;

        var wasChargeback = form.getAttribute('data-chargeback') === '1';
        if (wasChargeback) {
            if (window.Swal) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Revert chargeback?',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, revert'
                }).then(function (r) {
                    if (r.isConfirmed) form.submit();
                    else input.checked = true;
                });
            } else if (confirm('Revert chargeback?')) {
                form.submit();
            } else {
                input.checked = true;
            }
            return;
        }

        var amountInput = form.querySelector('input[name="chargeback_amount"]');
        var dateInput = form.querySelector('input[name="chargeback_at"]');
        var amount = amountInput ? parseFloat(amountInput.value) : NaN;
        var max = parseFloat(form.getAttribute('data-max') || '0');
        if (!amount || amount <= 0 || amount > max) {
            if (window.Swal) {
                Swal.fire({ icon: 'error', title: 'Enter a valid chargeback amount', text: 'Between $0.01 and $' + max.toFixed(2) });
            } else {
                alert('Enter a valid chargeback amount (max $' + max.toFixed(2) + ')');
            }
            input.checked = false;
            return;
        }
        if (!dateInput || !dateInput.value) {
            if (window.Swal) Swal.fire({ icon: 'error', title: 'Select the chargeback / dispute date' });
            else alert('Select the chargeback / dispute date');
            input.checked = false;
            return;
        }
        form.submit();
    });
});
</script>
@endsection
