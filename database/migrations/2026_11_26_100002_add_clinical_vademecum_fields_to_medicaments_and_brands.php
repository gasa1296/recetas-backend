<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('medicaments', function (Blueprint $table) {
            $table->string('sanitary_registration')->nullable()->index();
            $table->string('presentation')->nullable();
            $table->text('indications')->nullable();
            $table->text('contraindications')->nullable();
            $table->json('interactions')->nullable();
            $table->json('allergy_keywords')->nullable();
            $table->boolean('is_controlled_substance')->default(false);
        });

        Schema::table('brands', function (Blueprint $table) {
            $table->foreignId('medicament_id')->nullable()->after('laboratory_id')->constrained('medicaments')->nullOnDelete();
            $table->string('sanitary_registration')->nullable()->after('name')->index();
            $table->string('presentation')->nullable()->after('sanitary_registration');
        });
    }

    public function down(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->dropConstrainedForeignId('medicament_id');
            $table->dropColumn(['sanitary_registration', 'presentation']);
        });

        Schema::table('medicaments', function (Blueprint $table) {
            $table->dropColumn([
                'sanitary_registration',
                'presentation',
                'indications',
                'contraindications',
                'interactions',
                'allergy_keywords',
                'is_controlled_substance',
            ]);
        });
    }
};
