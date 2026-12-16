<?php

namespace Illuminate\Tests\Support;

use BadMethodCallException;
use Carbon\Carbon as BaseCarbon;
use Carbon\CarbonImmutable as BaseCarbonImmutable;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class SupportCarbonTest extends TestCase
{
    /**
     * @var \Illuminate\Support\Carbon
     */
    protected $now;

    protected function setUp(): void
    {
        Carbon::setTestNow($this->now = Carbon::create(2017, 6, 27, 13, 14, 15, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::serializeUsing(null);
    }

    public function testInstance()
    {
        $this->assertInstanceOf(Carbon::class, $this->now);
        $this->assertInstanceOf(DateTimeInterface::class, $this->now);
        $this->assertInstanceOf(BaseCarbon::class, $this->now);
        $this->assertInstanceOf(Carbon::class, $this->now);
    }

    public function testCarbonIsMacroableWhenNotCalledStatically()
    {
        Carbon::macro('diffInDecades', function (?Carbon $dt = null, $abs = true): int {
            return (int) ($this->diffInYears($dt, $abs) / 10);
        });

        $this->assertSame(2, $this->now->diffInDecades(Carbon::now()->addYears(25)));
    }

    public function testCarbonIsMacroableWhenCalledStatically()
    {
        Carbon::macro('twoDaysAgoAtNoon', function () {
            return Carbon::now()->subDays(2)->setTime(12, 0, 0);
        });

        $this->assertSame('2017-06-25 12:00:00', Carbon::twoDaysAgoAtNoon()->toDateTimeString());
    }

    public function testCarbonRaisesExceptionWhenStaticMacroIsNotFound()
    {
        $this->expectExceptionObject(new BadMethodCallException('nonExistingStaticMacro does not exist.'));

        Carbon::nonExistingStaticMacro();
    }

    public function testCarbonRaisesExceptionWhenMacroIsNotFound()
    {
        $this->expectExceptionObject(new BadMethodCallException('nonExistingMacro does not exist.'));

        Carbon::now()->nonExistingMacro();
    }

    public function testCarbonAllowsCustomSerializer()
    {
        Carbon::serializeUsing(function (Carbon $carbon) {
            return $carbon->getTimestamp();
        });

        $result = json_decode(json_encode($this->now), true);

        $this->assertSame(1498569255, $result);
    }

    public function testCarbonCanSerializeToJson()
    {
        $this->assertSame('2017-06-27T13:14:15.000000Z', $this->now->jsonSerialize());
    }

    public function testSetStateReturnsCorrectType()
    {
        $carbon = Carbon::__set_state([
            'date' => '2017-06-27 13:14:15.000000',
            'timezone_type' => 3,
            'timezone' => 'UTC',
        ]);

        $this->assertInstanceOf(Carbon::class, $carbon);
    }

    public function testDeserializationOccursCorrectly()
    {
        $carbon = new Carbon('2017-06-27 13:14:15.000000');
        $serialized = 'return '.var_export($carbon, true).';';
        $deserialized = eval($serialized);

        $this->assertInstanceOf(Carbon::class, $deserialized);
    }

    public function testSetTestNowWillPersistBetweenImmutableAndMutableInstance()
    {
        Carbon::setTestNow(new Carbon('2017-06-27 13:14:15.000000'));

        $this->assertSame('2017-06-27 13:14:15', Carbon::now()->toDateTimeString());
        $this->assertSame('2017-06-27 13:14:15', BaseCarbon::now()->toDateTimeString());
        $this->assertSame('2017-06-27 13:14:15', BaseCarbonImmutable::now()->toDateTimeString());
    }

    public function testCarbonIsConditionable()
    {
        $this->assertTrue(Carbon::now()->when(null, fn (Carbon $carbon) => $carbon->addDay())->isToday());
        $this->assertTrue(Carbon::now()->when(true, fn (Carbon $carbon) => $carbon->addDay())->isTomorrow());
    }

    public function testCreateFromUid()
    {
        $ulid = Carbon::createFromId('01DXH9C4P0ED4AGJJP9CRKQ55C');
        $this->assertSame('2020-01-01 19:30:00.000000', $ulid->toDateTimeString('microsecond'));

        $uuidv1 = Carbon::createFromId('71513cb4-f071-11ed-a0cf-325096b39f47');
        $this->assertSame('2023-05-12 03:02:34.147346', $uuidv1->toDateTimeString('microsecond'));

        $uuidv2 = Carbon::createFromId('000003e8-f072-21ed-9200-325096b39f47');
        $this->assertSame('2023-05-12 03:06:33.529139', $uuidv2->toDateTimeString('microsecond'));

        $uuidv6 = Carbon::createFromId('1edf0746-5d1c-6ce8-88ad-e0cb4effa035');
        $this->assertSame('2023-05-12 03:23:43.347428', $uuidv6->toDateTimeString('microsecond'));

        $uuidv7 = Carbon::createFromId('01880dfa-2825-72e4-acbb-b1e4981cf8af');
        $this->assertSame('2023-05-12 03:21:18.117000', $uuidv7->toDateTimeString('microsecond'));
    }

    public function testPlus(): void
    {
        $carbon = Carbon::parse('2026-01-31');
        $this->assertSame('2026-03-03', $carbon->plus(months: 1, overflow: true)->toDateString());

        $carbon = Carbon::parse('2026-01-31');
        $this->assertSame('2026-02-28', $carbon->plus(months: 1, overflow: false)->toDateString());
    }

    public function testMinus(): void
    {
        $carbon = Carbon::parse('2026-05-31');
        $this->assertSame('2026-05-01', $carbon->minus(months: 1, overflow: true)->toDateString());

        $carbon = Carbon::parse('2026-05-31');
        $this->assertSame('2026-04-30', $carbon->minus(months: 1, overflow: false)->toDateString());
    }

    public function testToIsoStringMatchesCarbon(): void
    {
        $base = new ReflectionMethod(BaseCarbon::class, 'toISOString');

        $dates = [
            Carbon::create(2026, 1, 1, 0, 0, 0, 'UTC'),
            Carbon::create(2024, 3, 10, 2, 30, 0, 'America/New_York')->setMicrosecond(123456),
            Carbon::create(2024, 11, 3, 1, 30, 0, 'America/New_York')->setMicrosecond(999999),
            Carbon::create(1969, 12, 31, 23, 59, 59, 'Asia/Kolkata')->setMicrosecond(1),
            Carbon::create(999, 1, 2, 3, 4, 5, '+05:30'),
            Carbon::create(1, 1, 1, 0, 0, 0, '+14:00'),
            Carbon::create(9999, 12, 31, 23, 59, 59, '-11:00'),
            Carbon::create(10000, 1, 1, 0, 0, 0, '+14:00'),
            Carbon::create(12345, 6, 7, 8, 9, 10, 'UTC'),
            Carbon::create(2020, 1, 1, 0, 0, 0, 'UTC')->setYear(-5),
            Carbon::create(2020, 1, 1, 0, 0, 0, 'UTC')->setYear(0),
            Carbon::createFromTimestamp(1700000000.5, 'Pacific/Chatham'),
        ];

        foreach ($dates as $date) {
            $state = $date->format('Y-m-d H:i:s.u e');

            $this->assertSame($base->invoke($date), $date->toISOString());
            $this->assertSame($base->invoke($date, true), $date->toISOString(true));
            $this->assertSame($base->invoke($date), $date->toJSON());
            $this->assertSame($state, $date->format('Y-m-d H:i:s.u e'));
        }

        $this->assertSame('2026-01-01T00:00:00.000000Z', Carbon::create(2026, 1, 1, 0, 0, 0, 'UTC')->toISOString());
        $this->assertSame('2024-03-10T07:30:00.123456Z', $dates[1]->toISOString());
        $this->assertNull($dates[10]->toISOString());
    }

    public function testToIsoStringOfSubclassUsesOverriddenFormatting(): void
    {
        $date = new class('2026-01-01 00:00:00', 'UTC') extends Carbon
        {
            public function isoFormat(string $format, ?string $originalFormat = null): string
            {
                return 'custom';
            }
        };

        $this->assertSame('custom', $date->toISOString());
    }

    public function testCreateFromDatabaseFormatMatchesCreateFromFormat(): void
    {
        Carbon::setTestNow();

        $timezone = date_default_timezone_get();

        try {
            foreach (['UTC', 'America/New_York', 'Asia/Kolkata'] as $zone) {
                date_default_timezone_set($zone);

                foreach (['2026-01-01 00:00:00', '2024-03-10 02:30:00', '2024-11-03 01:30:00', '0001-01-01 00:00:00', '9999-12-31 23:59:59', '2026-01-01 00:00:00'] as $value) {
                    $expected = Carbon::createFromFormat('Y-m-d H:i:s', $value);
                    $actual = Carbon::createFromDatabaseFormat($value);

                    $this->assertSame(Carbon::class, $actual::class);
                    $this->assertEquals($expected, $actual);
                    $this->assertSame(serialize($expected), serialize($actual));
                    $this->assertSame($expected->format('c u e U'), $actual->format('c u e U'));
                    $this->assertSame($zone, $actual->getTimezone()->getName());
                    $this->assertFalse(Carbon::getLastErrors());

                    // Every call returns its own instance, which can be changed like any other date.
                    $actual->year = 2000;
                    $actual->addDay();
                    $this->assertSame($expected->format('c u e U'), Carbon::createFromDatabaseFormat($value)->format('c u e U'));
                }
            }
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testCreateFromDatabaseFormatLeavesOtherValuesToCarbon(): void
    {
        Carbon::setTestNow();

        foreach (['2024-02-30 00:00:00', '2024-13-01 00:00:00', '2024-01-01 24:00:00', '2024-01-01 00:00:60', '2024-01-01', '2024-01-01T00:00:00', "2024-01-01 00:00:00\n", '2024-01-01 00:00:00.000000', '0000-00-00 00:00:00', ''] as $value) {
            $this->assertNull(Carbon::createFromDatabaseFormat($value), $value);
        }

        $this->assertNotNull(Carbon::createFromDatabaseFormat('2024-01-01 00:00:00'));

        Carbon::setTestNow('2020-05-05 05:05:05');
        $this->assertNull(Carbon::createFromDatabaseFormat('2024-01-01 00:00:00'));
        Carbon::setTestNow();

        $subclass = new class extends Carbon {};
        $this->assertNull($subclass::createFromDatabaseFormat('2024-01-01 00:00:00'));
    }

    public function testCreateFromDatabaseFormatClearsParserErrorsLikeCarbon(): void
    {
        Carbon::setTestNow();

        Carbon::createFromDatabaseFormat('2024-01-01 00:00:00');

        // An invalid day leaves a parser warning behind, which parsing the next date clears.
        Carbon::createFromFormat('Y-m-d H:i:s', '2024-02-30 00:00:00');
        $this->assertNotFalse(Carbon::getLastErrors());
        $this->assertNotFalse(DateTime::getLastErrors());

        $date = Carbon::createFromDatabaseFormat('2024-01-01 00:00:00');

        $this->assertSame('2024-01-01 00:00:00', $date->toDateTimeString());
        $this->assertFalse(Carbon::getLastErrors());
        $this->assertFalse(DateTime::getLastErrors());
    }
}
