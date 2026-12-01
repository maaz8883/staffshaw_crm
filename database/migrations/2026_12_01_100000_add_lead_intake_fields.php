<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Website lead intake:
 *  - brands.lead_key_hash: SHA-256 of the brand's intake key (the key itself is shown once, never stored)
 *  - leads.channel / campaign / tracking: where the lead came from (PPC, SMM, SEO, …)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            if (! Schema::hasColumn('brands', 'lead_key_hash')) {
                $table->char('lead_key_hash', 64)->nullable()->unique()->after('website');
            }
        });

        Schema::table('leads', function (Blueprint $table) {
            if (! Schema::hasColumn('leads', 'channel')) {
                $table->string('channel', 20)->nullable()->after('source');
                $table->index('channel');
            }
            if (! Schema::hasColumn('leads', 'campaign')) {
                $table->string('campaign', 191)->nullable()->after('channel');
                $table->index('campaign');
            }
            if (! Schema::hasColumn('leads', 'tracking')) {
                $table->json('tracking')->nullable()->after('campaign');
            }
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['channel']);
            $table->dropIndex(['campaign']);
            $table->dropColumn(['channel', 'campaign', 'tracking']);
        });
        Schema::table('brands', function (Blueprint $table) {
            $table->dropUnique(['lead_key_hash']);
            $table->dropColumn('lead_key_hash');
        });
    }
};
