<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\OutboxEvent;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LeadIntakeTest extends TestCase
{
    private const KEY = 'blk_test_key_for_orbit_brand_0123456789';

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        Cache::flush();
        $this->createSchema();

        $this->brand = Brand::create(['name' => 'orbit', 'website' => 'https://orbit.test']);
        $this->brand->forceFill(['lead_key_hash' => hash('sha256', self::KEY)])->save();
        DB::table('teams')->insert(['id' => 13, 'name' => 'Team SS']);
        DB::table('brand_team')->insert(['brand_id' => $this->brand->id, 'team_id' => 13]);
    }

    private function send(array $body, ?string $key = self::KEY)
    {
        return $this->postJson('/api/v1/intake/lead', $body, $key ? ['X-Brand-Key' => $key] : []);
    }

    private function lead(array $over = []): array
    {
        return array_merge([
            'form' => 'cta1',
            'name' => 'Sara Khan',
            'email' => 'Sara@Example.com',
            'phone' => '+1 555 0100',
            'message' => 'I need help publishing my first novel.',
            'service' => 'Book Publishing',
            'fields' => ['genre' => 'Fiction', 'manuscript_ready' => 'Yes'],
            'tracking' => [
                'first_source' => 'Google', 'first_medium' => 'PPC', 'first_campaign' => 'publishing-us',
                'last_source' => 'Referral', 'gclid' => 'abc123', 'page_url' => 'https://orbit.test/book-publishing-services',
                'ip' => '203.0.113.7', 'city' => 'Austin', 'country' => 'United States',
            ],
        ], $over);
    }

    public function test_rejects_missing_or_wrong_brand_key(): void
    {
        $this->send($this->lead(), null)->assertStatus(401);
        $this->send($this->lead(), 'blk_wrong_key_wrong_key_wrong_key_000')->assertStatus(401);
        $this->assertSame(0, Lead::count());
    }

    public function test_creates_a_lead_with_brand_team_channel_and_notes(): void
    {
        $res = $this->send($this->lead())->assertCreated();

        $res->assertJsonPath('data.channel', 'ppc')->assertJsonPath('data.campaign', 'publishing-us');
        $lead = Lead::firstOrFail();
        $this->assertSame('sara@example.com', $lead->email);
        $this->assertSame($this->brand->id, (int) $lead->brand_id);
        $this->assertSame(13, (int) $lead->team_id);
        $this->assertSame('new_lead', $lead->status);
        $this->assertSame('website', $lead->source);
        $this->assertSame('ppc', $lead->channel);
        $this->assertSame('google', $lead->tracking['platform']);
        $this->assertSame('Austin', $lead->city);
        $this->assertStringContainsString('I need help publishing my first novel.', $lead->notes);
        $this->assertStringContainsString('Genre: Fiction', $lead->notes);
        $this->assertStringContainsString('Service: Book Publishing', $lead->notes);

        // The CompanyOS event carries the channel (the Sales agent picks this up).
        $event = OutboxEvent::where('type', 'lead.created')->firstOrFail();
        $this->assertSame('ppc', $event->payload['channel']);
    }

    public function test_same_email_within_30_days_adds_a_note_instead_of_a_new_lead(): void
    {
        $this->send($this->lead())->assertCreated();
        $this->send($this->lead(['message' => 'Following up on my request', 'form' => 'contact']))
            ->assertOk()
            ->assertJsonPath('data.duplicate', true);

        $this->assertSame(1, Lead::count());
        $note = LeadActivity::firstOrFail();
        $this->assertStringContainsString('Following up on my request', $note->body);
        $this->assertStringContainsString('(contact)', $note->body);
    }

    public function test_honeypot_is_accepted_but_discarded(): void
    {
        $this->send($this->lead(['honeypot' => 'http://spam.test']))->assertStatus(202);
        $this->assertSame(0, Lead::count());
    }

    public function test_requires_a_valid_email(): void
    {
        $this->send($this->lead(['email' => 'not-an-email']))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_limits_submissions_per_visitor_ip(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->send($this->lead(['email' => "v{$i}@example.com"]))->assertSuccessful();
        }
        $this->send($this->lead(['email' => 'v11@example.com']))->assertStatus(429);
    }

    public function test_artisan_command_creates_a_working_key(): void
    {
        $brand = Brand::create(['name' => 'waltz', 'website' => 'https://waltz.test']);

        Artisan::call('brand:lead-key', ['brand' => $brand->id]);
        preg_match('/CRM_LEAD_KEY=(blk_\S+)/', Artisan::output(), $m);

        $this->assertNotEmpty($m[1] ?? null);
        $this->assertSame(hash('sha256', $m[1]), $brand->fresh()->getRawOriginal('lead_key_hash'));
        $this->send($this->lead(['email' => 'new@example.com']), $m[1])->assertCreated();
        $this->assertSame($brand->id, (int) Lead::where('email', 'new@example.com')->value('brand_id'));
    }

    private function createSchema(): void
    {
        Schema::create('brands', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('short_code')->nullable();
            $t->string('website')->nullable();
            $t->string('image')->nullable();
            $t->char('lead_key_hash', 64)->nullable()->unique();
            $t->timestamps();
        });
        Schema::create('teams', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('brand_team', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('brand_id');
            $t->unsignedBigInteger('team_id');
            $t->timestamps();
        });
        Schema::create('leads', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('company')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('city')->nullable();
            $t->string('country')->nullable();
            $t->unsignedBigInteger('brand_id')->nullable();
            $t->unsignedBigInteger('team_id')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('source')->nullable();
            $t->string('channel', 20)->nullable();
            $t->string('campaign', 191)->nullable();
            $t->json('tracking')->nullable();
            $t->string('status')->default('new_lead');
            $t->decimal('lead_value', 15, 2)->nullable();
            $t->date('follow_up_at')->nullable();
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('lead_activities', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('lead_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('type', 40)->default('note');
            $t->text('body');
            $t->timestamps();
        });
        (require database_path('migrations/2026_11_27_100000_create_outbox_events_table.php'))->up();
    }
}
