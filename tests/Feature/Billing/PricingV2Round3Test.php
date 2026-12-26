<?php

namespace Tests\Feature\Billing;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\MerchantAgreement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\WhatsApp\WhatsAppTestHelpers;
use Tests\TestCase;

/**
 * Pricing v2, round 3, with fictional merchants: every driver change is logged (who, when, the driver before), and the
 * invoice of an agreement on every delivery order shows how many pickups and cancelled orders there were and what they
 * were worth, flagging those that once had a driver for Hontal to check (never charged automatically).
 */
class PricingV2Round3Test extends TestCase
{
    use RefreshDatabase, WhatsAppTestHelpers;

    private User $admin;

    private Merchant $shop;

    private User $owner;

    private User $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Jakarta'));
        $this->admin = User::factory()->create(['role' => 'super_admin', 'merchant_id' => null]);
        $this->shop = Merchant::factory()->create(['company_name' => 'Toko Baru']);
        $this->owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->shop->id, 'name' => 'Pemilik Toko']);
        $this->dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $this->shop->id, 'name' => 'Admin Toko']);
    }

    private function agreement(): MerchantAgreement
    {
        $id = $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/merchants/{$this->shop->id}/agreements", ['model' => 'revenue_share', 'starts_on' => '2027-01-01'])
            ->assertCreated()->json('data.id');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$id}/activate")->assertOk();

        return MerchantAgreement::withoutGlobalScopes()->findOrFail($id);
    }

    /** An order recorded on $day; $set overrides columns */
    private function order(string $day, float $value = 100000, array $set = []): DeliveryOrder
    {
        $c = Customer::factory()->create(['merchant_id' => $this->shop->id, 'customer_name' => 'Pelanggan ' . Str::random(4), 'phone' => '0800' . random_int(10000000, 99999999)]);
        $o = DeliveryOrder::factory()->create(['merchant_id' => $this->shop->id, 'customer_id' => $c->id, 'customer_phone' => $c->phone, 'status' => 'pending',
            'order_value' => $value, 'requested_delivery_date' => $day, 'order_created_at' => "{$day} 07:00:00"]);
        if ($set) {
            DB::table('delivery_orders')->where('id', $o->id)->update($set);
        }

        return $o->fresh();
    }

    private function delivered(DeliveryOrder $o, string $day): void
    {
        DB::table('delivery_orders')->where('id', $o->id)->update(['status' => 'delivered', 'delivered_at' => "{$day} 11:00:00"]);
    }

    public function test_every_driver_change_is_logged_with_who_when_and_the_driver_before(): void
    {
        $asep = $this->driverFor($this->shop, ['driver_name' => 'Asep']);
        $budi = $this->driverFor($this->shop, ['driver_name' => 'Budi']);
        $order = $this->order(today()->toDateString());

        $this->actingAs($this->dispatcher)->postJson("/api/v1/orders/{$order->id}/assign", ['driver_id' => $asep->id])->assertOk();
        $this->actingAs($this->dispatcher)->postJson("/api/v1/orders/{$order->id}/unassign")->assertOk();
        $this->actingAs($this->owner)->postJson("/api/v1/orders/{$order->id}/assign", ['driver_id' => $budi->id])->assertOk();

        $events = DB::table('order_driver_events')->where('order_id', $order->id)->orderBy('id')->get();
        $this->assertSame([['assigned', $asep->id, null, $this->dispatcher->id], ['released', null, $asep->id, $this->dispatcher->id], ['assigned', $budi->id, null, $this->owner->id]],
            $events->map(fn ($e) => [$e->action, $e->driver_id, $e->previous_driver_id, $e->user_id])->all());
        $this->assertNotNull($events[0]->created_at);

        // Bulk changes are logged too: resetting the route takes the order back from Budi
        $routeId = DB::table('route_stops')->where('order_id', $order->id)->value('route_id');
        $this->actingAs($this->dispatcher)->postJson("/api/v1/routes/{$routeId}/reset")->assertNoContent();
        $last = DB::table('order_driver_events')->where('order_id', $order->id)->orderByDesc('id')->first();
        $this->assertSame(['released', null, $budi->id, 'route', $this->dispatcher->id], [$last->action, $last->driver_id, $last->previous_driver_id, $last->source, $last->user_id]);

        $h = \App\Services\Orders\OrderDriverLog::history([$order->id])[$order->id];
        $this->assertSame([true, ['Asep', 'Budi']], [$h['had_driver'], $h['drivers']]);
        $this->assertSame(['assigned', 'released', 'assigned', 'released'], array_column($h['events'], 'action'));
    }

    public function test_the_invoice_shows_pickups_and_cancelled_orders_with_their_value_and_flags_those_that_once_had_a_driver(): void
    {
        $a = $this->agreement();
        $asep = $this->driverFor($this->shop, ['driver_name' => 'Asep']);
        $this->travelTo(CarbonImmutable::parse('2027-01-15 08:00:00', 'Asia/Jakarta'));

        $counted = $this->order('2027-01-15', 100000, ['driver_id' => $asep->id]);
        $this->delivered($counted, '2027-01-15');
        $noDriver = $this->order('2027-01-15', 60000);                         // counted, "perlu dicek" (no driver)
        $this->delivered($noDriver, '2027-01-15');
        $cancelledPlain = $this->order('2027-01-15', 40000, ['status' => 'cancelled']);
        $cancelledDriven = $this->order('2027-01-15', 50000);                  // given to Asep, then cancelled
        $this->actingAs($this->dispatcher)->postJson("/api/v1/orders/{$cancelledDriven->id}/assign", ['driver_id' => $asep->id])->assertOk();
        $this->actingAs($this->dispatcher)->postJson("/api/v1/orders/{$cancelledDriven->id}/status", ['status' => 'cancelled', 'reason' => 'Pelanggan batal'])->assertOk();
        $pickupDriven = $this->order('2027-01-15', 70000);                     // given to Asep, released, then picked up at the store
        $this->actingAs($this->dispatcher)->postJson("/api/v1/orders/{$pickupDriven->id}/assign", ['driver_id' => $asep->id])->assertOk();
        $this->actingAs($this->dispatcher)->postJson("/api/v1/orders/{$pickupDriven->id}/unassign")->assertOk();
        $this->actingAs($this->owner)->patchJson("/api/v1/orders/{$pickupDriven->id}/fulfilment", ['fulfilment' => 'pickup'])->assertOk();
        $this->delivered($pickupDriven, '2027-01-15');
        $pickupPlain = $this->order('2027-01-15', 30000, ['fulfilment' => 'pickup']);
        $this->delivered($pickupPlain, '2027-01-15');

        $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Jakarta'));
        $p = $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/agreements/{$a->id}/preview?month=2027-01")->assertOk()->json('data');
        $lines = collect($p['lines'])->keyBy('order_id');
        $this->assertSame([2, 160000.0, 8000], [$p['eligible_orders'], (float) $p['eligible_amount'], $p['amount_due']]);
        $this->assertSame([90000.0, 100000.0], [(float) $p['excluded_value_by_reason']['cancelled'], (float) $p['excluded_value_by_reason']['picked_up']]);
        $this->assertSame([2, 2], [$p['excluded_by_reason']['cancelled'], $p['excluded_by_reason']['picked_up']]);
        $this->assertSame([1, 2], [$p['needs_check'], $p['needs_check_had_driver']]);
        $this->assertSame([false, true, false, true, true, false], [$lines[$counted->id]['needs_check'], $lines[$noDriver->id]['needs_check'],
            $lines[$cancelledPlain->id]['needs_check'], $lines[$cancelledDriven->id]['needs_check'], $lines[$pickupDriven->id]['needs_check'], $lines[$pickupPlain->id]['needs_check']]);
        $this->assertEqualsCanonicalizing([$cancelledDriven->id, $pickupDriven->id], array_map('intval', array_keys($p['check_details'])));
        $this->assertSame(['Asep'], $p['check_details'][$pickupDriven->id]['drivers']);
        $this->assertSame(['assigned', 'released'], array_column($p['check_details'][$pickupDriven->id]['events'], 'action'));
        $this->assertSame('Admin Toko', $p['check_details'][$pickupDriven->id]['events'][1]['user']);

        // Issued: Hontal sees the count, value and the flags with the driver history; the client sees count and value only
        $invoice = $this->actingAs($this->admin)->postJson("/api/v1/admin/billing/agreements/{$a->id}/invoices", ['month' => '2027-01'])->assertCreated()->json('data');
        $admin = $this->actingAs($this->admin)->getJson("/api/v1/admin/billing/invoices/{$invoice['id']}")->assertOk()->json('data');
        $this->assertSame(['count' => 2, 'value' => 90000], $admin['excluded_summary']['cancelled']);
        $this->assertSame(['count' => 2, 'value' => 100000], $admin['excluded_summary']['picked_up']);
        $this->assertSame([1, 2, 8000], [$admin['needs_check'], $admin['needs_check_had_driver'], $admin['amount_due']]);
        $this->assertSame(['Asep'], $admin['check_details'][$cancelledDriven->id]['drivers']);
        $client = $this->actingAs($this->owner)->getJson("/api/v1/billing/invoices/{$invoice['id']}")->assertOk()->json('data');
        $this->assertSame(['count' => 2, 'value' => 100000], $client['excluded_summary']['picked_up']);
        $this->assertArrayNotHasKey('needs_check_had_driver', $client);
        $this->assertArrayNotHasKey('check_details', $client);
        $this->assertSame(1, collect($client['lines'])->where('needs_check', true)->count()); // only the delivered order without a driver
        $this->actingAs($this->owner)->getJson('/api/v1/billing/account?month=2027-01')->assertOk()->assertJsonMissingPath('data.month.0.calculation.needs_check_had_driver');
    }
}
