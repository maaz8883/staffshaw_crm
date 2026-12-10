<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Auto mode: replies CompanyOS may send without a click, until a person steps into the chat. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('social_chats', 'human_took_over')) {
            return;
        }
        Schema::table('social_chats', function (Blueprint $table) {
            $table->boolean('human_took_over')->default(false);
            $table->boolean('auto_disclosed')->default(false); // the "virtual assistant" line was sent
            $table->unsignedSmallInteger('auto_replies')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('social_chats', function (Blueprint $table) {
            $table->dropColumn(['human_took_over', 'auto_disclosed', 'auto_replies']);
        });
    }
};
