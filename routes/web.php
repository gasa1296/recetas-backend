<?php

use App\Http\Controllers\PublicPrescriptionController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => view('welcome_portal'))->name('home');

Route::get('/public/prescriptions/{prescription}', [PublicPrescriptionController::class, 'show'])
    ->name('public.prescription.show')
    ->middleware('throttle:60,1');

Route::post('/public/prescriptions/{prescription}/unlock', [PublicPrescriptionController::class, 'unlock'])
    ->name('public.prescription.unlock')
    ->middleware('throttle:5,15');

Route::post('/public/prescriptions/{prescription}/dispense', [PublicPrescriptionController::class, 'dispense'])
    ->name('public.prescription.dispense')
    ->middleware(['auth:web,sanctum', 'throttle:30,1']);
