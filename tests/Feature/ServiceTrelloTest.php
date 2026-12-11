<?php

namespace Tests\Feature;

use App\Models\TeamTrelloIntegration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ServiceTrelloTest extends TestCase
{
    private const READ = ['X-Service-Key' => 'read-key'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'services.companyos.service_key' => 'read-key',
        ]);
        DB::purge('sqlite');
        Cache::flush();
        Schema::create('teams', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        (require database_path('migrations/2026_10_13_235000_create_team_trello_integrations_table.php'))->up();
        DB::table('teams')->insert(['id' => 5, 'name' => 'Production']);
        TeamTrelloIntegration::create(['team_id' => 5, 'api_key' => 'k', 'api_token' => 't', 'is_active' => true]);
    }

    public function test_it_needs_the_service_key(): void
    {
        $this->getJson('/api/v1/service/trello/boards')->assertStatus(401);
    }

    public function test_boards_and_cards_are_read_without_descriptions_or_changes(): void
    {
        Http::fake([
            'api.trello.com/1/members/me/boards*' => Http::response([['id' => 'b1abcdefg', 'name' => 'Client X', 'dateLastActivity' => '2026-12-10T10:00:00Z', 'shortUrl' => 'https://trello.com/b/x', 'organization' => ['displayName' => 'Staffshaw']]]),
            'api.trello.com/1/boards/b1abcdefg/cards*' => Http::response([['id' => 'c1', 'name' => 'Logo design', 'desc' => 'secret brief', 'idList' => 'l1', 'due' => '2026-12-12T00:00:00Z', 'dueComplete' => false, 'labels' => [['name' => 'Urgent', 'color' => 'red']], 'idMembers' => ['m1']]]),
            'api.trello.com/1/boards/b1abcdefg/lists*' => Http::response([['id' => 'l1', 'name' => 'In progress']]),
            'api.trello.com/1/boards/b1abcdefg/members*' => Http::response([['id' => 'm1', 'fullName' => 'Fahad Iqbal']]),
            'api.trello.com/1/boards/b1abcdefg/labels*' => Http::response([]),
            'api.trello.com/1/boards/b1abcdefg*' => Http::response(['id' => 'b1abcdefg', 'name' => 'Client X']),
        ]);

        $this->getJson('/api/v1/service/trello/boards', self::READ)
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Client X')
            ->assertJsonPath('data.0.team', 'Production');

        $res = $this->getJson('/api/v1/service/trello/boards/b1abcdefg?team_id=5', self::READ)->assertOk();
        $res->assertJsonPath('data.lists.0.name', 'In progress')
            ->assertJsonPath('data.lists.0.cards.0.name', 'Logo design')
            ->assertJsonPath('data.lists.0.cards.0.members.0', 'Fahad Iqbal')
            ->assertJsonPath('data.lists.0.cards.0.labels.0', 'Urgent');
        $this->assertStringNotContainsString('secret brief', $res->getContent());
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_bad_input_is_refused(): void
    {
        $this->getJson('/api/v1/service/trello/boards/../x', self::READ)->assertStatus(404);
        $this->getJson('/api/v1/service/trello/boards/bad!', self::READ)->assertStatus(422);
        $this->getJson('/api/v1/service/trello/search?q=a', self::READ)->assertStatus(422);
    }
}
