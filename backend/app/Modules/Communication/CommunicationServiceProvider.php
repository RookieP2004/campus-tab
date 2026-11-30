<?php

namespace App\Modules\Communication;

use App\Modules\Communication\Events\NotificationCreated;
use App\Modules\Communication\Listeners\ForgetPushDevices;
use App\Modules\Identity\Events\DeviceSessionEnded;
use App\Modules\Identity\Models\User;
use App\Support\Integrations\Integrations;
use App\Support\Push\PushSender;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Notices and notifications: the push driver, the Reverb channel auth
 * route, and the one private channel per signed-in user.
 */
class CommunicationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // PUSH_DRIVER, through the integrations registry (config/integrations.php):
        // not set means log in local and testing, none elsewhere; log and
        // array are refused outside local and testing.
        $this->app->singleton(PushSender::class, function (): PushSender {
            $sender = $this->app->make(Integrations::class)->make('push');

            return $sender instanceof PushSender ? $sender : throw new RuntimeException('The PUSH_DRIVER class does not implement PushSender.');
        });
    }

    public function boot(): void
    {
        Event::listen(DeviceSessionEnded::class, ForgetPushDevices::class);

        // POST /api/v1/broadcasting/auth: the web app's socket asks here (as a
        // background request) before joining its own private channel.
        Broadcast::routes(['prefix' => 'api/v1', 'middleware' => ['api', 'account']]);

        // school.<tenant>.user.<user>: only that signed-in user.
        Broadcast::channel(str_replace(['<t>', '<u>'], ['{tenantId}', '{userId}'], NotificationCreated::channel('<t>', '<u>')), function ($user, string $tenantId, string $userId): bool {
            return $user instanceof User && $user->tenant_id === $tenantId && (string) $user->getKey() === $userId;
        });
    }
}
