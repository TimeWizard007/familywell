<?php

use Modules\Vehicles\FuelCardCalendar;
use Modules\Vehicles\FuelCardRollover;
use Modules\Vehicles\FuelFx;
use Modules\Vehicles\FuelMoney;
use Modules\Vehicles\FuelVolume;

it('builds day-1 periods as calendar months', function () {
    expect(FuelCardCalendar::containing('2026-12-01', 1))->toBe(['2026-12-01', '2026-12-31'])
        ->and(FuelCardCalendar::containing('2026-12-31', 1))->toBe(['2026-12-01', '2026-12-31']);
});

it('builds day-10 and day-15 periods across month boundaries', function () {
    expect(FuelCardCalendar::containing('2026-12-10', 10))->toBe(['2026-12-10', '2027-01-09'])
        ->and(FuelCardCalendar::containing('2027-01-09', 10))->toBe(['2026-12-10', '2027-01-09'])
        ->and(FuelCardCalendar::containing('2026-12-15', 15))->toBe(['2026-12-15', '2027-01-14']);
});

it('clamps day 31 in February and restores it in March', function () {
    expect(FuelCardCalendar::containing('2026-02-15', 31))->toBe(['2026-01-31', '2026-02-27'])
        ->and(FuelCardCalendar::containing('2026-02-28', 31))->toBe(['2026-02-28', '2026-03-30'])
        ->and(FuelCardCalendar::containing('2026-03-31', 31))->toBe(['2026-03-31', '2026-04-29']);
});

it('uses 29 February in a leap year for start day 31', function () {
    expect(FuelCardCalendar::containing('2024-02-15', 31))->toBe(['2024-01-31', '2024-02-28'])
        ->and(FuelCardCalendar::containing('2024-02-29', 31))->toBe(['2024-02-29', '2024-03-30'])
        ->and(FuelCardCalendar::containing('2024-02-29', 30))->toBe(['2024-02-29', '2024-03-29']);
});

it('clamps start days 29 and 30 in February', function () {
    expect(FuelCardCalendar::containing('2026-02-28', 29))->toBe(['2026-02-28', '2026-03-28'])
        ->and(FuelCardCalendar::containing('2026-02-28', 30))->toBe(['2026-02-28', '2026-03-29']);
});

it('bridges a billing-day change without a gap or overlap', function () {
    expect(FuelCardCalendar::following('2027-01-09', 15))->toBe(['2027-01-10', '2027-01-14'])
        ->and(FuelCardCalendar::following('2027-01-14', 15))->toBe(['2027-01-15', '2027-02-14'])
        ->and(FuelCardCalendar::following('2027-01-09', 1))->toBe(['2027-01-10', '2027-01-31'])
        ->and(FuelCardCalendar::following('2027-01-09', 10))->toBe(['2027-01-10', '2027-02-09']);
});

it('keeps US and imperial gallons distinct with exact nanolitre factors', function () {
    expect(FuelVolume::toNanolitres('1', 'l'))->toBe(1_000_000_000)
        ->and(FuelVolume::toNanolitres('1', 'us_gal'))->toBe(3_785_411_784)
        ->and(FuelVolume::toNanolitres('1', 'imp_gal'))->toBe(4_546_090_000)
        ->and(FuelVolume::toNanolitres('1', 'us_gal'))->not->toBe(FuelVolume::toNanolitres('1', 'imp_gal'));
});

it('converts money with integer hundredths', function () {
    expect(FuelMoney::toMinor('90.50'))->toBe(9050)
        ->and(FuelMoney::toMinor('10'))->toBe(1000)
        ->and(FuelMoney::convertMinor(10000, '4.5'))->toBe(45000);
});

it('caps rollover at one extra base and never carries overspend', function () {
    expect(FuelCardRollover::carry(1000, 0, 400, true))->toBe(600)
        ->and(FuelCardRollover::carry(1000, 600, 100, true))->toBe(1000)
        ->and(FuelCardRollover::carry(1000, 0, 1400, true))->toBe(0)
        ->and(FuelCardRollover::carry(1000, 0, 400, false))->toBe(0)
        ->and(FuelCardRollover::carry(null, 0, 0, true))->toBe(0);
});

it('never treats a missing FX rate as 1:1', function () {
    expect(FuelFx::resolve(10000, 'RON', 'EUR', '2026-12-01', 2010))
        ->toMatchArray(['status' => 'manual', 'money_minor' => 2010]);
});
