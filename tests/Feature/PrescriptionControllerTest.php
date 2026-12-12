<?php

use App\Models\Medicament;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Room;
use App\Models\Specialty;
use App\Models\User;
use App\Notifications\PrescriptionReadyNotification;
use App\Services\CertificateService;
use App\Services\Media\FileStorageService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| PrescriptionController
|--------------------------------------------------------------------------
| GET    /api/prescriptions               -> auth:sanctum (SearchRequest)
| POST   /api/prescriptions               -> auth:sanctum (PrescriptionRequest)
| GET    /api/prescriptions/{id}          -> auth:sanctum
| PUT    /api/prescriptions/{id}          -> auth:sanctum (PrescriptionRequest)
| DELETE /api/prescriptions/{id}          -> auth:sanctum
| POST   /api/prescriptions/{id}/finish   -> auth:sanctum
*/

dataset('invalid_prescription_payloads', [
    'missing patient_id' => [
        ['specialty_id' => 1, 'room_id' => 1],
        ['patient_id'],
    ],
    'missing room_id' => [
        ['specialty_id' => 1, 'patient_id' => 1],
        ['room_id'],
    ],
    'missing specialty_id' => [
        ['patient_id' => 1, 'room_id' => 1],
        ['specialty_id'],
    ],
    'non-existent room_id' => [
        ['specialty_id' => 1, 'patient_id' => 1, 'room_id' => 999999],
        ['room_id'],
    ],
    'non-existent patient_id' => [
        ['specialty_id' => 1, 'patient_id' => 999999, 'room_id' => 1],
        ['patient_id'],
    ],
    'non-existent specialty_id' => [
        ['specialty_id' => 999999, 'patient_id' => 1, 'room_id' => 1],
        ['patient_id'],
    ],
    'negative temp' => [
        ['specialty_id' => 1, 'patient_id' => 1, 'room_id' => 1, 'temp' => -1],
        ['temp'],
    ],
    'medicament without dosage' => [
        ['specialty_id' => 1, 'patient_id' => 1, 'room_id' => 1, 'medicaments' => [
            ['id' => 1, 'frequency' => '8h', 'duration' => '5d', 'medicament_quantity' => 1, 'medicament_quantity_letters' => 'one'],
        ]],
        ['medicaments.1.dosage'],
    ],
]);

test('prescriptions index requires authentication', function () {
    $response = $this->getJson('/api/prescriptions');

    $response->assertStatus(401);
});

test('prescriptions index rejects invalid search query', function () {
    $response = $this->actingAs(User::factory()->hasSpecialty()->create(), 'sanctum')
        ->getJson('/api/prescriptions?search='.str_repeat('a', 256));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['search']);
});

test('prescriptions index returns only the authenticated user prescriptions', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    Prescription::factory()->count(3)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create();
    Prescription::factory()->count(2)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($other)
        ->create();

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/prescriptions');

    $response->assertSuccessful()
        ->assertJsonStructure([
            'message',
            'success',
            'data' => [
                '*' => [
                    'id',
                    'user_id',
                    'patient_id',
                    'room_id',
                    'specialty_id',
                    'temp',
                    'weight',
                    'height',
                    'pressure',
                    'saturation',
                    'ppm',
                    'allergy',
                    'diagnostic',
                    'diet',
                    'comments',
                    'status',
                    'pretty_status',
                ],
            ],
        ])
        ->assertJsonCount(3, 'data');
});

test('prescriptions index filters by description when search is provided', function () {
    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['diagnostic' => 'flu']);
    Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['diagnostic' => 'migraine']);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/prescriptions?search=flu');

    $response->assertSuccessful()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.diagnostic', 'flu');
});

test('prescriptions store requires authentication', function () {
    $payload = [
        'patient_id' => 1,
        'room_id' => 1,
        'specialty_id' => 1,
    ];

    $response = $this->postJson('/api/prescriptions', $payload);

    $response->assertStatus(401);
});

test('prescriptions store rejects invalid request structure', function (array $payload, array $errors) {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions', $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors($errors);
})->with('invalid_prescription_payloads');

