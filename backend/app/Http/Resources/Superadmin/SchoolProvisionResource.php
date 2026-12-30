<?php

namespace App\Http\Resources\Superadmin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class SchoolProvisionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $centralDomain = config('tenancy.central_domain', env('CENTRAL_DOMAIN', 'shulepay.nexoryatech.com'));
        $subscription = $this->whenLoaded('subscription');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'is_provisioned' => $this->is_provisioned,
            'database' => $this->when($this->is_provisioned, $this->database),
            'tenant_url' => $this->when(
                $this->is_provisioned,
                "https://{$this->slug}.{$centralDomain}"
            ),
            'subscription' => $this->when(
                $subscription !== null,
                fn () => [
                    'plan' => $subscription->plan,
                    'status' => $subscription->status,
                    'trial_ends_at' => $subscription->trial_ends_at?->toDateString(),
                    'expires_at' => $subscription->expires_at?->toDateString(),
                ]
            ),
        ];
    }
}
