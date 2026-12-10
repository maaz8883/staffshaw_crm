<?php

namespace App\Notifications;

use App\Models\SocialChat;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SocialChatNeedsPersonNotification extends Notification
{
    public function __construct(public SocialChat $chat, public bool $withEmail = true)
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->withEmail && $notifiable->email ? ['database', 'mail'] : ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => 'social_needs_person',
            'social_chat_id' => $this->chat->id,
            'title' => $this->who(),
            'body' => trim(sprintf('%s: %s is waiting for a person. %s', $this->brand(), $this->who(), $this->chat->draft_note)),
            'action_url' => route('admin.social-chats.show', $this->chat),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject("{$this->brand()}: a chat is waiting for you")
            ->line("{$this->who()} on ".ucfirst($this->chat->platform).' needs a reply from a person.');
        if ($this->chat->draft_note) {
            $mail->line("Why: {$this->chat->draft_note}");
        }

        return $mail
            ->action('Open the chat', route('admin.social-chats.show', $this->chat))
            ->line('Meta only allows a reply within 24 hours of their last message.');
    }

    private function brand(): string
    {
        return $this->chat->brand?->name ?? 'Social chat';
    }

    private function who(): string
    {
        return $this->chat->contact_name ?: ucfirst($this->chat->platform).' ...'.substr($this->chat->contact_id, -6);
    }
}
