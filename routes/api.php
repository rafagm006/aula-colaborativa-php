<?php

use App\Http\Controllers\Api\ClassroomController;
use App\Http\Controllers\Api\ClassroomSessionController;
use App\Http\Controllers\Api\LeaseController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\WhiteboardStrokeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('token', [SessionController::class, 'store'])->middleware('throttle:5,1');
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('me', [SessionController::class, 'show']);
        Route::delete('token', [SessionController::class, 'destroy']);
        Route::get('classrooms', [ClassroomController::class, 'index']);
        Route::get('classrooms/{classroom}/sessions', [ClassroomController::class, 'sessions'])->whereNumber('classroom');
        Route::post('classrooms/{classroom}/sessions', [ClassroomSessionController::class, 'open'])->whereNumber('classroom');
        Route::get('sessions/{session}', [ClassroomSessionController::class, 'show'])->whereNumber('session');
        Route::post('sessions/{session}/participants/me', [ClassroomSessionController::class, 'join'])->whereNumber('session');
        Route::delete('sessions/{session}/participants/me', [ClassroomSessionController::class, 'leave'])->whereNumber('session');
        Route::patch('sessions/{session}/close', [ClassroomSessionController::class, 'close'])->whereNumber('session');
        Route::get('whiteboards/{whiteboard}/lease', [LeaseController::class, 'status'])->whereNumber('whiteboard');
        Route::post('whiteboards/{whiteboard}/lease', [LeaseController::class, 'acquire'])->whereNumber('whiteboard');
        Route::post('whiteboards/{whiteboard}/lease/recover', [LeaseController::class, 'recover'])->whereNumber('whiteboard');
        Route::put('whiteboards/{whiteboard}/lease', [LeaseController::class, 'renew'])->whereNumber('whiteboard');
        Route::delete('whiteboards/{whiteboard}/lease', [LeaseController::class, 'release'])->whereNumber('whiteboard');
        Route::post('whiteboards/{whiteboard}/strokes', [WhiteboardStrokeController::class, 'store'])->whereNumber('whiteboard');
        Route::get('whiteboards/{whiteboard}/changes', [WhiteboardStrokeController::class, 'changes'])->whereNumber('whiteboard');
        Route::post('whiteboards/{whiteboard}/clear', [WhiteboardStrokeController::class, 'clear'])->whereNumber('whiteboard');
    });
});