test('prescriptions store creates a prescription with valid request structure', function () {
    $user = User::factory()->create();
    $patient = Patient::factory()->for($user)->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    $medicament = Medicament::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions', [
            'temp' => 37.0,
            'weight' => 70,
            'height' => 175,
            'pressure' => 120,
            'saturation' => 98,
            'ppm' => 75,
            'allergy' => 'None',
            'diagnostic' => 'Common cold',
            'diet' => 'Normal',
            'comments' => 'Rest',
            'room_id' => $room->id,
            'patient_id' => $patient->id,
            'specialty_id' => $specialty->id,
            'medicaments' => [
                [
                    'id' => $medicament->id,
                    'dosage' => '500mg',
                    'frequency' => '8h',
                    'duration' => '5d',
                    'medicament_quantity' => 10,
                    'medicament_quantity_letters' => 'ten',
                ],
            ],
        ]);
    $response->assertSuccessful()
        ->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'id',
                'user_id',
                'patient_id',
                'room_id',
                'specialty_id',
                'temp',
                'weight',
                'height',
                'pressure',
                'saturation',
                'ppm',
                'allergy',
                'diagnostic',
                'diet',
                'comments',
                'room' => ['id', 'name', 'zip', 'address', 'phone'],
                'specialty' => ['name', 'identification'],
                'patient' => ['id', 'first_name', 'last_name', 'identification', 'email', 'phone', 'birth_date'],
                'medicaments' => [
                    '*' => [
                        'id',
                        'active_ingredient',
                        'type',
                        'group',
                        'dosage',
                        'frequency',
                        'duration',
                        'medicament_quantity',
                        'medicament_quantity_letters',
                    ],
                ],
                'status',
                'pretty_status',
            ],
        ])
        ->assertJsonPath('data.diagnostic', 'Common cold')
        ->assertJsonPath('data.status', config('custom.prescription.status_keys.draft'))
        ->assertJsonPath('data.pretty_status', config('custom.prescription.status.0'))
        ->assertJsonPath('data.user_id', $user->id)
        ->assertJsonPath('data.room.id', $room->id)
        ->assertJsonPath('data.specialty.name', $specialty->name)
        ->assertJsonPath('data.specialty.identification', $specialty->identification)
        ->assertJsonPath('data.patient.id', $patient->id)
        ->assertJsonPath('data.medicaments.0.dosage', '500mg');

    $this->assertDatabaseHas('prescriptions', [
        'user_id' => $user->id,
        'patient_id' => $patient->id,
        'room_id' => $room->id,
        'specialty_id' => $specialty->id,
        'diagnostic' => 'Common cold',
    ]);
});

test('prescriptions show requires authentication', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $response = $this->getJson('/api/prescriptions/'.$prescription->id);

    $response->assertStatus(401);
});

test('prescriptions show returns 404 for prescription not owned by user', function () {
    $user = User::factory()->create();
    $stranger = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $response = $this->actingAs($stranger, 'sanctum')
        ->getJson('/api/prescriptions/'.$prescription->id);

    $response->assertNotFound();
});

test('prescriptions show returns the requested prescription with full relations', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $medicament = Medicament::factory()->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);
    $prescription->medicaments()->attach($medicament->id, [
        'dosage' => '500mg',
        'frequency' => '8h',
        'duration' => '5d',
        'medicament_quantity' => '10',
        'medicament_quantity_letters' => 'ten',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/prescriptions/'.$prescription->id);

    $response->assertSuccessful()
        ->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'id',
                'user_id',
                'patient_id',
                'room_id',
                'specialty_id',
                'temp',
                'weight',
                'height',
                'pressure',
                'saturation',
                'ppm',
                'allergy',
                'diagnostic',
                'diet',
                'comments',
                'room' => ['id', 'name', 'zip', 'address', 'phone'],
                'specialty' => ['name', 'identification'],
                'patient' => ['id', 'first_name', 'last_name', 'identification', 'email', 'phone', 'birth_date'],
                'medicaments' => [
                    '*' => [
                        'id',
                        'active_ingredient',
                        'type',
                        'group',
                        'dosage',
                        'frequency',
                        'duration',
                        'medicament_quantity',
                        'medicament_quantity_letters',
                    ],
                ],
                'status',
                'pretty_status',
            ],
        ])
        ->assertJsonPath('data.id', $prescription->id)
        ->assertJsonPath('data.user_id', $user->id)
        ->assertJsonPath('data.patient.id', $patient->id)
        ->assertJsonPath('data.specialty.name', $specialty->name)
        ->assertJsonPath('data.specialty.identification', $specialty->identification)
        ->assertJsonPath('data.room.id', $room->id);

});

