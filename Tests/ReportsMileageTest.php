<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use estuaries_modules\AssetManager\Reports\Mileage;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeDB;

/**
 * Miles from the Mileage Record's odometer readings, on the shapes the real
 * log holds: entries logged late and twice, "15,751", a trip's miles typed
 * where the odometer goes, a typo, and a long gap with no entries.
 */
final class ReportsMileageTest extends TestCase
{
    private static function r(string $date, string $value, string $where = ''): array
    {
        static $id = 0;

        return ['id' => ++$id, 'date' => $date, 'value' => $value, 'destination' => $where];
    }

    private static function counted(array $out): array
    {
        return array_map(static fn(array $e) => $e['miles'], $out);
    }

    public function testEachReadingCountsTheMilesSinceTheOneBelowIt(): void
    {
        $out = Mileage::trips([
            self::r('2023-07-17', '14771'),
            self::r('2023-07-21', '14775'),
            self::r('2023-07-25', '14871'),
        ], 1500);

        self::assertSame([0.0, 4.0, 96.0], self::counted($out));
        self::assertSame([null, null, null], array_column($out, 'problem'));
    }

    public function testACommaAndADuplicateAreFine(): void
    {
        $out = Mileage::trips([self::r('2023-10-06', '15745'), self::r('2023-10-17', '15,751'), self::r('2023-10-17', '15,751')], 1500);

        self::assertSame([0.0, 6.0, 0.0], self::counted($out));
    }

    /** Logged late: the miles still add up to highest minus lowest, and nothing is to check. */
    public function testAnEntryLoggedLateIsNotAProblem(): void
    {
        $out = Mileage::trips([self::r('2023-08-10', '15105'), self::r('2023-08-23', '14896', 'Bowie State'), self::r('2023-09-11', '15162')], 1500);

        self::assertSame(15162.0 - 14896.0, array_sum(self::counted($out)));
        self::assertSame([null, null, null], array_column($out, 'problem'));
    }

    /** One reading typed too high (25,648 for 24,648) once held back every reading after it. */
    public function testATypoInRangeLosesNoMiles(): void
    {
        $out = Mileage::trips([
            self::r('2026-01-20', '24600'), self::r('2026-01-28', '25648'), self::r('2026-02-05', '24718'),
            self::r('2026-02-12', '24920'), self::r('2026-03-06', '25700'),
        ], 1500);

        self::assertSame(1100.0, array_sum(self::counted($out)));
        self::assertSame([null, null, null, null, null], array_column($out, 'problem'));
    }

    public function testTripMilesTypedAsAnOdometerAreToCheck(): void
    {
        $out = Mileage::trips([self::r('2024-01-03', '16222'), self::r('2024-01-08', '128'), self::r('2024-01-10', '16350'), self::r('2024-01-24', '16524')], 1500);

        self::assertSame([0.0, 0.0, 128.0, 174.0], self::counted($out));
        self::assertSame("does not fit this vehicle's other readings", $out[1]['problem']);
        self::assertNull($out[0]['problem']);
    }

    public function testAWildTypoIsToCheck(): void
    {
        $out = Mileage::trips([self::r('2023-10-06', '15745'), self::r('2023-10-17', '157510'), self::r('2023-10-23', '15997'), self::r('2023-10-30', '16001')], 1500);

        self::assertSame(256.0, array_sum(self::counted($out)));
        self::assertSame("does not fit this vehicle's other readings", $out[1]['problem']);
    }

    /** A long gap between two runs of readings is joined, its jump not counted. */
    public function testALongGapIsNotMiles(): void
    {
        $out = Mileage::trips([
            self::r('2023-01-01', '10000'), self::r('2023-01-08', '10100'), self::r('2023-01-15', '10200'),
            self::r('2024-06-01', '14000'), self::r('2024-06-08', '14050'), self::r('2024-06-15', '14120'),
        ], 1500);

        self::assertSame([0.0, 100.0, 100.0, 0.0, 50.0, 70.0], self::counted($out));
        self::assertSame('a jump of 3,800 miles from the reading below it, not counted', $out[3]['problem']);
    }

    public function testNotANumberIsToCheck(): void
    {
        $out = Mileage::trips([self::r('2023-10-06', '15745'), self::r('2023-10-07', 'n/a'), self::r('2023-10-08', ''), self::r('2023-10-09', '15800')], 1500);

        self::assertSame('not a number', $out[1]['problem']);
        self::assertSame('no reading', $out[2]['problem']);
        self::assertSame(55.0, array_sum(self::counted($out)));
    }

