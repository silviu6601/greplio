<?php

use App\Http\Controllers\PhotoUploadController;
use Illuminate\Support\Facades\Route;

Route::get('/p/{photo}', [PhotoUploadController::class, 'show'])->name('photo.upload');
Route::post('/p/{photo}', [PhotoUploadController::class, 'store'])->name('photo.store');
Route::get('/photo-preview/{photo}', [PhotoUploadController::class, 'preview'])->middleware('auth')->name('photo.preview');
