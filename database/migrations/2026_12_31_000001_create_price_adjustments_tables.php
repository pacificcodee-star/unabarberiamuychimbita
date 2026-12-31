<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('type', 20); // incremento | descuento
            $table->decimal('percentage', 5, 2);
            $table->string('reason', 255)->nullable();
            $table->text('description')->nullable();
            $table->string('scope', 20)->default('todos'); // todos | seleccionados
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('announcement_title', 160)->nullable();
            $table->text('announcement_body')->nullable();
            $table->text('conditions')->nullable();
            $table->boolean('announce_web')->default(true);
            $table->boolean('announce_whatsapp')->default(true);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['active', 'starts_at', 'ends_at']);
        });

        Schema::create('price_adjustment_service', function (Blueprint $table) {
            $table->foreignId('price_adjustment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->unique(['price_adjustment_id', 'service_id']);
        });

        Schema::create('price_adjustment_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_adjustment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->json('changes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_adjustment_logs');
        Schema::dropIfExists('price_adjustment_service');
        Schema::dropIfExists('price_adjustments');
    }
};