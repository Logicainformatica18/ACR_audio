<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El cambio de tono pasa a ser en tiempo real en el navegador (SoundTouch) y
 * no se guarda: se quitan las columnas de la transposición en segundo plano
 * (versión, pistas, verificación...). Solo queda la afinación detectada y el
 * estado de su medición (pitch_* -> tuning_*).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->dropColumn(['pitch_semitones', 'pitch_fix', 'pitch_stems', 'pitch_action', 'pitch_version', 'pitch_verify_cents']);
        });
        Schema::table('songs', function (Blueprint $table) {
            $table->renameColumn('pitch_status', 'tuning_status');
            $table->renameColumn('pitch_error', 'tuning_error');
            $table->renameColumn('pitch_pid', 'tuning_pid');
        });
    }

    public function down(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->renameColumn('tuning_status', 'pitch_status');
            $table->renameColumn('tuning_error', 'pitch_error');
            $table->renameColumn('tuning_pid', 'pitch_pid');
        });
        Schema::table('songs', function (Blueprint $table) {
            $table->tinyInteger('pitch_semitones')->default(0)->after('tuning_confidence');
            $table->boolean('pitch_fix')->default(false)->after('pitch_semitones');
            $table->json('pitch_stems')->nullable()->after('pitch_fix');
            $table->string('pitch_action', 10)->nullable()->after('pitch_stems');
            $table->string('pitch_version', 40)->nullable()->after('pitch_error');
            $table->decimal('pitch_verify_cents', 6, 1)->nullable()->after('pitch_version');
        });
    }
};