test('prescriptions update requires authentication', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $response = $this->putJson('/api/prescriptions/'.$prescription->id, [
        'patient_id' => 1,
        'room_id' => 1,
    ]);

    $response->assertStatus(401);
});

test('prescriptions update rejects invalid request structure', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/prescriptions/'.$prescription->id, [
            'patient_id' => null,
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['patient_id']);
});

test('prescriptions update only allows editing draft prescriptions', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.active')]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/prescriptions/'.$prescription->id, [
            'patient_id' => $patient->id,
            'room_id' => $room->id,
            'specialty_id' => $specialty->id,
        ]);

    $response->assertNotFound();
});

test('prescriptions update modifies the prescription with valid request structure', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/prescriptions/'.$prescription->id, [
            'patient_id' => $patient->id,
            'room_id' => $room->id,
            'specialty_id' => $specialty->id,
            'diagnostic' => 'Updated',
        ]);

    $response->assertSuccessful()
        ->assertJsonPath('data.id', $prescription->id)
        ->assertJsonPath('data.diagnostic', 'Updated');

    $this->assertDatabaseHas('prescriptions', [
        'id' => $prescription->id,
        'diagnostic' => 'Updated',
    ]);
});

test('prescriptions destroy requires authentication', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $response = $this->deleteJson('/api/prescriptions/'.$prescription->id);

    $response->assertStatus(401);
});

test('prescriptions destroy only allows removing draft prescriptions', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.active')]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson('/api/prescriptions/'.$prescription->id);

    $response->assertNotFound();
});

test('prescriptions destroy soft deletes a draft prescription', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson('/api/prescriptions/'.$prescription->id);

    $response->assertSuccessful()
        ->assertJsonStructure(['success', 'message', 'data']);

    $this->assertSoftDeleted('prescriptions', [
        'id' => $prescription->id,
    ]);
});

test('prescriptions finish requires authentication', function () {
    $validPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    $response = $this->postJson('/api/prescriptions/1/finish', [
        'signature' => $validPngBase64,
    ]);

    $response->assertStatus(401);
});

test('prescriptions finish rejects missing signature', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions/'.$prescription->id.'/finish', []);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['signature']);
});

test('prescriptions finish only allows drafting prescriptions', function () {
    $user = User::factory()->create();
    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.active')]);

    $validPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions/'.$prescription->id.'/finish', [
            'signature' => $validPngBase64,
        ]);

    $response->assertNotFound();
});

test('prescriptions finish generates signed pdf and activates prescription', function () {
    $user = User::factory()->create();
    $cert = app(CertificateService::class)->generateForUser($user);
    $user->forceFill([
        'certificate_path' => $cert['certificate_path'],
        'certificate_key_path' => $cert['key_path'],
        'certificate_expires_at' => $cert['expires_at'],
    ])->save();

    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $validPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions/'.$prescription->id.'/finish', [
            'signature' => $validPngBase64,
        ]);

    $response->assertSuccessful()
        ->assertJsonStructure(['success', 'message']);

    $this->assertDatabaseHas('prescriptions', [
        'id' => $prescription->id,
        'status' => config('custom.prescription.status_keys.active'),
    ]);

    $this->assertDatabaseHas('files', [
        'model_id' => $prescription->id,
        'model_type' => Prescription::class,
        'type' => 'signed',
    ]);

    $signedFile = $prescription->files()->where('type', 'signed')->first();
    expect($signedFile)->not->toBeNull();
    $pdfPath = Storage::disk('local')->path($signedFile->path);
    expect(file_exists($pdfPath))->toBeTrue();

    exec('which pdfsig', $whichOut, $whichRet);
    if ($whichRet === 0) {
        $pdfsigOutput = shell_exec('pdfsig '.escapeshellarg($pdfPath));
        expect($pdfsigOutput)
            ->toContain('Signature is Valid')
            ->not->toContain('Digest Mismatch')
            ->not->toContain('Syntax Error');
    }
});

