<?php

use App\Models\Examination;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\PrescriptionTemplate;
use App\Models\Room;
use App\Models\Specialty;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

it('serves the official CreaMed lookup portal on home route instead of empty SPA', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('Verificación Institucional de Récipes')
        ->assertSee('/farmacia')
        ->assertSee('/admin');
});

it('grants pharmacy panel access to farmacia and admin while isolating admin panel', function () {
    $farmacia = User::factory()->create();
    $farmacia->assignRole('farmacia');

    $medic = User::factory()->create();
    $medic->assignRole('medic');

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $adminPanel = Filament::getPanel('admin');
    $pharmacyPanel = Filament::getPanel('pharmacy');

    expect($farmacia->canAccessPanel($pharmacyPanel))->toBeTrue();
    expect($farmacia->canAccessPanel($adminPanel))->toBeFalse();

    expect($medic->canAccessPanel($pharmacyPanel))->toBeFalse();
    expect($medic->canAccessPanel($adminPanel))->toBeFalse();

    expect($admin->canAccessPanel($pharmacyPanel))->toBeTrue();
    expect($admin->canAccessPanel($adminPanel))->toBeTrue();
});

it('enforces room, specialty, prescription template and examination policies strictly', function () {
    $medicA = User::factory()->create();
    $medicA->assignRole('medic');

    $medicB = User::factory()->create();
    $medicB->assignRole('medic');

    $farmacia = User::factory()->create();
    $farmacia->assignRole('farmacia');

    $roleless = User::factory()->create();

    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $room = Room::factory()->for($medicA)->create();
    $patient = Patient::factory()->for($medicA)->create();
    $template = PrescriptionTemplate::factory()->for($medicA)->create();
    $exam = Examination::factory()->create([
        'user_id' => $medicA->id,
        'patient_id' => $patient->id,
    ]);

    expect($medicA->can('update', $room))->toBeTrue();
    expect($medicB->can('update', $room))->toBeFalse();
    expect($admin->can('update', $room))->toBeTrue();
    expect($farmacia->can('create', Room::class))->toBeFalse();
    expect($roleless->can('viewAny', Room::class))->toBeFalse();

    expect($medicA->can('delete', $template))->toBeTrue();
    expect($medicB->can('delete', $template))->toBeFalse();
    expect($admin->can('delete', $template))->toBeTrue();

    expect($medicA->can('view', $exam))->toBeTrue();
    expect($medicB->can('view', $exam))->toBeFalse();
    expect($admin->can('view', $exam))->toBeTrue();

    $this->actingAs($roleless, 'sanctum')
        ->getJson('/api/rooms')
        ->assertForbidden();

    $this->actingAs($farmacia, 'sanctum')
        ->getJson('/api/prescription-templates')
        ->assertForbidden();
});

it('allows admin to list all doctors prescriptions, patients, and global analytics', function () {
    $medicA = User::factory()->create();
    $medicA->assignRole('medic');
    $medicB = User::factory()->create();
    $medicB->assignRole('medic');
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $patientA = Patient::factory()->for($medicA)->create(['first_name' => 'PacienteUno']);
    $patientB = Patient::factory()->for($medicB)->create(['first_name' => 'PacienteDos']);
    $roomA = Room::factory()->for($medicA)->create();
    $roomB = Room::factory()->for($medicB)->create();
    $specA = Specialty::factory()->for($medicA)->create();
    $specB = Specialty::factory()->for($medicB)->create();

    Prescription::factory()->for($medicA)->for($patientA, 'patient')->for($roomA, 'room')->for($specA, 'specialty')->create(['diagnostic' => 'Dx Medic A']);
    Prescription::factory()->for($medicB)->for($patientB, 'patient')->for($roomB, 'room')->for($specB, 'specialty')->create(['diagnostic' => 'Dx Medic B']);

    $this->actingAs($medicA, 'sanctum')
        ->getJson('/api/patients')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/patients')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/prescriptions')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/statistics/overview')
        ->assertOk()
        ->assertJsonPath('data.total_prescriptions', 2);
});
