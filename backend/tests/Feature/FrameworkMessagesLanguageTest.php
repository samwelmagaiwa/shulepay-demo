<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The framework's own messages — an expired login, a missing role — follow the language
 * the app sends, instead of always coming back in English.
 */
class FrameworkMessagesLanguageTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setLocale('en');
        App::setLocale('en');

        parent::tearDown();
    }

    public function test_an_expired_login_is_reported_in_the_selected_language(): void
    {
        $this->withHeader('X-Locale', 'en')->getJson('/api/auth/me')
            ->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');

        $this->withHeader('X-Locale', 'sw')->getJson('/api/auth/me')
            ->assertUnauthorized()->assertJsonPath('message', 'Hujaingia. Tafadhali ingia tena.');
    }

    public function test_a_missing_role_is_reported_in_the_selected_language(): void
    {
        Role::findOrCreate('accountant');
        $user = User::factory()->create();
        $user->assignRole('accountant');
        $this->actingAs($user, 'sanctum');

        $this->withHeader('X-Locale', 'en')->getJson('/api/superadmin/users')
            ->assertForbidden()->assertJsonPath('message', 'User does not have the right roles.');

        $this->withHeader('X-Locale', 'sw')->getJson('/api/superadmin/users')
            ->assertForbidden()->assertJsonPath('message', 'Huna jukumu linalohitajika kwa kitendo hiki.');
    }
}