test('prescriptions finish uses default certificate when user has no certificate and fallback is enabled', function () {
    config(['custom.prescription.signature.allow_fallback_certificate' => true]);

    $user = User::factory()->create([
        'certificate_path' => null,
        'certificate_key_path' => null,
    ]);
    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $validPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions/'.$prescription->id.'/finish', [
            'signature' => $validPngBase64,
        ]);

    $response->assertSuccessful()
        ->assertJsonStructure(['success', 'message']);

    $this->assertDatabaseHas('prescriptions', [
        'id' => $prescription->id,
        'status' => config('custom.prescription.status_keys.active'),
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'prescription.fallback_signature_used',
        'auditable_id' => $user->id,
    ]);
});

test('prescriptions finish can use saved signature from user profile without providing signature in payload', function () {
    $validPngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    $user = User::factory()->create([
        'saved_signature' => $validPngBase64,
    ]);
    $cert = app(CertificateService::class)->generateForUser($user);
    $user->forceFill([
        'certificate_path' => $cert['certificate_path'],
        'certificate_key_path' => $cert['key_path'],
        'certificate_expires_at' => $cert['expires_at'],
    ])->save();

    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions/'.$prescription->id.'/finish', []);

    $response->assertSuccessful()
        ->assertJsonStructure(['success', 'message']);

    $this->assertDatabaseHas('prescriptions', [
        'id' => $prescription->id,
        'status' => config('custom.prescription.status_keys.active'),
    ]);
});

test('prescriptions finish can persist new signature to profile when save_signature is true', function () {
    $user = User::factory()->create(['saved_signature' => null]);
    $cert = app(CertificateService::class)->generateForUser($user);
    $user->forceFill([
        'certificate_path' => $cert['certificate_path'],
        'certificate_key_path' => $cert['key_path'],
        'certificate_expires_at' => $cert['expires_at'],
    ])->save();

    $room = Room::factory()->for($user)->create();
    $patient = Patient::factory()->create();
    $specialty = Specialty::factory()->for($user)->create();
    $prescription = Prescription::factory()
        ->for($user)
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->create(['status' => config('custom.prescription.status_keys.draft')]);

    $newSig = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions/'.$prescription->id.'/finish', [
            'signature' => $newSig,
            'save_signature' => true,
        ]);

    $response->assertSuccessful();
    expect($user->fresh()->saved_signature)->toBe($newSig);
});

test('user has valid certificate returns true when certificate exists and is not expired', function () {
    $user = User::factory()->create([
        'certificate_path' => 'test-cert.pem',
        'certificate_key_path' => 'test-key.pem',
        'certificate_expires_at' => now()->addYear(),
    ]);

    // Mock storage to return true for file existence
    Storage::fake('local');
    Storage::disk('local')->put('test-cert.pem', 'test-cert-content');
    Storage::disk('local')->put('test-key.pem', 'test-key-content');

    expect($user->hasValidCertificate())->toBeTrue();
});

test('user has valid certificate returns false when certificate is expired', function () {
    $user = User::factory()->create([
        'certificate_path' => 'test-cert.pem',
        'certificate_key_path' => 'test-key.pem',
        'certificate_expires_at' => now()->subYear(),
    ]);

    Storage::fake('local');
    Storage::disk('local')->put('test-cert.pem', 'test-cert-content');
    Storage::disk('local')->put('test-key.pem', 'test-key-content');

    expect($user->hasValidCertificate())->toBeFalse();
});

test('user has valid certificate returns false when certificate paths are null', function () {
    $user = User::factory()->create([
        'certificate_path' => null,
        'certificate_key_path' => null,
    ]);

    expect($user->hasValidCertificate())->toBeFalse();
});

test('doctor can null their active prescription', function () {
    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(30),
        ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions/'.$prescription->id.'/null');

    $response->assertSuccessful()
        ->assertJsonPath('data.status', config('custom.prescription.status_keys.nulled'));

    $this->assertDatabaseHas('prescriptions', [
        'id' => $prescription->id,
        'status' => config('custom.prescription.status_keys.nulled'),
    ]);
});

test('doctor cannot null another doctors prescription', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($other)->create();
    $specialty = Specialty::factory()->for($other)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($other)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(30),
        ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions/'.$prescription->id.'/null');

    $response->assertStatus(404);
});

