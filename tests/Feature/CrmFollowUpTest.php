<?php

namespace Tests\Feature;

use App\Models\CrmFollowUp;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The CRM's "Follow up today": due and overdue customers, ticked "OK" one by one or all at once */
class CrmFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $merchant;

    private User $owner;

    /** @var array<string, Customer> */
    private array $c = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-16 10:00:00', config('app.timezone'))); // a Monday
        $this->merchant = Merchant::factory()->create();
        $this->owner = User::factory()->create(['role' => 'merchant_owner', 'merchant_id' => $this->merchant->id, 'name' => 'Ani Owner']);

        // Weekly buyers in different states today
        $this->buys('Ani', ['10-19', '10-26', '11-02', '11-09']);          // expected today: due
        $this->buys('Budi', ['10-20', '10-27', '11-03']);                  // expected 11-10: overdue 6 days
        $this->buys('Gita', ['10-13', '10-20', '10-27']);                  // expected 11-03: overdue 13 days
        $this->buys('Citra', ['11-01', '11-08', '11-15']);                 // expected 11-22: on track
        $this->buys('Dedi', ['10-20', '10-27', '11-03', '11-18']);         // already ordered for Wednesday
        $this->buys('Eko', ['11-10']);                                     // one purchase so far
        $this->buys('Fani', ['08-01', '08-08', '08-15']);                  // lapsed: reactivation, not a routine follow-up
    }

    private function buys(string $name, array $days): void
    {
        $this->c[$name] = Customer::factory()->create(['merchant_id' => $this->merchant->id, 'customer_name' => $name, 'phone' => '0812000' . strlen($name)]);
        foreach ($days as $d) {
            DeliveryOrder::factory()->create(['merchant_id' => $this->merchant->id, 'customer_id' => $this->c[$name]->id, 'customer_name' => $name,
                'product_name' => 'Galon x1', 'requested_delivery_date' => "2026-{$d}", 'status' => "2026-{$d}" > '2026-11-16' ? 'pending' : 'delivered', 'order_value' => 20000]);
        }
    }

    private function list(bool $refresh = false, ?int $limit = null): array
    {
        $query = http_build_query(array_filter(['refresh' => $refresh ? 1 : null, 'limit' => $limit]));

        return $this->actingAs($this->owner)->getJson('/api/v1/crm/follow-ups' . ($query ? "?{$query}" : ''))->assertOk()->json('data');
    }

    private function mark(array $names, bool $done = true, ?int $limit = null): array
    {
        return $this->actingAs($this->owner)->postJson('/api/v1/crm/follow-ups', array_filter([
            'customer_ids' => array_map(fn ($n) => $this->c[$n]->id, $names), 'done' => $done, 'limit' => $limit,
        ], fn ($v) => $v !== null))->assertOk()->json('data');
    }

    public function test_today_lists_overdue_then_due_customers_most_urgent_first(): void
    {
        $data = $this->list();
        $this->assertSame('2026-11-16', $data['date']);
        $this->assertSame(['Gita', 'Budi', 'Ani'], array_column($data['items'], 'customer_name'));
        $this->assertSame(['overdue', 'overdue', 'due'], array_column($data['items'], 'status'));
        $this->assertSame([13, 6, 0], array_column($data['items'], 'days_late'));
        $this->assertSame([3, 0], [$data['total'], $data['done']]);
        $this->assertSame([40, 3, 0], [$data['limit'], $data['eligible'], $data['waiting']]); // the daily cap
        $this->assertSame('Galon', $data['items'][0]['top_products'][0]['name']);
    }

    public function test_the_days_list_is_capped_most_urgent_first_and_ticks_count_towards_the_cap(): void
    {
        $data = $this->list(false, 2);
        $this->assertSame(['Gita', 'Budi'], array_column($data['items'], 'customer_name'));
        $this->assertSame([2, 3, 1], [$data['total'], $data['eligible'], $data['waiting']]); // Ani waits

        $data = $this->mark(['Gita'], true, 2);
        $this->assertSame([['Gita', true], ['Budi', false]], array_map(fn ($i) => [$i['customer_name'], $i['done']], $data['items']));
        $this->assertSame(1, $data['waiting']); // ticking does not pull Ani in

        $data = $this->mark(['Budi'], true, 2);
        $this->assertSame([2, 2, 1], [$data['total'], $data['done'], $data['waiting']]); // all done for today

        $data = $this->list(false, 3); // "Show more"
        $this->assertSame(['Gita', 'Budi', 'Ani'], array_column($data['items'], 'customer_name'));
        $this->assertSame([false, 0], [$data['items'][2]['done'], $data['waiting']]);

        $data = $this->mark(['Ani'], true, 2); // back on the usual cap: everyone ticked today still shows
        $this->assertSame([3, 3, 0], [$data['total'], $data['done'], $data['waiting']]);
    }

    public function test_a_customer_beyond_the_cap_can_still_be_ticked(): void
    {
        $data = $this->mark(['Ani'], true, 1); // not shown with a cap of 1, but due today
        $this->assertSame([['Ani', true]], array_map(fn ($i) => [$i['customer_name'], $i['done']], $data['items']));
        $this->assertSame(2, $data['waiting']);
        $this->assertSame(1, CrmFollowUp::withoutGlobalScopes()->count());
    }

    public function test_ticking_one_records_who_and_unticking_takes_it_back(): void
    {
        $data = $this->mark(['Budi']);
        $budi = collect($data['items'])->firstWhere('customer_name', 'Budi');
        $this->assertSame([true, 'Ani Owner'], [$budi['done'], $budi['done_by']]);
        $this->assertSame([3, 1], [$data['total'], $data['done']]); // stays on today's list, ticked
        $this->assertSame('overdue', CrmFollowUp::withoutGlobalScopes()->sole()->habit_status);

        $data = $this->mark(['Budi'], false);
        $this->assertFalse(collect($data['items'])->firstWhere('customer_name', 'Budi')['done']);
        $this->assertSame(0, CrmFollowUp::withoutGlobalScopes()->count());
    }

    public function test_check_all_ticks_everyone_on_the_list_once(): void
    {
        $data = $this->mark(['Gita', 'Budi', 'Ani']);
        $this->assertSame([3, 3], [$data['total'], $data['done']]);
        $this->mark(['Gita', 'Budi', 'Ani']); // twice: still one row each
        $this->assertSame(3, CrmFollowUp::withoutGlobalScopes()->count());
    }

    public function test_a_customer_followed_up_comes_back_after_half_their_gap_if_they_still_have_not_ordered(): void
    {
        $this->mark(['Gita', 'Budi', 'Ani']);
        $this->travel(1)->day();
        $this->assertSame([], $this->list(true)['items']); // followed up yesterday: give them time

        $this->travel(3)->days(); // 4 days after: half of a 7-day gap
        $data = $this->list(true);
        $this->assertSame(['Budi', 'Ani'], array_column($data['items'], 'customer_name')); // still no order: back; Gita has lapsed by now
        $this->assertSame([false, false], array_column($data['items'], 'done'));
        $this->assertSame('2026-11-16', $data['items'][0]['last_followed_up']);
    }

    public function test_a_customer_who_orders_drops_off_the_list(): void
    {
        DeliveryOrder::factory()->create(['merchant_id' => $this->merchant->id, 'customer_id' => $this->c['Budi']->id, 'customer_name' => 'Budi',
            'product_name' => 'Galon x1', 'requested_delivery_date' => '2026-11-17', 'status' => 'pending', 'order_value' => 20000]);
        $this->assertSame(['Gita', 'Ani'], array_column($this->list(true)['items'], 'customer_name'));
    }

    public function test_only_the_merchants_own_customers_on_the_list_and_only_crm_roles(): void
    {
        $other = Customer::factory()->create(['merchant_id' => Merchant::factory()->create()->id, 'customer_name' => 'Lain']);
        $this->actingAs($this->owner)->postJson('/api/v1/crm/follow-ups', ['customer_ids' => [$other->id, $this->c['Citra']->id], 'done' => true])->assertOk();
        $this->assertSame(0, CrmFollowUp::withoutGlobalScopes()->count()); // another merchant's, and one not due: ignored
        $this->actingAs($this->owner)->postJson('/api/v1/crm/follow-ups', ['customer_ids' => [], 'done' => true])->assertStatus(422);

        $dispatcher = User::factory()->create(['role' => 'dispatcher', 'merchant_id' => $this->merchant->id]);
        $this->actingAs($dispatcher)->getJson('/api/v1/crm/follow-ups')->assertForbidden();
    }
}
