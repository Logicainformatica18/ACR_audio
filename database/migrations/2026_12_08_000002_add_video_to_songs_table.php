<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Video de YouTube (solo imagen) que se ve sincronizado en el mezclador.
 * Se descarga aparte del audio (cola "descargas"); si falla, la canción sigue igual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            // null = sin video (subida desde el PC o aún no pedido); pending, processing, ready, failed
            $table->string('video_status', 16)->nullable()->after('youtube_import_id');
            $table->string('video_file', 40)->nullable()->after('video_status');   // "video.mp4"
            $table->unsignedBigInteger('video_size')->nullable()->after('video_file');
            $table->unsignedSmallInteger('video_height')->nullable()->after('video_size');
            $table->string('video_error', 500)->nullable()->after('video_height');
        });
    }

    public function down(): void
    {
        Schema::table('songs', function (Blueprint $table) {
            $table->dropColumn(['video_status', 'video_file', 'video_size', 'video_height', 'video_error']);
        });
    }
};
