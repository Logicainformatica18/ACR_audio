<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Afinación detectada (A4 de referencia) y transposición de la canción.
 * Las pistas transpuestas van en caché en {usuario}/{canción}/tono/{versión}/;
 * pitch_version es la que el mezclador está usando (null = el tono original).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->decimal('tuning_cents', 6, 1)->nullable()->after('chords_key');
            $table->decimal('tuning_hz', 7, 2)->nullable()->after('tuning_cents');
            $table->decimal('tuning_confidence', 3, 2)->nullable()->after('tuning_hz');
            $table->tinyInteger('pitch_semitones')->default(0)->after('tuning_confidence');
            $table->boolean('pitch_fix')->default(false)->after('pitch_semitones');
            $table->json('pitch_stems')->nullable()->after('pitch_fix');
            $table->string('pitch_action', 10)->nullable()->after('pitch_stems');
            $table->string('pitch_status', 12)->nullable()->after('pitch_action');
            $table->string('pitch_error', 500)->nullable()->after('pitch_status');
            $table->string('pitch_version', 40)->nullable()->after('pitch_error');
            $table->decimal('pitch_verify_cents', 6, 1)->nullable()->after('pitch_version');
            $table->unsignedInteger('pitch_pid')->nullable()->after('pitch_verify_cents');
        });
    }

    public function down(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->dropColumn([
                'tuning_cents', 'tuning_hz', 'tuning_confidence', 'pitch_semitones', 'pitch_fix',
                'pitch_stems', 'pitch_action', 'pitch_status', 'pitch_error', 'pitch_version',
                'pitch_verify_cents', 'pitch_pid',
            ]);
        });
    }
};
