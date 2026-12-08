{{-- Salesperson dashboard: today's counts from My Day, with a link to the full page. --}}
@php
    try {
        $myDayStrip = app(\App\Services\MyDay::class)->build(auth()->id());
    } catch (\Throwable $e) {
        report($e);
        $myDayStrip = null;
    }
@endphp
@if($myDayStrip)
<a href="{{ route('admin.my-day') }}" class="card border-0 shadow-sm mb-3 text-decoration-none" style="color:inherit">
    <div class="card-body d-flex flex-wrap align-items-center gap-3 py-2">
        <div class="d-flex align-items-center gap-2">
            <i class="bi bi-sunrise fs-4 text-warning"></i>
            <div>
                <div class="fw-semibold">My Day</div>
                <div class="small text-muted">{{ $myDayStrip['total'] }} to work on today</div>
            </div>
        </div>
        @foreach($myDayStrip['sections'] as $section)
            @continue($section['items']->isEmpty())
            <span class="badge rounded-pill bg-light text-dark border">{{ $section['title'] }}: {{ $section['items']->count() }}</span>
        @endforeach
        <span class="ms-auto small text-primary">Open <i class="bi bi-arrow-right"></i></span>
    </div>
</a>
@endif
