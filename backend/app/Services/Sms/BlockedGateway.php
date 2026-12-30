<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/** Sends nothing. Used when a school's SMS is switched off, or its own account is unusable. */
final class BlockedGateway implements SmsGatewayInterface
{
    public function __construct(private string $reason) {}

    public function send(string $to, string $message): bool
    {
        Log::info("[SMS-blocked] {$this->reason} To:{$to}");

        return false;
    }
}
