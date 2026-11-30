<?php

namespace App\Modules\Fees\Domain\Gateway;

use App\Support\Http\ApiException;
use App\Support\Integrations\Integrations;

/**
 * Picks the driver by name from config/integrations.php
 * (services.payments.drivers): razorpay, or fake (local and testing only).
 * A new gateway is one PaymentGateway class plus one line there.
 */
class Gateways
{
    public function __construct(private readonly Integrations $integrations) {}

    public function driver(string $name): PaymentGateway
    {
        if (! in_array($name, $this->available(), true) || ($name === 'fake' && ! FakeGateway::allowed())) {
            throw new ApiException('gateway_unknown', 'That payment gateway is not available here.', 404);
        }

        $driver = app($this->integrations->driverClass('payments', $name));

        return $driver instanceof PaymentGateway ? $driver : throw new ApiException('gateway_unknown', 'That payment gateway is not available here.', 404);
    }

    /** @return list<string> the drivers this server may use */
    public function available(): array
    {
        return array_values(array_filter(
            $this->integrations->drivers('payments'),
            fn (string $name) => $name !== 'fake' || FakeGateway::allowed(),
        ));
    }
}
