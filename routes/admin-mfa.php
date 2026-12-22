<?php

use App\Http\Controllers\Admin\AdminMfaController;
use Illuminate\Support\Facades\Route;

// Zweiter Faktor für den Admin-Bereich (22.12.2026). Höchstens fünf Versuche
// pro Minute — sechs Ziffern lassen sich sonst durchprobieren.
Route::get('/einrichten',  [AdminMfaController::class, 'setup'])    ->name('setup');
Route::post('/einrichten', [AdminMfaController::class, 'confirm'])  ->name('confirm')->middleware('throttle:5,1');
Route::get('/notfall-codes', [AdminMfaController::class, 'codes'])  ->name('codes');
Route::get('/',            [AdminMfaController::class, 'challenge'])->name('challenge');
Route::post('/',           [AdminMfaController::class, 'verify'])   ->name('verify')->middleware('throttle:5,1');
