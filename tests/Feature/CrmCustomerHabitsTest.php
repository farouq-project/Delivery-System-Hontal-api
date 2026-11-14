<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrmCustomerHabitsTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();
        // Monday
        $this->travelTo(CarbonImmutable::parse('2026-11-16 10:00:00', config('app.timezone')));
        $this->merchant = Merchant::factory()->create();
    }

    private function customer(string $name, ?Merchant $merchant = null): Customer
    {
        return Customer::factory()->create(['merchant_id' => ($merchant ?? $this->merchant)->id, 'customer_name' => $name]);
    }

    private function order(Customer $customer, string $date, array $extra = []): DeliveryOrder
    {
        return DeliveryOrder::factory()->create(array_merge([
            'merchant_id'             => $customer->merchant_id,
            'customer_id'             => $customer->id,
            'customer_name'           => $customer->customer_name,
            'product_name'            => 'Galon x1',
            'requested_delivery_date' => $date,
            'status'                  => 'delivered',
            'order_value'             => 20000,
        ], $extra));
    }

    private function fetch(): array
    {
        $owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->merchant->id]);

        $data = $this->actingAs($owner)->getJson('/api/v1/crm/customer-habits')->assertOk()->json('data');

        return [$data, collect($data['customers'])->keyBy('customer_name')];
    }

    public function test_it_derives_gap_category_usual_weekday_products_and_status(): void
    {
        $weekly = $this->customer('Weekly Monday');
        foreach (['2026-10-19', '2026-10-26', '2026-11-02', '2026-11-09'] as $date) {
            $this->order($weekly, $date, ['items' => [['name' => 'Galon', 'quantity' => 2]], 'product_name' => 'Galon x2']);
        }
        $this->order($weekly, '2026-11-09', ['product_name' => 'Gas 3kg x1']); // same day: one purchase day
        $this->order($weekly, '2026-11-16', ['status' => 'cancelled']);           // ignored

        $late = $this->customer('Late Buyer');
        $this->order($late, '2026-11-04', ['product_name' => 'Gas 3kg x1, Galon x2']);
        $this->order($late, '2026-11-08', ['product_name' => 'Gas 3kg x1']);

        $once = $this->customer('Bought Once');
        $this->order($once, '2026-08-01');

        $booked = $this->customer('Already Booked');
        $this->order($booked, '2026-11-10');
        $this->order($booked, '2026-11-18', ['status' => 'pending']);

        $this->customer('Never Ordered');

        [$data, $rows] = $this->fetch();

        $this->assertSame('2026-11-16', $data['today']);
        $this->assertSame(1, $data['summary']['never_purchased']);
        $this->assertCount(4, $rows);

        $w = $rows['Weekly Monday'];
        $this->assertSame(4, $w['purchase_days']);
        $this->assertSame(5, $w['total_orders']);
        $this->assertSame('2026-11-09', $w['last_purchase_date']);
        $this->assertSame(7, $w['days_since_last']);
        $this->assertEquals(7, $w['avg_gap_days']);
        $this->assertSame('weekly', $w['category']);
        $this->assertSame([1], $w['usual_weekdays']);
        $this->assertSame([4, 0, 0, 0, 0, 0, 0], $w['weekday_counts']);
        $this->assertSame('Galon', $w['top_products'][0]['name']);
        $this->assertEquals(1, $w['top_products'][0]['share']);
        $this->assertSame('Gas 3kg', $w['top_products'][1]['name']);
        $this->assertSame('2026-11-16', $w['next_expected_date']);
        $this->assertSame('due', $w['status']);

        $l = $rows['Late Buyer'];
        $this->assertSame('weekly', $l['category']);          // 4-day gap
        $this->assertSame('2026-11-12', $l['next_expected_date']);
        $this->assertSame('overdue', $l['status']);
        $this->assertSame(['Gas 3kg', 'Galon'], array_column($l['top_products'], 'name'));
        $this->assertSame([], $l['usual_weekdays']);          // one purchase per weekday — no pattern yet

        $this->assertSame('one_time', $rows['Bought Once']['category']);
        $this->assertSame('lapsed', $rows['Bought Once']['status']);
        $this->assertNull($rows['Bought Once']['avg_gap_days']);

        $this->assertSame('scheduled', $rows['Already Booked']['status']);
        $this->assertSame('2026-11-18', $rows['Already Booked']['next_expected_date']);
        $this->assertSame('2026-11-10', $rows['Already Booked']['last_purchase_date']);
    }

    public function test_it_only_shows_the_users_own_merchant(): void
    {
        $other = Merchant::factory()->create();
        $this->order($this->customer('Mine'), '2026-11-10');
        $this->order($this->customer('Theirs', $other), '2026-11-10');

        [, $rows] = $this->fetch();

        $this->assertSame(['Mine'], $rows->keys()->all());
    }

    public function test_dispatchers_cannot_open_the_crm(): void
    {
        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $this->merchant->id]);

        $this->actingAs($dispatcher)->getJson('/api/v1/crm/customer-habits')->assertForbidden();
    }
}
