<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guitarra solista / rítmica: la opción elegida en Preferencias y la que se
 * usó (o se usará) en cada canción. null = no dividir la guitarra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_preferences', function (Blueprint $table) {
            $table->string('guitar_split', 20)->nullable()->after('separation_model');
        });
        Schema::table('songs', function (Blueprint $table) {
            $table->string('guitar_split', 20)->nullable()->after('model');
            // Estado de la división (pending, processing, ready, failed, canceled) y su error.
            $table->string('guitar_status', 20)->nullable()->after('guitar_split');
            $table->string('guitar_error', 500)->nullable()->after('guitar_status');
            $table->unsignedInteger('guitar_pid')->nullable()->after('guitar_error');
        });
    }

    public function down(): void
    {
        Schema::table('songs', fn (Blueprint $table) => $table->dropColumn(['guitar_split', 'guitar_status', 'guitar_error', 'guitar_pid']));
        Schema::table('user_preferences', fn (Blueprint $table) => $table->dropColumn('guitar_split'));
    }
};
