<?php

namespace App\Support;

use App\Models\Brand;
use App\Models\Lead;
use App\Models\SocialChat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who sees and answers social chats.
 *   Admin / Manager   every chat
 *   PPC / team head   chats of their teams' brands; they answer while no salesperson has the lead
 *   Agent             chats of leads assigned to them (team heads: leads of their teams)
 */
class SocialChatAccess
{
    public static function brandIds(): Collection
    {
        $teamIds = AuthScope::accessibleTeamIds();

        return Brand::query()->whereHas('teams', fn (Builder $q) => $q->whereIn('teams.id', $teamIds))->pluck('id');
    }

    private static function watchesBrands(): bool
    {
        return AuthScope::isPpc() || AuthScope::headedTeamIds()->isNotEmpty();
    }

    public static function scope(Builder $query): Builder
    {
        if (AuthScope::isAdminOrManager()) {
            return $query;
        }

        return $query->where(function (Builder $q) {
            $q->whereIn('lead_id', AuthScope::scopeLeads(Lead::query())->select('id'));
            if (self::watchesBrands()) {
                $q->orWhereIn('brand_id', self::brandIds());
            }
        });
    }

    public static function canSee(SocialChat $chat): bool
    {
        return self::scope(SocialChat::query()->whereKey($chat->id))->exists();
    }

    public static function canReply(SocialChat $chat): bool
    {
        if (AuthScope::isAdminOrManager()) {
            return true;
        }
        $lead = $chat->lead;
        if ($lead && (int) $lead->assigned_to === (int) auth()->id()) {
            return true;
        }
        if ($lead && AuthScope::headedTeamIds()->contains($lead->team_id)) {
            return true;
        }

        return (! $lead || ! $lead->assigned_to) && self::watchesBrands() && self::brandIds()->contains($chat->brand_id);
    }
}
