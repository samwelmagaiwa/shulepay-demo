<?php

namespace App\Services\Sms;

use App\Models\SchoolSmsSetting;

/** The account a gateway sends through. Built from one school's stored settings. */
final class SmsCredentials
{
    public function __construct(
        public readonly string $provider,
        public readonly string $senderId,
        public readonly string $apiKey,
        public readonly string $secretKey,
    ) {}

    public static function fromSetting(SchoolSmsSetting $s): self
    {
        return new self((string) $s->provider, (string) $s->sender_id, (string) $s->api_key, (string) $s->secret_key);
    }
}