test('doctor cannot null draft prescription', function () {
    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.draft'),
        ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/prescriptions/'.$prescription->id.'/null');

    $response->assertStatus(404);
});

test('public show returns json verification data when requested with accept json', function () {
    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();
    $medicament = Medicament::factory()->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(15),
            'prescription_hash' => 'test-verification-hash-12345',
        ]);

    $prescription->medicaments()->attach($medicament->id, [
        'dosage' => '500mg',
        'frequency' => '8h',
        'duration' => '7d',
        'medicament_quantity' => 21,
        'medicament_quantity_letters' => 'veintiuno',
        'recommended_brand' => 'Amoxil',
    ]);

    $response = $this->getJson('/api/public/prescriptions/test-verification-hash-12345');

    $response->assertSuccessful()
        ->assertJsonPath('data.prescription_hash', 'test-verification-hash-12345')
        ->assertJsonPath('data.is_valid', true)
        ->assertJsonPath('data.medicaments.0.recommended_brand', 'Amoxil');
});

test('public prescription returns pdf when format=pdf query parameter is present and identity is verified', function () {
    Storage::fake('local');

    $user = User::factory()->create();
    $patient = Patient::factory()->create(['identification' => 'V-12345678']);
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(15),
            'prescription_hash' => 'test-pdf-hash-99999',
        ]);

    app(FileStorageService::class)->storePrescriptionPdf($prescription, '%PDF-1.7 dummy pdf content', 'signed');

    $this->get('/api/public/prescriptions/test-pdf-hash-99999?format=pdf')
        ->assertForbidden();

    $unlock = $this->postJson('/api/public/prescriptions/test-pdf-hash-99999/unlock', [
        'verification_code' => '5678',
    ])->assertSuccessful();

    $token = $unlock->json('data.unlock_token');

    $response = $this->withHeader('X-Phi-Unlock-Token', $token)
        ->get('/api/public/prescriptions/test-pdf-hash-99999?format=pdf');

    $response->assertSuccessful();
    expect($response->headers->get('Content-Type'))->toContain('application/pdf');
    expect($response->streamedContent())->toBe('%PDF-1.7 dummy pdf content');
});

test('public prescription returns web verification view for browser / qr scan', function () {
    Storage::fake('local');

    $user = User::factory()->create([
        'first_name' => 'Gregory',
        'last_name' => 'House',
        'identification' => 'DOC-12345',
    ]);
    $patient = Patient::factory()->create([
        'first_name' => 'John',
        'last_name' => 'Doe',
        'identification' => 'V-99887766',
    ]);
    $room = Room::factory()->for($user)->create(['name' => 'Consultorio 101']);
    $specialty = Specialty::factory()->for($user)->create(['name' => 'Diagnóstico']);

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(15),
            'prescription_hash' => 'test-web-view-hash-999',
        ]);

    app(FileStorageService::class)->storePrescriptionPdf($prescription, '%PDF-1.7 dummy pdf content', 'signed');

    $response = $this->get('/public/prescriptions/test-web-view-hash-999', [
        'Accept' => 'text/html',
    ]);

    $response->assertSuccessful();
    expect($response->headers->get('Content-Type'))->toContain('text/html');
    $response->assertSee('Portal Oficial de Verificación')
        ->assertSee('Gregory House')
        ->assertSee('J*** D***')
        ->assertDontSee('John Doe')
        ->assertSee('test-web-view-hash-999')
        ->assertSee('Prescripción Médica Válida y Vigente');

    $postUnlock = $this->post('/public/prescriptions/test-web-view-hash-999/unlock', [
        'verification_code' => '7766',
    ]);
    $postUnlock->assertRedirect('/public/prescriptions/test-web-view-hash-999');

    $unlockedResponse = $this->get('/public/prescriptions/test-web-view-hash-999', [
        'Accept' => 'text/html',
    ]);

    $unlockedResponse->assertSuccessful()
        ->assertSee('John Doe');
});

test('public prescription works on web route without api prefix', function () {
    Storage::fake('local');

    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(15),
            'prescription_hash' => 'test-web-route-hash',
        ]);

    $response = $this->get('/public/prescriptions/test-web-route-hash');

    $response->assertSuccessful();
    expect($response->headers->get('Content-Type'))->toContain('text/html');
    $response->assertSee('Portal Oficial de Verificación');
});

