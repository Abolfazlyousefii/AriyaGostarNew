<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->string('site_discount_mode', 20)->nullable();
            $table->unsignedBigInteger('site_discount_value')->nullable();
            $table->dateTime('site_discount_starts_at')->nullable();
            $table->dateTime('site_discount_ends_at')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('prices', function (Blueprint $table) {
            $table->dropColumn(['site_discount_mode','site_discount_value','site_discount_starts_at','site_discount_ends_at']);
        });
    }
};
