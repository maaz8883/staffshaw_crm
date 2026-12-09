<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\OutboxEvent;
use App\Models\Sale;
use App\Models\Team;
use App\Models\TeamPpcSpending;
use App\Support\Outbox;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CompanyOsServiceApiTest extends TestCase
{
    private const KEY = 'companyos-test-key';

    private const ACTION_KEY = 'companyos-action-key';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.companyos.service_key' => self::KEY,
            'services.companyos.action_key' => self::ACTION_KEY,
        ]);
        DB::purge('sqlite');
        $this->createSchema();
        Carbon::setTestNow('2026-11-15 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── authentication ───────────────────────────────────────────────────────

    public function test_missing_key_is_rejected(): void
    {
        $this->getJson('/api/v1/service/summary')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHORIZED');
    }

    public function test_wrong_key_is_rejected(): void
    {
        $this->getJson('/api/v1/service/summary', ['X-Service-Key' => 'wrong'])->assertStatus(401);
    }

    public function test_bearer_token_is_accepted(): void
    {
        $this->getJson('/api/v1/service/summary', ['Authorization' => 'Bearer '.self::KEY])->assertOk();
    }

    public function test_unconfigured_key_returns_503(): void
    {
        config(['services.companyos.service_key' => '']);

        $this->getJson('/api/v1/service/summary', ['X-Service-Key' => 'anything'])->assertStatus(503);
    }

    public function test_invalid_dates_return_422_json(): void
    {
        $this->getJson('/api/v1/service/summary?from=15-11-2026', $this->auth())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');

        $this->getJson('/api/v1/service/summary?from=2026-11-20&to=2026-11-01', $this->auth())
            ->assertStatus(422);
    }

    // ── summary ──────────────────────────────────────────────────────────────

    public function test_summary_matches_finance_definitions(): void
    {
        $team = Team::create(['name' => 'Alpha']);

        // Booked is gross: every approved sale dated in November, refunded/chargeback ones included
        // (refunds and chargebacks are reported separately).
        $this->sale(['amount' => 1000, 'received_amount' => 400, 'team_id' => $team->id]);
        $this->sale(['amount' => 500, 'received_amount' => 500, 'team_id' => $team->id, 'status' => 'pending']);
        // Not booked: awaiting approval, other month
        $this->sale(['amount' => 9999, 'approval_status' => Sale::APPROVAL_PENDING]);
        $this->sale(['amount' => 700, 'sale_date' => '2026-10-20']);
        // Booked at full amount; fully refunded, so it adds 0 to revenue
        $this->sale(['amount' => 300, 'is_refunded' => true, 'refunded_at' => '2026-11-10 12:00:00', 'status' => Sale::STATUS_REFUNDED]);
        // Booked at full amount; revenue counts it net of the 150 chargeback (= 50)
        $this->sale(['amount' => 200, 'is_chargeback' => true, 'chargeback_at' => '2026-11-12 09:00:00', 'chargeback_amount' => 150, 'status' => Sale::STATUS_CHARGEBACK]);

        // Sale-linked receipt (counts as received) + standalone invoice with a partial payment (overdue)
        Invoice::create(['sale_id' => 1, 'invoice_number' => 'R-1', 'amount' => 400, 'issued_at' => '2026-11-03', 'status' => Invoice::STATUS_ISSUED, 'client_name' => 'A']);
        $open = Invoice::create(['invoice_number' => 'INV-1', 'amount' => 800, 'issued_at' => '2026-11-01', 'due_date' => '2026-11-10', 'status' => Invoice::STATUS_ISSUED, 'client_name' => 'B']);
        InvoicePayment::create(['invoice_id' => $open->id, 'amount' => 200, 'paid_at' => '2026-11-05']);

        Expense::create(['category' => 'Utilities', 'amount' => 15000, 'expense_date' => '2026-11-02']);
        TeamPpcSpending::create(['team_id' => $team->id, 'month' => 11, 'year' => 2026, 'amount' => 250]);
        Lead::create(['name' => 'Lead A', 'status' => 'new_lead', 'source' => 'website']);

        $data = $this->getJson('/api/v1/service/summary?from=2026-11-01&to=2026-11-30', $this->auth())
            ->assertOk()
            ->json('data');

        $this->assertSame(2000.0, (float) $data['sales']['booked']);
        $this->assertSame(4, $data['sales']['count']);
        // Completed 1000 + refunded 300 at net 0 + chargeback 200 at net 50; the pending 500 does not count.
        $this->assertSame(1050.0, (float) $data['sales']['completed_revenue']);
        $this->assertSame(600.0, (float) $data['sales']['received']);
        $this->assertSame(300.0, (float) $data['sales']['refunds_total']);
        $this->assertSame(150.0, (float) $data['sales']['chargebacks_total']);
        $this->assertSame(1, $data['sales']['chargebacks_count']);
        $this->assertSame(1, $data['sales']['awaiting_approval_count']);
        $this->assertSame(250.0, (float) $data['ppc']['spend']);
        $this->assertSame(350.0, (float) $data['ppc']['net_cash']);
        $this->assertSame(1, $data['receivables']['open_invoices_count']);
        $this->assertSame(600.0, (float) $data['receivables']['open_invoices_amount']);
        $this->assertSame(1, $data['receivables']['overdue_invoices_count']);
        $this->assertSame(15000.0, (float) $data['expenses']['total']);
        $this->assertSame(1, $data['leads']['new_count']);
        $this->assertSame('Alpha', $data['by_team'][0]['team_name']);
        $this->assertSame(1500.0, (float) $data['by_team'][0]['booked']);
    }

    public function test_unpaid_invoices_list_only_open_standalone_invoices(): void
    {
        Invoice::create(['sale_id' => 1, 'invoice_number' => 'R-1', 'amount' => 400, 'issued_at' => '2026-11-03', 'status' => Invoice::STATUS_ISSUED, 'client_name' => 'A']);
        Invoice::create(['invoice_number' => 'PAID', 'amount' => 100, 'issued_at' => '2026-11-01', 'status' => Invoice::STATUS_ISSUED, 'client_name' => 'B']);
        InvoicePayment::create(['invoice_id' => 2, 'amount' => 100, 'paid_at' => '2026-11-02']);
        Invoice::create(['invoice_number' => 'OPEN', 'amount' => 300, 'issued_at' => '2026-11-01', 'status' => Invoice::STATUS_ISSUED, 'client_name' => 'C']);

        $this->getJson('/api/v1/service/invoices?status=unpaid', $this->auth())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice_number', 'OPEN')
            ->assertJsonPath('meta.total', 1);
    }

    // ── events ───────────────────────────────────────────────────────────────

    public function test_sale_lifecycle_records_events(): void
    {
        $sale = $this->sale(['approval_status' => Sale::APPROVAL_PENDING]);
        $sale->update(['approval_status' => Sale::APPROVAL_APPROVED]);
        $sale->update(['is_refunded' => true, 'refunded_at' => now()]);

        $sale->update(['is_chargeback' => true, 'chargeback_at' => now()]);

        $this->assertSame(
            ['sale.submitted', 'sale.approved', 'sale.refunded', 'sale.chargeback'],
            OutboxEvent::query()->orderBy('id')->pluck('type')->all()
        );
        $this->assertSame(1000.0, (float) OutboxEvent::query()->first()->payload['amount']);
    }

    public function test_draft_sale_records_event_only_when_submitted(): void
    {
        $sale = $this->sale(['is_draft' => true, 'approval_status' => Sale::APPROVAL_PENDING]);
        $this->assertSame(0, OutboxEvent::query()->count());

        $sale->update(['is_draft' => false]);
        $this->assertSame(['sale.submitted'], OutboxEvent::query()->pluck('type')->all());
    }

    public function test_lead_and_payment_events(): void
    {
        $lead = Lead::create(['name' => 'Lead A', 'status' => 'new_lead', 'source' => 'website']);
        $lead->update(['status' => 'contacted']);
        $invoice = Invoice::create(['invoice_number' => 'INV-9', 'amount' => 100, 'status' => Invoice::STATUS_ISSUED, 'client_name' => 'C']);
        InvoicePayment::create(['invoice_id' => $invoice->id, 'amount' => 60, 'paid_at' => '2026-11-14']);

        $types = OutboxEvent::query()->orderBy('id')->pluck('type')->all();
        $this->assertSame(['lead.created', 'lead.status_changed', 'invoice.payment_received'], $types);

        $payment = OutboxEvent::query()->where('type', 'invoice.payment_received')->first();
        $this->assertSame('INV-9', $payment->payload['invoice_number']);
        $this->assertSame(60.0, (float) $payment->payload['amount']);
    }

    public function test_import_context_is_recorded(): void
    {
        Outbox::withContext('import', fn () => Lead::create(['name' => 'Old lead', 'status' => 'new_lead']));
        Lead::create(['name' => 'New lead', 'status' => 'new_lead']);

        $this->assertSame(['import', 'live'], OutboxEvent::query()->orderBy('id')->pluck('context')->all());
    }

    public function test_events_endpoint_pages_with_cursor(): void
    {
        foreach (range(1, 3) as $i) {
            Lead::create(['name' => "Lead {$i}", 'status' => 'new_lead']);
        }

        $first = $this->getJson('/api/v1/service/events?after=0&limit=2', $this->auth())
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.source', 'crm')
            ->assertJsonPath('meta.has_more', true);

        $next = $first->json('meta.next_after');

        $this->getJson("/api/v1/service/events?after={$next}&limit=2", $this->auth())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.has_more', false);
    }

    public function test_bad_legacy_date_does_not_break_saving(): void
    {
        $lead = Lead::create(['name' => 'Legacy', 'status' => 'new_lead']);
        // Simulate a legacy row whose follow-up date cannot be parsed
        DB::table('leads')->where('id', $lead->id)->update(['follow_up_at' => 'not-a-date']);

        $legacy = Lead::query()->find($lead->id);
        $legacy->status = 'contacted';
        $legacy->save();

        $this->assertSame('contacted', DB::table('leads')->where('id', $lead->id)->value('status'));
    }

    // ── lead detail and agent actions ───────────────────────────────────────

    public function test_lead_detail_needs_the_read_key(): void
    {
        DB::table('users')->insert(['id' => 7, 'name' => 'Ali Agent', 'email' => 'ali@crm.test']);
        $lead = Lead::create(['name' => 'Acme Corp', 'email' => 'buyer@acme.test', 'status' => 'new_lead', 'source' => 'website', 'assigned_to' => 7, 'tracking' => ['page_url' => 'https://orbit.test/book-editing-services']]);
        LeadActivity::create(['lead_id' => $lead->id, 'type' => 'note', 'body' => 'Asked for pricing']);

        $this->getJson("/api/v1/service/leads/{$lead->id}")->assertStatus(401);

        $this->getJson("/api/v1/service/leads/{$lead->id}", $this->auth())
            ->assertOk()
            ->assertJsonPath('data.email', 'buyer@acme.test')
            ->assertJsonPath('data.assigned_to.name', 'Ali Agent')
            ->assertJsonPath('data.page_url', 'https://orbit.test/book-editing-services')
            ->assertJsonPath('data.recent_activities.0.body', 'Asked for pricing');

        $this->getJson('/api/v1/service/leads/999', $this->auth())->assertStatus(404);
    }

    public function test_actions_need_the_separate_action_key(): void
    {
        $lead = Lead::create(['name' => 'Acme', 'status' => 'new_lead']);
        $url = "/api/v1/service/actions/leads/{$lead->id}/activity";

        // The read key must not be able to change data.
        $this->postJson($url, ['body' => 'x'], $this->auth())->assertStatus(401);

        config(['services.companyos.action_key' => '']);
        $this->postJson($url, ['body' => 'x'], ['X-Service-Key' => self::ACTION_KEY])->assertStatus(503);
    }

    public function test_approved_action_adds_a_note_and_sets_follow_up(): void
    {
        DB::table('users')->insert(['id' => 3, 'name' => 'Sara', 'email' => 'sara@crm.test']);
        $lead = Lead::create(['name' => 'Acme', 'status' => 'new_lead']);
        $url = "/api/v1/service/actions/leads/{$lead->id}/activity";
        $payload = [
            'body' => 'Intro email sent by CompanyOS Sales Agent (approved by Sara).',
            'type' => 'contact',
            'follow_up_at' => '2026-11-18',
            'actor_email' => 'sara@crm.test',
            'reference' => 'agent-action-42',
        ];

        $this->postJson($url, $payload, ['X-Service-Key' => self::ACTION_KEY])
            ->assertCreated()
            ->assertJsonPath('data.duplicate', false)
            ->assertJsonPath('data.lead.follow_up_at', '2026-11-18')
            ->assertJsonPath('data.lead.last_contact_at', '2026-11-15');

        $activity = LeadActivity::query()->firstOrFail();
        $this->assertSame(3, (int) $activity->user_id);
        $this->assertStringEndsWith('[ref:agent-action-42]', $activity->body);

        // A retry with the same reference does not add a second note.
        $this->postJson($url, $payload, ['X-Service-Key' => self::ACTION_KEY])
            ->assertOk()
            ->assertJsonPath('data.duplicate', true);
        $this->assertSame(1, LeadActivity::query()->count());
    }

    public function test_action_validates_input(): void
    {
        $lead = Lead::create(['name' => 'Acme', 'status' => 'new_lead']);

        $this->postJson("/api/v1/service/actions/leads/{$lead->id}/activity", ['body' => '', 'follow_up_at' => 'tomorrow'], ['X-Service-Key' => self::ACTION_KEY])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_ai_insight_needs_the_action_key_and_records_score_stage_and_meeting(): void
    {
        $lead = Lead::create(['name' => 'Sara Khan', 'email' => 'sara@example.test', 'status' => 'new_lead']);
        $url = "/api/v1/service/actions/leads/{$lead->id}/ai-insight";
        $payload = [
            'score' => 'hot',
            'interest' => 88,
            'stage' => 'meeting',
            'summary' => 'Finished 60k-word memoir, wants editing and Amazon publishing before March.',
            'next_step' => 'Call before the meeting to confirm the package.',
            'meeting_at' => '2026-11-17T15:00:00-05:00', // 3 PM New York = 01:00 PKT on the 18th
            'meeting_note' => 'Zoom call about the publishing package',
            'status' => 'follow_up',
        ];

        $this->postJson($url, $payload, $this->auth())->assertStatus(401); // read key is not enough

        $this->postJson($url, $payload, ['X-Service-Key' => self::ACTION_KEY])
            ->assertOk()
            ->assertJsonPath('data.ai.score', 'hot')
            ->assertJsonPath('data.ai.interest', 88)
            ->assertJsonPath('data.ai.stage', 'meeting');

        $lead->refresh();
        $this->assertSame('follow_up', $lead->status);
        $this->assertSame('2026-11-17 20:00:00', $lead->ai_meeting_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-18', $lead->follow_up_at->toDateString());
        $this->assertNotNull($lead->ai_updated_at);

        // A salesperson's own status is never overwritten.
        $lead->update(['status' => 'proposal']);
        $this->postJson($url, ['score' => 'warm', 'interest' => 60, 'stage' => 'talking', 'summary' => 'x', 'status' => 'contacted'], ['X-Service-Key' => self::ACTION_KEY])->assertOk();
        $this->assertSame('proposal', $lead->fresh()->status);

        $this->postJson($url, ['score' => 'boiling', 'interest' => 140, 'stage' => 'x', 'summary' => ''], ['X-Service-Key' => self::ACTION_KEY])
            ->assertStatus(422);

        $this->getJson('/api/v1/service/leads?per_page=5', $this->auth())->assertOk()->assertJsonPath('data.0.ai_score', 'warm');
    }

    public function test_creates_a_lead_from_a_direct_email_without_duplicates(): void
    {
        DB::table('brands')->insert(['id' => 1, 'name' => 'orbit']);
        DB::table('teams')->insert(['id' => 12, 'name' => 'Team Ahmad']);
        DB::table('brand_team')->insert(['brand_id' => 1, 'team_id' => 12]);
        $body = ['brand_id' => 1, 'name' => 'Mia Lopez', 'email' => 'Mia@Example.test', 'subject' => 'Publishing my novel', 'message' => 'Hi, I finished my novel and want to publish it.'];

        $this->postJson('/api/v1/service/actions/leads', $body, $this->auth())->assertStatus(401);

        $first = $this->postJson('/api/v1/service/actions/leads', $body, ['X-Service-Key' => self::ACTION_KEY])
            ->assertCreated()->assertJsonPath('data.duplicate', false);
        $lead = Lead::findOrFail($first->json('data.lead_id'));
        $this->assertSame('mia@example.test', $lead->email);
        $this->assertSame(['email', 'email', 'new_lead', 12], [$lead->source, $lead->channel, $lead->status, (int) $lead->team_id]);
        $this->assertStringContainsString('finished my novel', $lead->notes);

        $this->postJson('/api/v1/service/actions/leads', $body + ['message' => 'Following up!'], ['X-Service-Key' => self::ACTION_KEY])
            ->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.lead_id', $lead->id);
        $this->assertSame(1, Lead::count());
        $this->assertSame(1, LeadActivity::where('lead_id', $lead->id)->count());

        $this->postJson('/api/v1/service/actions/leads', ['brand_id' => 99, 'email' => 'x', 'message' => ''], ['X-Service-Key' => self::ACTION_KEY])->assertStatus(422);
    }

    public function test_lists_brands_for_companyos(): void
    {
        DB::table('brands')->insert([['id' => 3, 'name' => 'Zeta Books', 'website' => 'https://zeta.test'], ['id' => 1, 'name' => 'orbit', 'website' => null]]);

        $this->getJson('/api/v1/service/brands')->assertStatus(401);
        $this->getJson('/api/v1/service/brands', $this->auth())
            ->assertOk()
            ->assertJsonPath('data.0', ['id' => 1, 'name' => 'orbit', 'website' => null])
            ->assertJsonPath('data.1.website', 'https://zeta.test');
    }

    public function test_missing_outbox_table_does_not_break_saving(): void
    {
        Schema::drop('outbox_events');

        $lead = Lead::create(['name' => 'Still saved', 'status' => 'new_lead']);

        $this->assertNotNull($lead->id);
    }

    // ── lead stats (CompanyOS leads dashboard) ──────────────────────────────

    public function test_lead_stats_count_pakistan_days_brands_channels_and_campaigns(): void
    {
        DB::table('brands')->insert([['id' => 1, 'name' => 'orbit'], ['id' => 2, 'name' => 'other']]);
        $make = function (array $attrs, string $createdUtc) {
            $lead = Lead::create($attrs + ['status' => 'new_lead']);
            DB::table('leads')->where('id', $lead->id)->update(['created_at' => $createdUtc]);

            return $lead;
        };
        // 20:00 UTC on the 14th is 01:00 PKT on the 15th.
        $make(['name' => 'A', 'brand_id' => 1, 'channel' => 'ppc', 'campaign' => 'pub-us', 'tracking' => ['platform' => 'google']], '2026-11-14 20:00:00');
        $make(['name' => 'B', 'brand_id' => 1, 'channel' => 'seo'], '2026-11-14 18:00:00');
        $c = $make(['name' => 'C', 'brand_id' => 2, 'channel' => 'ppc', 'campaign' => 'pub-us'], '2026-11-15 09:00:00');
        LeadActivity::create(['lead_id' => $c->id, 'type' => 'contact', 'body' => 'Called']);
        $make(['name' => 'Outside', 'brand_id' => 1, 'channel' => 'ppc'], '2026-11-13 18:00:00');

        $res = $this->getJson('/api/v1/service/leads/stats?from=2026-11-14&to=2026-11-15', $this->auth())->assertOk();

        $res->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.period.timezone', 'Asia/Karachi')
            ->assertJsonPath('data.by_day.0', ['date' => '2026-11-14', 'count' => 1])
            ->assertJsonPath('data.by_day.1', ['date' => '2026-11-15', 'count' => 2])
            ->assertJsonPath('data.by_channel.ppc', 2)
            ->assertJsonPath('data.by_channel.seo', 1)
            ->assertJsonPath('data.by_brand.0.brand_name', 'orbit')
            ->assertJsonPath('data.by_brand.0.count', 2)
            ->assertJsonPath('data.by_brand.0.by_channel.seo', 1)
            ->assertJsonPath('data.top_campaigns.0', ['campaign' => 'pub-us', 'channel' => 'ppc', 'count' => 2])
            ->assertJsonPath('data.not_contacted', 2)
            ->assertJsonPath('data.recent.0.name', 'C')
            ->assertJsonPath('data.recent.1.platform', 'google');

        $this->getJson('/api/v1/service/leads/stats?from=2026-11-14&to=2026-11-15&brand_id=1&channel=ppc', $this->auth())
            ->assertOk()->assertJsonPath('data.total', 1);

        $this->getJson('/api/v1/service/leads?from=2026-11-14&to=2026-11-15', $this->auth())
            ->assertOk()->assertJsonPath('data.0.brand.name', 'other');
    }

    public function test_lead_stats_validates_and_needs_the_key(): void
    {
        $this->getJson('/api/v1/service/leads/stats?from=2026-11-01&to=2026-11-02')->assertStatus(401);
        $this->getJson('/api/v1/service/leads/stats', $this->auth())->assertStatus(422);
        $this->getJson('/api/v1/service/leads/stats?from=2026-01-01&to=2026-11-02', $this->auth())
            ->assertStatus(422)->assertJsonPath('error.code', 'RANGE_TOO_LONG');
        $this->getJson('/api/v1/service/leads/stats?from=2026-11-01&to=2026-11-02&tz=Mars/Base', $this->auth())->assertStatus(422);
    }

    // ── lead assignment (CompanyOS sales team) ──────────────────────────────

    public function test_sales_team_lists_agents_with_brands_load_and_results(): void
    {
        DB::table('roles')->insert([['id' => 1, 'name' => 'Agent'], ['id' => 2, 'name' => 'Finance']]);
        DB::table('teams')->insert([['id' => 12, 'name' => 'Team Ahmad', 'parent_team_id' => null], ['id' => 13, 'name' => 'Ahmad B', 'parent_team_id' => 12]]);
        DB::table('brands')->insert([['id' => 1, 'name' => 'orbit'], ['id' => 2, 'name' => 'zeta']]);
        DB::table('brand_team')->insert([['brand_id' => 1, 'team_id' => 12], ['brand_id' => 2, 'team_id' => 13]]);
        DB::table('users')->insert([
            ['id' => 5, 'name' => 'Ali', 'email' => 'ali@x.test', 'role_id' => 1, 'team_id' => 12, 'sub_team_id' => 13, 'account_status' => 'active'],
            ['id' => 6, 'name' => 'Banned', 'email' => 'b@x.test', 'role_id' => 1, 'team_id' => 12, 'sub_team_id' => null, 'account_status' => 'banned'],
            ['id' => 7, 'name' => 'Fin', 'email' => 'f@x.test', 'role_id' => 2, 'team_id' => 12, 'sub_team_id' => null, 'account_status' => 'active'],
        ]);
        // "Today" in Pakistan is 2026-11-15 (test clock 10:00 UTC = 15:00 PKT).
        Lead::create(['name' => 'Open hot', 'status' => 'contacted', 'assigned_to' => 5, 'ai_score' => 'hot', 'follow_up_at' => '2026-11-10']);
        Lead::create(['name' => 'Won', 'status' => 'customer', 'assigned_to' => 5]);
        $old = Lead::create(['name' => 'Old open', 'status' => 'follow_up', 'assigned_to' => 5]);
        DB::table('leads')->where('id', $old->id)->update(['created_at' => '2026-11-14 12:00:00']);
        $this->sale(['user_id' => 5, 'amount' => 900]);
        $this->sale(['user_id' => 5, 'amount' => 100, 'is_refunded' => true]);

        $this->getJson('/api/v1/service/sales-team')->assertStatus(401);
        $res = $this->getJson('/api/v1/service/sales-team', $this->auth())->assertOk();

        $res->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.today', '2026-11-15')
            ->assertJsonPath('data.0.name', 'Ali')
            ->assertJsonPath('data.0.role', 'Agent')
            ->assertJsonPath('data.0.brand_ids', [1, 2])
            ->assertJsonPath('data.0.load', ['open_leads' => 2, 'hot_open_leads' => 1, 'new_today' => 2, 'overdue_follow_ups' => 1])
            ->assertJsonPath('data.0.performance.leads_assigned', 3)
            ->assertJsonPath('data.0.performance.leads_won', 1)
            ->assertJsonPath('data.0.performance.sales_count', 1);
        $this->assertEquals(900, $res->json('data.0.performance.sales_amount'));
    }

    public function test_assign_gives_an_unassigned_lead_and_never_steals_one(): void
    {
        DB::table('users')->insert([
            ['id' => 5, 'name' => 'Ali', 'email' => 'ali@x.test', 'account_status' => 'active'],
            ['id' => 6, 'name' => 'Sara', 'email' => 'sara@x.test', 'account_status' => 'active'],
            ['id' => 7, 'name' => 'Gone', 'email' => 'gone@x.test', 'account_status' => 'banned'],
        ]);
        $lead = Lead::create(['name' => 'New one', 'status' => 'new_lead']);
        $action = ['X-Service-Key' => self::ACTION_KEY];
        $url = "/api/v1/service/actions/leads/{$lead->id}/assign";

        $this->postJson($url, ['user_id' => 5], $this->auth())->assertStatus(401);
        $this->postJson($url, ['user_id' => 7], $action)->assertStatus(422)->assertJsonPath('error.code', 'USER_NOT_AVAILABLE');

        $this->postJson($url, ['user_id' => 5, 'reason' => 'Strong PPC lead; Ali is senior, 12/40 open.'], $action)
            ->assertOk()->assertJsonPath('data.duplicate', false)->assertJsonPath('data.lead.assigned_to.name', 'Ali');
        $this->assertSame(5, (int) $lead->fresh()->assigned_to);
        $this->assertStringContainsString('Why: Strong PPC lead', LeadActivity::where('lead_id', $lead->id)->value('body'));

        $this->postJson($url, ['user_id' => 5], $action)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->postJson($url, ['user_id' => 6], $action)->assertStatus(409)
            ->assertJsonPath('error.code', 'ALREADY_ASSIGNED')->assertJsonPath('error.details.assigned_to.name', 'Ali');
        $this->assertSame(5, (int) $lead->fresh()->assigned_to);

        $this->postJson($url, ['user_id' => 6, 'only_if_unassigned' => false], $action)->assertOk();
        $this->assertSame(6, (int) $lead->fresh()->assigned_to);
        $this->assertSame(2, LeadActivity::where('lead_id', $lead->id)->count());
        $this->assertStringContainsString('Moved from Ali to Sara', LeadActivity::where('lead_id', $lead->id)->latest('id')->value('body'));
    }

    public function test_leads_filter_by_salesperson_and_open(): void
    {
        Lead::create(['name' => 'Mine open', 'status' => 'contacted', 'assigned_to' => 5]);
        Lead::create(['name' => 'Mine won', 'status' => 'customer', 'assigned_to' => 5]);
        Lead::create(['name' => 'Other', 'status' => 'contacted', 'assigned_to' => 6]);

        $this->getJson('/api/v1/service/leads?assigned_to=5', $this->auth())->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/service/leads?assigned_to=5&open=1', $this->auth())->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Mine open');
        $this->getJson('/api/v1/service/leads?open=1', $this->auth())->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/service/leads?assigned_to=abc', $this->auth())->assertStatus(422);
    }

    // ── after the call ───────────────────────────────────────────────────────

    public function test_after_call_feed_suggestion_apply_and_email(): void
    {
        DB::table('roles')->insert([['id' => 1, 'name' => 'Admin']]);
        DB::table('users')->insert([['id' => 5, 'name' => 'Ali', 'email' => 'ali@x.test', 'role_id' => 1, 'account_status' => 'active']]);
        $lead = Lead::create(['name' => 'Sara', 'email' => 'sara@reader.test', 'status' => 'contacted', 'assigned_to' => 5]);
        LeadActivity::create(['lead_id' => $lead->id, 'user_id' => null, 'type' => 'note', 'body' => 'System note']);
        $note = LeadActivity::create(['lead_id' => $lead->id, 'user_id' => 5, 'type' => 'note', 'body' => 'Call done. Wants editing + KDP, budget ~1500, send proposal Monday.']);
        $action = ['X-Service-Key' => self::ACTION_KEY];

        // 1. CompanyOS reads people's notes only.
        $feed = $this->getJson('/api/v1/service/lead-activities?after=0', $this->auth())->assertOk();
        $feed->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $note->id)->assertJsonPath('data.0.user.name', 'Ali')
            ->assertJsonPath('meta.next_after', $note->id)->assertJsonPath('meta.has_more', false);
        $this->getJson('/api/v1/service/lead-activities?after=latest', $this->auth())->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('meta.next_after', $note->id);

        // 2. It stores a suggestion (once per note); the read key cannot.
        $body = [
            'source_activity_id' => $note->id, 'for_user_id' => 5, 'note' => 'Call: wants editing and KDP publishing, budget about $1,500. Proposal due Monday.',
            'follow_up_at' => '2026-11-17', 'status' => 'proposal', 'email_subject' => 'Your memoir: next steps', 'email_body' => "Hi Sara,\n\nThanks for the call…", 'can_email' => true, 'why' => 'Proposal promised for Monday.',
        ];
        $url = "/api/v1/service/actions/leads/{$lead->id}/suggestions";
        $this->postJson($url, $body, $this->auth())->assertStatus(401);
        $this->postJson($url, array_merge($body, ['status' => 'customer']), $action)->assertStatus(422);
        $id = $this->postJson($url, $body, $action)->assertStatus(201)->json('data.suggestion_id');
        $this->postJson($url, $body, $action)->assertOk()->assertJsonPath('data.duplicate', true);

        // 3. The salesperson presses "Apply & send email" on the lead page (edited email).
        $this->actingAs(\App\Models\User::find(5));
        $this->post("/admin/leads/{$lead->id}/ai-suggestions/{$id}", [
            'action' => 'apply_send', 'note' => $body['note'], 'follow_up_at' => '2026-11-17', 'status' => 'proposal',
            'email_subject' => 'Your memoir: next steps', 'email_body' => "Hi Sara,\n\nGreat speaking today.",
        ])->assertRedirect();
        $lead->refresh();
        $this->assertSame('proposal', $lead->status);
        $this->assertSame('2026-11-17', $lead->follow_up_at->toDateString());
        $this->assertSame('2026-11-15', $lead->last_contact_at->toDateString());
        $this->assertDatabaseHas('lead_ai_suggestions', ['id' => $id, 'state' => 'applied', 'email_state' => 'requested', 'decided_by' => 5]);

        // The note Apply added is not fed back to CompanyOS.
        $this->getJson("/api/v1/service/lead-activities?after={$note->id}", $this->auth())->assertOk()->assertJsonCount(0, 'data');

        // 4. CompanyOS picks up the email, sends it and reports back (once).
        $this->getJson('/api/v1/service/suggestions/outbox', $this->auth())->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.lead.email', 'sara@reader.test')
            ->assertJsonPath('data.0.body', "Hi Sara,\n\nGreat speaking today.")->assertJsonPath('data.0.sender.name', 'Ali');
        $result = "/api/v1/service/actions/suggestions/{$id}/email-result";
        $this->postJson($result, ['sent' => true], $action)->assertOk()->assertJsonPath('data.email_state', 'sent');
        $this->postJson($result, ['sent' => true], $action)->assertOk()->assertJsonPath('data.duplicate', true);
        $this->getJson('/api/v1/service/suggestions/outbox', $this->auth())->assertOk()->assertJsonCount(0, 'data');
        $this->assertStringContainsString('Follow-up email sent', LeadActivity::where('lead_id', $lead->id)->latest('id')->value('body'));
        $this->getJson("/api/v1/service/lead-activities?after={$note->id}", $this->auth())->assertOk()->assertJsonCount(0, 'data');

        // 5. Already handled: a second Apply is refused.
        $this->post("/admin/leads/{$lead->id}/ai-suggestions/{$id}", ['action' => 'apply', 'note' => 'again'])->assertSessionHas('error');
    }

    public function test_newer_suggestion_replaces_a_pending_one_and_email_needs_an_address(): void
    {
        DB::table('roles')->insert([['id' => 1, 'name' => 'Admin']]);
        DB::table('users')->insert([['id' => 5, 'name' => 'Ali', 'email' => 'ali@x.test', 'role_id' => 1, 'account_status' => 'active']]);
        $lead = Lead::create(['name' => 'No email', 'status' => 'contacted']);
        $action = ['X-Service-Key' => self::ACTION_KEY];
        $url = "/api/v1/service/actions/leads/{$lead->id}/suggestions";

        $first = $this->postJson($url, ['source_activity_id' => 1, 'note' => 'first', 'email_subject' => 'S', 'email_body' => 'B', 'can_email' => true], $action)->json('data.suggestion_id');
        $second = $this->postJson($url, ['source_activity_id' => 2, 'note' => 'second', 'email_subject' => 'S', 'email_body' => 'B', 'can_email' => true], $action)->json('data.suggestion_id');
        $this->assertDatabaseHas('lead_ai_suggestions', ['id' => $first, 'state' => 'dismissed']);
        $this->assertDatabaseHas('lead_ai_suggestions', ['id' => $second, 'state' => 'pending', 'can_email' => false]);

        $this->actingAs(\App\Models\User::find(5));
        $this->post("/admin/leads/{$lead->id}/ai-suggestions/{$second}", ['action' => 'send', 'email_subject' => 'S', 'email_body' => 'B'])->assertSessionHas('error');
        $this->post("/admin/leads/{$lead->id}/ai-suggestions/{$second}", ['action' => 'dismiss'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('lead_ai_suggestions', ['id' => $second, 'state' => 'dismissed', 'email_state' => 'none']);
        $this->postJson("/api/v1/service/actions/suggestions/{$second}/email-result", ['sent' => true], $action)->assertStatus(409);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function auth(): array
    {
        return ['X-Service-Key' => self::KEY];
    }

    private function sale(array $overrides = []): Sale
    {
        return Sale::create(array_merge([
            'title' => 'Website',
            'client_name' => 'Acme',
            'amount' => 1000,
            'received_amount' => 0,
            'sale_date' => '2026-11-05',
            'status' => 'completed',
            'sale_type' => 'front',
            'approval_status' => Sale::APPROVAL_APPROVED,
            'is_refunded' => false,
            'is_draft' => false,
        ], $overrides));
    }

    public function test_my_day_sorts_a_salespersons_open_leads_into_sections(): void
    {
        DB::table('roles')->insert([['id' => 1, 'name' => 'Admin'], ['id' => 2, 'name' => 'Agent']]);
        DB::table('users')->insert([
            ['id' => 5, 'name' => 'Ali Khan', 'email' => 'ali@x.test', 'role_id' => 2, 'account_status' => 'active'],
            ['id' => 6, 'name' => 'Bilal', 'email' => 'bilal@x.test', 'role_id' => 2, 'account_status' => 'active'],
        ]);
        $mk = fn (string $name, array $attrs = []) => Lead::forceCreate(array_merge(['name' => $name, 'status' => 'contacted', 'assigned_to' => 5, 'last_contact_at' => '2026-11-14'], $attrs));
        $mk('Meeting Mo', ['ai_meeting_at' => '2026-11-15 14:00:00', 'ai_meeting_note' => 'KDP questions']);
        $mk('Handoff Hal', ['ai_stage' => 'handoff', 'ai_next_step' => 'Asked for a price']);
        $mk('Late Fiona', ['follow_up_at' => '2026-11-12']);
        $mk('Hot Hana', ['ai_score' => 'hot', 'ai_interest' => 85]);
        $mk('New Ned', ['status' => 'new_lead', 'last_contact_at' => null]);
        $mk('Quiet Quinn', ['last_contact_at' => '2026-11-05']);
        $mk('Fine Fred');
        $mk('Client Cara', ['status' => 'customer', 'follow_up_at' => '2026-11-10']);
        $mk('Other Olga', ['assigned_to' => 6, 'follow_up_at' => '2026-11-10']);
        $noted = $mk('Noted Nora', ['follow_up_at' => '2026-11-10']);
        DB::table('lead_ai_suggestions')->insert(['lead_id' => $noted->id, 'source_activity_id' => 1, 'for_user_id' => 5, 'note' => 'x', 'state' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        $day = app(\App\Services\MyDay::class)->build(5);
        $names = fn (string $key) => $day['sections'][$key]['items']->map(fn ($r) => $r['lead']->name)->all();

        $this->assertSame('2026-11-15', $day['date']);
        $this->assertSame(8, $day['open']);
        $this->assertSame(['Meeting Mo'], $names('calls'));
        $this->assertStringStartsWith('07:00 PM PKT (09:00 AM New York) — KDP questions', $day['sections']['calls']['items'][0]['why']);
        $this->assertSame(['Noted Nora'], $names('confirm'));
        $this->assertSame(['Handoff Hal'], $names('waiting'));
        $this->assertSame('Asked for a price', $day['sections']['waiting']['items'][0]['why']);
        $this->assertSame(['Late Fiona'], $names('follow_ups'));
        $this->assertSame('3 days overdue', $day['sections']['follow_ups']['items'][0]['why']);
        $this->assertSame(['Hot Hana', 'New Ned'], $names('call_first'));
        $this->assertSame(['Quiet Quinn'], $names('quiet'));
        $this->assertSame('Last contact 10 days ago', $day['sections']['quiet']['items'][0]['why']);
        $this->assertSame(7, $day['total']);

        // The page (inside a bare layout: the real sidebar needs tables this test schema does not have).
        // A salesperson sees their own day only, even if they ask for someone else's.
        $layoutDir = sys_get_temp_dir().'/myday-test-views';
        @mkdir($layoutDir.'/admin', 0777, true);
        file_put_contents($layoutDir.'/admin/layout.blade.php', "@yield('content')");
        app('view')->getFinder()->prependLocation($layoutDir);
        $this->actingAs(\App\Models\User::find(6));
        $this->get('/admin/my-day?user=5')->assertOk()->assertSee('Other Olga')->assertDontSee('Late Fiona');
        $this->actingAs(\App\Models\User::find(5));
        $this->get('/admin/my-day')->assertOk()->assertSee('Good day, Ali')->assertSee('Late Fiona')->assertSee('Gone quiet')->assertDontSee('Client Cara');
    }

    public function test_an_agent_sees_only_their_own_sales_not_the_teams_unassigned_imports(): void
    {
        DB::table('roles')->insert([['id' => 1, 'name' => 'Admin'], ['id' => 2, 'name' => 'Agent']]);
        DB::table('teams')->insert(['id' => 13, 'name' => 'Team SS', 'team_head_id' => 9]);
        DB::table('users')->insert([
            ['id' => 9, 'name' => 'Head', 'email' => 'head@x.test', 'role_id' => 2, 'team_id' => 13, 'sub_team_head_id' => null],
            ['id' => 21, 'name' => 'Emmanuel', 'email' => 'em@x.test', 'role_id' => 2, 'team_id' => 13, 'sub_team_head_id' => null],
            ['id' => 22, 'name' => 'Sub Head', 'email' => 'sub@x.test', 'role_id' => 2, 'team_id' => 13, 'sub_team_head_id' => null],
            ['id' => 23, 'name' => 'Member', 'email' => 'mem@x.test', 'role_id' => 2, 'team_id' => 13, 'sub_team_head_id' => 1],
        ]);
        DB::table('sub_team_heads')->insert(['id' => 1, 'team_id' => 13, 'user_id' => 22]);
        $sale = fn (?int $userId, string $client) => Sale::forceCreate(['title' => 'Book', 'client_name' => $client, 'amount' => 500, 'user_id' => $userId, 'team_id' => 13, 'sales_agent_name' => $userId ? null : 'Manu']);
        $own = $sale(21, 'Own client');
        $unassigned = $sale(null, 'Imported client');
        $sale(23, 'Member client');
        $sale(9, 'Head client');

        $call = function (string $class, string $method, int $userId, ...$args) {
            \Illuminate\Support\Facades\Auth::setUser(\App\Models\User::find($userId));
            $m = new \ReflectionMethod($class, $method);
            $m->setAccessible(true);

            return $m->invoke(app($class), ...$args);
        };
        $clients = fn (string $class, string $method, int $userId) => $call($class, $method, $userId)->orderBy('sales.id')->pluck('client_name')->all();
        $sales = \App\Http\Controllers\Admin\SaleController::class;
        $disputes = \App\Http\Controllers\Admin\SaleDisputeController::class;

        // Agent: own sale only, on the Sales list and on Disputes.
        $this->assertSame(['Own client'], $clients($sales, 'baseQuery', 21));
        $this->assertSame(['Own client'], $clients($disputes, 'scopedSales', 21));
        // Sub-team head: own + members, not the unassigned import.
        $this->assertSame(['Member client'], $clients($sales, 'baseQuery', 22));
        $this->assertSame(['Member client'], $clients($disputes, 'scopedSales', 22));
        // Team head: the whole team, unassigned imports included.
        $this->assertCount(4, $clients($sales, 'baseQuery', 9));

        // The agent cannot open or claim the unassigned import by URL; the team head can.
        $call($sales, 'authorizeView', 21, $own);
        try {
            $call($sales, 'authorizeView', 21, $unassigned);
            $this->fail('Agent opened an unassigned import');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertFalse($call($sales, 'userCanEditSale', 21, $unassigned));
        $this->assertTrue($call($sales, 'userCanEditSale', 9, $unassigned));
    }

    private function createSchema(): void
    {
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('parent_team_id')->nullable();
            $table->unsignedBigInteger('team_head_id')->nullable();
            $table->timestamps();
        });
        Schema::create('team_heads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        Schema::create('brand_team', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('brand_id');
            $table->unsignedBigInteger('team_id');
            $table->timestamps();
        });
        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('website')->nullable();
            $table->timestamps();
        });
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('client_name');
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('received_amount', 15, 2)->default(0);
            $table->date('sale_date')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('sales_agent_name')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->string('status')->default('completed');
            $table->string('sale_type')->default('front');
            $table->string('approval_status')->default('pending_approval');
            $table->boolean('is_refunded')->default(false);
            $table->timestamp('refunded_at')->nullable();
            $table->decimal('refunded_amount', 12, 2)->nullable();
            $table->boolean('is_chargeback')->default(false);
            $table->timestamp('chargeback_at')->nullable();
            $table->decimal('chargeback_amount', 12, 2)->nullable();
            $table->boolean('is_ppc')->default(false);
            $table->boolean('is_draft')->default(false);
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('sub_team_id')->nullable();
            $table->unsignedBigInteger('sub_team_head_id')->nullable();
            $table->string('account_status')->default('active');
            $table->timestamps();
        });
        Schema::create('sub_team_heads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('lead_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('type', 40)->default('note');
            $table->text('body');
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_12_08_100000_create_lead_ai_suggestions_table.php'))->up();
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('company')->nullable();
            $table->string('position')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('website')->nullable();
            $table->string('city')->nullable();
            $table->string('country')->nullable();
            $table->string('tags')->nullable();
            $table->text('notes')->nullable();
            $table->string('channel', 20)->nullable();
            $table->string('campaign', 191)->nullable();
            $table->json('tracking')->nullable();
            $table->string('ai_score', 10)->nullable();
            $table->unsignedTinyInteger('ai_interest')->nullable();
            $table->string('ai_stage', 20)->nullable();
            $table->text('ai_summary')->nullable();
            $table->string('ai_next_step')->nullable();
            $table->dateTime('ai_meeting_at')->nullable();
            $table->string('ai_meeting_note')->nullable();
            $table->timestamp('ai_updated_at')->nullable();
            $table->string('source')->nullable();
            $table->string('status')->default('new_lead');
            $table->decimal('lead_value', 15, 2)->nullable();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->date('follow_up_at')->nullable();
            $table->date('last_contact_at')->nullable();
            $table->timestamps();
        });
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sale_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('invoice_number');
            $table->date('issued_at')->nullable();
            $table->date('due_date')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('currency')->nullable();
            $table->string('client_name')->nullable();
            $table->string('brand_name')->nullable();
            $table->string('team_name')->nullable();
            $table->string('status')->default('issued');
            $table->timestamps();
        });
        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->decimal('amount', 15, 2);
            $table->date('paid_at')->nullable();
            $table->string('payment_mode')->nullable();
            $table->timestamps();
        });
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->string('category');
            $table->decimal('amount', 15, 2);
            $table->decimal('tax_amount', 15, 2)->nullable();
            $table->date('expense_date');
            $table->text('note')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->boolean('is_billable')->default(false);
            $table->timestamps();
        });
        Schema::create('team_ppc_spendings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedTinyInteger('month');
            $table->unsignedSmallInteger('year');
            $table->decimal('amount', 15, 2);
            $table->timestamps();
        });

        (require database_path('migrations/2026_11_27_100000_create_outbox_events_table.php'))->up();
    }
}
