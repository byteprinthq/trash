<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Trash\TrashController;

Route::get('/', [TrashController::class, 'index']);
Route::get('/ids', [TrashController::class, 'ids']);
Route::get('/summary', [TrashController::class, 'summary']);
Route::get('/{item}/text', [TrashController::class, 'text'])->whereNumber('item');
Route::post('/restore', [TrashController::class, 'restore']);
Route::post('/remove', [TrashController::class, 'remove']);
Route::post('/empty', [TrashController::class, 'clear']);
Route::post('/now', [TrashController::class, 'now']);
