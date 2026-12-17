<?php

use App\Support\ChatgptLinks;
use App\Support\LeadSegment;
use App\Support\PipelineResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Contact\Models\Person;
use Webkul\Lead\Models\Lead;

/*
 * The ChatGPT-Enterprise-SMB section: routing, field scoping, the signup-link API, the
 * link actions on a lead, the links page and its CSV. The tests share the installed
 * database, so each one makes its own links and leads and deletes them afterwards.
 */

function chatgptSmbHeaders(): array
{
    return ['Authorization' => 'Bearer test-crm-api-token', 'Accept' => 'application/json'];
}

function chatgptSmbCode(): string
{
    return 'chatgpt.com/p/T'.strtoupper(Str::random(15));
}

function chatgptSmbImport(array $links): void
{
    test()->withHeaders(chatgptSmbHeaders())
        ->postJson('/api/outreach/chatgpt-links/import', ['batch' => 'TestBatch', 'links' => $links])
        ->assertOk();
}

/**
 * Krayin's installer runs the migrations, then seeds its own pipelines, sources and
 * attributes over what the migrations seeded. Production never re-seeds; the test
 * database does. So put the section back the way its migration does: it is idempotent.
 */
function chatgptSmbSeedSection(): void
{
    static $migration = null;

    $migration ??= require base_path('database/migrations/2026_12_17_120000_add_chatgpt_smb_section.php');

    $migration->up();
}

function chatgptSmbLead(): int
{
    return test()->withHeaders(chatgptSmbHeaders())
        ->postJson('/api/outreach/leads/upsert', [
            'name' => 'Test Preparer',
            'company' => 'Test Tax Office '.Str::random(8),
            'source' => 'ChatGPT-Enterprise-SMB',
        ])
        ->assertOk()
        ->assertJson(['action' => 'created', 'stage' => 'identified'])
        ->json('lead_id');
}

beforeEach(function () {
    chatgptSmbSeedSection();

    putenv('CRM_API_TOKEN=test-crm-api-token');
    $_ENV['CRM_API_TOKEN'] = 'test-crm-api-token';
    $_SERVER['CRM_API_TOKEN'] = 'test-crm-api-token';

    $this->madeUrls = [];
    $this->madeLeads = [];
});

afterEach(function () {
    DB::table(ChatgptLinks::TABLE)->whereIn('url', $this->madeUrls)->delete();

    foreach ($this->madeLeads as $leadId) {
        $lead = Lead::find($leadId);

        if (! $lead) {
            continue;
        }

        $activityIds = DB::table('lead_activities')->where('lead_id', $leadId)->pluck('activity_id');
        $person = Person::find($lead->person_id);

        $lead->delete();
        DB::table('activities')->whereIn('id', $activityIds)->delete();

        if ($person) {
            $organizationId = $person->organization_id;
            $person->delete();
            DB::table('organizations')->where('id', $organizationId)->delete();
        }
    }

    putenv('CRM_API_TOKEN');
    unset($_ENV['CRM_API_TOKEN'], $_SERVER['CRM_API_TOKEN']);
});

it('routes the section to its own pipeline and first stage', function () {
    $route = PipelineResolver::forSource('ChatGPT-Enterprise-SMB');

    expect($route['pipeline_id'])->toBe(ChatgptLinks::pipelineId())
        ->and($route['stage_code'])->toBe('identified')
        ->and(PipelineResolver::stageId($route['pipeline_id'], 'warm_intro'))->toBeNull();

    $stages = DB::table('lead_pipeline_stages')
        ->where('lead_pipeline_id', $route['pipeline_id'])
        ->orderBy('sort_order')
        ->pluck('code')
        ->all();

    expect($stages)->toBe(['identified', 'invited', 'demo_held', 'link_sent', 'subscribed', 'lost']);
});

it('shows each section its own fields, shared ones included', function () {
    expect(LeadSegment::forSource('ChatGPT-Enterprise-SMB'))->toBe('chatgpt')
        ->and(LeadSegment::forSource('HR / Work-Edu'))->toBe('hr')
        ->and(LeadSegment::forSource('Reward Partner'))->toBe('partner')
        ->and(LeadSegment::forSource('Publisher'))->toBe('publisher')
        ->and(LeadSegment::forSource('VC'))->toBe('vc')
        ->and(LeadSegment::forSource('Direct'))->toBeNull();

    $hidden = [
        'ChatGPT-Enterprise-SMB' => [
            'shown' => ['industry', 'company_size', 'region', 'expected_seats', 'seats_bought', 'outreach_date'],
            'hidden' => ['fund_stage', 'affiliate_network', 'domain', 'seats_or_students'],
        ],
        'HR / Work-Edu' => [
            'shown' => ['industry', 'company_size', 'region', 'seats_or_students'],
            'hidden' => ['expected_seats', 'seats_bought', 'outreach_date', 'fund_stage'],
        ],
        'VC' => [
            'shown' => ['fund_stage', 'check_size', 'warm_intro_path'],
            'hidden' => ['industry', 'expected_seats', 'domain'],
        ],
        'Direct' => [
            'shown' => [],
            'hidden' => ['industry', 'fund_stage', 'expected_seats'],
        ],
    ];

    foreach ($hidden as $source => $fields) {
        $codes = LeadSegment::hiddenCodes($source);

        foreach ($fields['shown'] as $code) {
            expect($codes)->not->toContain($code);
        }

        foreach ($fields['hidden'] as $code) {
            expect($codes)->toContain($code);
        }
    }
});

