<?php

use App\Http\Controllers\GenerationController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => auth()->check() ? to_route('dashboard') : inertia('Welcome'))->name('home');

Route::middleware('auth')->group(function () {
    Route::get('dashboard', [GenerationController::class, 'index'])->name('dashboard');
    Route::get('generations/{generation}/download', [GenerationController::class, 'download'])->name('generations.download');
    Route::post('generations/quote', [GenerationController::class, 'quote'])->middleware('throttle:120,1,generation-quote:')->name('generations.quote');
    Route::post('generations', [GenerationController::class, 'store'])->middleware('throttle:20,1,generation-submit:')->name('generations.store');
});

require __DIR__.'/settings.php';
