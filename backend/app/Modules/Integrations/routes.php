<?php

use App\Modules\Integrations\Http\Controllers\ConsoleIntegrationController;
use Illuminate\Support\Facades\Route;

/*
| Outside services, seen from the platform console (our team only): behind
| `console` like every console route. Read-only status, and a test send to
| the signed-in admin's own email or number (limited and audited in
| ConsoleIntegrations).
*/

Route::prefix('platform')->name('platform.')->middleware('console')->group(function (): void {
    Route::get('integrations', [ConsoleIntegrationController::class, 'index'])->name('integrations.index');
    Route::post('integrations/live-check', [ConsoleIntegrationController::class, 'liveCheck'])->name('integrations.live-check');
    Route::post('integrations/{channel}/test', [ConsoleIntegrationController::class, 'test'])->where('channel', 'sms|mail')->name('integrations.test');
});
