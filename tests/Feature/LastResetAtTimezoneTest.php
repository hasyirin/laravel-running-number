<?php

use Hasyirin\RunningNumber\Enums\ResetInterval;
use Hasyirin\RunningNumber\Models\RunningNumber;
use Hasyirin\RunningNumber\RunningNumberManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['app.timezone' => 'Asia/Kuala_Lumpur']);
    date_default_timezone_set('Asia/Kuala_Lumpur');
});

afterEach(fn () => Carbon::setTestNow());

function skipUnlessPostgres(): void
{
    if (DB::connection()->getDriverName() !== 'pgsql') {
        test()->markTestSkipped('Needs PostgreSQL.');
    }
}

function useKualaLumpurSessionZone(bool $timestamptz): void
{
    if ($timestamptz) {
        DB::statement('alter table running_numbers alter column last_reset_at type timestamptz');
    }

    DB::statement("set time zone 'Asia/Kuala_Lumpur'");
}

function travelToKualaLumpur(string $time): Carbon
{
    $now = Carbon::parse($time, 'Asia/Kuala_Lumpur');
    Carbon::setTestNow($now);

    return $now;
}

function createYearlyType(string $path): void
{
    $manager = new RunningNumberManager;

    match ($path) {
        'upsert' => $manager->registerFor('invoice', ResetInterval::YEARLY, timezone: 'Asia/Kuala_Lumpur'),
        'model' => RunningNumber::query()->create(['type' => 'invoice', 'reset_interval' => ResetInterval::YEARLY, 'timezone' => 'Asia/Kuala_Lumpur']),
    };
}

/**
 * @return array{0: string, 1: string, 2: int}
 */
function generateAcrossNewYear(): array
{
    $manager = new RunningNumberManager;

    travelToKualaLumpur('2027-01-01 00:30:00');
    $first = $manager->generateFor('invoice', null, 0, null);

    travelToKualaLumpur('2027-01-01 01:00:00');
    $second = $manager->generateFor('invoice', null, 0, null);

    return [$first, $second, RunningNumber::query()->type('invoice')->value('reset_cycle')];
}

function storedEpoch(): int
{
    return (int) DB::table('running_numbers')->where('type', 'invoice')->value(DB::raw('extract(epoch from last_reset_at)'));
}

it('stores the correct instant in a timestamptz column with a non-UTC session zone', function (string $path) {
    skipUnlessPostgres();
    useKualaLumpurSessionZone(timestamptz: true);

    $createdAt = travelToKualaLumpur('2026-12-31 12:00:00');
    createYearlyType($path);

    expect(storedEpoch())->toBe($createdAt->getTimestamp())
        ->and(RunningNumber::query()->type('invoice')->first()->last_reset_at->equalTo($createdAt))->toBeTrue();

    $cycle = RunningNumber::query()->type('invoice')->value('reset_cycle');

    expect(generateAcrossNewYear())->toBe(['1', '2', $cycle + 1])
        ->and(storedEpoch())->toBe(Carbon::parse('2027-01-01 00:30:00', 'Asia/Kuala_Lumpur')->getTimestamp());
})->with(['upsert', 'model']);

it('keeps storing UTC wall-clock text in a timestamp column with a non-UTC session zone', function (string $path) {
    skipUnlessPostgres();
    useKualaLumpurSessionZone(timestamptz: false);

    travelToKualaLumpur('2026-12-31 12:00:00');
    createYearlyType($path);

    expect(DB::table('running_numbers')->where('type', 'invoice')->value('last_reset_at'))->toBe('2026-12-31 04:00:00');

    $cycle = RunningNumber::query()->type('invoice')->value('reset_cycle');

    expect(generateAcrossNewYear())->toBe(['1', '2', $cycle + 1])
        ->and(DB::table('running_numbers')->where('type', 'invoice')->value('last_reset_at'))->toBe('2026-12-31 16:30:00');
})->with(['upsert', 'model']);

it('resets once at the type boundary when app.timezone is not UTC', function (string $path) {
    travelToKualaLumpur('2026-12-31 12:00:00');
    createYearlyType($path);

    expect(DB::table('running_numbers')->where('type', 'invoice')->value('last_reset_at'))->toBe('2026-12-31 04:00:00');

    $cycle = RunningNumber::query()->type('invoice')->value('reset_cycle');

    expect(generateAcrossNewYear())->toBe(['1', '2', $cycle + 1])
        ->and(DB::table('running_numbers')->where('type', 'invoice')->value('last_reset_at'))->toBe('2026-12-31 16:30:00')
        ->and(RunningNumber::query()->type('invoice')->first()->last_reset_at->format('Y-m-d H:i:s P'))->toBe('2027-01-01 00:30:00 +08:00');
})->with(['upsert', 'model']);
