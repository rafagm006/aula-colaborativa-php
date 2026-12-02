<?php

use App\Http\Controllers\SpaSessionController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [SpaSessionController::class, 'store'])->middleware('throttle:5,1');
Route::post('/logout', [SpaSessionController::class, 'destroy'])->middleware('auth');

Route::get('/', function () {
    return view('welcome');
});
