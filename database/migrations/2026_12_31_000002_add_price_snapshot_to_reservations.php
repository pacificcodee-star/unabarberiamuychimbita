<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Precio confirmado de cada reserva: base, porcentaje y ajuste aplicado.
     * El precio final ya vive en service_price; estas columnas solo lo documentan.
     * Nullable: las reservas anteriores al módulo no se tocan.
     */
    public function up(): void
    {
        foreach (['appointments', 'turns'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->decimal('price_base', 10, 2)->nullable()->after('service_price');
                $table->decimal('price_percentage', 5, 2)->nullable()->after('price_base');
                $table->foreignId('price_adjustment_id')->nullable()->after('price_percentage')
                    ->constrained('price_adjustments')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['appointments', 'turns'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('price_adjustment_id');
                $table->dropColumn(['price_base', 'price_percentage']);
            });
        }
    }
};