test('public prescription returns json when format=json query parameter is present', function () {
    Storage::fake('local');

    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(15),
            'prescription_hash' => 'test-json-query-hash-123',
        ]);

    app(FileStorageService::class)->storePrescriptionPdf($prescription, '%PDF-1.7 dummy pdf content', 'signed');

    $response = $this->getJson('/api/public/prescriptions/test-json-query-hash-123?format=json');

    $response->assertSuccessful()
        ->assertJsonPath('data.prescription_hash', 'test-json-query-hash-123')
        ->assertJsonPath('data.is_valid', true);
});

test('public dispense endpoint requires authentication', function () {
    $response = $this->postJson('/api/public/prescriptions/test-dispense-hash-123/dispense', [
        'mode' => 'full',
    ]);

    $response->assertUnauthorized();
});

test('public dispense endpoint rejects unauthorized users without farmacia or admin role', function () {
    $this->seed(RoleSeeder::class);
    $medic = User::factory()->create();
    $medic->assignRole('medic');

    $response = $this->actingAs($medic, 'sanctum')
        ->postJson('/api/public/prescriptions/test-dispense-hash-123/dispense', [
            'mode' => 'full',
        ]);

    $response->assertForbidden();
});

test('public dispense marks active prescription as dispensed when authenticated as farmacia', function () {
    $this->seed(RoleSeeder::class);
    $pharmacy = User::factory()->create();
    $pharmacy->assignRole('farmacia');

    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(15),
            'prescription_hash' => 'test-dispense-hash-123',
        ]);

    $response = $this->actingAs($pharmacy, 'sanctum')
        ->postJson('/api/public/prescriptions/test-dispense-hash-123/dispense', [
            'mode' => 'full',
        ]);

    $response->assertSuccessful()
        ->assertJsonPath('data.status', config('custom.prescription.status_keys.fully_dispensed'))
        ->assertJsonPath('data.dispensed_by_id', $pharmacy->id);

    $this->assertDatabaseHas('prescriptions', [
        'id' => $prescription->id,
        'status' => config('custom.prescription.status_keys.fully_dispensed'),
        'dispensed_by_id' => $pharmacy->id,
    ]);

    $this->assertNotNull($prescription->fresh()->dispensed_at);
});

test('public dispense allows admin role to dispense', function () {
    $this->seed(RoleSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(15),
            'prescription_hash' => 'test-dispense-admin-hash',
        ]);

    $response = $this->actingAs($admin, 'sanctum')
        ->postJson('/api/public/prescriptions/test-dispense-admin-hash/dispense', [
            'mode' => 'full',
        ]);

    $response->assertSuccessful()
        ->assertJsonPath('data.status', config('custom.prescription.status_keys.fully_dispensed'))
        ->assertJsonPath('data.dispensed_by_id', $admin->id);
});

test('public dispense can mark active prescription as partially dispensed', function () {
    $this->seed(RoleSeeder::class);
    $pharmacy = User::factory()->create();
    $pharmacy->assignRole('farmacia');

    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.active'),
            'expires_at' => now()->addDays(15),
            'prescription_hash' => 'test-dispense-partial-hash',
        ]);

    $response = $this->actingAs($pharmacy, 'sanctum')
        ->postJson('/api/public/prescriptions/test-dispense-partial-hash/dispense', [
            'mode' => 'partial',
        ]);

    $response->assertSuccessful()
        ->assertJsonPath('data.status', config('custom.prescription.status_keys.partially_dispensed'))
        ->assertJsonPath('data.dispensed_by_id', $pharmacy->id);
});

test('public dispense rejects prescription that is already nulled', function () {
    $this->seed(RoleSeeder::class);
    $pharmacy = User::factory()->create();
    $pharmacy->assignRole('farmacia');

    $user = User::factory()->create();
    $patient = Patient::factory()->create();
    $room = Room::factory()->for($user)->create();
    $specialty = Specialty::factory()->for($user)->create();

    $prescription = Prescription::factory()
        ->for($patient, 'patient')
        ->for($room, 'room')
        ->for($specialty, 'specialty')
        ->for($user)
        ->create([
            'status' => config('custom.prescription.status_keys.nulled'),
            'expires_at' => now()->addDays(15),
            'prescription_hash' => 'test-dispense-nulled-hash',
        ]);

    $response = $this->actingAs($pharmacy, 'sanctum')
        ->postJson('/api/public/prescriptions/test-dispense-nulled-hash/dispense');

    $response->assertStatus(422);
});

