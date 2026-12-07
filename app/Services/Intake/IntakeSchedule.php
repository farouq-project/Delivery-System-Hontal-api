<?php

namespace App\Services\Intake;

use App\Models\MerchantSetting;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The next delivery day: today when today is a working day and the order comes in at least an
 * hour before the working day ends (15:00 when no hours are set), otherwise the next working day.
 * No working days set: every day is one.
 */
class IntakeSchedule
{
    private const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    public static function nextDeliveryDay(int $merchantId, string $timezone, ?CarbonInterface $at = null): Carbon
    {
        $settings = MerchantSetting::withoutGlobalScopes()->where('merchant_id', $merchantId)->first();
        $days = array_values(array_intersect(self::DAYS, array_map('strtolower', (array) ($settings?->working_days ?: self::DAYS)))) ?: self::DAYS;
        $now = Carbon::instance($at ?? now())->setTimezone($timezone);

        $cutoff = $settings?->working_hours_end
            ? $now->copy()->setTimeFromTimeString((string) $settings->working_hours_end)->subHour()
            : $now->copy()->setTime(15, 0);

        $day = $now->copy()->startOfDay();
        if ($now->gte($cutoff) || !in_array(self::DAYS[$day->dayOfWeek], $days, true)) {
            $day->addDay();
            while (!in_array(self::DAYS[$day->dayOfWeek], $days, true)) {
                $day->addDay();
            }
        }
        return $day;
    }

    /** A day the customer asked for: from today up to 30 days ahead */
    public static function acceptable(string $date, string $timezone): bool
    {
        try {
            $day = Carbon::createFromFormat('Y-m-d', $date, $timezone)->startOfDay();
        } catch (\Throwable) {
            return false;
        }
        $today = Carbon::now($timezone)->startOfDay();
        return $day->gte($today) && $day->lte($today->copy()->addDays(30));
    }

    /** "Senin, 8 Des 2026" */
    public static function label(?CarbonInterface $day, string $timezone): string
    {
        if (!$day) {
            return '-';
        }
        $names = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $d = Carbon::parse($day->format('Y-m-d'), $timezone);
        $today = Carbon::now($timezone)->startOfDay();
        $prefix = $d->isSameDay($today) ? 'Hari ini, ' : ($d->isSameDay($today->copy()->addDay()) ? 'Besok, ' : '');
        return $prefix . $names[$d->dayOfWeek] . ', ' . $d->day . ' ' . $months[$d->month - 1] . ' ' . $d->year;
    }
}