    public function testTheListComesBackInDateOrderThenEntryOrder(): void
    {
        $out = Mileage::trips([
            ['id' => 9, 'date' => '2026-05-30', 'value' => '26357', 'destination' => ''],
            ['id' => 3, 'date' => '2026-05-12', 'value' => '25987', 'destination' => ''],
            ['id' => 5, 'date' => '2026-05-13', 'value' => '26164', 'destination' => ''],
        ], 1500);

        self::assertSame([3, 5, 9], array_column($out, 'id'));
        self::assertSame([0.0, 177.0, 193.0], self::counted($out));
    }

    /** The Ford Fusion, 2025-02-28: "230" for the trip to Shepherdstown, between 38,012.7 and 38,593.5. */
    public function testTripMilesBecomeTheOdometerTheyShouldHaveBeen(): void
    {
        $fixes = Mileage::corrections([
            ['id' => 4243, 'date' => '2024-12-13 09:26:54', 'value' => '37737'],
            ['id' => 4344, 'date' => '2025-01-18 19:27:14', 'value' => '38012.7'],
            ['id' => 4393, 'date' => '2025-02-28 11:09:23', 'value' => '230', 'destination' => 'Shepherdstown WV'],
            ['id' => 4397, 'date' => '2025-04-02 17:19:42', 'value' => '38593.5'],
        ], 1500);

        self::assertSame([['id' => 4393, 'date' => '2025-02-28 11:09:23', 'from' => '230', 'to' => '38242.7']], $fixes);
    }

    private const CONFIG = ['type' => 'State Vehicles', 'form' => 'Mileage Record', 'odometer' => 'Mileage', 'gallons' => 'Gas: Gallons',
                            'cost' => 'Gas: cost', 'destination' => 'Destination', 'max_trip' => 1500];

    /** The Ford Fusion's log around 2025-02-28, before the 1.12.0 fix, and a second vehicle. */
    private static function fusion(): FakeDB
    {
        $db = new FakeDB();
        $log = static fn(int $id, int $asset, string $sub, int $field, string $text, string $when) =>
            ['asset_log_id' => $id, 'assets_id' => $asset, 'submission_instance' => $sub, 'asset_field_id' => $field, 'text' => $text, 'date_logged' => $when];
        $db->answerByQuery([
            'FROM asset_types WHERE title' => ['asset_types_id' => 1],
            'FROM asset_field_groups WHERE asset_types_id' => ['asset_field_groups_id' => 2],
            'FROM asset_field WHERE asset_types_id' => [
                ['asset_field_id' => 15, 'form_label' => 'Destination'], ['asset_field_id' => 16, 'form_label' => 'Gas: Gallons'],
                ['asset_field_id' => 17, 'form_label' => 'Gas: cost'], ['asset_field_id' => 21, 'form_label' => 'Mileage'],
            ],
            'FROM assets WHERE asset_types_id' => [['assets_id' => 1, 'title' => 'Ford Fusion', 'is_active' => 1], ['assets_id' => 5, 'title' => 'Chevy Impala', 'is_active' => 1]],
            'FROM asset_log l' => [
                $log(4340, 1, 'a', 15, 'Ocean City', '2025-01-18 19:27:14'),
                $log(4343, 1, 'a', 21, '38012.7', '2025-01-18 19:27:14'),
                $log(4390, 1, 'b', 15, 'Shepherdstown WV', '2025-02-28 11:09:23'),
                $log(4393, 1, 'b', 21, '230', '2025-02-28 11:09:23'),
                $log(4396, 1, 'c', 21, '38593.5', '2025-04-02 17:19:42'),
                $log(4397, 1, 'c', 16, '9.1', '2025-04-02 17:19:42'),
                $log(4398, 1, 'd', 21, '38650', '2025-04-09 10:00:00'),
                $log(4400, 5, 'e', 21, '20000', '2025-04-03 10:00:00'),
                $log(4401, 5, 'f', 21, '20120', '2025-04-20 10:00:00'),
                $log(4402, 5, 'g', 21, '19800', '2024-04-20 10:00:00'),
            ],
        ]);

        return $db;
    }

    /** What the 1.12.0 migration rewrites: the odometer row of that entry, found by name, not id. */
    public function testTheMigrationFindsTheOdometerRowToRewrite(): void
    {
        self::assertSame(
            [['asset_log_id' => 4393, 'vehicle' => 'Ford Fusion', 'id' => 4390, 'date' => '2025-02-28 11:09:23', 'from' => '230', 'to' => '38242.7']],
            (new Mileage(self::fusion(), self::CONFIG))->trip_mile_corrections()
        );
    }

