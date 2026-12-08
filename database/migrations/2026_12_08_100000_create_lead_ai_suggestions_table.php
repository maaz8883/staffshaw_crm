<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "After the call": when a salesperson logs a note on a lead, CompanyOS reads it and suggests a clean
 * CRM note, the next follow-up date and status, and a follow-up email to the lead. The suggestion
 * waits on the lead page; nothing changes until the salesperson presses Apply or Send.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lead_ai_suggestions')) {
            return;
        }
        Schema::create('lead_ai_suggestions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('source_activity_id')->nullable()->unique(); // the salesperson's note it came from
            $table->unsignedBigInteger('for_user_id')->nullable();                 // who wrote that note
            $table->text('note');
            $table->date('follow_up_at')->nullable();
            $table->string('status', 20)->nullable();                              // suggested lead status; null = keep
            $table->string('email_subject', 255)->nullable();
            $table->text('email_body')->nullable();
            $table->boolean('can_email')->default(false);                          // a brand inbox can send it
            $table->string('why', 500)->nullable();
            $table->string('state', 20)->default('pending');                       // pending | applied | dismissed
            $table->string('email_state', 20)->default('none');                    // none | requested | sent | failed
            $table->string('email_error', 500)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('email_requested_at')->nullable();
            $table->timestamp('email_sent_at')->nullable();
            // Timeline notes this suggestion added (kept out of the notes feed CompanyOS reads).
            $table->unsignedBigInteger('applied_activity_id')->nullable()->index();
            $table->unsignedBigInteger('email_activity_id')->nullable()->index();
            $table->timestamps();

            $table->index(['lead_id', 'state']);
            $table->index('email_state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_ai_suggestions');
    }
};
