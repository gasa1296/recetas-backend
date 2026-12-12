<?php

use App\Actions\Prescription\IssuePrescriptionAction;
use App\Filament\Pharmacy\Pages\DispensePrescriptionPage;
use App\Jobs\ExpirePrescriptionsJob;
use App\Jobs\IssuePrescriptionJob;
use App\Models\AuditLog;
use App\Models\Medicament;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Room;
use App\Models\Specialty;
use App\Models\User;
use App\Services\CertificateService;
use App\Services\Prescription\DispensationService;
use App\Services\Prescription\PdfIntegrityVerifier;
use App\Services\Prescription\PhiAccessGuard;
use App\Services\Signature\PdfDigitalSignatureService;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function validPngSignature(): string
{
    return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
}

function attachDoctorCertificate(User $doctor): User
{
    $cert = app(CertificateService::class)->generateForUser($doctor);
    $doctor->forceFill([
        'certificate_path' => $cert['certificate_path'],
        'certificate_key_path' => $cert['key_path'],
        'certificate_expires_at' => $cert['expires_at'],
    ])->save();

    return $doctor->fresh();
}

test('phi guard masks last digits, ignores get verification_code, fails closed on empty id and missing hash, and rate limits post unlock', function () {
    $this->seed(RoleSeeder::class);
    $doctor = User::factory()->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();

    $guard = app(PhiAccessGuard::class);
    expect($guard->maskIdentification('V-19876543'))->toBe('V-********');
    expect($guard->maskIdentification('V-19876543'))->not->toContain('6543');

    // Empty patient identification fails closed
    $patientEmptyId = Patient::factory()->for($doctor)->create(['identification' => '']);
    $rxEmpty = Prescription::factory()->for($doctor)->for($patientEmptyId, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => now()->addDays(5),
        'prescription_hash' => 'phi-empty-id-hash-001',
    ]);

    $this->getJson('/api/public/prescriptions/phi-empty-id-hash-001')
        ->assertSuccessful()
        ->assertJsonPath('data.phi_unlocked', false)
        ->assertJsonPath('data.pdf_url', null);

    // Missing meta['sha256'] fails closed with missing_hash
    $patient = Patient::factory()->for($doctor)->create(['identification' => 'V-19876543']);
    $rx = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => now()->addDays(5),
        'prescription_hash' => 'phi-rate-limit-hash-002',
    ]);

    Storage::disk('local')->put('2026/12/nohash.pdf', '%PDF-1.7 test');
    $rx->files()->create([
        'path' => '2026/12/nohash.pdf',
        'type' => 'signed',
        'location' => 'local',
        'filename' => 'nohash.pdf',
        'meta' => [],
    ]);

    $integrity = app(PdfIntegrityVerifier::class)->verify($rx->fresh('signed_file'));
    expect($integrity['integrity_status'])->toBe('missing_hash');

    // GET ?verification_code= must NOT unlock
    $this->getJson('/api/public/prescriptions/phi-rate-limit-hash-002?verification_code=6543')
        ->assertSuccessful()
        ->assertJsonPath('data.phi_unlocked', false);

    // 5 failed POST /unlock attempts trigger audit logs and 6th returns 429
    for ($i = 0; $i < 5; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.99.99.1'])
            ->postJson('/api/public/prescriptions/phi-rate-limit-hash-002/unlock', [
                'verification_code' => '0000',
            ])->assertStatus(403);
    }

    expect(AuditLog::where('event', 'prescription.phi_unlock_failed')->count())->toBe(5);

    $this->withServerVariables(['REMOTE_ADDR' => '10.99.99.1'])
        ->postJson('/api/public/prescriptions/phi-rate-limit-hash-002/unlock', [
            'verification_code' => '6543',
        ])->assertStatus(429);
});