    /** Anita's month-end report: one month's miles, against the same month a year before. */
    public function testAMonthNarrowsTheTotalsButNotTheYearCharts(): void
    {
        $r = (new Mileage(self::fusion(), self::CONFIG))->report(2025, '2025-04');

        self::assertSame('2025-04', $r['month']);
        $by = array_column($r['vehicles'], null, 'title');
        self::assertEqualsWithDelta(637.3, $by['Ford Fusion']['miles'], 0.001);
        self::assertSame(2, $by['Ford Fusion']['entries']);
        self::assertEqualsWithDelta(9.1, $by['Ford Fusion']['gallons'], 0.001);
        self::assertEqualsWithDelta(320.0, $by['Chevy Impala']['miles'], 0.001);
        //April 2024 for the year before: the Impala's 19,800 was its first reading
        self::assertEqualsWithDelta(0.0, $by['Chevy Impala']['prior_miles'], 0.001);
        self::assertSame(4, $r['totals']['entries']);
        self::assertSame(['2025-04'], array_values(array_unique(array_map(static fn($e) => substr($e['date'], 0, 7), $r['entries']))));
        //the year chart still has February's (uncounted) trip and January's reading in place
        self::assertEqualsWithDelta(637.3 + 320.0, array_sum($r['months']['this']), 0.001);
        self::assertSame([], $r['to_check'], "February's reading is not in April's list");

        self::assertNull((new Mileage(self::fusion(), self::CONFIG))->report(2025, '2025-13')['month']);
    }

    public function testOneVehiclesCsv(): void
    {
        $r    = (new Mileage(self::fusion(), self::CONFIG))->report(2025);
        $rows = Mileage::csv_rows($r, 5);

        self::assertSame(['Chevy Impala', 'Chevy Impala'], array_column($rows, 1));
        self::assertCount(6, Mileage::csv_rows($r), "four Fusion entries and two Impala ones in FY2025");
    }

    /** One vehicle's own log CSV gets each entry's counted miles, by submission. */
    public function testMilesBySubmission(): void
    {
        $m = (new Mileage(self::fusion(), self::CONFIG))->miles_by_submission(1, 2);

        self::assertSame(['a', 'b', 'c', 'd'], array_keys($m));
        self::assertSame("does not fit this vehicle's other readings", $m['b']['problem']);
        self::assertEqualsWithDelta(580.8, $m['c']['miles'], 0.001);
        self::assertSame([], (new Mileage(self::fusion(), self::CONFIG))->miles_by_submission(1, 99), 'another form is not the Mileage Record');
        self::assertSame('2024-10', Mileage::year_before('2025-10'));
    }

    public function testAFixThatWouldPassTheNextReadingIsLeftForAPerson(): void
    {
        $readings = [
            ['id' => 1, 'date' => '2025-01-01', 'value' => '38000'],
            ['id' => 2, 'date' => '2025-01-05', 'value' => '38100'],
            ['id' => 3, 'date' => '2025-01-09', 'value' => '900'],
            ['id' => 4, 'date' => '2025-01-12', 'value' => '38150'],
        ];

        self::assertSame([], Mileage::corrections($readings, 1500));
    }

    public function testOnlyATripSizedReadingIsTakenForTripMiles(): void
    {
        //a digit too many is not a trip; nor is a reading with nothing before it
        self::assertSame([], Mileage::corrections([
            ['id' => 1, 'date' => '2025-01-01', 'value' => '15745'], ['id' => 2, 'date' => '2025-01-02', 'value' => '157510'],
            ['id' => 3, 'date' => '2025-01-03', 'value' => '15800'], ['id' => 4, 'date' => '2025-01-04', 'value' => '15900'],
        ], 1500));
        self::assertSame([], Mileage::corrections([
            ['id' => 1, 'date' => '2025-01-01', 'value' => '40'], ['id' => 2, 'date' => '2025-01-02', 'value' => '15745'],
            ['id' => 3, 'date' => '2025-01-03', 'value' => '15800'], ['id' => 4, 'date' => '2025-01-04', 'value' => '15900'],
        ], 1500));
        self::assertSame('38243', Mileage::format_reading(38243.0));
    }

    public function testFuelIsReadAsGallonsAndDollarsOrAMotorPoolFill(): void
    {
        self::assertSame(4.5, Mileage::number('4.5'));
        self::assertSame(30.0, Mileage::number('$30'));
        self::assertSame(1234.5, Mileage::number('1,234.5'));
        self::assertNull(Mileage::number('N/A'));
        self::assertNull(Mileage::number('0'));
        self::assertTrue(Mileage::is_motor_pool('Motor pool'));
        self::assertTrue(Mileage::is_motor_pool('Motorpool'));
        self::assertFalse(Mileage::is_motor_pool('49.77'));
    }
}
