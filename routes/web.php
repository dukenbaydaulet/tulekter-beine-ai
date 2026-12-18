<?php

use App\Http\Controllers\CapcutController;
use App\Http\Controllers\PixverseAccountController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\StudioController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SessionController::class, 'index'])->name('login');
Route::get('/join/{invite}', [SessionController::class, 'invite'])->name('invite');
Route::middleware(['guest', 'throttle:12,1'])->group(function () {
    Route::post('/login', [SessionController::class, 'login']);
});
Route::middleware('auth')->group(function () {
    Route::post('/logout', [SessionController::class, 'logout']);
    Route::get('/projects', [StudioController::class, 'index'])->name('projects');
    Route::get('/accounts', [PixverseAccountController::class, 'index'])->name('accounts');
    Route::post('/accounts', [PixverseAccountController::class, 'store']);
    Route::post('/accounts/{id}/default/{kind}', [PixverseAccountController::class, 'makeDefault'])->where('id', '[a-f0-9]{12}')->whereIn('kind', ['photo', 'video']);
    Route::get('/capcut/connect', [CapcutController::class, 'connect']);
    Route::get('/capcut/callback', [CapcutController::class, 'callback']);
    Route::delete('/capcut', [CapcutController::class, 'disconnect']);
    Route::get('/users', [UserController::class, 'index'])->name('users');
    Route::post('/users/{user}/role', [UserController::class, 'updateRole'])->whereNumber('user');
    Route::delete('/accounts/{id}', [PixverseAccountController::class, 'destroy'])->where('id', '[a-f0-9]{12}');
    Route::post('/projects', [StudioController::class, 'create']);
    Route::post('/projects/{id}/clients', [StudioController::class, 'addClient']);
    Route::delete('/projects/{id}', [StudioController::class, 'destroy'])->whereNumber('id');
    Route::post('/projects/{id}/materials/{item}/enhance', [StudioController::class, 'enhance']);
    Route::post('/projects/{id}/sections/{category}/process', [StudioController::class, 'batch'])->whereIn('category', ['people', 'school', 'gallery', 'vignette']);
    Route::post('/projects/{id}/settings', [StudioController::class, 'settings'])->whereNumber('id');
    Route::post('/projects/{id}/credits/sync', [StudioController::class, 'syncCredits'])->whereNumber('id');
    Route::post('/projects/{id}/render', [StudioController::class, 'render']);
    Route::get('/projects/{id}/film', [StudioController::class, 'film']);
    Route::get('/projects/{id}/film/watch', [StudioController::class, 'watchFilm']);
    Route::get('/projects/{id}', [StudioController::class, 'show'])->whereNumber('id');
    Route::post('/projects/{id}/materials', [StudioController::class, 'upload'])->whereNumber('id');
    Route::get('/projects/{id}/variants/{item}/{index}', [StudioController::class, 'variant'])->whereNumber(['id', 'item', 'index']);
    Route::get('/projects/{id}/media/{item}/{slot}', [StudioController::class, 'media'])->whereIn('slot', ['file', 'second', 'enhanced_file', 'enhanced_second', 'clip']);
});
