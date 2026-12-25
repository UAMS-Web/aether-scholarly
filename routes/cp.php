<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use UAMSWeb\Aether\Scholarly\Http\Controllers\ImportController;
use UAMSWeb\Aether\Scholarly\Http\Controllers\ReviewController;

// Control Panel routes: Statamic prefixes the path with the Control Panel route and the name with `statamic.cp.`
Route::prefix('scholarly')->name('scholarly.')->group(function (): void {
    Route::get('review', [ReviewController::class, 'index'])->name('review.index');
    Route::get('import', [ImportController::class, 'index'])->name('import.index');
    Route::post('import', [ImportController::class, 'store'])->name('import.store');
    Route::post('review/decide', [ReviewController::class, 'decide'])->name('review.decide');
});
