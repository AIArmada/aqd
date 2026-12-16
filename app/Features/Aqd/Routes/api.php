<?php

declare(strict_types=1);

use App\Features\Aqd\EntryPoints\Http\Controllers\HttpApi\V1\PeopleController;
use App\Features\Aqd\EntryPoints\Http\Controllers\HttpApi\V1\RecordController;
use App\Features\Aqd\EntryPoints\Http\Middleware\HandleApiToken;
use Illuminate\Support\Facades\Route;

Route::middleware(['api', HandleApiToken::class])->prefix('api/v1')->name('api.v1.')->group(function (): void {
    Route::get('records', [RecordController::class, 'index'])->name('records.index');
    Route::post('records', [RecordController::class, 'store'])->name('records.store');
    Route::post('records/{obligation}/movements', [RecordController::class, 'storeMovement'])->name('records.movements.store');
    Route::get('people', [PeopleController::class, 'index'])->name('people.index');
});
