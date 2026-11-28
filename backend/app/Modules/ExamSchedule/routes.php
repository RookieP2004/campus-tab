<?php

use App\Modules\ExamSchedule\Http\Controllers\ExamScheduleController;
use Illuminate\Support\Facades\Route;

/*
| The exam date sheet and invigilation (licensable module "exam_schedule").
| It schedules the exams of the assessment module (Phase 6). Who may see a
| class's date sheet is decided in ExamSchedulePolicy.
*/

$id = '[a-f0-9]{24}';

Route::middleware(['school', 'module:exam_schedule'])->group(function () use ($id): void {
    Route::get('exams/datesheets', [ExamScheduleController::class, 'index'])->middleware('permission:datesheet.view,datesheet.manage,invigilation.assign')->name('exams.datesheets');
    Route::get('exams/duties/me', [ExamScheduleController::class, 'mine'])->middleware('permission:invigilation.view')->name('exams.duties.me');
    Route::post('exams/duties', [ExamScheduleController::class, 'assign'])->middleware(['permission:invigilation.assign', 'idempotent'])->name('exams.duties.store');
    Route::post('exams/duties/{id}/remove', [ExamScheduleController::class, 'remove'])->where('id', $id)->middleware(['permission:invigilation.assign', 'idempotent'])->name('exams.duties.remove');
    Route::get('exams/slots/{slot}/suggestions', [ExamScheduleController::class, 'suggestions'])->where('slot', $id)->middleware('permission:invigilation.assign')->name('exams.slots.suggestions');
    Route::get('exams/{id}/datesheet', [ExamScheduleController::class, 'show'])->where('id', $id)->middleware('permission:datesheet.view,datesheet.manage,invigilation.assign')->name('exams.datesheet.show');
    Route::put('exams/{id}/datesheet', [ExamScheduleController::class, 'save'])->where('id', $id)->middleware('permission:datesheet.manage')->name('exams.datesheet.save');
    Route::post('exams/{id}/datesheet/publish', [ExamScheduleController::class, 'publish'])->where('id', $id)->middleware(['permission:datesheet.manage', 'idempotent'])->name('exams.datesheet.publish');
    Route::get('exams/{id}/duties', [ExamScheduleController::class, 'duties'])->where('id', $id)->middleware('permission:invigilation.assign')->name('exams.duties.index');
});