it('refuses the signup-link API without the token', function () {
    test()->postJson('/api/outreach/chatgpt-links/import', ['links' => []])->assertStatus(401);

    test()->getJson('/api/outreach/chatgpt-links/summary')->assertStatus(401);
});

it('imports links, reruns without changes, and never moves a link backwards', function () {
    $unused = chatgptSmbCode();
    $shared = chatgptSmbCode();
    $this->madeUrls = [$unused, $shared];

    test()->withHeaders(chatgptSmbHeaders())
        ->postJson('/api/outreach/chatgpt-links/import', [
            'batch' => 'TestBatch',
            'links' => [
                ['url' => 'https://'.$unused],
                ['url' => strtolower($shared), 'shared_with' => 'Yes, via a test'],
                ['url' => 'https://example.com/not-a-link'],
            ],
        ])
        ->assertOk()
        ->assertJson(['created' => 2, 'updated' => 0, 'unchanged' => 0, 'skipped' => 1]);

    expect(DB::table(ChatgptLinks::TABLE)->where('url', $unused)->value('status'))->toBe('unused')
        ->and(DB::table(ChatgptLinks::TABLE)->where('url', $shared)->value('status'))->toBe('shared');

    test()->withHeaders(chatgptSmbHeaders())
        ->postJson('/api/outreach/chatgpt-links/import', [
            'batch' => 'TestBatch',
            'links' => [['url' => $unused], ['url' => $shared, 'shared_with' => 'Yes, via a test']],
        ])
        ->assertOk()
        ->assertJson(['created' => 0, 'updated' => 0, 'unchanged' => 2]);

    test()->withHeaders(chatgptSmbHeaders())
        ->postJson('/api/outreach/chatgpt-links/import', ['links' => [['url' => $shared, 'redeemed_at' => '2026-12-01']]])
        ->assertOk()
        ->assertJson(['updated' => 1]);

    test()->withHeaders(chatgptSmbHeaders())
        ->postJson('/api/outreach/chatgpt-links/import', ['links' => [['url' => $shared]]])
        ->assertOk()
        ->assertJson(['unchanged' => 1]);

    $row = DB::table(ChatgptLinks::TABLE)->where('url', $shared)->first();

    expect($row->status)->toBe('redeemed')
        ->and($row->redeemed_at)->toBe('2026-12-01')
        ->and($row->shared_with)->toBe('Yes, via a test')
        ->and($row->batch)->toBe('TestBatch');
});

it('summarizes the links and the section for the outreach agent', function () {
    test()->withHeaders(chatgptSmbHeaders())
        ->getJson('/api/outreach/chatgpt-links/summary')
        ->assertOk()
        ->assertJsonPath('section', 'ChatGPT-Enterprise-SMB')
        ->assertJsonPath('first_stage', 'identified')
        ->assertJsonPath('stages', ['identified', 'invited', 'demo_held', 'link_sent', 'subscribed', 'lost'])
        ->assertJsonStructure([
            'links' => ['total', 'unused', 'shared', 'redeemed'],
            'leads' => ['leads', 'subscribed_accounts', 'seats_bought'],
        ]);
});

