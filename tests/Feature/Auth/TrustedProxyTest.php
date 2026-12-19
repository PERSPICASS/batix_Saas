<?php

namespace Tests\Feature\Auth;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * In production PHP is called by the nginx container, itself behind Traefik. Every login was
 * journalled with nginx's Docker address, and every visitor shared the same rate limits.
 */
class TrustedProxyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_login_is_journalled_with_the_visitors_address_not_the_proxys(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret-password')]);

        $this->withServerVariables([
            'REMOTE_ADDR' => '172.18.0.4',
            'HTTP_X_FORWARDED_FOR' => '196.47.1.20',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])->post('/login', ['email' => $user->email, 'password' => 'secret-password']);

        $this->assertAuthenticatedAs($user);
        $this->assertSame('196.47.1.20', ActivityLog::latest('id')->firstOrFail()->ip_address);
    }

    public function test_an_address_forged_by_the_client_is_not_taken(): void
    {
        // The proxy appends the real address after whatever the client sent.
        $this->withServerVariables([
            'REMOTE_ADDR' => '172.18.0.4',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 196.47.1.20',
        ])->get('/login');

        $this->assertSame('196.47.1.20', request()->ip());
    }
}
