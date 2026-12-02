<?php

namespace Tests\Feature\WhatsApp;

use App\Models\MerchantSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrackingTokenTest extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    public function test_new_orders_get_a_random_tracking_token_that_opens_the_tracking_page(): void
    {
        [$merchant] = $this->merchantWithWhatsApp();
        MerchantSetting::factory()->create(['merchant_id' => $merchant->id, 'public_tracking_enabled' => true]);
        $order = $this->orderFor($merchant);

        $this->assertSame(32, strlen($order->tracking_token));
        $this->getJson("/api/v1/track/{$order->tracking_token}")->assertOk()->assertJsonPath('data.order_number', $order->order_number);
    }

    public function test_ulid_links_work_until_switched_off(): void
    {
        [$merchant] = $this->merchantWithWhatsApp();
        MerchantSetting::factory()->create(['merchant_id' => $merchant->id, 'public_tracking_enabled' => true]);
        $order = $this->orderFor($merchant);

        $this->getJson("/api/v1/track/{$order->ulid}")->assertOk();

        config(['tracking.allow_ulid_links' => false]);
        $this->getJson("/api/v1/track/{$order->ulid}")->assertNotFound();
        $this->getJson("/api/v1/track/{$order->tracking_token}")->assertOk();
    }

    public function test_older_orders_get_a_token_on_first_use(): void
    {
        [$merchant] = $this->merchantWithWhatsApp();
        $order = $this->orderFor($merchant);
        $order->forceFill(['tracking_token' => null])->saveQuietly();

        $token = $order->fresh()->ensureTrackingToken();

        $this->assertSame(32, strlen($token));
        $this->assertSame($token, $order->fresh()->tracking_token);
    }
}
