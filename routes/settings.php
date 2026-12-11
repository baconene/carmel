<?php

use App\Http\Controllers\Settings\EnvironmentController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');

    // Environments: global CCS connection settings + the user's current environment
    Route::get('settings/environments', [EnvironmentController::class, 'index'])->name('environments.index');
    Route::put('settings/environments/active', [EnvironmentController::class, 'activate'])->name('environments.activate');
    Route::post('settings/environments', [EnvironmentController::class, 'store'])->name('environments.store');
    Route::put('settings/environments/{environment}', [EnvironmentController::class, 'update'])->name('environments.update');
    Route::delete('settings/environments/{environment}', [EnvironmentController::class, 'destroy'])->name('environments.destroy');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
