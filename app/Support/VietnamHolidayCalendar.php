<?php

namespace App\Support;

use Carbon\CarbonInterface;
use IntlCalendar;

class VietnamHolidayCalendar
{
    // Officially announced full holiday periods, including adjacent days off.
    // 2026: https://en.baochinhphu.vn/ministry-of-home-affairs-announces-2026-holiday-schedule-111251017163421877.htm
    // 2027: https://xaydungchinhsach.chinhphu.vn/lich-nghi-tet-nghi-le-2027-119261115134738791.htm
    private const ANNOUNCED_PERIODS = [
        2026 => [
            ['2026-02-14', '2026-02-22'],
            ['2026-08-29', '2026-09-02'],
        ],
        2027 => [
            ['2027-01-01', '2027-01-03'],
            ['2027-02-04', '2027-02-10'],
            ['2027-04-16', '2027-04-18'],
            ['2027-04-30', '2027-05-03'],
            ['2027-09-02', '2027-09-05'],
        ],
    ];

    public static function isHoliday(CarbonInterface $date): bool
    {
        $day = $date->format('Y-m-d');
        $year = (int) $date->format('Y');
        $monthDay = $date->format('m-d');

        if (in_array($monthDay, ['01-01', '04-30', '05-01', '09-02'], true)
            || ($year >= 2027 && $monthDay === '07-27')
            || ($year >= 2026 && $monthDay === '11-24')) {
            return true;
        }

        foreach (self::ANNOUNCED_PERIODS[$year] ?? [] as [$from, $to]) {
            if ($day >= $from && $day <= $to) {
                return true;
            }
        }

        // The lunar dates recur each year; the published periods above cover
        // the exact announced days off for years with an official schedule.
        $calendar = IntlCalendar::createInstance('Asia/Ho_Chi_Minh', 'en_US@calendar=chinese');
        $noon = new \DateTimeImmutable($day.' 12:00:00', new \DateTimeZone('Asia/Ho_Chi_Minh'));
        $calendar->setTime($noon->getTimestamp() * 1000);
        $month = $calendar->get(IntlCalendar::FIELD_MONTH) + 1;
        $lunarDay = $calendar->get(IntlCalendar::FIELD_DAY_OF_MONTH);
        $leapMonth = (bool) $calendar->get(IntlCalendar::FIELD_IS_LEAP_MONTH);

        return ! $leapMonth && (
            ($month === 1 && $lunarDay <= 5)
            || ($month === 12 && $lunarDay >= 28)
            || ($month === 3 && $lunarDay === 10)
        );
    }
}