test('prescriptions resend requires authentication', function () {
    $response = $this->postJson('/api/prescriptions/1/resend');
    $response->assertUnauthorized();
});

test('prescriptions resend rejects prescription not owned by doctor', function () {
    $doctor1 = User::factory()->create();
    $doctor2 = User::factory()->create();
    $room = Room::factory()->for($doctor1)->create();
    $specialty = Specialty::factory()->for($doctor1)->create();
    $patient = Patient::factory()->for($doctor1)->create(['email' => 'patient@example.com']);
    $prescription = Prescription::factory()->for($doctor1)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
    ]);

    $this->actingAs($doctor2, 'sanctum')
        ->postJson("/api/prescriptions/{$prescription->id}/resend")
        ->assertNotFound();
});

test('prescriptions resend rejects draft prescriptions', function () {
    $doctor = User::factory()->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();
    $patient = Patient::factory()->for($doctor)->create(['email' => 'patient@example.com']);
    $prescription = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.draft'),
    ]);

    $this->actingAs($doctor, 'sanctum')
        ->postJson("/api/prescriptions/{$prescription->id}/resend")
        ->assertStatus(422);
});

test('prescriptions resend rejects patient without email', function () {
    $doctor = User::factory()->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();
    $patient = Patient::factory()->for($doctor)->create(['email' => null]);
    $prescription = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
    ]);

    $this->actingAs($doctor, 'sanctum')
        ->postJson("/api/prescriptions/{$prescription->id}/resend")
        ->assertStatus(422);
});

test('prescriptions resend sends notification to patient for active prescription', function () {
    Notification::fake();

    $doctor = User::factory()->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();
    $patient = Patient::factory()->for($doctor)->create(['email' => 'patient@example.com']);
    $prescription = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create([
        'status' => config('custom.prescription.status_keys.active'),
    ]);

    $response = $this->actingAs($doctor, 'sanctum')
        ->postJson("/api/prescriptions/{$prescription->id}/resend");

    $response->assertSuccessful()
        ->assertJsonPath('success', true);

    Notification::assertSentTo(
        $patient,
        PrescriptionReadyNotification::class
    );
});

test('prescription ready notification attaches file from cloud storage disk', function () {
    Storage::fake('s3');

    $doctor = User::factory()->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();
    $patient = Patient::factory()->for($doctor)->create(['email' => 'patient@example.com']);
    $prescription = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create();

    Storage::disk('s3')->put('2026/09/sample.pdf', '%PDF-1.4 test content');

    $prescription->files()->create([
        'path' => '2026/09/sample.pdf',
        'type' => 'signed',
        'location' => 's3',
        'filename' => 'sample.pdf',
    ]);

    $prescription->load('signed_file');

    $notification = new PrescriptionReadyNotification($prescription);
    $mailMessage = $notification->toMail($patient);

    expect($mailMessage->rawAttachments)->toHaveCount(1);
    expect($mailMessage->rawAttachments[0]['data'])->toBe('%PDF-1.4 test content');
    expect($mailMessage->rawAttachments[0]['name'])->toBe('sample.pdf');
});

test('file storage storePrescriptionPdf saves to configured default disk', function () {
    Storage::fake('s3');
    config(['filesystems.default' => 's3']);

    $doctor = User::factory()->create();
    $room = Room::factory()->for($doctor)->create();
    $specialty = Specialty::factory()->for($doctor)->create();
    $patient = Patient::factory()->for($doctor)->create();
    $prescription = Prescription::factory()->for($doctor)->for($patient, 'patient')->for($room, 'room')->for($specialty, 'specialty')->create();

    app(FileStorageService::class)->storePrescriptionPdf($prescription, '%PDF-1.4 fake binary', 'signed');

    $file = $prescription->fresh()->signed_file;
    expect($file)->not->toBeNull();
    expect($file->location)->toBe('s3');
    Storage::disk('s3')->assertExists($file->path);
});
