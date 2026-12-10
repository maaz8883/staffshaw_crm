<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which brand each connected Facebook Page / Instagram account belongs to. Set from CompanyOS. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_accounts')) {
            return;
        }
        Schema::create('social_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('account_id', 64)->unique();
            $table->string('platform', 20);
            $table->unsignedBigInteger('brand_id')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_accounts');
    }
};
