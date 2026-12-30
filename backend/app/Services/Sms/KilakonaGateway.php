<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Without credentials this is the platform's shared account, read from config, and it
 * keeps its lenient "log and pretend" behaviour. With credentials (one school's own
 * account) it is strict: missing keys or a rejected message is reported as a failure.
 */
class KilakonaGateway implements ReportsBalance, SmsGatewayInterface
{
    /** Why the last send failed, for the superadmin's test button. Never contains a key. */
    public ?string $lastError = null;

    public function __construct(private ?SmsCredentials $credentials = null) {}

    public function balance(): ?int
    {
        $this->lastError = null;

        $apiKey = $this->credentials?->apiKey ?? config('sms.kilakona.api_key');
        $secretKey = $this->credentials?->secretKey ?? config('sms.kilakona.secret_key');

        if (! $apiKey || ! $secretKey) {
            $this->lastError = 'API key or secret key is missing.';

            return null;
        }

        try {
            $response = Http::timeout(8)->withHeaders([
                'api_key' => $apiKey,
                'api_secret' => $secretKey,
            ])->get(config('sms.kilakona.balance_url'));

            $total = $response->json('data.totalSms');
            if (! $response->successful() || $response->json('success') === false || ! is_numeric($total)) {
                $this->lastError = 'The provider did not return a balance.';

                return null;
            }

            return max(0, (int) $total);
        } catch (\Throwable $e) {
            Log::warning('[Kilakona SMS] Balance failed: '.$e->getMessage());
            $this->lastError = 'Could not reach the provider.';

            return null;
        }
    }

    public function send(string $to, string $message): bool
    {
        $this->lastError = null;

        if (! config('sms.enabled')) {
            Log::info("[SMS-disabled] To:{$to} — {$message}");

            return true;
        }

        $apiKey = $this->credentials?->apiKey ?? config('sms.kilakona.api_key');
        $secretKey = $this->credentials?->secretKey ?? config('sms.kilakona.secret_key');
        $senderId = $this->credentials?->senderId ?? config('sms.kilakona.sender_id');
        $apiUrl = config('sms.kilakona.api_url');

        if (! $apiKey || ! $secretKey) {
            if ($this->credentials) {
                $this->lastError = 'API key or secret key is missing.';

                return false;
            }
            Log::info("[SMS-stub] To:{$to} — {$message}");

            return true;
        }

        try {
            $response = Http::timeout(10)->withHeaders([
                'api-key' => $apiKey,
                'api_secret' => $secretKey,
                'Content-Type' => 'application/json',
            ])->post($apiUrl, [
                'senderId' => $senderId,
                'messageType' => 'text',
                'contacts' => ltrim($to, '+'),
                'message' => $message,
            ]);

            if (! $response->successful()) {
                Log::error("[Kilakona SMS] HTTP {$response->status()}: ".$response->body());
                $this->lastError = "Provider answered HTTP {$response->status()}: ".mb_substr(trim(strip_tags($response->body())), 0, 120);

                return false;
            }

            $body = $response->json();

            // Kilakona returns {"success":true,...} or {"code":200,...}
            $success = ($body['success'] ?? false) === true
                || (isset($body['code']) && (int) $body['code'] === 200);

            if (! $success) {
                Log::warning('[Kilakona SMS] Non-success response: '.$response->body());
                $this->lastError = 'Provider rejected the message: '.mb_substr(trim(strip_tags($response->body())), 0, 120);
            }

            return $success;
        } catch (\Throwable $e) {
            Log::error('[Kilakona SMS] Failed: '.$e->getMessage());
            $this->lastError = 'Could not reach the provider.';

            return false;
        }
    }
}
