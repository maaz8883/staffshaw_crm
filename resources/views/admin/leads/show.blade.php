@extends('admin.layout')

@section('title', 'Lead Details')
@section('page-title', 'Lead Details')
@section('page-icon', 'funnel')

@section('content')
    <div class="mb-3">
        <a href="{{ route('admin.leads.edit', $lead) }}" class="btn btn-outline-warning btn-sm">Edit</a>
        @if($lead->client_id)
            <a href="{{ route('admin.clients.show', $lead->client_id) }}" class="btn btn-outline-success btn-sm">View Client</a>
            @if(!auth()->user()->hasRole('Admin'))
            <a href="{{ route('admin.sales.create', ['lead_id' => $lead->id, 'client_id' => $lead->client_id]) }}" class="btn btn-primary btn-sm">Create Sale</a>
            @endif
        @else
            <form action="{{ route('admin.leads.convert', $lead) }}" method="POST" class="d-inline">
                @csrf
                <button class="btn btn-success btn-sm" type="submit">
                    {{ auth()->user()->hasRole('Admin') ? 'Convert to Client' : 'Convert & Create Sale' }}
                </button>
            </form>
        @endif
        <a href="{{ route('admin.leads.index') }}" class="btn btn-outline-secondary btn-sm">Back</a>
    </div>

    @if($lead->isFollowUpOverdue())
        <div class="alert alert-danger py-2">Follow-up is overdue ({{ $lead->follow_up_at->format('d M Y') }}). Log activity or set a new date.</div>
    @elseif($lead->follow_up_at)
        <div class="alert alert-info py-2">Next follow-up: <strong>{{ $lead->follow_up_at->format('d M Y') }}</strong></div>
    @endif

    @if($lead->ai_updated_at)
        @php
            $aiColor = ['hot' => 'danger', 'warm' => 'warning', 'cold' => 'secondary'][$lead->ai_score] ?? 'secondary';
        @endphp
        <div class="card mb-3 border-{{ $aiColor }}">
            <div class="card-header bg-white d-flex flex-wrap align-items-center gap-2">
                <strong><i class="bi bi-robot"></i> AI Sales Assistant</strong>
                <span class="badge bg-{{ $aiColor }}">{{ strtoupper($lead->ai_score) }}</span>
                @if($lead->ai_interest !== null)
                    <span class="small text-muted">Interest {{ $lead->ai_interest }}/100</span>
                @endif
                <span class="badge bg-light text-dark border">{{ \App\Models\Lead::AI_STAGE_LABELS[$lead->ai_stage] ?? $lead->ai_stage }}</span>
                <span class="small text-muted ms-auto">Updated {{ $lead->ai_updated_at->diffForHumans() }}</span>
            </div>
            <div class="card-body">
                @if($lead->ai_score === 'hot' || $lead->ai_stage === 'handoff')
                    <div class="alert alert-danger py-2 mb-3"><strong>Call this lead first.</strong> {{ $lead->ai_next_step }}</div>
                @endif
                @if($lead->ai_meeting_at)
                    <div class="alert alert-success py-2 mb-3">
                        <i class="bi bi-calendar-check"></i>
                        Meeting agreed: <strong>{{ $lead->ai_meeting_at->copy()->setTimezone('Asia/Karachi')->format('D d M Y, h:i A') }} PKT</strong>
                        <span class="text-muted">({{ $lead->ai_meeting_at->copy()->setTimezone('America/New_York')->format('h:i A') }} New York)</span>
                        @if($lead->ai_meeting_note) — {{ $lead->ai_meeting_note }} @endif
                    </div>
                @endif
                <small class="text-muted d-block">What the client wants</small>
                <p class="mb-2" style="white-space: pre-line">{{ $lead->ai_summary }}</p>
                @if($lead->ai_next_step && $lead->ai_score !== 'hot' && $lead->ai_stage !== 'handoff')
                    <small class="text-muted d-block">Next step</small>
                    <p class="mb-0">{{ $lead->ai_next_step }}</p>
                @endif
            </div>
        </div>
    @endif

    <div class="card mb-3">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <small class="text-muted d-block">Name</small>
                    <strong>{{ $lead->name }}</strong>
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Status</small>
                    @php
                        $colors = [
                            'new_lead' => 'primary',
                            'contacted' => 'info',
                            'follow_up' => 'info',
                            'proposal' => 'warning',
                            'customer' => 'success',
                            'lost' => 'danger',
                        ];
                    @endphp
                    <span class="badge bg-{{ $colors[$lead->status] ?? 'secondary' }}">{{ $lead->statusLabel() }}</span>
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Email</small>
                    {{ $lead->email ?: '-' }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Phone</small>
                    {{ $lead->phone ?: '-' }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Source</small>
                    {{ $lead->source ? ucwords(str_replace('_', ' ', $lead->source)) : '-' }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Channel</small>
                    @if($lead->channel)
                        <span class="badge bg-{{ \App\Support\LeadChannel::badge($lead->channel) }}">{{ \App\Support\LeadChannel::label($lead->channel) }}</span>
                        @if(!empty($lead->tracking['platform']))
                            <span class="text-muted small">via {{ ucfirst($lead->tracking['platform']) }}</span>
                        @endif
                    @else
                        -
                    @endif
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Campaign</small>
                    {{ $lead->campaign ?: '-' }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Assigned To</small>
                    {{ $lead->assignedUser?->name ?? '-' }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Team</small>
                    {{ $lead->team?->name ?? '-' }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Brand</small>
                    {{ $lead->brand?->name ?? '-' }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Lead Value</small>
                    ${{ number_format((float) $lead->lead_value, 2) }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Last Contact</small>
                    {{ $lead->last_contact_at?->format('d M Y') ?? '-' }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Next Follow-up</small>
                    {{ $lead->follow_up_at?->format('d M Y') ?? '-' }}
                </div>
                <div class="col-md-6">
                    <small class="text-muted d-block">Created</small>
                    {{ $lead->created_at->format('d M Y, h:i A') }}
                </div>
                <div class="col-12">
                    <small class="text-muted d-block">Notes</small>
                    {{ $lead->notes ?: '-' }}
                </div>
                @if(!empty($lead->tracking))
                <div class="col-12">
                    <details>
                        <summary class="text-muted small">Tracking details (where this lead came from)</summary>
                        <table class="table table-sm table-borderless small mt-2 mb-0">
                            @foreach($lead->tracking as $key => $value)
                                @if($value !== null && $value !== '')
                                <tr>
                                    <td class="text-muted" style="width:180px">{{ ucwords(str_replace('_', ' ', $key)) }}</td>
                                    <td class="text-break">{{ is_scalar($value) ? $value : json_encode($value) }}</td>
                                </tr>
                                @endif
                            @endforeach
                        </table>
                    </details>
                </div>
                @endif
            </div>
        </div>
    </div>

    @foreach($aiSuggestions ?? [] as $s)
        <div class="card mb-3 border-primary">
            <div class="card-header bg-white d-flex flex-wrap align-items-center gap-2">
                <strong><i class="bi bi-stars"></i> After the call — AI suggestion</strong>
                <span class="small text-muted">from your note of {{ $s->created_at->diffForHumans() }}</span>
                @if($s->email_state === 'requested')
                    <span class="badge bg-info ms-auto">Email is being sent…</span>
                @elseif($s->email_state === 'failed')
                    <span class="badge bg-danger ms-auto">Email not sent</span>
                @endif
            </div>
            <div class="card-body">
                @if($s->email_state === 'failed')
                    <div class="alert alert-danger py-2">The email could not be sent: {{ $s->email_error }}</div>
                @endif
                @if($s->state === 'pending')
                    <form method="POST" action="{{ route('admin.leads.ai-suggestions.decide', [$lead, $s]) }}" class="row g-2">
                        @csrf
                        <div class="col-12">
                            <label class="form-label small text-muted mb-1">Note for the timeline (edit if needed)</label>
                            <textarea name="note" class="form-control" rows="3">{{ $s->note }}</textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small text-muted mb-1">Next follow-up</label>
                            <input type="date" name="follow_up_at" class="form-control" value="{{ $s->follow_up_at?->toDateString() }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small text-muted mb-1">Status</label>
                            <select name="status" class="form-select">
                                <option value="">Keep ({{ $lead->statusLabel() }})</option>
                                @foreach(\App\Models\LeadAiSuggestion::STATUSES as $st)
                                    <option value="{{ $st }}" @selected($s->status === $st)>{{ \App\Models\Lead::STATUS_LABELS[$st] ?? $st }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if($s->why)
                            <div class="col-md-4 small text-muted d-flex align-items-end">{{ $s->why }}</div>
                        @endif
                        @if($s->email_body)
                            <div class="col-12 mt-3">
                                <label class="form-label small text-muted mb-1">
                                    Follow-up email to {{ $lead->email ?: 'the lead' }}
                                    @unless($s->can_email) <span class="text-danger">(cannot be sent from here: no brand inbox in CompanyOS or no email address — copy it if you need it)</span> @endunless
                                </label>
                                <input type="text" name="email_subject" class="form-control mb-2" value="{{ $s->email_subject }}">
                                <textarea name="email_body" class="form-control" rows="7">{{ $s->email_body }}</textarea>
                            </div>
                        @endif
                        <div class="col-12 d-flex flex-wrap gap-2 justify-content-end mt-2">
                            <button class="btn btn-outline-secondary btn-sm" name="action" value="dismiss" formnovalidate>Dismiss</button>
                            <button class="btn btn-primary btn-sm" name="action" value="apply">Apply</button>
                            @if($s->email_body && $s->can_email)
                                <button class="btn btn-success btn-sm" name="action" value="apply_send">Apply &amp; send email</button>
                            @endif
                        </div>
                    </form>
                @elseif($s->email_state === 'failed' && $s->can_email)
                    <form method="POST" action="{{ route('admin.leads.ai-suggestions.decide', [$lead, $s]) }}" class="row g-2">
                        @csrf
                        <div class="col-12">
                            <input type="text" name="email_subject" class="form-control mb-2" value="{{ $s->email_subject }}">
                            <textarea name="email_body" class="form-control" rows="6">{{ $s->email_body }}</textarea>
                        </div>
                        <div class="col-12 text-end">
                            <button class="btn btn-success btn-sm" name="action" value="send">Try sending again</button>
                        </div>
                    </form>
                @else
                    <div class="small text-muted">Applied. The email goes out from the brand inbox within a couple of minutes.</div>
                @endif
            </div>
        </div>
    @endforeach

    <div class="card mb-3">
        <div class="card-header bg-white"><strong>Activity / Follow-up Log</strong></div>
        <div class="card-body">
            <form method="POST" action="{{ route('admin.leads.activities.store', $lead) }}" class="row g-2 mb-3">
                @csrf
                <div class="col-md-6">
                    <label class="form-label">Note</label>
                    <textarea name="body" class="form-control" rows="2" required placeholder="Call done / WhatsApp sent / next step..."></textarea>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Type</label>
                    <select name="type" class="form-select">
                        <option value="note">Note</option>
                        <option value="contact">Contact made</option>
                        <option value="follow_up">Follow-up update</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Set next follow-up</label>
                    <input type="date" name="follow_up_at" class="form-control" value="{{ $lead->follow_up_at?->toDateString() }}">
                </div>
                <div class="col-12 text-end">
                    <button class="btn btn-primary btn-sm">Add Activity</button>
                </div>
            </form>

            @forelse($lead->activities as $activity)
                <div class="border-bottom py-2">
                    <div class="d-flex justify-content-between gap-2">
                        <strong class="small">{{ $activity->user?->name ?? 'System' }}</strong>
                        <span class="text-muted small">{{ $activity->created_at->format('d M Y, h:i A') }}</span>
                    </div>
                    <div class="small text-muted text-uppercase">{{ str_replace('_', ' ', $activity->type) }}</div>
                    <div>{{ $activity->body }}</div>
                </div>
            @empty
                <div class="text-muted small">No activity logged yet.</div>
            @endforelse
        </div>
    </div>
@endsection
