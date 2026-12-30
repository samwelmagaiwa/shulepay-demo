<?php

namespace App\Services\Sms;

/** A gateway that can tell how many messages are left on the account behind it. */
interface ReportsBalance
{
    /** Messages left, or null when the provider could not say (see the gateway's lastError). */
    public function balance(): ?int;
}
