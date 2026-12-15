<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\EnforceSessionTimeout;
use App\Models\Setting;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** Follow-ups of the authentication / authorization test of 2026-11-29 (API-26, API-27, WEB-06). */
class AuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_build_older_than_the_minimum_is_refused_and_the_config_stays_open(): void
    {
        \App\Models\AppVersion::find('android')->update(['latest' => '2.0.0', 'min_supported' => '2.0.0']);
        $old = ['X-App-Version' => '1.9.9', 'X-App-Platform' => 'android'];

        $this->getJson('/api/v1/venues', $old)->assertStatus(426)->assertJsonPath('code', 'update_required')
            ->assertJsonPath('data.minimum', '2.0.0');
        $this->getJson('/api/v1/app/config', $old)->assertOk();

        // A current build, another platform, and callers that send no version at all carry on.
        $this->getJson('/api/v1/venues', ['X-App-Version' => '2.0.0', 'X-App-Platform' => 'android'])->assertOk();
        $this->getJson('/api/v1/venues', ['X-App-Version' => '1.0.0', 'X-App-Platform' => 'ios'])->assertOk();
        $this->getJson('/api/v1/venues')->assertOk();
    }

    public function test_forged_webhook_calls_are_always_refused_but_recorded_only_up_to_a_limit(): void
    {
        RateLimiter::clear('webhook:invalid-signature');

        for ($i = 0; $i < 35; $i++) {
            $this->postJson('/api/v1/payments/webhook', ['id' => 'evt_'.$i, 'type' => 'payment.paid', 'data' => ['reference' => 'x']], ['X-Signature' => 'wrong'])
                ->assertStatus(401);
        }

        $this->assertSame(30, WebhookEvent::where('signature_valid', false)->count());
        $this->assertSame([], WebhookEvent::where('signature_valid', false)->first()->payload);
    }

    public function test_each_panel_has_its_own_session_limits(): void
    {
        config(['farah.admin_session.idle_minutes' => 30, 'farah.provider_session.idle_minutes' => 120, 'farah.provider_session.absolute_minutes' => 10080]);

        $this->assertSame(30 * 60, EnforceSessionTimeout::idleSeconds());
        $this->assertSame(120 * 60, EnforceSessionTimeout::idleSeconds('provider'));
        $this->assertSame(10080 * 60, EnforceSessionTimeout::absoluteSeconds('provider'));
    }
}
