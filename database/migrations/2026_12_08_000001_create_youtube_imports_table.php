<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase B: importación de una lista de YouTube como LOTE, para ver el avance
 * ("12 de 50"), pausarla y reanudarla. Cada canción del lote apunta a él.
 * Las canciones en pausa usan download_status = "paused" (fuera de la cola).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('youtube_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('playlist_id', 64)->nullable();
            $table->string('title', 200);
            $table->timestamp('paused_at')->nullable();
            // El usuario cerró el resumen final: ya no se muestra.
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'dismissed_at']);
        });

        Schema::table('songs', function (Blueprint $table) {
            $table->foreignId('youtube_import_id')->nullable()->after('download_then_chords')
                ->constrained('youtube_imports')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('youtube_import_id');
        });
        Schema::dropIfExists('youtube_imports');
    }
};
