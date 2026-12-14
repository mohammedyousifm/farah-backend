<?php

namespace App\Services\Integrations\Drivers;

use App\Services\Integrations\Contracts\SmsSender;
use App\Services\Integrations\IntegrationLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Real text messages through Taqnyat (SMS_DRIVER=taqnyat, SMS_TOKEN and SMS_SENDER in .env).
 * Taqnyat only answers the server addresses allowed in its dashboard.
 */
class TaqnyatSmsSender implements SmsSender
{
    public function send(string $phone, string $message): bool
    {
        $to = self::recipient($phone);
        $body = self::text($message);

        try {
            // The body is not kept in the log: it carries the sign-in code.
            IntegrationLogger::call('sms', 'send', ['to' => $to], function () use ($to, $body) {
                return Http::withToken((string) config('farah.integrations.sms.token'))
                    ->connectTimeout(4)
                    ->timeout(8)
                    // A refused or timed-out reply may already have sent the text: only a failed connection is retried.
                    ->retry(2, 300, fn ($e) => $e instanceof ConnectionException && preg_match('/cURL error (6|7):/', $e->getMessage()) === 1)
                    ->post('https://api.taqnyat.sa/v1/messages', [
                        'recipients' => [$to],
                        'body' => $body,
                        'sender' => self::sender(),
                    ])->throw()->json() ?? [];
            });

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The sender name exactly as it is registered with the provider. */
    public static function sender(): string
    {
        return trim((string) config('farah.integrations.sms.sender')) ?: 'Farahksa';
    }

    /** Every text names the registered sender; one that does not gets the name in front. */
    public static function text(string $message): string
    {
        $sender = self::sender();
        $message = trim(str_replace(':sender', $sender, $message));

        return str_contains($message, $sender) ? $message : "{$sender}: {$message}";
    }

    /** 05XXXXXXXX, +9665XXXXXXXX or 9665XXXXXXXX become 9665XXXXXXXX. */
    public static function recipient(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $digits = preg_replace('/^00/', '', $digits) ?? $digits;
        if (str_starts_with($digits, '05') && strlen($digits) === 10) {
            return '966'.substr($digits, 1);
        }
        if (str_starts_with($digits, '5') && strlen($digits) === 9) {
            return '966'.$digits;
        }

        return $digits;
    }
}
