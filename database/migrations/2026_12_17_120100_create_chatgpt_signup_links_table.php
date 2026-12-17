<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per one-time ChatGPT Business signup link, so the CRM tracks which link went
 * to whom: OpenAI's sheet has the same four columns (link, date shared, date redeemed,
 * customer). Rows arrive through POST /api/outreach/chatgpt-links/import, never through a
 * migration or seed: this repository is public.
 *
 * status: unused, shared or redeemed. A link only ever moves forward.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded so a boot-time re-run after a partial failure doesn't stop on "table exists".
        if (Schema::hasTable('chatgpt_signup_links')) {
            return;
        }

        Schema::create('chatgpt_signup_links', function (Blueprint $table) {
            $table->increments('id');
            $table->string('url', 191)->unique();
            $table->string('batch', 64)->nullable();
            $table->string('status', 16)->default('unused')->index();
            $table->date('shared_at')->nullable();
            $table->string('shared_with', 191)->nullable();
            $table->date('redeemed_at')->nullable();
            $table->string('customer_name', 191)->nullable();
            $table->unsignedInteger('lead_id')->nullable();
            $table->foreign('lead_id')->references('id')->on('leads')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatgpt_signup_links');
    }
};
