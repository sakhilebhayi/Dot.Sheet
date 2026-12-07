<?php

use App\Http\Controllers\Api\ConnectWorkbookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// R-81 Phase 2c: another Dot platform reads a business's workbooks for the person working in it (Dot.Finance imports
// a sheet's rows). Each request carries a pass InfoDot issued in that person's name; with DOTCONNECT_ENABLED off these are 404.
Route::prefix('/connect/v1/workbooks')->name('api.connect.workbooks.')->middleware(['throttle:dotconnect', 'dotconnect.pass:documents.read,person'])->group(function () {
    Route::get('/', [ConnectWorkbookController::class, 'index'])->name('index');
    Route::get('/{uuid}/sheets/{sheet}/csv', [ConnectWorkbookController::class, 'csv'])->whereUuid('uuid')->whereNumber('sheet')->name('csv');
});
