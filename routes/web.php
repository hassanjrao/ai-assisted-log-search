<?php

use Hassanjrao\AiLogSearch\Http\Controllers\LogSearchController;
use Illuminate\Support\Facades\Route;

Route::get('/', [LogSearchController::class, 'index'])->name('index');
Route::get('/files', [LogSearchController::class, 'files'])->name('files');
Route::post('/query', [LogSearchController::class, 'query'])->name('query');
Route::post('/results', [LogSearchController::class, 'results'])->name('results');
