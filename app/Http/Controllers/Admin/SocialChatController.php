<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SocialChat;
use App\Support\SocialChatAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SocialChatController extends Controller
{
    public function index(): View
    {
        $chats = SocialChatAccess::scope(SocialChat::query()->with(['brand', 'lead']))
            ->orderByDesc('last_message_at')
            ->paginate(30);

        return view('admin.social-chats.index', ['chats' => $chats]);
    }

    public function show(SocialChat $chat): View
    {
        abort_unless(SocialChatAccess::canSee($chat), 403);

        return view('admin.social-chats.show', [
            'chat' => $chat->load(['brand', 'lead']),
            'messages' => $chat->messages()->orderByDesc('sent_at')->orderByDesc('id')->limit(100)->get()->reverse(),
            'canReply' => SocialChatAccess::canReply($chat),
        ]);
    }

    /** "Send": the person approves the (possibly edited) text. CompanyOS delivers it. */
    public function send(Request $request, SocialChat $chat): RedirectResponse
    {
        abort_unless(SocialChatAccess::canSee($chat) && SocialChatAccess::canReply($chat), 403);
        $data = $request->validate(['reply' => 'required|string|max:1000']);

        if (! $chat->replyWindowOpen()) {
            return back()->withInput()->with('error', 'The 24-hour reply window is over. Reply from the Meta inbox if allowed.');
        }

        // Atomic: a double click or two people cannot queue two replies.
        $queued = SocialChat::query()->whereKey($chat->id)->where('reply_state', '!=', 'requested')->update([
            'reply_text' => trim($data['reply']),
            'reply_by' => $request->user()->id,
            'reply_state' => 'requested',
            'reply_error' => null,
            'reply_requested_at' => now(),
            'human_took_over' => true,
        ]);

        return $queued
            ? back()->with('success', 'Reply queued. It goes out within a minute.')
            : back()->with('error', 'A reply is already waiting to be sent.');
    }

    /** Hand the chat back to automatic replies after a person stepped in. */
    public function resumeAuto(SocialChat $chat): RedirectResponse
    {
        abort_unless(SocialChatAccess::canSee($chat) && SocialChatAccess::canReply($chat), 403);
        $chat->update(['human_took_over' => false, 'auto_replies' => 0, 'draft_for_message_id' => null]);

        return back()->with('success', 'Automatic replies can answer this chat again.');
    }

    public function toggleAi(SocialChat $chat): RedirectResponse
    {
        abort_unless(SocialChatAccess::canSee($chat) && SocialChatAccess::canReply($chat), 403);
        $chat->update(['ai_enabled' => ! $chat->ai_enabled, 'draft_text' => null, 'draft_note' => null, 'needs_person' => false, 'draft_for_message_id' => null]);

        return back()->with('success', $chat->ai_enabled ? 'AI drafts are on for this chat.' : 'AI drafts are off for this chat.');
    }
}
