<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corte del final: la canción (todas sus pistas a la vez) termina en end_cut,
 * bajando el volumen durante los últimos end_fade segundos. No toca el audio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->decimal('end_cut', 10, 3)->nullable();
            $table->decimal('end_fade', 5, 2)->default(4);
        });
    }

    public function down(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->dropColumn(['end_cut', 'end_fade']);
        });
    }
};
