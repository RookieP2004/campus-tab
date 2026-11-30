<?php

namespace App\Support\Sms;

/**
 * Sends a text message. The driver is chosen by SMS_DRIVER and listed in
 * config/integrations.php (services.sms.drivers):
 *   log   - writes the message to the Laravel log (development)
 *   array - keeps messages in memory (tests)
 *   msg91 - MSG91, India, with DLT-registered templates
 *
 * $type names the message (one of the constants below). Indian operators
 * deliver only text that matches a DLT-registered template, so each type
 * has its own template id in config/services.php (sms.msg91.templates). A
 * new kind of text message needs a new constant, a registered template and
 * its id in config.
 */
interface SmsSender
{
    public const PARENT_OTP = 'parent_otp';

    public const ACTIVATION_OTP = 'activation_otp';

    public const PASSWORD_SET_LINK = 'password_set_link';

    public const PASSWORD_RESET_LINK = 'password_reset_link';

    public const PASSWORD_CHANGED = 'password_changed';

    public const CHIEF_RECOVERY_OTP = 'chief_recovery_otp';

    public const INTEGRATION_TEST = 'integration_test';

    public const TYPES = [
        self::PARENT_OTP,
        self::ACTIVATION_OTP,
        self::PASSWORD_SET_LINK,
        self::PASSWORD_RESET_LINK,
        self::PASSWORD_CHANGED,
        self::CHIEF_RECOVERY_OTP,
        self::INTEGRATION_TEST,
    ];

    public function send(string $to, string $message, string $type = ''): void;
}
