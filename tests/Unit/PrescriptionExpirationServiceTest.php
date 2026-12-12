<?php

use App\Models\Medicament;
use App\Models\Prescription;
use App\Services\Prescription\PrescriptionExpirationService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

uses(TestCase::class);

test('calculates default expiration days when prescription has no special medicaments', function () {
    config()->set('custom.prescription.expiration_days', [
        'default' => 30,
        'Antibiotico' => 7,
    ]);

    $service = new PrescriptionExpirationService;
    $prescription = new Prescription;
    $prescription->setRelation('medicaments', collect());

    $now = Carbon::parse('2026-09-06 10:00:00');
    Carbon::setTestNow($now);

    $result = $service->calculateExpiration($prescription);

    expect($result['days'])->toBe(30)
        ->and($result['expires_at']->toDateString())->toBe($now->copy()->addDays(30)->toDateString())
        ->and($result['expires_at']->format('H:i:s'))->toBe('23:59:59');
});

test('calculates specific expiration days based on medicament group and picks minimum days', function () {
    config()->set('custom.prescription.expiration_days', [
        'default' => 30,
        'Antibiotico' => 7,
        'Ansiolitico' => 0,
    ]);

    $service = new PrescriptionExpirationService;
    $prescription = new Prescription;

    $antibiotic = new Medicament;
    $antibiotic->type = 'Tabletas';
    $antibiotic->group = 'Antibiótico Betalactámico';
    $antibiotic->is_controlled_substance = false;

    $prescription->setRelation('medicaments', collect([$antibiotic]));

    $now = Carbon::parse('2026-09-06 10:00:00');
    Carbon::setTestNow($now);

    $result = $service->calculateExpiration($prescription);

    expect($result['days'])->toBe(7)
        ->and($result['expires_at']->toDateString())->toBe($now->copy()->addDays(7)->toDateString())
        ->and($result['expires_at']->format('H:i:s'))->toBe('23:59:59');

    $controlled = new Medicament;
    $controlled->type = 'Tabletas';
    $controlled->group = 'Ansiolítico';
    $controlled->is_controlled_substance = true;

    $prescription->setRelation('medicaments', collect([$antibiotic, $controlled]));

    $minResult = $service->calculateExpiration($prescription);

    expect($minResult['days'])->toBe(0)
        ->and($minResult['expires_at']->toDateString())->toBe($now->toDateString())
        ->and($minResult['expires_at']->format('H:i:s'))->toBe('23:59:59');
});
