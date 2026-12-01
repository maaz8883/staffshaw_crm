<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the CompanyOS AI sales assistant has learned about a lead from its email conversation,
 * so salespeople can call the most interested leads first. Written only through the
 * CompanyOS action endpoint (POST /api/v1/service/actions/leads/{id}/ai-insight).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            if (! Schema::hasColumn('leads', 'ai_score')) {
                $table->string('ai_score', 10)->nullable()->after('tracking');          // hot | warm | cold
                $table->unsignedTinyInteger('ai_interest')->nullable()->after('ai_score'); // 0-100
                $table->string('ai_stage', 20)->nullable()->after('ai_interest');       // talking | meeting | handoff | stopped | no_reply
                $table->text('ai_summary')->nullable()->after('ai_stage');
                $table->string('ai_next_step', 255)->nullable()->after('ai_summary');
                $table->dateTime('ai_meeting_at')->nullable()->after('ai_next_step');   // UTC
                $table->string('ai_meeting_note', 255)->nullable()->after('ai_meeting_at');
                $table->timestamp('ai_updated_at')->nullable()->after('ai_meeting_note');
                $table->index(['ai_score', 'ai_interest']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            if (Schema::hasColumn('leads', 'ai_score')) {
                $table->dropIndex(['ai_score', 'ai_interest']);
                $table->dropColumn(['ai_score', 'ai_interest', 'ai_stage', 'ai_summary', 'ai_next_step', 'ai_meeting_at', 'ai_meeting_note', 'ai_updated_at']);
            }
        });
    }
};
