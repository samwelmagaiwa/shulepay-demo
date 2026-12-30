<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Same rule as KilakonaGateway: lenient on the platform account, strict on a school's own. */
class BeemGateway implements ReportsBalance, SmsGatewayInterface
{
    public ?string $lastError = null;

    public function __construct(private ?SmsCredentials $credentials = null) {}

    public function balance(): ?int
    {
        $this->lastError = null;

        $apiKey = $this->credentials?->apiKey ?? config('sms.beem.api_key');
        $secretKey = $this->credentials?->secretKey ?? config('sms.beem.secret_key');

        if (! $apiKey || ! $secretKey) {
            $this->lastError = 'API key or secret key is missing.';

            return null;
        }

        try {
            $response = Http::timeout(8)->withBasicAuth($apiKey, $secretKey)->get(config('sms.beem.balance_url'));
            $credit = $response->json('data.credit_balance') ?? $response->json('credit_balance');
            if (! $response->successful() || ! is_numeric($credit)) {
                $this->lastError = 'The provider did not return a balance.';

                return null;
            }

            return max(0, (int) floor((float) $credit));
        } catch (\Throwable $e) {
            Log::warning('[Beem SMS] Balance failed: '.$e->getMessage());
            $this->lastError = 'Could not reach the provider.';

            return null;
        }
    }

    public function send(string $to, string $message): bool
    {
        $this->lastError = null;

        if ($this->credentials && ! config('sms.enabled')) {
            Log::info("[SMS-disabled] To:{$to} — {$message}");

            return true;
        }

        $apiKey = $this->credentials?->apiKey ?? config('sms.beem.api_key');
        $secretKey = $this->credentials?->secretKey ?? config('sms.beem.secret_key');
        $sender = $this->credentials?->senderId ?? config('sms.beem.sender_name');

        if (! $apiKey || ! $secretKey) {
            if ($this->credentials) {
                $this->lastError = 'API key or secret key is missing.';

                return false;
            }
            Log::info("[SMS-stub] To:{$to} — {$message}");

            return true;
        }

        try {
            $response = Http::timeout(10)->withBasicAuth($apiKey, $secretKey)
                ->post('https://apisms.beem.africa/v1/send', [
                    'source_addr' => $sender,
                    'schedule_time' => '',
                    'encoding' => 0,
                    'message' => $message,
                    'recipients' => [['recipient_id' => 1, 'dest_addr' => $to]],
                ]);

            $ok = $response->successful();
            if ($ok && $this->credentials) {
                $ok = ($response->json('successful') ?? true) !== false;
            }
            if (! $ok) {
                $this->lastError = "Provider answered HTTP {$response->status()}: ".mb_substr(trim(strip_tags($response->body())), 0, 120);
            }

            return $ok;
        } catch (\Throwable $e) {
            Log::error('[Beem SMS] Failed: '.$e->getMessage());
            $this->lastError = 'Could not reach the provider.';

            return false;
        }
    }
}
