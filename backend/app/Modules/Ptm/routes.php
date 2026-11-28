<?php

use App\Modules\Ptm\Http\Controllers\PtmController;
use Illuminate\Support\Facades\Route;

/*
| Parent-teacher meetings (licensable module "ptm"). Routes name the
| abilities that may reach them; a teacher's own slots and a parent's own
| children are checked in Ptm. Creates and moves take an Idempotency-Key.
*/

$id = '[a-f0-9]{24}';
$any = 'permission:ptm.manage,ptm.slots,ptm.book,ptm.summary';

Route::middleware(['school', 'module:ptm'])->group(function () use ($id, $any): void {
    Route::get('ptm/meetings', [PtmController::class, 'index'])->middleware($any)->name('ptm.meetings.index');
    Route::get('ptm/classes', [PtmController::class, 'classes'])->middleware('permission:ptm.manage')->name('ptm.classes');
    Route::post('ptm/meetings', [PtmController::class, 'store'])->middleware(['permission:ptm.manage', 'idempotent'])->name('ptm.meetings.store');
    Route::get('ptm/meetings/{id}', [PtmController::class, 'show'])->where('id', $id)->middleware($any)->name('ptm.meetings.show');
    Route::delete('ptm/meetings/{id}', [PtmController::class, 'destroy'])->where('id', $id)->middleware('permission:ptm.manage')->name('ptm.meetings.destroy');
    Route::get('ptm/meetings/{id}/summary', [PtmController::class, 'summary'])->where('id', $id)->middleware('permission:ptm.summary')->name('ptm.meetings.summary');
    Route::post('ptm/meetings/{id}/slots', [PtmController::class, 'publishSlots'])->where('id', $id)->middleware(['permission:ptm.slots', 'idempotent'])->name('ptm.slots.store');
    Route::delete('ptm/slots/{id}', [PtmController::class, 'removeSlot'])->where('id', $id)->middleware('permission:ptm.slots')->name('ptm.slots.destroy');
    Route::post('ptm/bookings', [PtmController::class, 'book'])->middleware(['permission:ptm.book', 'idempotent'])->name('ptm.bookings.store');
    Route::post('ptm/bookings/{id}/move', [PtmController::class, 'move'])->where('id', $id)->middleware(['permission:ptm.book', 'idempotent'])->name('ptm.bookings.move');
    Route::post('ptm/bookings/{id}/cancel', [PtmController::class, 'cancel'])->where('id', $id)->middleware(['permission:ptm.book', 'idempotent'])->name('ptm.bookings.cancel');
    Route::post('ptm/bookings/{id}/attendance', [PtmController::class, 'attendance'])->where('id', $id)->middleware('permission:ptm.slots')->name('ptm.bookings.attendance');
});