it('gives a section lead the next unused link, then marks it redeemed', function () {
    $code = chatgptSmbCode();
    $this->madeUrls = [$code];

    chatgptSmbImport([['url' => $code]]);

    $leadId = chatgptSmbLead();
    $this->madeLeads = [$leadId];
    $admin = getDefaultAdmin();

    test()->actingAs($admin, 'user')
        ->get(route('admin.leads.view', $leadId))
        ->assertOk()
        ->assertSee('Give the next unused link');

    test()->actingAs($admin, 'user')
        ->post(route('admin.chatgpt_smb.links.give', $leadId))
        ->assertRedirect(route('admin.leads.view', $leadId));

    $link = ChatgptLinks::forLead($leadId);

    expect($link->url)->toBe($code)
        ->and($link->status)->toBe('shared')
        ->and($link->shared_at)->toBe(now()->toDateString())
        ->and(Lead::find($leadId)->stage->code)->toBe('link_sent');

    // One link per lead.
    test()->actingAs($admin, 'user')->post(route('admin.chatgpt_smb.links.give', $leadId));

    expect(DB::table(ChatgptLinks::TABLE)->where('lead_id', $leadId)->count())->toBe(1);

    test()->actingAs($admin, 'user')
        ->post(route('admin.chatgpt_smb.links.redeem', $link->id), ['redeemed_at' => '2026-12-17', 'seats' => 3])
        ->assertRedirect();

    $link = ChatgptLinks::forLead($leadId);

    expect($link->status)->toBe('redeemed')
        ->and($link->redeemed_at)->toBe('2026-12-17')
        ->and(Lead::find($leadId)->stage->code)->toBe('subscribed');

    $seatsAttributeId = DB::table('attributes')
        ->where('entity_type', 'leads')
        ->where('code', 'seats_bought')
        ->value('id');

    $seats = DB::table('attribute_values')
        ->where('entity_type', 'leads')
        ->where('entity_id', $leadId)
        ->where('attribute_id', $seatsAttributeId)
        ->value('text_value');

    expect($seats)->toBe('3');

    // A redeemed link can't be released.
    test()->actingAs($admin, 'user')->post(route('admin.chatgpt_smb.links.release', $link->id));

    expect(ChatgptLinks::forLead($leadId)->status)->toBe('redeemed');
});

it('releases a link given by mistake, but not one shared outside the CRM', function () {
    $given = chatgptSmbCode();
    $elsewhere = chatgptSmbCode();
    $this->madeUrls = [$given, $elsewhere];

    chatgptSmbImport([['url' => $given], ['url' => $elsewhere, 'shared_with' => 'Yes, via skimify-news']]);

    $leadId = chatgptSmbLead();
    $this->madeLeads = [$leadId];
    $admin = getDefaultAdmin();

    test()->actingAs($admin, 'user')->post(route('admin.chatgpt_smb.links.give', $leadId));

    $link = ChatgptLinks::forLead($leadId);

    expect($link->url)->toBe($given);

    test()->actingAs($admin, 'user')->post(route('admin.chatgpt_smb.links.release', $link->id));

    $row = DB::table(ChatgptLinks::TABLE)->where('url', $given)->first();

    expect($row->status)->toBe('unused')
        ->and($row->lead_id)->toBeNull()
        ->and($row->shared_at)->toBeNull();

    $elsewhereId = DB::table(ChatgptLinks::TABLE)->where('url', $elsewhere)->value('id');

    test()->actingAs($admin, 'user')->post(route('admin.chatgpt_smb.links.release', $elsewhereId));

    expect(DB::table(ChatgptLinks::TABLE)->where('id', $elsewhereId)->value('status'))->toBe('shared');
});

it('keeps a lead\'s collateral when the API moves its stage', function () {
    $leadId = chatgptSmbLead();
    $this->madeLeads = [$leadId];

    DB::table('lead_products')->insert([
        'lead_id' => $leadId,
        'product_id' => DB::table('products')->where('sku', 'COLL-SMB-01-TAX')->value('id'),
        'quantity' => 1,
        'price' => 0,
        'amount' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    test()->withHeaders(chatgptSmbHeaders())
        ->postJson('/api/outreach/touches', [
            'lead_id' => $leadId,
            'channel' => 'note',
            'direction' => 'outbound',
            'subject' => 'Demo invite',
            'occurred_at' => now()->toIso8601String(),
            'set_stage' => 'invited',
        ])
        ->assertOk()
        ->assertJson(['stage' => 'invited']);

    expect(DB::table('lead_products')->where('lead_id', $leadId)->count())->toBe(1)
        ->and(Lead::find($leadId)->stage->code)->toBe('invited');
});

it('lists the links, opens the section board and downloads the CSV', function () {
    $code = chatgptSmbCode();
    $this->madeUrls = [$code];

    chatgptSmbImport([['url' => $code, 'shared_with' => '=HYPERLINK("x")']]);

    $admin = getDefaultAdmin();

    test()->actingAs($admin, 'user')
        ->get(route('admin.chatgpt_smb.links.index', ['status' => 'shared', 'q' => substr($code, -8)]))
        ->assertOk()
        ->assertSee($code);

    test()->actingAs($admin, 'user')
        ->get(route('admin.chatgpt_smb.leads'))
        ->assertRedirect(route('admin.leads.index', ['pipeline_id' => ChatgptLinks::pipelineId()]));

    $csv = test()->actingAs($admin, 'user')
        ->get(route('admin.chatgpt_smb.links.export'))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain('"Code URL","Date of Code Shared","Date of Code Redeemed","Customer Name",Status,"Shared with"')
        ->and($csv)->toContain($code)
        ->and($csv)->toContain("'=HYPERLINK");
});
