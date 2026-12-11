@extends('admin.layout')

@section('title', 'Social Chat')
@section('page-title', 'Social Chat')
@section('page-icon', 'chat-dots')

@section('content')
<div class="mb-3 d-flex flex-wrap gap-2 align-items-center">
    <a href="{{ route('admin.social-chats.index') }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> All chats</a>
    <strong>{{ $chat->contact_name ?: ucfirst($chat->platform).' …'.substr($chat->contact_id, -6) }}</strong>
    <span class="text-muted small">{{ ucfirst($chat->platform) }} · {{ $chat->brand?->name ?? 'brand not set' }}</span>
    @if($chat->lead)<a href="{{ route('admin.leads.show', $chat->lead) }}" class="btn btn-sm btn-outline-primary ms-auto">Open lead</a>@endif
</div>

@if(session('success'))<div class="alert alert-success py-2">{{ session('success') }}</div>@endif
@if(session('error'))<div class="alert alert-danger py-2">{{ session('error') }}</div>@endif
@error('reply')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror

<div class="card border-0 shadow-sm mb-3">
    <div class="card-body">
        @foreach($messages as $m)
            <div class="d-flex mb-2 {{ $m->direction === 'out' ? 'justify-content-end' : '' }}">
                <div class="rounded px-3 py-2 {{ $m->direction === 'out' ? 'bg-primary bg-opacity-10' : 'bg-secondary bg-opacity-10' }}" style="max-width:80%;word-break:break-word">
                    <div style="white-space:pre-wrap">{{ $m->text ?? '['.implode(', ', $m->attachments ?? ['attachment']).']' }}</div>
                    <div class="small text-muted">{{ $m->sent_at?->diffForHumans() }}</div>
                </div>
            </div>
        @endforeach
    </div>
</div>

@if($chat->ai_summary)
    <div class="alert alert-light border py-2"><i class="bi bi-robot"></i> {{ $chat->ai_summary }}
        @if($chat->ai_score)<span class="badge bg-secondary">{{ strtoupper($chat->ai_score) }}</span>@endif</div>
@endif

<div class="card border-0 shadow-sm">
    <div class="card-body">
        @if($chat->reply_state === 'requested')
            <div class="text-muted">Sending: “{{ $chat->reply_text }}”</div>
        @elseif(! $canReply)
            <div class="text-muted">You can read this chat. The assigned salesperson answers it.</div>
        @elseif(! $chat->replyWindowOpen())
            <div class="text-muted">The 24-hour reply window is over.</div>
        @else
            @if($chat->reply_state === 'failed')<div class="alert alert-danger py-2">Not sent: {{ $chat->reply_error }}</div>@endif
            @if($chat->needs_person)<div class="alert alert-warning py-2">The AI left this one for you: {{ $chat->draft_note }}</div>@endif
            <form method="POST" action="{{ route('admin.social-chats.send', $chat) }}">
                @csrf
                <label class="form-label small text-muted" for="reply">{{ $chat->draft_text ? 'AI draft — edit if needed, then send' : 'Your reply' }}</label>
                <textarea class="form-control mb-2" id="reply" name="reply" rows="4" maxlength="1000" required>{{ old('reply', $chat->reply_state === 'failed' ? $chat->reply_text : $chat->draft_text) }}</textarea>
                <button class="btn btn-primary" type="submit"><i class="bi bi-send"></i> Send</button>
            </form>
        @endif
        @if($canReply && ($chat->human_took_over || $chat->auto_replies >= \App\Models\SocialChat::MAX_AUTO_REPLIES))
            <form method="POST" action="{{ route('admin.social-chats.resume-auto', $chat) }}" class="mt-2">
                @csrf
                <span class="small text-muted">{{ $chat->human_took_over ? 'A person is handling this chat, so nothing is sent automatically.' : 'The limit of automatic replies for today was reached.' }}</span>
                <button class="btn btn-sm btn-link p-0 align-baseline" type="submit">Let AI reply automatically again</button>
            </form>
        @endif
        @if($canReply)
            <form method="POST" action="{{ route('admin.social-chats.ai', $chat) }}" class="mt-2">
                @csrf
                <button class="btn btn-sm btn-link p-0" type="submit">{{ $chat->ai_enabled ? 'Turn AI drafts off for this chat' : 'Turn AI drafts on for this chat' }}</button>
            </form>
        @endif
    </div>
</div>
@endsection
