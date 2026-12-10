@extends('admin.layout')

@section('title', 'Social Chats')
@section('page-title', 'Social Chats')
@section('page-icon', 'chat-dots')

@section('content')
<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Chat</th><th>Brand</th><th>Lead</th><th>Waiting</th><th>Last message</th></tr></thead>
            <tbody>
            @forelse($chats as $chat)
                <tr>
                    <td><a href="{{ route('admin.social-chats.show', $chat) }}">{{ $chat->contact_name ?: ucfirst($chat->platform).' …'.substr($chat->contact_id, -6) }}</a>
                        <div class="small text-muted">{{ ucfirst($chat->platform) }}</div></td>
                    <td>{{ $chat->brand?->name ?? '—' }}</td>
                    <td>@if($chat->lead){{ $chat->lead->name }}<div class="small text-muted">{{ $chat->lead->assignedUser?->name ?? 'Not assigned' }}</div>@else — @endif</td>
                    <td>
                        @if($chat->reply_state === 'requested')<span class="badge bg-secondary">Sending</span>
                        @elseif($chat->reply_state === 'failed')<span class="badge bg-danger">Send failed</span>
                        @elseif($chat->needs_person)<span class="badge bg-danger">Needs you</span>
                        @elseif($chat->draft_text)<span class="badge bg-warning text-dark">Draft to approve</span>
                        @endif
                        @unless($chat->replyWindowOpen())<span class="badge bg-light text-muted border">24h over</span>@endunless
                    </td>
                    <td class="small text-muted">{{ $chat->last_message_at?->diffForHumans() }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-muted text-center py-4">No chats yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $chats->links() }}</div>
@endsection