test('dispense pharmacy page handles zero quantities safely and dispenses using model', function () {
    $this->seed(RoleSeeder::class);
    $pharmacy = User::factory()->create();
    $pharmacy->assignRole('farmacia');

    $doctor = User::factory()->create();
    $patient = Patient::factory()->for($doctor)->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();
    $med = Medicament::factory()->create(['active_ingredient' => 'Amoxicilina']);

    $hash = str_repeat('a', 64);
    $prescription = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => now()->addDays(7),
        'prescription_hash' => $hash,
    ]);
    $prescription->medicaments()->attach($med->id, [
        'dosage' => '500mg',
        'frequency' => 'c/8h',
        'duration' => '7d',
        'medicament_quantity' => 21,
        'medicament_quantity_letters' => 'veintiuno',
    ]);

    Filament::setCurrentPanel(Filament::getPanel('pharmacy'));
    $this->actingAs($pharmacy);

    $component = Livewire::test(DispensePrescriptionPage::class)
        ->set('searchHash', $hash)
        ->call('lookupPrescription')
        ->assertSet('loadedPrescriptionId', $prescription->id);

    // Setting all quantities to 0 must NOT trigger full dispensation
    $component->set("quantities.{$med->id}", 0)
        ->call('submitDispensation')
        ->assertNotified('Error de validación');

    expect((string) $prescription->fresh()->status)->toBe((string) config('custom.prescription.status_keys.active'));

    // Valid partial dispensation works without ModelNotFoundException
    $component->set("quantities.{$med->id}", 10)
        ->set('pharmacyName', 'Farmacia Central')
        ->call('submitDispensation')
        ->assertNotified('Dispensación registrada');

    expect((string) $prescription->fresh()->status)->toBe((string) config('custom.prescription.status_keys.partially_dispensed'));
});

test('dispensation service consolidates duplicate medicament_id, rejects empty items, and honors endOfDay expiration', function () {
    $this->seed(RoleSeeder::class);
    $pharmacy = User::factory()->create();
    $pharmacy->assignRole('farmacia');
    $doctor = User::factory()->create();
    $patient = Patient::factory()->for($doctor)->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();
    $med = Medicament::factory()->create(['active_ingredient' => 'Ibuprofeno']);

    Carbon::setTestNow(Carbon::parse('2026-12-12 18:00:00'));

    $prescription = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => Carbon::parse('2026-12-12'),
        'issued_at' => Carbon::parse('2026-12-10 09:00:00'),
    ]);
    $prescription->medicaments()->attach($med->id, [
        'dosage' => '400mg',
        'frequency' => 'c/8h',
        'duration' => '3d',
        'medicament_quantity' => 10,
        'medicament_quantity_letters' => 'diez',
    ]);

    $service = app(DispensationService::class);

    // Empty items array must throw ValidationException (no fallback to full)
    expect(fn () => $service->dispense($prescription, $pharmacy, ['items' => []]))
        ->toThrow(ValidationException::class);

    // Duplicate medicament_id exceeding remaining (6 + 6 = 12 > 10) must throw ValidationException
    expect(fn () => $service->dispense($prescription, $pharmacy, [
        'items' => [
            ['medicament_id' => $med->id, 'quantity_dispensed' => 6],
            ['medicament_id' => $med->id, 'quantity_dispensed' => 6],
        ],
    ]))->toThrow(ValidationException::class);

    // Valid dispensation on the same day of expires_at (18:00 <= 23:59:59) succeeds and preserves issued_at
    $service->dispense($prescription, $pharmacy, [
        'items' => [
            ['medicament_id' => $med->id, 'quantity_dispensed' => 5],
        ],
    ]);

    $fresh = $prescription->fresh();
    expect((string) $fresh->status)->toBe((string) config('custom.prescription.status_keys.partially_dispensed'));
    expect($fresh->issued_at->toDateTimeString())->toBe('2026-12-10 09:00:00');
});

