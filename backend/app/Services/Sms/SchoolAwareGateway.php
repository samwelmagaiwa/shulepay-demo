<?php

namespace App\Services\Sms;

use App\Models\SchoolSmsSetting;
use App\Support\Tenant;

/**
 * The gateway the container hands out. It looks at the school that is active at the
 * moment of sending, so every existing SmsService call keeps working unchanged and a
 * command looping over many schools sends each school's messages from its own account.
 */
final class SchoolAwareGateway implements SmsGatewayInterface
{
    public function send(string $to, string $message): bool
    {
        $school = Tenant::school();
        $sent = SmsGateways::forSchool($school)->send($to, $message);

        // Count only messages that really left: with SMS globally off the gateways just log.
        if ($sent && $school !== null && config('sms.enabled')) {
            SchoolSmsSetting::where('school_id', $school->id)->increment('sent_count');
        }

        return $sent;
    }
}
