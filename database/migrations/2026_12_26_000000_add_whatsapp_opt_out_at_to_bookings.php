<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca una baja explícita de avisos por WhatsApp (BAJA/STOP). Así los avisos se envían
 * aunque la casilla de autorización no esté marcada, pero se respeta a quien pidió no recibirlos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->timestamp('whatsapp_opt_out_at')->nullable();
        });

        Schema::table('turns', function (Blueprint $table) {
            $table->timestamp('whatsapp_opt_out_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('whatsapp_opt_out_at');
        });

        Schema::table('turns', function (Blueprint $table) {
            $table->dropColumn('whatsapp_opt_out_at');
        });
    }
};
