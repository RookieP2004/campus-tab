<?php

use App\Modules\Timetable\Http\Controllers\CoverController;
use App\Modules\Timetable\Http\Controllers\TimetableController;
use Illuminate\Support\Facades\Route;

/*
| Timetable and substitution (licensable module "timetable"). Routes name
| the abilities that may reach them; which section, wing or teacher a
| person may touch is decided in TimetablePolicy and Cover. Creates and
| workflow moves take an Idempotency-Key.
*/

$id = '[a-f0-9]{24}';
$anyTimetable = 'permission:timetable.view,timetable.manage,timetable.publish,timetable.arrange';

Route::middleware(['school', 'module:timetable'])->group(function () use ($id, $anyTimetable): void {
    Route::get('timetable/settings', [TimetableController::class, 'settings'])->middleware($anyTimetable)->name('timetable.settings');
    Route::get('timetable/sections', [TimetableController::class, 'sections'])->middleware($anyTimetable)->name('timetable.sections');
    Route::get('timetable/sections/{id}/week', [TimetableController::class, 'sectionWeek'])->where('id', $id)->middleware($anyTimetable)->name('timetable.sections.week');
    Route::get('timetable/me', [TimetableController::class, 'me'])->middleware('permission:timetable.view')->name('timetable.me');

    Route::get('timetables', [TimetableController::class, 'index'])->middleware('permission:timetable.manage,timetable.publish')->name('timetables.index');
    Route::post('timetables', [TimetableController::class, 'store'])->middleware(['permission:timetable.manage', 'idempotent'])->name('timetables.store');
    Route::get('timetables/{id}', [TimetableController::class, 'show'])->where('id', $id)->middleware('permission:timetable.manage,timetable.publish')->name('timetables.show');
    Route::put('timetables/{id}', [TimetableController::class, 'update'])->where('id', $id)->middleware('permission:timetable.manage')->name('timetables.update');
    Route::post('timetables/{id}/publish', [TimetableController::class, 'publish'])->where('id', $id)->middleware(['permission:timetable.publish', 'idempotent'])->name('timetables.publish');
    Route::delete('timetables/{id}', [TimetableController::class, 'destroy'])->where('id', $id)->middleware('permission:timetable.manage')->name('timetables.destroy');

    Route::get('timetable/cover', [CoverController::class, 'index'])->middleware('permission:timetable.arrange')->name('timetable.cover');
    Route::get('timetable/cover/suggestions', [CoverController::class, 'suggestions'])->middleware('permission:timetable.arrange')->name('timetable.cover.suggestions');
    Route::post('arrangements', [CoverController::class, 'store'])->middleware(['permission:timetable.arrange', 'idempotent'])->name('arrangements.store');
    Route::post('arrangements/{id}/remove', [CoverController::class, 'remove'])->where('id', $id)->middleware(['permission:timetable.arrange', 'idempotent'])->name('arrangements.remove');
    Route::get('timetable/reports/arrangements', [CoverController::class, 'report'])->middleware('permission:timetable.reports')->name('timetable.reports.arrangements');
});
