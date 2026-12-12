# The Laravel scheduler — investigation (12 December 2026)

"The scheduler still isn't running" in the earlier audit means **Laravel's task scheduler** (`php artisan schedule:run`),
not the WhatsApp queue worker and not any follow-up or messaging feature.

## What is scheduled

`routes/console.php`:

```php
Schedule::command('customers:recalculate-health')->dailyAt('03:00');
Schedule::command('kirim:close-batch')->everyThirtyMinutes();
```

| Task | Code | What it does | Used by |
|---|---|---|---|
| `customers:recalculate-health`, daily 03:00 | `app/Console/Commands/RecalculateCustomerHealth.php` → `CustomerHealthService::updateHealth()`, `CustomerSegmentationService`; thresholds in `app/Analytics/BusinessRuleRegistry.php` (active 30, at risk 60, dormant 90, lost 180 days without an order) | Re-classifies every customer's health (healthy / active / at risk / dormant / lost) and segment in `customer_profiles`, for merchants with the `customer_domain` feature | Customer list filter "Health", the customer profile's health badge (`customers/[id]`, `customer-summary-card`), the executive dashboard's "Dormant / Lost" and "Requires attention", BI customer counts (`GrowthDashboardController`) |
| `kirim:close-batch`, every 30 minutes | `app/Console/Commands/CloseKirimBatchCommand.php` → `KirimBatchService::closeExpiredBatches()` / `getOrOpenBatch()` | Closes expired Hontal Kirim pickup windows and opens the next one | Hontal Kirim (pooled courier service) only |

Neither task sends WhatsApp messages, notifications, reports or customer follow-ups.

Health is also updated when an order is created or changes (`DeliveryOrderObserver` → `CustomerProfileService::recalculate()`
→ `CustomerHealthService::updateHealth()`). The daily task is what moves a customer who **stops** ordering to at risk,
dormant or lost: without a new order, nothing else re-evaluates them.

## Is it running on production? No

Checked read-only on the server, 12 December 2026:

- `php artisan schedule:list` shows both tasks, so they are **configured in code**.
- There is no `crontab` command over SSH; on this host cron jobs are set in hPanel (not visible from here). A cron job
  does process the queue (a test job is picked up within a minute after each deploy), but nothing runs
  `schedule:run`, as the next two points show.
- `hontal_kirim_batches` has **0 rows**. `kirim:close-batch` opens a batch on every run, so it has never run.
- `customer_profiles`: 2,162 healthy, 181 active, 56 at risk, **0 dormant, 0 lost**, while **370** profiles have a last
  order more than 90 days ago. `customers:recalculate-health` has never run either.

Configured, not running: the missing piece is one cron entry, no code.

## Is it needed for current operations?

Not for orders, routing, dispatch, the driver app, klotter, WhatsApp, the CRM "Follow up today" list or the new
billing. The follow-up list uses `CustomerHabitService` (calculated live when the page opens), and invoices are issued
by Hontal's admin by hand.

If it stays off:
- customer health and segments stay stale: customers who stopped buying keep showing as healthy or active, and
  "Dormant / Lost" stays 0 on dashboards and in BI;
- Hontal Kirim batch windows would never close or open by themselves (Kirim has only test data today).

## To turn it on (not done, needs approval)

Add one hPanel cron job, every minute:

```
* * * * * /opt/alt/php83/usr/bin/php /home/u377056002/hontal-api/artisan schedule:run >> /dev/null 2>&1
```

Expect on the first night: about 370 customers move to dormant or lost, which changes those dashboard and BI figures.
Kirim would start opening batch windows every 30 minutes (harmless while Kirim is unused, but worth knowing).

## Future automatic follow-up

There is no automatic follow-up or promotional messaging today, and nothing in this task turns it on. If it is built
later, it needs the scheduler (or delayed queue jobs) to decide daily who to contact, plus the WhatsApp Cloud API with
approved message templates, customer consent records and an opt-out. The scheduler is a prerequisite, not the feature.
