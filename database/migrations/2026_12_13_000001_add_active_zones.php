<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zonas activas: tramos donde la pista SÍ suena (fuera de ellos queda en
 * silencio). Se guardan junto a los silencios programados, con su tipo.
 * Cada pista recuerda qué crea el arrastre (región) y si sus zonas están
 * apagadas temporalmente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_silences', function (Blueprint $table) {
            $table->string('kind', 8)->default('silence')->after('track_id');
        });
        Schema::table('track_settings', function (Blueprint $table) {
            $table->string('region_mode', 8)->default('silence');
            $table->boolean('zones_off')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_silences', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
        Schema::table('track_settings', function (Blueprint $table) {
            $table->dropColumn(['region_mode', 'zones_off']);
        });
    }
};
