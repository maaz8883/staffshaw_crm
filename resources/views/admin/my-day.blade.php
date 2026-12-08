@extends('admin.layout')

@section('title', 'My Day')
@section('page-title', 'My Day')
@section('page-icon', 'sunrise')

@section('content')
@php
    $icons = [
        'calls' => ['calendar-check', 'success'],
        'confirm' => ['stars', 'primary'],
        'waiting' => ['robot', 'danger'],
        'follow_ups' => ['alarm', 'warning'],
        'call_first' => ['telephone-outbound', 'info'],
        'quiet' => ['hourglass-split', 'secondary'],
    ];
    $first = explode(' ', trim($person->name))[0] ?: $person->name;
@endphp

<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <div>
        <h5 class="mb-0">{{ $isMe ? "Good day, {$first}" : "{$person->name}'s day" }}</h5>
        <div class="small text-muted">
            {{ \Illuminate\Support\Carbon::parse($day['date'])->format('l, d M Y') }} ·
            {{ $day['open'] }} open {{ \Illuminate\Support\Str::plural('lead', $day['open']) }} ·
            {{ $day['total'] }} to work on today
        </div>
    </div>
    @if($people->isNotEmpty())
        <form method="GET" class="ms-auto d-flex gap-2 align-items-center">
            <label class="small text-muted mb-0">Show the day of</label>
            <select name="user" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()">
                <option value="">Me</option>
                @foreach($people as $p)
                    <option value="{{ $p->id }}" @selected(! $isMe && $person->id === $p->id)>{{ $p->name }}</option>
                @endforeach
            </select>
        </form>
    @endif
</div>

@if($day['total'] === 0)
    <div class="card border-0 shadow-sm">
        <div class="card-body text-center py-5">
            <i class="bi bi-check2-circle fs-1 text-success"></i>
            <p class="mb-0 mt-2">Nothing urgent today. All follow-ups are on time.</p>
        </div>
    </div>
@endif

<div class="row g-3">
    @foreach($day['sections'] as $key => $section)
        @continue($section['items']->isEmpty())
        @php [$icon, $tone] = $icons[$key]; @endphp
        <div class="col-lg-6">
            <div class="card h-100 border-{{ $tone }}" style="border-left-width:4px">
                <div class="card-header bg-white">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-{{ $icon }} text-{{ $tone }}"></i>
                        <strong>{{ $section['title'] }}</strong>
                        <span class="badge bg-{{ $tone }} ms-auto">{{ $section['items']->count() }}</span>
                    </div>
                    <div class="small text-muted">{{ $section['hint'] }}</div>
                </div>
                <ul class="list-group list-group-flush">
                    @foreach($section['items']->take(25) as $row)
                        @php $lead = $row['lead']; @endphp
                        <li class="list-group-item">
                            <div class="d-flex justify-content-between gap-2">
                                <a href="{{ route('admin.leads.show', $lead) }}" class="fw-semibold text-decoration-none">{{ $lead->name }}</a>
                                <span class="small text-muted text-nowrap">{{ $lead->brand?->name }}</span>
                            </div>
                            <div class="small text-muted">
                                {{ $row['why'] }}
                                @if($lead->phone) · <a href="tel:{{ $lead->phone }}" class="text-decoration-none">{{ $lead->phone }}</a>@endif
                            </div>
                        </li>
                    @endforeach
                    @if($section['items']->count() > 25)
                        <li class="list-group-item small text-muted">…and {{ $section['items']->count() - 25 }} more — see Leads.</li>
                    @endif
                </ul>
            </div>
        </div>
    @endforeach
</div>
@endsection
