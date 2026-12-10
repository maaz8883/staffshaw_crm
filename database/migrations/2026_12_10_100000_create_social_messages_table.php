<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Facebook Messenger and Instagram messages received on the Meta webhook. CompanyOS reads them. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_messages')) {
            return;
        }
        Schema::create('social_messages', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);        // messenger | instagram
            $table->string('account_id', 64);      // our Facebook Page or Instagram account
            $table->string('contact_id', 64);      // the person writing (id scoped to that Page / account)
            $table->string('message_id', 191)->unique();
            $table->string('direction', 3);        // in | out (out = sent from the Page inbox or by us)
            $table->text('text')->nullable();
            $table->json('attachments')->nullable(); // attachment types only, e.g. ["image"]
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_messages');
    }
};
