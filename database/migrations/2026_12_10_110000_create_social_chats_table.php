<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One Messenger / Instagram conversation as staff work on it: whose brand and lead it is, the AI's
 * draft, and the reply a person asked to send. Nothing is sent until a person presses Send.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_chats')) {
            return;
        }
        Schema::create('social_chats', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);
            $table->string('account_id', 64);
            $table->string('contact_id', 64);
            $table->string('contact_name', 191)->nullable();
            $table->unsignedBigInteger('brand_id')->nullable()->index();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->boolean('ai_enabled')->default(true);
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamp('last_inbound_at')->nullable();
            $table->unsignedBigInteger('draft_for_message_id')->nullable();
            $table->text('draft_text')->nullable();
            $table->boolean('needs_person')->default(false);
            $table->string('draft_note', 500)->nullable();
            $table->text('ai_summary')->nullable();
            $table->string('ai_score', 10)->nullable();
            // The reply a person approved: none | requested | sent | failed.
            $table->text('reply_text')->nullable();
            $table->unsignedBigInteger('reply_by')->nullable();
            $table->string('reply_state', 20)->default('none');
            $table->string('reply_error', 500)->nullable();
            $table->timestamp('reply_requested_at')->nullable();
            $table->timestamps();

            $table->unique(['platform', 'account_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_chats');
    }
};
