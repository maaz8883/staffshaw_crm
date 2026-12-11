<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\SocialAccount;
use App\Models\SocialChat;
use App\Models\SocialMessage;
use App\Models\User;
use App\Notifications\SocialChatNeedsPersonNotification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SocialChatTest extends TestCase
{
    private const READ = ['X-Service-Key' => 'read-key'];

    private const ACT = ['X-Service-Key' => 'action-key'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'services.companyos.service_key' => 'read-key',
            'services.companyos.action_key' => 'action-key',
        ]);
        DB::purge('sqlite');
        foreach (['2026_12_10_100000_create_social_messages_table', '2026_12_10_110000_create_social_chats_table', '2026_12_10_120000_add_auto_reply_fields_to_social_chats', '2026_12_10_130000_create_social_accounts_table'] as $m) {
            (require database_path("migrations/{$m}.php"))->up();
        }
        Schema::create('brands', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('teams', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('brand_team', function (Blueprint $t) {
            $t->unsignedBigInteger('brand_id');
            $t->unsignedBigInteger('team_id');
            $t->timestamps();
        });
        Schema::create('leads', function (Blueprint $t) {
            $t->id();
            foreach (['name', 'email', 'phone', 'source', 'status', 'channel', 'notes', 'context'] as $c) {
                $t->text($c)->nullable();
            }
            $t->unsignedBigInteger('brand_id')->nullable();
            $t->unsignedBigInteger('team_id')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->timestamps();
        });
        Schema::create('outbox_events', function (Blueprint $t) {
            $t->id();
            $t->string('type');
            $t->string('aggregate_type');
            $t->unsignedBigInteger('aggregate_id');
            $t->string('context');
            $t->json('payload')->nullable();
            $t->timestamp('occurred_at')->nullable();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email');
            $t->unsignedBigInteger('role_id');
            $t->unsignedBigInteger('team_id')->nullable();
            $t->string('account_status')->default('active');
            $t->timestamps();
        });
        Schema::create('team_heads', function (Blueprint $t) {
            $t->unsignedBigInteger('team_id');
            $t->unsignedBigInteger('user_id');
        });
        Schema::table('teams', fn (Blueprint $t) => $t->unsignedBigInteger('team_head_id')->nullable());
        Notification::fake();
        DB::table('brands')->insert(['id' => 1, 'name' => 'orbit']);
        DB::table('teams')->insert(['id' => 13, 'name' => 'Team SS']);
        DB::table('brand_team')->insert(['brand_id' => 1, 'team_id' => 13]);
        SocialAccount::create(['account_id' => 'PAGE1', 'platform' => 'messenger', 'brand_id' => 1]);
    }

    private function message(string $id, string $direction = 'in', int $minutesAgo = 5): SocialMessage
    {
        $m = SocialMessage::create([
            'platform' => 'messenger', 'account_id' => 'PAGE1', 'contact_id' => 'USER9', 'message_id' => $id,
            'direction' => $direction, 'text' => "text {$id}", 'sent_at' => now()->subMinutes($minutesAgo),
        ]);
        SocialChat::touchFor($m);

        return $m;
    }

    public function test_companyos_connects_accounts_and_older_chats_get_their_brand(): void
    {
        SocialAccount::query()->delete();
        $this->message('m1');
        $this->assertNull(SocialChat::sole()->brand_id);

        $body = ['brand_id' => 1, 'accounts' => [['account_id' => 'PAGE1', 'platform' => 'messenger'], ['account_id' => 'IG1', 'platform' => 'instagram']]];
        $this->postJson('/api/v1/service/actions/social-accounts', $body, self::READ)->assertStatus(401);
        $this->postJson('/api/v1/service/actions/social-accounts', $body, self::ACT)->assertOk();
        $this->assertSame(1, (int) SocialChat::sole()->brand_id);
        $this->assertSame(2, SocialAccount::count());

        // Disconnecting empties the brand.
        $this->postJson('/api/v1/service/actions/social-accounts', ['brand_id' => 1, 'accounts' => []], self::ACT)->assertOk();
        $this->assertSame(0, SocialAccount::count());
    }

    private function user(string $role, ?int $teamId = null): User
    {
        $roleId = DB::table('roles')->where('name', $role)->value('id') ?? DB::table('roles')->insertGetId(['name' => $role]);
        $id = DB::table('users')->insertGetId(['name' => $role, 'email' => strtolower($role).uniqid().'@x.test', 'role_id' => $roleId, 'team_id' => $teamId]);

        return User::findOrFail($id);
    }

    public function test_a_chat_that_needs_a_person_alerts_the_right_people_once(): void
    {
        $ppc = $this->user('PPC', 13);
        $otherPpc = $this->user('PPC', 99);
        $head = $this->user('Agent', 13);
        DB::table('team_heads')->insert(['team_id' => 13, 'user_id' => $head->id]);
        $agent = $this->user('Agent', 13);
        $admin = $this->user('Admin');

        $m = $this->message('m1');
        $chat = SocialChat::sole();
        $body = ['for_message_id' => $m->id, 'needs_person' => true, 'note' => 'Asked for a price twice.'];
        $url = "/api/v1/service/actions/social-chats/{$chat->id}/draft";
        $this->postJson($url, $body, self::ACT)->assertOk();

        Notification::assertSentToTimes($ppc, SocialChatNeedsPersonNotification::class, 1);
        Notification::assertSentTo($head, SocialChatNeedsPersonNotification::class, fn ($n, $via) => $via === ['database', 'mail']);
        Notification::assertSentTo($admin, SocialChatNeedsPersonNotification::class, fn ($n, $via) => $via === ['database']);
        Notification::assertNotSentTo([$otherPpc, $agent], SocialChatNeedsPersonNotification::class);

        // Another draft for the same wait adds no alert. In tests the first request's after-response
        // work runs again, so exactly that one repeat is expected (two would mean a new alert).
        Notification::fake();
        $this->postJson($url, $body, self::ACT)->assertOk();
        Notification::assertSentToTimes($ppc, SocialChatNeedsPersonNotification::class, 1);
    }

    public function test_a_chat_waits_for_a_draft_until_one_is_stored(): void
    {
        $m = $this->message('m1');
        $chat = SocialChat::sole();
        $this->assertSame(1, (int) $chat->brand_id);

        $this->getJson('/api/v1/service/social-chats/pending', self::READ)->assertJsonPath('data.0.for_message_id', $m->id);
        $draft = ['for_message_id' => $m->id, 'reply' => 'Hello!', 'needs_person' => false];
        $this->postJson("/api/v1/service/actions/social-chats/{$chat->id}/draft", $draft, self::READ)->assertStatus(401);
        $this->postJson("/api/v1/service/actions/social-chats/{$chat->id}/draft", $draft, self::ACT)->assertOk();
        $this->getJson('/api/v1/service/social-chats/pending', self::READ)->assertJsonCount(0, 'data');
        $this->assertSame(0, Lead::count());

        // A draft is never sent on its own.
        $this->getJson('/api/v1/service/social-chats/outbox', self::READ)->assertJsonCount(0, 'data');
    }

    public function test_contact_details_create_one_smm_lead(): void
    {
        $m = $this->message('m1');
        $chat = SocialChat::sole();
        $body = ['for_message_id' => $m->id, 'needs_person' => false, 'name' => 'Sara', 'email' => 'Sara@Example.com', 'summary' => 'Memoir.'];

        $this->postJson("/api/v1/service/actions/social-chats/{$chat->id}/draft", $body, self::ACT)->assertOk();
        $this->postJson("/api/v1/service/actions/social-chats/{$chat->id}/draft", $body, self::ACT)->assertOk();

        $lead = Lead::sole();
        $this->assertSame(['sara@example.com', 'smm', 'social_media', 13], [$lead->email, $lead->channel, $lead->source, (int) $lead->team_id]);
        $this->assertSame($lead->id, (int) $chat->fresh()->lead_id);
    }

    public function test_an_approved_reply_goes_out_once_and_its_echo_is_not_duplicated(): void
    {
        $this->message('m1');
        $chat = SocialChat::sole();
        $chat->update(['reply_state' => 'requested', 'reply_text' => 'Hi Sara', 'reply_requested_at' => now()]);

        $this->getJson('/api/v1/service/social-chats/outbox', self::READ)->assertJsonPath('data.0.text', 'Hi Sara');
        $url = "/api/v1/service/actions/social-chats/{$chat->id}/send-result";
        $this->postJson($url, ['sent' => true, 'message_id' => 'out1'], self::ACT)->assertJsonPath('data.state', 'sent');
        $this->postJson($url, ['sent' => true, 'message_id' => 'out2'], self::ACT)->assertJsonPath('data.state', 'sent');

        $this->assertSame(2, SocialMessage::count());
        $this->getJson('/api/v1/service/social-chats/outbox', self::READ)->assertJsonCount(0, 'data');
    }

    public function test_auto_replies_are_queued_until_a_person_steps_in(): void
    {
        $m = $this->message('m1', 'in', 5);
        $chat = SocialChat::sole();
        $url = "/api/v1/service/actions/social-chats/{$chat->id}/draft";
        $draft = ['for_message_id' => $m->id, 'reply' => 'Hello!', 'needs_person' => false, 'auto' => true];

        $this->getJson('/api/v1/service/social-chats/pending', self::READ)->assertJsonPath('data.0.can_auto', true);
        $this->postJson($url, $draft, self::ACT)->assertOk();
        $this->getJson('/api/v1/service/social-chats/outbox', self::READ)->assertJsonPath('data.0.text', 'Hello!');

        // Our own echo is not a person; a message typed in the Meta inbox is.
        $this->postJson("/api/v1/service/actions/social-chats/{$chat->id}/send-result", ['sent' => true, 'message_id' => 'o1'], self::ACT);
        $this->assertFalse($chat->fresh()->human_took_over);
        $this->message('typed_by_staff', 'out', 3);
        $this->assertTrue($chat->fresh()->human_took_over);

        $next = $this->message('m2', 'in', 1);
        $this->postJson($url, ['for_message_id' => $next->id] + $draft, self::ACT)->assertOk();
        $this->getJson('/api/v1/service/social-chats/outbox', self::READ)->assertJsonCount(0, 'data');
        $this->assertSame('Hello!', $chat->fresh()->draft_text);
    }

    public function test_automatic_replies_come_back_after_quiet_hours_and_on_a_new_day(): void
    {
        $this->travelTo(now('Asia/Karachi')->setTime(15, 0));
        $this->message('staff', 'out', 60 * 4);
        $this->message('m1', 'in', 1);
        $chat = SocialChat::sole();
        $this->assertTrue($chat->human_took_over);
        $pending = fn () => $this->getJson('/api/v1/service/social-chats/pending', self::READ);

        // Staff last wrote four hours ago.
        $pending()->assertJsonPath('data.0.can_auto', true);

        // Today's limit holds until tomorrow.
        $chat->refresh()->update(['auto_replies' => SocialChat::MAX_AUTO_REPLIES, 'reply_requested_at' => now()->subHour()]);
        $pending()->assertJsonPath('data.0.can_auto', false);
        $chat->refresh()->update(['reply_requested_at' => now()->subDay()]);
        $pending()->assertJsonPath('data.0.can_auto', true);
        $this->assertSame(0, (int) $chat->fresh()->auto_replies);

        // A recent staff message still keeps the AI out.
        $this->message('staff2', 'out', 10);
        $this->message('m2', 'in', 0);
        $pending()->assertJsonPath('data.0.can_auto', false);
    }

    public function test_auto_never_sends_a_stale_or_needs_person_draft(): void
    {
        $old = $this->message('m1', 'in', 5);
        $this->message('m2', 'in', 1);
        $chat = SocialChat::sole();
        $url = "/api/v1/service/actions/social-chats/{$chat->id}/draft";

        $this->postJson($url, ['for_message_id' => $old->id, 'reply' => 'Late', 'needs_person' => false, 'auto' => true], self::ACT)->assertOk();
        $this->postJson($url, ['for_message_id' => $old->id + 1, 'reply' => 'Hold on', 'needs_person' => true, 'auto' => true], self::ACT)->assertOk();
        $this->getJson('/api/v1/service/social-chats/outbox', self::READ)->assertJsonCount(0, 'data');
    }

    public function test_the_reply_window_closes_after_24_hours(): void
    {
        $this->message('old', 'in', 60 * 25);
        $this->assertFalse(SocialChat::sole()->replyWindowOpen());
        $this->getJson('/api/v1/service/social-chats/pending', self::READ)->assertJsonCount(0, 'data');
    }
}
