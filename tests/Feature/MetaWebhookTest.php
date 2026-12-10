<?php

namespace Tests\Feature;

use App\Models\SocialMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MetaWebhookTest extends TestCase
{
    private const SECRET = 'meta-test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'services.meta.app_secret' => self::SECRET,
            'services.meta.verify_token' => 'verify-me',
            'services.companyos.service_key' => 'read-key',
        ]);
        DB::purge('sqlite');
        Schema::dropIfExists('social_messages');
        (require database_path('migrations/2026_12_10_100000_create_social_messages_table.php'))->up();
        Schema::dropIfExists('social_chats');
        (require database_path('migrations/2026_12_10_110000_create_social_chats_table.php'))->up();
        (require database_path('migrations/2026_12_10_120000_add_auto_reply_fields_to_social_chats.php'))->up();
        Schema::dropIfExists('social_accounts');
        (require database_path('migrations/2026_12_10_130000_create_social_accounts_table.php'))->up();
    }

    private function deliver(array $body, string $secret = self::SECRET)
    {
        $raw = json_encode($body);

        return $this->call('POST', '/api/v1/webhooks/meta', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, $secret),
        ], $raw);
    }

    private function body(string $object = 'page', array $message = []): array
    {
        return ['object' => $object, 'entry' => [['id' => 'PAGE1', 'messaging' => [[
            'sender' => ['id' => 'USER9'],
            'recipient' => ['id' => 'PAGE1'],
            'timestamp' => 1796900000000,
            'message' => array_merge(['mid' => 'm_1', 'text' => 'Do you publish memoirs?'], $message),
        ]]]]];
    }

    public function test_verification_returns_the_challenge_only_with_the_right_token(): void
    {
        $this->get('/api/v1/webhooks/meta?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=12345')
            ->assertOk()->assertSee('12345');
        $this->get('/api/v1/webhooks/meta?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345')
            ->assertForbidden();
    }

    public function test_rejects_a_bad_signature(): void
    {
        $this->deliver($this->body(), 'another-secret')->assertStatus(401);
        $this->assertSame(0, SocialMessage::count());
    }

    public function test_stores_a_message_once(): void
    {
        $this->deliver($this->body())->assertOk()->assertJson(['stored' => 1]);
        $this->deliver($this->body())->assertOk()->assertJson(['stored' => 0]);

        $m = SocialMessage::sole();
        $this->assertSame(['messenger', 'PAGE1', 'USER9', 'in'], [$m->platform, $m->account_id, $m->contact_id, $m->direction]);
        $this->assertSame('Do you publish memoirs?', $m->text);
    }

    public function test_an_echo_is_outgoing_and_receipts_are_ignored(): void
    {
        $echo = $this->body('instagram', ['mid' => 'm_2', 'is_echo' => true]);
        $echo['entry'][0]['messaging'][0]['sender'] = ['id' => 'PAGE1'];
        $echo['entry'][0]['messaging'][0]['recipient'] = ['id' => 'USER9'];
        $echo['entry'][0]['messaging'][] = ['sender' => ['id' => 'USER9'], 'recipient' => ['id' => 'PAGE1'], 'read' => ['watermark' => 1]];

        $this->deliver($echo)->assertOk()->assertJson(['stored' => 1]);
        $m = SocialMessage::sole();
        $this->assertSame(['instagram', 'PAGE1', 'USER9', 'out'], [$m->platform, $m->account_id, $m->contact_id, $m->direction]);
    }

    public function test_service_api_pages_through_messages_with_the_read_key(): void
    {
        $this->deliver($this->body());
        $this->deliver($this->body('page', ['mid' => 'm_2', 'text' => 'Hello?']));

        $this->getJson('/api/v1/service/social-messages')->assertStatus(401);
        $res = $this->getJson('/api/v1/service/social-messages?limit=1', ['X-Service-Key' => 'read-key'])->assertOk();
        $res->assertJsonPath('meta.has_more', true)->assertJsonPath('data.0.message_id', 'm_1');
        $this->getJson('/api/v1/service/social-messages?after='.$res->json('meta.next_after'), ['X-Service-Key' => 'read-key'])
            ->assertJsonPath('data.0.message_id', 'm_2')->assertJsonPath('meta.has_more', false);
    }
}
