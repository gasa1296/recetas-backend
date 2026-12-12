<?php

use App\Models\File;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Room;
use App\Models\Specialty;
use App\Models\User;
use App\Services\Media\FileStorageService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('farmacia role is blocked from medic clinical endpoints', function () {
    $this->seed(RoleSeeder::class);
    $pharmacy = User::factory()->create();
    $pharmacy->assignRole('farmacia');

    $this->actingAs($pharmacy, 'sanctum')->getJson('/api/rooms')->assertForbidden();
    $this->actingAs($pharmacy, 'sanctum')->getJson('/api/patients')->assertForbidden();
    $this->actingAs($pharmacy, 'sanctum')->getJson('/api/prescriptions')->assertForbidden();
    $this->actingAs($pharmacy, 'sanctum')->getJson('/api/specialty')->assertForbidden();
    $this->actingAs($pharmacy, 'sanctum')->getJson('/api/prescription-templates')->assertForbidden();
    $this->actingAs($pharmacy, 'sanctum')->getJson('/api/statistics/overview')->assertForbidden();

    // Profile remains accessible to authenticated farmacia users
    $this->actingAs($pharmacy, 'sanctum')->getJson('/api/profile')->assertSuccessful();
});

test('prescription accepts systolic/diastolic pressure string like 120/80 without scaledDecimal corruption', function () {
    $this->seed(RoleSeeder::class);
    $medic = User::factory()->create();
    $medic->assignRole('medic');
    $patient = Patient::factory()->for($medic)->create();
    $room = Room::factory()->for($medic)->create();
    $specialty = Specialty::factory()->for($medic)->create();

    $response = $this->actingAs($medic, 'sanctum')->postJson('/api/prescriptions', [
        'patient_id' => $patient->id,
        'room_id' => $room->id,
        'specialty_id' => $specialty->id,
        'pressure' => '120/80',
        'diagnostic' => 'Control hipertensión',
    ]);

    $response->assertSuccessful()
        ->assertJsonPath('data.pressure', '120/80');

    $this->assertDatabaseHas('prescriptions', [
        'id' => $response->json('data.id'),
        'pressure' => '120/80',
    ]);
});

test('doctor can download prescription pdf after partial or full dispense', function () {
    Storage::fake('local');
    $this->seed(RoleSeeder::class);
    $medic = User::factory()->create();
    $medic->assignRole('medic');
    $patient = Patient::factory()->for($medic)->create();
    $room = Room::factory()->for($medic)->create();
    $specialty = Specialty::factory()->for($medic)->create();

    foreach (['partially_dispensed', 'fully_dispensed'] as $statusKey) {
        $prescription = Prescription::factory()
            ->for($medic)
            ->for($patient, 'patient')
            ->for($room, 'room')
            ->for($specialty, 'specialty')
            ->create([
                'status' => config("custom.prescription.status_keys.{$statusKey}"),
                'expires_at' => now()->addDays(10),
            ]);

        app(FileStorageService::class)->storePrescriptionPdf($prescription, '%PDF-1.7 signed-'.$statusKey, 'signed');

        $response = $this->actingAs($medic, 'sanctum')
            ->get("/api/prescriptions/{$prescription->id}/file");

        $response->assertSuccessful();
        expect($response->streamedContent())->toBe('%PDF-1.7 signed-'.$statusKey);
    }
});

test('profile password update requires valid current_password and revokes other tokens', function () {
    $user = User::factory()->create();
    $currentToken = $user->createToken('current-device');
    $otherToken = $user->createToken('old-device');

    $this->withHeader('Authorization', 'Bearer '.$currentToken->plainTextToken)
        ->putJson('/api/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'current_password' => 'wrong-password',
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['current_password']);

    $this->withHeader('Authorization', 'Bearer '.$currentToken->plainTextToken)
        ->putJson('/api/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'current_password' => 'password',
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ])
        ->assertSuccessful();

    expect($user->tokens()->where('id', $otherToken->accessToken->id)->exists())->toBeFalse();
    expect($user->tokens()->where('id', $currentToken->accessToken->id)->exists())->toBeTrue();
});

test('profile destroy revokes all tokens and deletes certificate files', function () {
    Storage::fake('local');
    $user = User::factory()->create([
        'certificate_path' => 'certificates/999/certificate.pem',
        'certificate_key_path' => 'certificates/999/private.key',
    ]);
    Storage::disk('local')->put('certificates/999/certificate.pem', 'cert');
    Storage::disk('local')->put('certificates/999/private.key', 'key');
    $token = $user->createToken('device');

    $this->withHeader('Authorization', 'Bearer '.$token->plainTextToken)
        ->deleteJson('/api/profile', ['current_password' => 'password'])
        ->assertSuccessful();

    expect($user->tokens()->count())->toBe(0);
    expect(Storage::disk('local')->exists('certificates/999/certificate.pem'))->toBeFalse();
    expect(Storage::disk('local')->exists('certificates/999/private.key'))->toBeFalse();
});

