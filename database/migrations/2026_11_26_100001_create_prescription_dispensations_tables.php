<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('prescription_dispensations')) {
            Schema::create('prescription_dispensations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('prescription_id')->constrained('prescriptions')->cascadeOnDelete();
                $table->foreignId('dispensed_by_id')->constrained('users');
                $table->string('pharmacy_name')->nullable();
                $table->string('mode')->default('full');
                $table->text('notes')->nullable();
                $table->timestamp('dispensed_at');
                $table->timestamps();

                $table->index(['prescription_id', 'dispensed_at']);
            });
        }

        if (! Schema::hasTable('prescription_dispensation_items')) {
            Schema::create('prescription_dispensation_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('prescription_dispensation_id')
                    ->constrained('prescription_dispensations', 'id', 'dispensation_items_dispensation_id_foreign')
                    ->cascadeOnDelete();
                $table->foreignId('medicament_id')->constrained('medicaments');
                $table->unsignedInteger('quantity_prescribed')->default(0);
                $table->unsignedInteger('quantity_dispensed');
                $table->string('lot_number')->nullable();
                $table->string('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('prescription_dispensation_items');
        Schema::dropIfExists('prescription_dispensations');
    }
};
