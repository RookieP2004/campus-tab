<?php

namespace App\Modules\Integrations\Http\Controllers;

use App\Modules\Integrations\Domain\ConsoleIntegrations;
use App\Modules\Platform\Http\Controllers\ConsoleAuthController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The console's Integrations page (our team only, behind `console`).
 *
 *   GET  /platform/integrations              status (no calls to any provider)
 *   POST /platform/integrations/live-check   the same, with each live check (limited, audited)
 *   POST /platform/integrations/{channel}/test   channel sms|mail: a test to the signed-in admin only
 *
 * Read-only: keys are set in the server's .env, never here. The test's
 * recipient is the admin's own account; any recipient in the request is
 * ignored.
 */
class ConsoleIntegrationController
{
    public function __construct(private readonly ConsoleIntegrations $integrations) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->integrations->status(ConsoleAuthController::admin($request), false)]);
    }

    public function liveCheck(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->integrations->status(ConsoleAuthController::admin($request), true)]);
    }

    public function test(Request $request, string $channel): JsonResponse
    {
        return response()->json(['data' => $this->integrations->sendTest(ConsoleAuthController::admin($request), $channel)]);
    }
}
