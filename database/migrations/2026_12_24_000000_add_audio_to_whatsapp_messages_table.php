<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guarda los medios entrantes (notas de voz y fotos) en el disco privado para que
 * el panel los muestre y para conservar el contexto interno que usa el bot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('media_path', 255)->nullable()->after('body');
            $table->string('media_mime', 100)->nullable()->after('media_path');
            $table->text('media_context')->nullable()->after('media_mime');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropColumn(['media_path', 'media_mime', 'media_context']);
        });
    }
};
