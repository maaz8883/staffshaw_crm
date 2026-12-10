<?php

namespace App\Http\Controllers\Api\Service;

use App\Http\Controllers\Controller;
use App\Models\SocialMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/service/social-messages?after=<last id seen>&limit=100 — in id order, for CompanyOS. */
class ServiceSocialController extends Controller
{
    public function messages(Request $request): JsonResponse
    {
        $after = max(0, (int) $request->query('after', 0));
        $limit = min(500, max(1, (int) $request->query('limit', 100)));

        $rows = SocialMessage::query()->where('id', '>', $after)->orderBy('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        return response()->json([
            'data' => $rows->map(fn (SocialMessage $m) => [
                'id' => $m->id,
                'platform' => $m->platform,
                'account_id' => $m->account_id,
                'contact_id' => $m->contact_id,
                'message_id' => $m->message_id,
                'direction' => $m->direction,
                'text' => $m->text,
                'attachments' => $m->attachments ?? [],
                'sent_at' => optional($m->sent_at)->toIso8601String(),
            ]),
            'meta' => [
                'next_after' => $rows->isNotEmpty() ? $rows->last()->id : $after,
                'has_more' => $hasMore,
            ],
        ]);
    }
}
