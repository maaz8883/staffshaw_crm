<?php

namespace App\Http\Controllers\Api\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\SocialChat;
use App\Models\SocialMessage;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Meta (Messenger + Instagram) webhook. Only stores messages; it never answers anyone.
 * GET  = subscription check (META_VERIFY_TOKEN).
 * POST = events, signed by Meta with the app secret (META_APP_SECRET).
 */
class MetaWebhookController extends Controller
{
    private const PLATFORMS = ['page' => 'messenger', 'instagram' => 'instagram'];

    public function verify(Request $request): Response
    {
        $token = (string) config('services.meta.verify_token');
        // PHP turns "hub.mode" into "hub_mode".
        if (
            $token === ''
            || $request->query('hub_mode') !== 'subscribe'
            || ! hash_equals($token, (string) $request->query('hub_verify_token'))
        ) {
            return response('Forbidden', 403);
        }

        return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request): JsonResponse
    {
        $secret = (string) config('services.meta.app_secret');
        if ($secret === '') {
            return response()->json(['error' => ['code' => 'NOT_CONFIGURED', 'message' => 'Meta webhook is not configured.']], 503);
        }
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        if (! hash_equals($expected, (string) $request->header('X-Hub-Signature-256'))) {
            return response()->json(['error' => ['code' => 'UNAUTHORIZED', 'message' => 'Bad signature.']], 401);
        }

        $platform = self::PLATFORMS[(string) $request->input('object')] ?? null;
        $stored = 0;
        if ($platform) {
            foreach ((array) $request->input('entry', []) as $entry) {
                foreach ($this->events((array) $entry) as $event) {
                    $stored += $this->store($platform, (array) $event) ? 1 : 0;
                }
            }
        }

        // Always 200 for a signed request, otherwise Meta keeps retrying.
        return response()->json(['stored' => $stored]);
    }

    /** Messages arrive as entry.messaging[]; Instagram may also use entry.changes[].value. */
    private function events(array $entry): array
    {
        $events = (array) ($entry['messaging'] ?? []);
        foreach ((array) ($entry['changes'] ?? []) as $change) {
            if (($change['field'] ?? null) === 'messages') {
                $events[] = (array) ($change['value'] ?? []);
            }
        }

        return $events;
    }

    private function store(string $platform, array $event): bool
    {
        // Delivery, read receipts and reactions carry neither of these.
        $message = $event['message'] ?? $event['postback'] ?? null;
        $id = (string) ($message['mid'] ?? '');
        if ($id === '' || strlen($id) > 191 || ! empty($message['is_deleted'])) {
            return false;
        }

        // An "echo" is a message the Page itself sent: the contact is then the recipient.
        $out = ! empty($message['is_echo']);
        $account = (string) ($event[$out ? 'sender' : 'recipient']['id'] ?? '');
        $contact = (string) ($event[$out ? 'recipient' : 'sender']['id'] ?? '');
        if ($account === '' || $contact === '') {
            return false;
        }

        $time = (int) ($event['timestamp'] ?? 0);
        if ($time > 100_000_000_000) {
            $time = intdiv($time, 1000); // milliseconds
        }
        $text = (string) ($message['text'] ?? $message['title'] ?? '');
        $types = array_values(array_filter(array_map(
            fn ($a) => $a['type'] ?? null,
            (array) ($message['attachments'] ?? [])
        )));

        $stored = SocialMessage::query()->firstOrCreate(['message_id' => $id], [
            'platform' => $platform,
            'account_id' => mb_substr($account, 0, 64),
            'contact_id' => mb_substr($contact, 0, 64),
            'direction' => $out ? 'out' : 'in',
            'text' => $text === '' ? null : mb_substr($text, 0, 5000),
            'attachments' => $types ?: null,
            'sent_at' => $time > 0 ? Carbon::createFromTimestamp($time) : now(),
        ]);
        if ($stored->wasRecentlyCreated) {
            SocialChat::touchFor($stored);
        }

        return $stored->wasRecentlyCreated;
    }
}
