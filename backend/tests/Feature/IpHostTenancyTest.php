<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reaching the API by IP address (127.0.0.1, a dev proxy that rewrites Host to its target)
 * used to read the first octet as a school slug and answer "School not found".
 */
class IpHostTenancyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_request_to_an_ip_address_host_is_not_treated_as_a_school(): void
    {
        $this->call('GET', 'http://127.0.0.1/api/pricing-tiers/public')->assertOk();
    }
}
