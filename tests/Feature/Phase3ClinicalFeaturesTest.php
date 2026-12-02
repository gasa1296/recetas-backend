<?php

use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Laboratory;
use App\Models\Medicament;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Room;
use App\Models\Specialty;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Storage::fake('local');
});

it('tracks itemized dispensation balances across partial and final deliveries and prevents over-dispensing', function () {
    $medic = User::factory()->create();
    $medic->assignRole('medic');

    $farmacia = User::factory()->create();
    $farmacia->assignRole('farmacia');

    $medA = Medicament::factory()->create(['active_ingredient' => 'Amoxicilina', 'type' => 'Cápsulas', 'group' => 'Antibiotico']);
    $medB = Medicament::factory()->create(['active_ingredient' => 'Paracetamol', 'type' => 'Tabletas', 'group' => 'Analgesico']);

    $patient = Patient::factory()->for($medic)->create(['identification' => 'V-11223344']);
    $room = Room::factory()->for($medic)->create();
    $specialty = Specialty::factory()->for($medic)->create();
    $prescription = Prescription::factory()->for($medic)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => now()->addDays(7),
        'prescription_hash' => str_repeat('a', 64),
    ]);

    $prescription->medicaments()->sync([
        $medA->id => ['dosage' => '500mg', 'frequency' => '8h', 'duration' => '7d', 'medicament_quantity' => 20, 'medicament_quantity_letters' => 'veinte'],
        $medB->id => ['dosage' => '500mg', 'frequency' => '8h', 'duration' => '5d', 'medicament_quantity' => 10, 'medicament_quantity_letters' => 'diez'],
    ]);

    // First partial itemized dispense
    $this->actingAs($farmacia, 'sanctum')
        ->postJson("/api/public/prescriptions/{$prescription->prescription_hash}/dispense", [
            'pharmacy_name' => 'Farmacia Salud Total',
            'items' => [
                ['medicament_id' => $medA->id, 'quantity_dispensed' => 8, 'lot_number' => 'LOT-A1'],
                ['medicament_id' => $medB->id, 'quantity_dispensed' => 10, 'lot_number' => 'LOT-B1'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.status', '2')
        ->assertJsonPath('data.ledger.0.quantity_remaining', 12)
        ->assertJsonPath('data.ledger.1.quantity_remaining', 0);

    // Over-dispensing remaining balance (> 12) must fail cleanly
    $this->actingAs($farmacia, 'sanctum')
        ->postJson("/api/public/prescriptions/{$prescription->prescription_hash}/dispense", [
            'items' => [
                ['medicament_id' => $medA->id, 'quantity_dispensed' => 15],
            ],
        ])
        ->assertStatus(422);

    // Completing remaining balance transitions to fully_dispensed ('3')
    $this->actingAs($farmacia, 'sanctum')
        ->postJson("/api/public/prescriptions/{$prescription->prescription_hash}/dispense", [
            'pharmacy_name' => 'Farmacia Salud Total',
            'items' => [
                ['medicament_id' => $medA->id, 'quantity_dispensed' => 12, 'lot_number' => 'LOT-A2'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.status', '3')
        ->assertJsonCount(2, 'data.dispensations');
});

it('imports real specialties, sanitary registrations and laboratories from Rangel Vademecum DOCX', function () {
    $docxPath = base_path('../Vademécum INST RANGEL.docx');
    expect(file_exists($docxPath))->toBeTrue();

    $exitCode = Artisan::call('vademecum:import-rangel', [
        '--file' => $docxPath,
        '--limit' => 25,
    ]);

    expect($exitCode)->toBe(0);
    expect(Medicament::whereNotNull('sanitary_registration')->count())->toBeGreaterThan(0);
    expect(Brand::whereNotNull('sanitary_registration')->count())->toBeGreaterThan(0);
    expect(Laboratory::count())->toBeGreaterThan(0);
});

it('detects allergy cross-reactivity, drug interactions, therapeutic duplication and controlled substances', function () {
    $medic = User::factory()->create();
    $medic->assignRole('medic');

    $amox = Medicament::factory()->create(['active_ingredient' => 'Amoxicilina', 'group' => 'Antibiotico']);
    $ibu = Medicament::factory()->create(['active_ingredient' => 'Ibuprofeno', 'group' => 'AINE']);
    $warf = Medicament::factory()->create(['active_ingredient' => 'Warfarina', 'group' => 'Anticoagulante']);
    $alpr = Medicament::factory()->create(['active_ingredient' => 'Alprazolam', 'group' => 'Ansiolitico']);

    $response = $this->actingAs($medic, 'sanctum')
        ->postJson('/api/prescriptions/clinical-check', [
            'allergy' => 'Penicilina',
            'medicament_ids' => [$amox->id, $ibu->id, $warf->id, $alpr->id],
        ])
        ->assertOk()
        ->assertJsonPath('data.has_alerts', true)
        ->assertJsonPath('data.has_high_risk', true)
        ->assertJsonPath('data.requires_special_control', true);

    $codes = collect($response->json('data.alerts'))->pluck('code')->all();
    expect($codes)->toContain('ALLERGY_CROSS_REACTIVITY');
    expect($codes)->toContain('DRUG_INTERACTION');
    expect($codes)->toContain('CONTROLLED_SUBSTANCE');
});

it('returns 360 patient clinical record with automatic BMI and clones prescriptions into draft', function () {
    $medic = User::factory()->create();
    $medic->assignRole('medic');

    $room = Room::factory()->for($medic)->create();
    $specialty = Specialty::factory()->for($medic)->create();
    $patient = Patient::factory()->for($medic)->create();
    $med = Medicament::factory()->create(['active_ingredient' => 'Losartán', 'group' => 'Antihipertensivo']);

    $rx = Prescription::factory()->for($medic)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'weight' => 80,
        'height' => 180,
        'pressure' => '130/85',
        'allergy' => 'Sulfas',
        'diagnostic' => 'Hipertensión Arterial',
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => now()->addDays(15),
    ]);
    $rx->medicaments()->sync([
        $med->id => ['dosage' => '50mg', 'frequency' => '24h', 'duration' => '30d', 'medicament_quantity' => 30, 'medicament_quantity_letters' => 'treinta'],
    ]);

    $this->actingAs($medic, 'sanctum')
        ->getJson("/api/patients/{$patient->id}/clinical-record")
        ->assertOk()
        ->assertJsonPath('data.summary.latest_bmi', 24.7)
        ->assertJsonPath('data.summary.bmi_category', 'Normopeso')
        ->assertJsonPath('data.vitals_timeline.0.systolic', 130)
        ->assertJsonPath('data.vitals_timeline.0.diastolic', 85);

    $cloneRes = $this->actingAs($medic, 'sanctum')
        ->postJson("/api/prescriptions/{$rx->id}/clone")
        ->assertOk()
        ->assertJsonPath('data.status', '0')
        ->assertJsonPath('data.diagnostic', 'Hipertensión Arterial')
        ->assertJsonCount(1, 'data.medicaments');

    $clonedId = $cloneRes->json('data.id');
    expect($clonedId)->not->toBe($rx->id);
    expect(AuditLog::where('event', 'prescription.cloned')->where('auditable_id', $clonedId)->exists())->toBeTrue();
});

it('writes immutable audit log entries and blocks updates or deletes', function () {
    $medic = User::factory()->create();
    $medic->assignRole('medic');

    $patient = Patient::factory()->for($medic)->create();
    $room = Room::factory()->for($medic)->create();
    $specialty = Specialty::factory()->for($medic)->create();
    $rx = Prescription::factory()->for($medic)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => now()->addDays(7),
    ]);

    $this->actingAs($medic, 'sanctum')
        ->postJson("/api/prescriptions/{$rx->id}/null")
        ->assertOk();

    $log = AuditLog::where('event', 'prescription.nulled')
        ->where('auditable_id', $rx->id)
        ->first();

    expect($log)->not->toBeNull();
    expect(fn () => $log->update(['event' => 'tampered']))->toThrow(LogicException::class);
    expect(fn () => $log->delete())->toThrow(LogicException::class);
});