test('public verification masks pii until unlocked and detects real pdf integrity', function () {
    Storage::fake('local');
    $this->seed(RoleSeeder::class);

    $medic = User::factory()->create();
    $patient = Patient::factory()->create([
        'first_name' => 'Maria',
        'last_name' => 'Gomez',
        'identification' => 'V-19876543',
    ]);
    $room = Room::factory()->for($medic)->create();
    $specialty = Specialty::factory()->for($medic)->create();

    $prescription = Prescription::factory()
        ->for($medic)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(10),
            'prescription_hash' => 'hash-integrity-check-001',
        ]);

    // Unsigned state initially
    $this->getJson('/api/public/prescriptions/hash-integrity-check-001')
        ->assertSuccessful()
        ->assertJsonPath('data.phi_unlocked', false)
        ->assertJsonPath('data.patient.name', 'M*** G***')
        ->assertJsonPath('data.signature_verification.integrity_status', 'unsigned')
        ->assertJsonPath('data.pdf_url', null);

    // Signed & verified state
    app(FileStorageService::class)->storePrescriptionPdf($prescription, '%PDF-1.7 original-signed-bytes', 'signed');

    // Query string verification_code must NOT unlock PHI
    $this->getJson('/api/public/prescriptions/hash-integrity-check-001?verification_code=6543')
        ->assertSuccessful()
        ->assertJsonPath('data.phi_unlocked', false);

    $unlockResponse = $this->postJson('/api/public/prescriptions/hash-integrity-check-001/unlock', [
        'verification_code' => '6543',
    ])->assertSuccessful();

    $unlockToken = $unlockResponse->json('data.unlock_token');

    $this->withHeader('X-Phi-Unlock-Token', $unlockToken)
        ->getJson('/api/public/prescriptions/hash-integrity-check-001')
        ->assertSuccessful()
        ->assertJsonPath('data.phi_unlocked', true)
        ->assertJsonPath('data.patient.name', 'Maria Gomez')
        ->assertJsonPath('data.patient.identification', 'V-19876543')
        ->assertJsonPath('data.signature_verification.integrity_status', 'verified');

    // Tampered file detection
    $signedFile = $prescription->fresh()->signed_file;
    Storage::disk('local')->put($signedFile->path, '%PDF-1.7 tampered-bytes');

    $this->getJson('/api/public/prescriptions/hash-integrity-check-001')
        ->assertSuccessful()
        ->assertJsonPath('data.signature_verification.integrity_status', 'tampered');
});

test('self registered medic is unverified and blocked from signing when medic approval is required', function () {
    $this->seed(RoleSeeder::class);
    config(['custom.prescription.require_medic_approval' => true]);

    $response = $this->postJson('/api/auth/register', [
        'first_name' => 'Carlos',
        'last_name' => 'Rojas',
        'identification' => 'V-22334455',
        'email' => 'carlos.rojas@example.com',
        'password' => 'Password123',
        'password_confirmation' => 'Password123',
        'specialty' => [
            'name' => 'Pediatría',
            'identification' => [
                'medic_society' => 'SMP-100',
                'medic_registration' => '7654321',
            ],
        ],
    ]);

    $response->assertStatus(201);
    $user = User::where('email', 'carlos.rojas@example.com')->firstOrFail();
    expect($user->email_verified_at)->toBeNull();
    expect($user->medic_verified_at)->toBeNull();
    expect($user->certificate_path)->toBeNull();

    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($user->specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $validPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/prescriptions/{$prescription->id}/finish", [
            'signature' => $validPngBase64,
        ])
        ->assertForbidden();
});

test('file storage response enforces nosniff and sandbox csp headers and specialty store avoids duplicates', function () {
    Storage::fake('local');
    Storage::disk('local')->put('patients/1/sample.png', 'png-bytes');

    $file = new File([
        'location' => 'local',
        'path' => 'patients/1/sample.png',
        'filename' => 'sample.png',
        'mime_type' => 'image/png',
    ]);

    $response = app(FileStorageService::class)->response($file);
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect($response->headers->get('Content-Security-Policy'))->toContain('sandbox');

    $this->seed(RoleSeeder::class);
    $medic = User::factory()->create();
    $medic->assignRole('medic');

    $payload = [
        'name' => 'Cardiología',
        'identification' => [
            'medic_society' => 'CARD-10',
            'medic_registration' => '1122334',
        ],
    ];

    $this->actingAs($medic, 'sanctum')->postJson('/api/specialty', $payload)->assertSuccessful();
    $this->actingAs($medic, 'sanctum')->postJson('/api/specialty', [
        'name' => 'Cardiología Clínica',
        'identification' => [
            'medic_society' => 'CARD-10',
            'medic_registration' => '1122334',
        ],
    ])->assertSuccessful();

    expect(Specialty::where('user_id', $medic->id)->count())->toBe(1);
});
