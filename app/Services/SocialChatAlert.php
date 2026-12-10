<?php

namespace App\Services;

use App\Models\Role;
use App\Models\SocialChat;
use App\Models\Team;
use App\Models\User;
use App\Notifications\SocialChatNeedsPersonNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Tells people a chat is waiting for them.
 *   Bell + email   the lead's salesperson; while there is none, the brand's PPC users and team heads
 *   Bell only      Admins and Managers (email too if nobody above was found)
 */
class SocialChatAlert
{
    public static function send(SocialChat $chat): void
    {
        $answering = self::answering($chat);
        $overseers = User::query()
            ->accountActive()
            ->whereHas('role', fn ($r) => $r->whereIn('name', [Role::ADMIN, Role::MANAGER]))
            ->whereNotIn('id', $answering->pluck('id'))
            ->get();

        Notification::send($answering, new SocialChatNeedsPersonNotification($chat));
        Notification::send($overseers, new SocialChatNeedsPersonNotification($chat, $answering->isEmpty()));
    }

    private static function answering(SocialChat $chat): Collection
    {
        $assigned = $chat->lead?->assigned_to;
        if ($assigned && $user = User::query()->accountActive()->find($assigned)) {
            return collect([$user]);
        }

        $teams = Team::query()->whereIn('id', $chat->brand?->teams()->pluck('teams.id') ?? [])->get();
        $heads = $teams->flatMap(fn (Team $t) => $t->headIds());

        return User::query()
            ->accountActive()
            ->where(fn ($q) => $q->whereIn('id', $heads)
                ->orWhere(fn ($ppc) => $ppc->whereIn('team_id', $teams->pluck('id'))
                    ->whereHas('role', fn ($r) => $r->where('name', Role::PPC))))
            ->get();
    }
}
