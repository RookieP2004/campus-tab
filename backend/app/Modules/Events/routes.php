<?php

use App\Modules\Events\Http\Controllers\EventController;
use Illuminate\Support\Facades\Route;

/*
| The school calendar (licensable module "events"). Who sees which event is
| decided on the server (EventAudience); routes name the abilities that may
| reach them. Creates and decisions take an Idempotency-Key.
*/

$id = '[a-f0-9]{24}';

Route::middleware(['school', 'module:events'])->group(function () use ($id): void {
    Route::get('events', [EventController::class, 'index'])->middleware('permission:events.view,events.manage,events.approve')->name('events.index');
    Route::get('events/calendar.ics', [EventController::class, 'ics'])->middleware('permission:events.view,events.manage,events.approve')->name('events.ics');
    Route::get('events/options', [EventController::class, 'options'])->middleware('permission:events.manage')->name('events.options');
    Route::get('events/{id}', [EventController::class, 'show'])->where('id', $id)->middleware('permission:events.view,events.manage,events.approve')->name('events.show');
    Route::get('events/{id}/ics', [EventController::class, 'eventIcs'])->where('id', $id)->middleware('permission:events.view,events.manage,events.approve')->name('events.event-ics');
    Route::post('events', [EventController::class, 'store'])->middleware(['permission:events.manage', 'idempotent'])->name('events.store');
    Route::patch('events/{id}', [EventController::class, 'update'])->where('id', $id)->middleware('permission:events.manage')->name('events.update');
    Route::delete('events/{id}', [EventController::class, 'destroy'])->where('id', $id)->middleware('permission:events.manage')->name('events.destroy');
    Route::post('events/{id}/approve', [EventController::class, 'approve'])->where('id', $id)->middleware(['permission:events.approve', 'idempotent'])->name('events.approve');
    Route::post('events/{id}/reject', [EventController::class, 'reject'])->where('id', $id)->middleware(['permission:events.approve', 'idempotent'])->name('events.reject');
});