test('admin issuing signs with owning doctor identity, prevents concurrent double issue, and job implements ShouldBeUnique', function () {
    $this->seed(RoleSeeder::class);
    $admin = User::factory()->create(['first_name' => 'Admin', 'last_name' => 'Root']);
    $admin->assignRole('admin');

    $doctor = User::factory()->create(['first_name' => 'Elena', 'last_name' => 'Mendez']);
    $doctor->assignRole('medic');
    $doctor = attachDoctorCertificate($doctor);

    $patient = Patient::factory()->for($doctor)->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();
    $med = Medicament::factory()->create(['type' => 'Tabletas', 'group' => 'General']);

    $prescription = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.draft'),
    ]);
    $prescription->medicaments()->attach($med->id, [
        'dosage' => '1',
        'frequency' => 'c/12h',
        'duration' => '5d',
        'medicament_quantity' => 10,
        'medicament_quantity_letters' => 'diez',
    ]);

    // Admin finishes prescription -> must sign using $doctor, NOT $admin saved_signature
    $this->actingAs($admin, 'sanctum')
        ->postJson("/api/prescriptions/{$prescription->id}/finish", [
            'signature' => validPngSignature(),
            'save_signature' => true,
        ])
        ->assertSuccessful();

    expect($admin->fresh()->saved_signature)->toBeNull();
    expect($prescription->fresh()->issued_at)->not->toBeNull();

    // Double issue attempt fails cleanly
    expect(fn () => app(IssuePrescriptionAction::class)->execute($prescription->fresh(), $doctor, validPngSignature()))
        ->toThrow(ValidationException::class);

    // Job contract check
    expect(is_subclass_of(IssuePrescriptionJob::class, ShouldBeUnique::class))->toBeTrue();
    $job = new IssuePrescriptionJob($prescription, $doctor, IssuePrescriptionJob::storeEphemeralSignature(validPngSignature()), false);
    expect($job->uniqueId())->toBe((string) $prescription->id);
});

test('expire prescriptions job transitions expired active and partially dispensed prescriptions to expired status', function () {
    $doctor = User::factory()->create();
    $patient = Patient::factory()->for($doctor)->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();

    $expiredActive = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => now()->subDay()->toDateString(),
    ]);

    $stillValidToday = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => now()->toDateString(),
    ]);

    $count = (new ExpirePrescriptionsJob)->handle();

    expect($count)->toBe(1);
    expect((string) $expiredActive->fresh()->status)->toBe((string) config('custom.prescription.status_keys.expired'));
    expect((string) $stillValidToday->fresh()->status)->toBe((string) config('custom.prescription.status_keys.active'));
});

test('clinical safety detects active treatment interaction, duplicate ids in clinical check, and requires audited override_reason on high alert', function () {
    $this->seed(RoleSeeder::class);
    $doctor = attachDoctorCertificate(User::factory()->create());
    $doctor->assignRole('medic');

    $patient = Patient::factory()->for($doctor)->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();

    $warfarin = Medicament::factory()->create(['active_ingredient' => 'Warfarina', 'group' => 'Anticoagulante']);
    $ibuprofen = Medicament::factory()->create(['active_ingredient' => 'Ibuprofeno', 'group' => 'AINE']);

    // Existing active prescription with Warfarina
    $activeRx = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
        'expires_at' => now()->addDays(10),
    ]);
    $activeRx->medicaments()->attach($warfarin->id, [
        'dosage' => '5mg',
        'frequency' => 'c/24h',
        'duration' => '30d',
        'medicament_quantity' => 30,
        'medicament_quantity_letters' => 'treinta',
    ]);

    // clinical-check against active treatment (Ibuprofeno + active Warfarina)
    $this->actingAs($doctor, 'sanctum')
        ->postJson('/api/prescriptions/clinical-check', [
            'patient_id' => $patient->id,
            'medicament_ids' => [$ibuprofen->id],
        ])
        ->assertSuccessful()
        ->assertJsonPath('data.has_high_risk', true);

    // clinical-check detects duplicated IDs [id, id]
    $dupResp = $this->actingAs($doctor, 'sanctum')
        ->postJson('/api/prescriptions/clinical-check', [
            'medicament_ids' => [$ibuprofen->id, $ibuprofen->id],
        ])
        ->assertSuccessful();
    expect(collect($dupResp->json('data.alerts'))->pluck('code')->all())
        ->toContain('THERAPEUTIC_DUPLICATION');

    // Finish prescription with high risk alert requires override_reason
    $draftRx = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.draft'),
    ]);
    $draftRx->medicaments()->attach($ibuprofen->id, [
        'dosage' => '400mg',
        'frequency' => 'c/8h',
        'duration' => '5d',
        'medicament_quantity' => 15,
        'medicament_quantity_letters' => 'quince',
    ]);

    $this->actingAs($doctor, 'sanctum')
        ->postJson("/api/prescriptions/{$draftRx->id}/finish", [
            'signature' => validPngSignature(),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['override_reason']);

    $this->actingAs($doctor, 'sanctum')
        ->postJson("/api/prescriptions/{$draftRx->id}/finish", [
            'signature' => validPngSignature(),
            'override_reason' => 'Evaluado riesgo/beneficio con gastroprotección.',
        ])
        ->assertSuccessful();

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'prescription.clinical_override_accepted',
        'auditable_id' => $draftRx->id,
    ]);
});

