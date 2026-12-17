<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The ChatGPT-Enterprise-SMB section: the small businesses we demo ChatGPT Business to.
 *
 * Seeds its lead source, its pipeline and six stages, three lead fields and the client
 * handouts as Collateral. Every insert checks for the row first, so a boot-time
 * `migrate --force` that re-runs this after a partial failure never duplicates anything.
 * Routing (App\Support\PipelineResolver) sends leads with this source to the pipeline.
 *
 * The signup links themselves are rows in chatgpt_signup_links, imported at runtime
 * through the outreach API. This repository is public: no link goes in a migration.
 */
return new class extends Migration
{
    private string $section = 'ChatGPT-Enterprise-SMB';

    /** Ordered [code, name, probability]. */
    private array $stages = [
        ['identified', 'Identified', 15],
        ['invited', 'Demo invited', 30],
        ['demo_held', 'Demo held', 45],
        ['link_sent', 'Signup link sent', 60],
        ['subscribed', 'Subscribed', 100],
        ['lost', 'Lost', 0],
    ];

    /** code => [name, type, validation]. */
    private array $attributes = [
        'expected_seats' => ['Expected Seats', 'text', 'numeric'],
        'seats_bought' => ['Seats Bought', 'text', 'numeric'],
        'outreach_date' => ['Outreach Date', 'date', null],
    ];

    /** sku => [name, description]. The files stay in the sales kit's Client handouts folder. */
    private array $collateral = [
        'COLL-SMB-01-TAX' => ['SMB 01: Tax preparation (EN-ES)', 'Client handout, 01 - Tax preparation EN-ES.pdf'],
        'COLL-SMB-02-ACCOUNTING' => ['SMB 02: Accounting and bookkeeping (EN-ES)', 'Client handout, 02 - Accounting and bookkeeping EN-ES.pdf'],
        'COLL-SMB-03-ELECTRICAL' => ['SMB 03: Electrical services (EN-ES)', 'Client handout, 03 - Electrical services EN-ES.pdf'],
        'COLL-SMB-04-PLUMBING' => ['SMB 04: Plumbing (EN-ES)', 'Client handout, 04 - Plumbing EN-ES.pdf'],
        'COLL-SMB-05-CONTRACTORS' => ['SMB 05: General contractors (EN-ES)', 'Client handout, 05 - General contractors EN-ES.pdf'],
        'COLL-SMB-06-RESTAURANTS' => ['SMB 06: Restaurants (EN-ES)', 'Client handout, 06 - Restaurants EN-ES.pdf'],
        'COLL-SMB-07-CLEANING' => ['SMB 07: Cleaning services (EN-ES)', 'Client handout, 07 - Cleaning services EN-ES.pdf'],
        'COLL-SMB-08-AUTO' => ['SMB 08: Auto repair (EN-ES)', 'Client handout, 08 - Auto repair EN-ES.pdf'],
        'COLL-SMB-09-BANKS' => ['SMB 09: Banks and institutions (EN-ES)', 'Client handout, 09 - Banks and institutions EN-ES.pdf'],
        'COLL-SMB-EXAMPLES' => ['SMB: ChatGPT Business examples (EN-ES)', 'Client handout, ChatGPT-Business-Examples-EN-ES.pdf'],
        'COLL-SMB-CLIENT-DECK' => ['SMB: ChatGPT Business client presentation', 'Client deck, ChatGPT-Business-Part-2-Client-Presentation.pptx'],
        'COLL-SMB-ELECTRICIANS-QUICK' => ['SMB: Electricians quick examples (ES-EN)', 'Client handout, Electricians - Quick examples ES-EN.pdf'],
        'COLL-SMB-ELECTRICIANS-WHATSAPP' => ['SMB: Electricians WhatsApp card (EN, ES)', 'Client handout, Electricians - WhatsApp EN.png and Electricistas - WhatsApp ES.png'],
    ];

    public function up(): void
    {
        $now = Carbon::now();

        if (! DB::table('lead_sources')->where('name', $this->section)->exists()) {
            DB::table('lead_sources')->insert([
                'name' => $this->section,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (! DB::table('lead_pipelines')->where('name', $this->section)->exists()) {
            DB::table('lead_pipelines')->insert([
                'name' => $this->section,
                'is_default' => 0,
                'rotten_days' => 30,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $pipelineId = DB::table('lead_pipelines')->where('name', $this->section)->value('id');

        foreach ($this->stages as $i => [$code, $name, $probability]) {
            $exists = DB::table('lead_pipeline_stages')
                ->where('lead_pipeline_id', $pipelineId)
                ->where('code', $code)
                ->exists();

            if (! $exists) {
                DB::table('lead_pipeline_stages')->insert([
                    'code' => $code,
                    'name' => $name,
                    'probability' => $probability,
                    'sort_order' => $i + 1,
                    'lead_pipeline_id' => $pipelineId,
                ]);
            }
        }

        $sort = 70;

        foreach ($this->attributes as $code => [$name, $type, $validation]) {
            $exists = DB::table('attributes')
                ->where('entity_type', 'leads')
                ->where('code', $code)
                ->exists();

            if (! $exists) {
                DB::table('attributes')->insert([
                    'code' => $code,
                    'name' => $name,
                    'type' => $type,
                    'entity_type' => 'leads',
                    'lookup_type' => null,
                    'validation' => $validation,
                    'sort_order' => $sort,
                    'is_required' => 0,
                    'is_unique' => 0,
                    'quick_add' => 0,
                    'is_user_defined' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $sort++;
        }

        foreach ($this->collateral as $sku => [$name, $description]) {
            if (! DB::table('products')->where('sku', $sku)->exists()) {
                DB::table('products')->insert([
                    'sku' => $sku,
                    'name' => $name,
                    'description' => $description,
                    'quantity' => 1,
                    'price' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Leads are deleted with their pipeline and with their source (cascading foreign
        // keys), so this only removes the section while no lead uses it. Never run in
        // production.
        $pipelineId = DB::table('lead_pipelines')->where('name', $this->section)->value('id');
        $sourceId = DB::table('lead_sources')->where('name', $this->section)->value('id');

        if ($pipelineId && DB::table('leads')->where('lead_pipeline_id', $pipelineId)->exists()) {
            return;
        }

        if ($sourceId && DB::table('leads')->where('lead_source_id', $sourceId)->exists()) {
            return;
        }

        DB::table('lead_pipelines')->where('name', $this->section)->delete();
        DB::table('lead_sources')->where('name', $this->section)->delete();
        DB::table('attributes')->where('entity_type', 'leads')
            ->whereIn('code', array_keys($this->attributes))->delete();
        DB::table('products')->whereIn('sku', array_keys($this->collateral))->delete();
    }
};
