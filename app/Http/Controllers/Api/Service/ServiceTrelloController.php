<?php

namespace App\Http\Controllers\Api\Service;

use App\Http\Controllers\Controller;
use App\Models\TeamTrelloIntegration;
use App\Services\Trello\TrelloApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Read-only view of the client work in Trello, for CompanyOS.
 *
 *   GET /api/v1/service/trello/boards?team_id=            boards of each connected team
 *   GET /api/v1/service/trello/boards/{boardId}?team_id=  lists and open cards of one board
 *   GET /api/v1/service/trello/search?q=&team_id=         cards and boards matching a word
 *
 * It uses the Trello connection each team already has in the CRM. Nothing is created, moved or
 * changed in Trello, and card descriptions, comments and attachments are never returned.
 * Answers are cached for a minute so a chat cannot hit Trello's rate limit.
 */
class ServiceTrelloController extends Controller
{
    private const MAX_CARDS = 400;

    /** @return Collection<int, TeamTrelloIntegration> */
    private function integrations(Request $request): Collection
    {
        $teamId = $request->query('team_id');

        return TeamTrelloIntegration::query()
            ->with('team:id,name')
            ->where('is_active', true)
            ->when($teamId !== null && $teamId !== '', fn ($q) => $q->where('team_id', (int) $teamId))
            ->orderBy('team_id')
            ->get()
            ->filter(fn (TeamTrelloIntegration $i) => $i->isReady())
            ->values();
    }

    private function fail(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    public function boards(Request $request): JsonResponse
    {
        $out = [];
        $problems = [];
        foreach ($this->integrations($request) as $integration) {
            try {
                $boards = Cache::remember('svc.trello.boards.'.$integration->team_id, 60, fn () => TrelloApiClient::forIntegration($integration)->boards());
            } catch (RuntimeException $e) {
                $problems[] = ['team_id' => $integration->team_id, 'message' => $e->getMessage()];

                continue;
            }
            foreach ($boards as $b) {
                $org = is_array($b['organization'] ?? null) ? $b['organization'] : [];
                $out[] = [
                    'team_id' => (int) $integration->team_id,
                    'team' => $integration->team?->name,
                    'id' => (string) ($b['id'] ?? ''),
                    'name' => (string) ($b['name'] ?? ''),
                    'workspace' => $org['displayName'] ?? $org['name'] ?? null,
                    'last_activity' => $b['dateLastActivity'] ?? null,
                    'url' => $b['shortUrl'] ?? $b['url'] ?? null,
                ];
            }
        }

        return response()->json(['data' => $out, 'meta' => ['teams_checked' => $this->integrations($request)->count(), 'problems' => $problems]]);
    }

    public function board(Request $request, string $boardId): JsonResponse
    {
        if (! preg_match('/^[A-Za-z0-9]{8,40}$/', $boardId)) {
            return $this->fail('VALIDATION_FAILED', 'Not a Trello board id.', 422);
        }
        $integrations = $this->integrations($request);
        if ($integrations->isEmpty()) {
            return $this->fail('NOT_CONNECTED', 'Trello is not connected for this team.', 404);
        }

        // A board belongs to one team's Trello account: ask each until one knows it.
        foreach ($integrations as $integration) {
            try {
                $data = Cache::remember('svc.trello.board.'.$integration->team_id.'.'.$boardId, 60, fn () => $this->load($integration, $boardId));

                return response()->json(['data' => $data + ['team_id' => (int) $integration->team_id, 'team' => $integration->team?->name]]);
            } catch (RuntimeException) {
                continue;
            }
        }

        return $this->fail('NOT_FOUND', 'No connected Trello account can open this board.', 404);
    }

    /** @return array<string, mixed> */
    private function load(TrelloApiClient|TeamTrelloIntegration $from, string $boardId): array
    {
        $client = $from instanceof TeamTrelloIntegration ? TrelloApiClient::forIntegration($from) : $from;
        $board = $client->board($boardId);
        $lists = $client->lists($boardId);
        $cards = array_slice($client->cards($boardId), 0, self::MAX_CARDS);
        $people = collect($client->boardMembersCached($boardId))->mapWithKeys(fn ($m) => [(string) ($m['id'] ?? '') => (string) ($m['fullName'] ?? $m['username'] ?? '')]);

        $byList = [];
        foreach ($cards as $c) {
            $byList[(string) ($c['idList'] ?? '')][] = [
                'name' => (string) ($c['name'] ?? ''),
                'due' => $c['due'] ?? null,
                'due_complete' => (bool) ($c['dueComplete'] ?? false),
                'labels' => collect($c['labels'] ?? [])->map(fn ($l) => ($l['name'] ?? '') !== '' ? $l['name'] : ($l['color'] ?? ''))->filter()->values()->all(),
                'members' => collect($c['idMembers'] ?? [])->map(fn ($id) => $people[(string) $id] ?? null)->filter()->values()->all(),
                'last_activity' => $c['dateLastActivity'] ?? null,
                'url' => $c['shortUrl'] ?? $c['url'] ?? null,
            ];
        }

        return [
            'board' => ['id' => (string) ($board['id'] ?? $boardId), 'name' => (string) ($board['name'] ?? ''), 'last_activity' => $board['dateLastActivity'] ?? null],
            'lists' => array_map(fn ($l) => [
                'name' => (string) ($l['name'] ?? ''),
                'cards' => $byList[(string) ($l['id'] ?? '')] ?? [],
            ], $lists),
            'truncated' => count($client->cards($boardId)) > self::MAX_CARDS,
        ];
    }

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2 || mb_strlen($q) > 100) {
            return $this->fail('VALIDATION_FAILED', 'q must be 2 to 100 characters.', 422);
        }

        $cards = [];
        $boards = [];
        foreach ($this->integrations($request) as $integration) {
            try {
                $found = Cache::remember('svc.trello.search.'.$integration->team_id.'.'.md5(mb_strtolower($q)), 60, fn () => TrelloApiClient::forIntegration($integration)->search($q));
            } catch (RuntimeException) {
                continue;
            }
            foreach ($found['cards'] as $c) {
                $cards[] = [
                    'team_id' => (int) $integration->team_id,
                    'name' => (string) ($c['name'] ?? ''),
                    'board' => (string) ($c['board']['name'] ?? ''),
                    'board_id' => (string) ($c['idBoard'] ?? ''),
                    'list' => (string) ($c['list']['name'] ?? ''),
                    'url' => $c['shortUrl'] ?? $c['url'] ?? null,
                ];
            }
            foreach ($found['boards'] as $b) {
                $boards[] = ['team_id' => (int) $integration->team_id, 'id' => (string) ($b['id'] ?? ''), 'name' => (string) ($b['name'] ?? ''), 'url' => $b['shortUrl'] ?? $b['url'] ?? null];
            }
        }

        return response()->json(['data' => ['cards' => $cards, 'boards' => $boards]]);
    }
}