test('pki hardening enforces ca basicConstraints, atomic refresh, strict doctor certificate, account rules, and bounded queries', function () {
    $this->seed(RoleSeeder::class);
    $doctor = User::factory()->create(['password' => Hash::make('secret123')]);
    $doctor->assignRole('medic');

    $certService = app(CertificateService::class);
    $ca = $certService->ensureRootCa();
    $caParsed = openssl_x509_parse($ca['cert_pem']);

    expect($caParsed['extensions']['basicConstraints'] ?? '')->toContain('CA:TRUE');

    $first = $certService->generateForUser($doctor);
    $doctor->forceFill([
        'certificate_path' => $first['certificate_path'],
        'certificate_key_path' => $first['key_path'],
        'certificate_expires_at' => $first['expires_at'],
    ])->save();

    $refreshed = $certService->refreshForUser($doctor);
    expect($refreshed['certificate_path'])->not->toBe($first['certificate_path']);
    expect(Storage::disk('local')->exists($refreshed['certificate_path']))->toBeTrue();
    expect(Storage::disk('local')->exists($first['certificate_path']))->toBeFalse();

    // PdfDigitalSignatureService rejects missing certificate when allow_fallback_certificate=false
    config(['custom.prescription.signature.allow_fallback_certificate' => false]);
    $uncertifiedDoctor = User::factory()->create(['certificate_path' => null, 'certificate_key_path' => null]);
    expect(fn () => app(PdfDigitalSignatureService::class)->signPdf('%PDF-1.4 dummy', $uncertifiedDoctor))
        ->toThrow(RuntimeException::class);

    // PUT /api/profile with password: null keeps existing password intact
    $this->actingAs($doctor, 'sanctum')
        ->putJson('/api/profile', [
            'first_name' => 'Actualizado',
            'last_name' => $doctor->last_name,
            'password' => null,
        ])
        ->assertSuccessful();
    expect(Hash::check('secret123', $doctor->fresh()->password))->toBeTrue();

    // DELETE /api/profile requires current_password
    $this->actingAs($doctor, 'sanctum')
        ->deleteJson('/api/profile', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['current_password']);

    // Bounded pagination & date validation return 422 instead of 500
    $this->actingAs($doctor, 'sanctum')
        ->getJson('/api/patients?per_page=500')
        ->assertStatus(422);

    $this->actingAs($doctor, 'sanctum')
        ->getJson('/api/statistics/overview?from=invalid-date')
        ->assertStatus(422);

    $this->actingAs($doctor, 'sanctum')
        ->getJson('/api/appointments?from=not-a-date')
        ->assertStatus(422);
});

test('prescription update allows clearing medicaments with empty array and rejects fake base64 images', function () {
    $this->seed(RoleSeeder::class);
    $doctor = User::factory()->create();
    $doctor->assignRole('medic');
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();
    $patient = Patient::factory()->for($doctor)->create();
    $med = Medicament::factory()->create();

    $prescription = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.draft'),
    ]);
    $prescription->medicaments()->attach($med->id, [
        'dosage' => '1',
        'frequency' => '8h',
        'duration' => '5d',
        'medicament_quantity' => 10,
        'medicament_quantity_letters' => 'diez',
    ]);

    $this->actingAs($doctor, 'sanctum')
        ->putJson("/api/prescriptions/{$prescription->id}", [
            'room_id' => $room->id,
            'patient_id' => $patient->id,
            'medicaments' => [],
        ])
        ->assertSuccessful();

    expect($prescription->fresh()->medicaments()->count())->toBe(0);

    // Non-image base64 rejected
    $this->actingAs($doctor, 'sanctum')
        ->postJson("/api/prescriptions/{$prescription->id}/finish", [
            'signature' => base64_encode('not-an-image'),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['signature']);
});
