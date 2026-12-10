<?php

use App\Http\Controllers\PresentationController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::get('docs/{slug}', [PresentationController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->name('presentations.show');

Route::get('docs/{slug}/slides.pptx', [PresentationController::class, 'slides'])
    ->where('slug', '[a-z0-9-]+')
    ->name('presentations.slides');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
    Route::inertia('tools/ccs-generator', 'CCSIntervalReadGenerator')->name('ccs-generator');

    Route::get('library/presentations', [PresentationController::class, 'index'])->name('presentations.index');
    Route::patch('library/presentations/{slug}', [PresentationController::class, 'update'])
        ->where('slug', '[a-z0-9-]+')
        ->name('presentations.update');
});

require __DIR__.'/settings.php';
