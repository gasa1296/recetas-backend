<?php

use App\Models\Specialty;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| ProfileController
|--------------------------------------------------------------------------
| GET    /api/profile -> auth:sanctum
| PUT    /api/profile -> auth:sanctum (ProfileRequest)
| DELETE /api/profile -> auth:sanctum
*/

dataset('invalid_profile_payloads', [
    'missing first_name' => [
        ['last_name' => 'Doe'],
        ['first_name'],
    ],
    'missing last_name' => [
        ['first_name' => 'John'],
        ['last_name'],
    ],
    'password without confirmation' => [
        ['first_name' => 'John', 'last_name' => 'Doe', 'password' => 'newpass1'],
        ['password'],
    ],
    'phone not array' => [
        ['first_name' => 'John', 'last_name' => 'Doe', 'phone' => 'string'],
        ['phone'],
    ],
]);

test('profile index requires authentication', function () {
    $response = $this->getJson('/api/profile');

    $response->assertStatus(401);
});

test('profile index returns the authenticated user profile', function () {
    $user = User::factory()->create([
        'first_name' => 'John',
        'last_name' => 'Doe',
        'email' => 'john@example.com',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/profile');

    $response->assertSuccessful()
        ->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'first_name',
                'last_name',
                'identification',
                'phone',
                'email',
                'rooms',
                'specialty',
            ],
        ])
        ->assertJsonPath('data.first_name', 'John')
        ->assertJsonPath('data.last_name', 'Doe')
        ->assertJsonPath('data.email', 'john@example.com');
});

test('profile update requires authentication', function () {
    $response = $this->putJson('/api/profile', [
        'first_name' => 'John',
        'last_name' => 'Doe',
    ]);

    $response->assertStatus(401);
});

test('profile update rejects invalid request structure', function (array $payload, array $errors) {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors($errors);
})->with('invalid_profile_payloads');

test('profile update modifies the user with valid request structure', function () {
    $user = User::factory()->create(['first_name' => 'Old']);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'first_name' => 'New',
            'last_name' => 'Name',
        ]);

    $response->assertSuccessful()
        ->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'first_name',
                'last_name',
                'identification',
                'phone',
                'email',
                'rooms',
                'specialty',
            ],
        ])
        ->assertJsonPath('data.first_name', 'New')
        ->assertJsonPath('data.last_name', 'Name');

    $this->assertDatabaseHas('users', [
        'id' => $user->id,
        'first_name' => 'New',
        'last_name' => 'Name',
    ]);
});

test('profile update persists password when confirmation matches', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'current_password' => 'password',
            'password' => 'newpass1',
            'password_confirmation' => 'newpass1',
        ]);

    $response->assertSuccessful();
});

test('profile destroy requires authentication', function () {
    $response = $this->deleteJson('/api/profile');

    $response->assertStatus(401);
});

test('profile destroy soft deletes the authenticated user', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson('/api/profile', ['current_password' => 'password']);

    $response->assertSuccessful()
        ->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'first_name',
                'last_name',
                'identification',
                'phone',
                'email',
                'rooms',
                'specialty',
            ],
        ]);

    $this->assertSoftDeleted('users', [
        'id' => $user->id,
    ]);
});

test('profile update creates specialty when provided', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'specialty' => [
                'name' => 'Cardiology',
                'identification' => [
                    'medic_society' => 'CARD-001',
                    'medic_registration' => '1234567',
                ],
            ],
        ]);

    $response->assertSuccessful()
        ->assertJsonPath('data.specialty.name', 'Cardiology')
        ->assertJsonPath('data.specialty.identification', [
            'medic_society' => 'CARD-001',
            'medic_registration' => '1234567',
        ]);

    $this->assertDatabaseHas('specialties', [
        'user_id' => $user->id,
        'name' => 'Cardiology',
        'identification' => json_encode([
            'medic_society' => 'CARD-001',
            'medic_registration' => '1234567',
        ]),
    ]);
});

test('profile update updates existing specialty', function () {
    $user = User::factory()->create();
    $specialty = Specialty::factory()->create(['user_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'specialty' => [
                'name' => 'Updated Specialty',
                'identification' => [
                    'medic_society' => 'UPD-001',
                    'medic_registration' => '1234567',
                ],
            ],
        ]);

    $response->assertSuccessful()
        ->assertJsonPath('data.specialty.name', 'Updated Specialty')
        ->assertJsonPath('data.specialty.identification', [
            'medic_society' => 'UPD-001',
            'medic_registration' => '1234567',
        ]);

    $this->assertDatabaseHas('specialties', [
        'id' => $specialty->id,
        'name' => 'Updated Specialty',
        'identification' => json_encode([
            'medic_society' => 'UPD-001',
            'medic_registration' => '1234567',
        ]),
    ]);
});

test('profile update allows keeping the same specialty identification', function () {
    $user = User::factory()->create();
    $specialty = Specialty::factory()->create([
        'user_id' => $user->id,
        'identification' => 'CARD-001',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'specialty' => [
                'name' => 'Cardiology',
                'identification' => [
                    'medic_society' => 'CARD-001',
                    'medic_registration' => '1234567',
                ],
            ],
        ]);

    $response->assertSuccessful();
});

test('profile update without specialty does not affect existing specialty', function () {
    $user = User::factory()->create();
    Specialty::factory()->create([
        'user_id' => $user->id,
        'name' => 'Original',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'first_name' => 'Updated',
            'last_name' => $user->last_name,
        ]);

    $response->assertSuccessful()
        ->assertJsonPath('data.specialty.name', 'Original');
});

dataset('invalid_specialty_payloads', [
    'specialty name missing' => [
        [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'specialty' => ['identification' => 'CARD-001'],
        ],
        ['specialty.name'],
    ],
    'specialty identification missing' => [
        [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'specialty' => ['name' => 'Cardiology'],
        ],
        ['specialty.identification'],
    ],
]);

test('profile update rejects invalid specialty payload', function (array $payload, array $errors) {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors($errors);
})->with('invalid_specialty_payloads');

test('profile update can save and return signature', function () {
    $user = User::factory()->create();
    $fakeSignature = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    $response = $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'first_name' => 'Doctor',
            'last_name' => 'Test',
            'saved_signature' => $fakeSignature,
        ]);

    $response->assertSuccessful()
        ->assertJsonPath('data.saved_signature', $fakeSignature);

    expect($user->fresh()->saved_signature)->toBe($fakeSignature);

    $indexResponse = $this->actingAs($user, 'sanctum')->getJson('/api/profile');
    $indexResponse->assertSuccessful()
        ->assertJsonPath('data.saved_signature', $fakeSignature);
});
