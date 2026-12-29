<?php

use App\Http\Controllers\IwsTesterController;
use App\Http\Controllers\PresentationController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::get('docs/{slug}', [PresentationController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->name('presentations.show');

Route::get('docs/{slug}/document.pdf', [PresentationController::class, 'pdf'])
    ->where('slug', '[a-z0-9-]+')
    ->name('presentations.pdf');

Route::get('docs/{slug}/slides.pptx', [PresentationController::class, 'slides'])
    ->where('slug', '[a-z0-9-]+')
    ->name('presentations.slides');

// sub-pages of a presentation, e.g. /docs/hth-secondary-person-review/testing
Route::get('docs/{slug}/{page}', [PresentationController::class, 'showPage'])
    ->where(['slug' => '[a-z0-9-]+', 'page' => '[a-z0-9-]+'])
    ->name('presentations.page');

Route::get('docs/{slug}/{page}/document.pdf', [PresentationController::class, 'pagePdf'])
    ->where(['slug' => '[a-z0-9-]+', 'page' => '[a-z0-9-]+'])
    ->name('presentations.page.pdf');

// files a sub-page offers for download (listed in its config), e.g. a bundle
Route::get('docs/{slug}/{page}/files/{name}', [PresentationController::class, 'pageFile'])
    ->where(['slug' => '[a-z0-9-]+', 'page' => '[a-z0-9-]+', 'name' => '[A-Za-z0-9][A-Za-z0-9._-]*'])
    ->name('presentations.page.file');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
    Route::inertia('tools/ccs-generator', 'CCSIntervalReadGenerator')->name('ccs-generator');
    Route::inertia('tools/iws-tester', 'IwsApiTester')->name('iws-tester');
    // a run's response as tables, a timeline and breakdowns (opened in a new tab)
    Route::get('tools/iws-tester/runs/{run}/visualize', [IwsTesterController::class, 'visualize'])->name('iws-tester.visualize');

    // Carmel IWS API Tester - JSON endpoints (session auth + CSRF)
    Route::prefix('tools/iws-tester/api')
        ->name('iws-tester.')
        ->controller(IwsTesterController::class)
        ->group(function () {
            Route::get('bootstrap', 'bootstrap')->name('bootstrap');

            // environments themselves are managed in Settings > Environments;
            // the tester only edits each environment's {{variables}}
            Route::put('environments/{environment}/variables', 'updateVariables')->name('environments.variables');

            Route::post('services', 'storeService')->name('services.store');
            Route::put('services/{service}', 'updateService')->name('services.update');
            Route::delete('services/{service}', 'destroyService')->name('services.destroy');
            Route::post('services/{service}/run', 'runService')->name('services.run');
            Route::post('services/import-openapi', 'importOpenApi')->name('services.import');

            Route::post('test-cases', 'storeTestCase')->name('test-cases.store');
            Route::put('test-cases/{testCase}', 'updateTestCase')->name('test-cases.update');
            Route::post('test-cases/{testCase}/duplicate', 'duplicateTestCase')->name('test-cases.duplicate');
            Route::delete('test-cases/{testCase}', 'destroyTestCase')->name('test-cases.destroy');

            Route::post('run', 'run')->name('run');
            Route::post('preview', 'preview')->name('preview');
            Route::get('runs', 'runs')->name('runs');
            Route::get('runs/{run}', 'showRun')->name('runs.show');
            Route::post('runs/{run}/follow', 'followLink')->name('runs.follow');

            Route::get('export/postman/collection', 'exportCollection')->name('export.collection');
            Route::get('export/postman/environments/{environment}', 'exportEnvironment')->name('export.environment');
        });

    Route::get('library/presentations', [PresentationController::class, 'index'])->name('presentations.index');
    Route::patch('library/presentations/{slug}', [PresentationController::class, 'update'])
        ->where('slug', '[a-z0-9-]+')
        ->name('presentations.update');
});

require __DIR__.'/settings.php';
