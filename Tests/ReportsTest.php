<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries_modules\AssetManager\AssetManager;
use estuaries_modules\AssetManager\Reports\Checkouts;
use estuaries_modules\AssetManager\Reports\Compliance;
use estuaries_modules\AssetManager\Reports\Inventory;
use estuaries_modules\AssetManager\Reports\Period;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;

require_once Paths::web() . '/core/scripts/base_functions.php';

/**
 * Asset Manager Reports (1.12.0): who may see them, and what each tab counts.
 * The Vehicles rule has its own test (ReportsMileageTest).
 */
final class ReportsTest extends TestCase
{
    private const HOSTILE = '<script>bad()</script>';

    private function manager(FakeDB $db, bool $reporter = true): AssetManager
    {
        $am = (new ReflectionClass(AssetManager::class))->newInstanceWithoutConstructor();

        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->config  = [];
        $core->message = [];
        $core->session = [];

        $am->core    = $core;
        $am->db      = $db;
        $am->session = ['user' => ['user_id' => 28], 'user_roles' => [3]];
        $am->get     = [];
        $am->url_array = [];
        $am->base_url  = '/apps/asset-manager/m~';
        $am->internal_links = ['index' => '/apps/asset-manager', 'asset' => '/apps/asset-manager/m~/asset',
                               'reports' => '/apps/asset-manager/m~/reports', 'reportcsv' => '/apps/asset-manager/m~/reportcsv'];
        $am->module_path = Paths::module('AssetManager');
        $am->module_config = ['reports' => (static function (): array { require Paths::module('AssetManager') . '/config.php'; return $config['reports']; })()];
        (new ReflectionProperty(AssetManager::class, 'is_reporter'))->setValue($am, $reporter);
        $am->is_admin = false;

        return $am;
    }

    /* ------------------------------------------------------------ who */

    public function testTheConfigNamesWhatTheReportsRead(): void
    {
        $config = (function () { require Paths::module('AssetManager') . '/config.php'; return $config; })();

        self::assertSame('1.13.7', $config['version_number']);
        self::assertSame(['Computers'], $config['reports']['replacement']['types']);
        self::assertSame(5, $config['reports']['replacement']['years']);
        self::assertSame(12, $config['reports']['compliance']['months']);
        self::assertSame('Mileage Record', $config['reports']['mileage']['form']);
        self::assertContains('reports.js', $config['js']);
    }

    public function testOnlyAReportsManagerSeesThem(): void
    {
        foreach (['rout_reports', 'rout_reportcsv'] as $route) {
            $db = new FakeDB();
            $am = $this->manager($db, reporter: false);

            self::assertSame('', @$am->$route(['id' => 'vehicles']), $route);
            self::assertSame([], $db->calls, "{$route} read the database for someone who may not report");
        }

        //and the gate is the reporter flag on a signed-in session
        $source = (string) file_get_contents(Paths::module('AssetManager') . '/AssetManager.php');
        self::assertStringContainsString("return \$this->signed_in() && (\$this->is_reporter ?? false);", $source);
    }

    public function testTheExportRoutesAreForReportsManagersToo(): void
    {
        foreach (['rout_assetcsv', 'rout_assetpdf'] as $route) {
            $db = new FakeDB();
            $am = $this->manager($db, reporter: false);
            $am->get = ['log_id' => '2', 'month' => '2026-10'];

            self::assertSame('', @$am->$route(['id' => '1']), $route);
            self::assertSame([], $db->calls, "{$route} read the database for someone who may not report");
        }
    }

    public function testAMonthIsItsFirstToLastDay(): void
    {
        self::assertSame(['2026-02-01', '2026-02-28'], AssetManager::month_window('2026-02'));
        self::assertSame(['2024-02-01', '2024-02-29'], AssetManager::month_window('2024-02'));
        self::assertNull(AssetManager::month_window('2026-13'));
        self::assertNull(AssetManager::month_window("2026-10' OR 1=1"));
        self::assertSame('ford-fusion', AssetManager::file_slug('Ford Fusion'));
    }

    /** A log id that is not one of this asset's type's logs is not exported. */
    public function testALogFromAnotherTypeIsRefused(): void
    {
        $db = new FakeDB();
        $am = $this->manager($db);
        $am->get = ['log_id' => '6', 'month' => '2026-10'];

        $asked = (new \ReflectionMethod(AssetManager::class, 'log_export_request'))->invoke($am, ['id' => '1']);

        self::assertNull($asked);
        self::assertStringContainsString('JOIN assets a ON a.asset_types_id = g.asset_types_id', $db->calls[0]['query']);
        self::assertSame(['log' => 6, 'asset' => 1], $db->calls[0]['params']);
    }

    public function testAnExportWindowIsAMonthOrTwoDates(): void
    {
        $db = new FakeDB();
        $db->answerByQuery(['FROM asset_field_groups g' => ['asset_field_groups_id' => 2]]);
        $am = $this->manager($db);
        $method = new \ReflectionMethod(AssetManager::class, 'log_export_request');

        $am->get = ['log_id' => '2', 'month' => '2026-10', 'fromdate' => '2026-01-01', 'todate' => '2026-01-31'];
        self::assertSame([1, 2, '2026-10-01', '2026-10-31'], $method->invoke($am, ['id' => '1']));

        $am->get = ['log_id' => '2', 'fromdate' => '2026-01-05', 'todate' => 'not a date'];
        self::assertSame([1, 2, '2026-01-05', null], $method->invoke($am, ['id' => '1']));
    }

    /** The Mileage Record's CSV: plain answers, when and who, and the miles counted. */
    public function testOneLogsCsv(): void
    {
        $db = new FakeDB();
        $field = static fn(int $id, int $fid, string $sub, string $text, string $when, int $user = 14) =>
            ['asset_log_id' => $id, 'assets_id' => 1, 'asset_field_id' => $fid, 'asset_field_groups_id' => 2, 'submission_instance' => $sub,
             'user_id' => $user, 'date_logged' => $when, 'date_value' => null, 'boolean' => 0, 'text' => $text, 'long_text' => null];
        $db->answerByQuery([
            //get_log(): the form, its fields, its entries
            'FROM asset_field_groups WHERE asset_field_groups_id' => ['asset_field_groups_id' => 2, 'title' => 'Mileage Record', 'asset_types_id' => 1,
                                                                     'asset_type_field_ids' => '15,21', 'featured' => 0, 'deleted' => 0],
            'FROM asset_field WHERE asset_field_id IN' => [['asset_field_id' => 15, 'form_label' => 'Destination', 'form_type' => 'text'],
                                                          ['asset_field_id' => 21, 'form_label' => 'Mileage', 'form_type' => 'text']],
            'FROM asset_log WHERE assets_id' => [
                $field(10, 15, 'a', 'Annapolis', '2026-10-02 09:00:00'), $field(11, 21, 'a', '38000', '2026-10-02 09:00:00'),
                $field(12, 15, 'b', 'Baltimore', '2026-10-09 09:00:00'), $field(13, 21, 'b', '38120', '2026-10-09 09:00:00'),
            ],
            'SELECT title FROM assets' => ['title' => 'Ford Fusion'],
            'FROM users WHERE user_id IN' => [['user_id' => 14, 'user_first' => 'Anita', 'user_last' => 'K']],
            //Mileage, found by name
            'FROM asset_types WHERE title' => ['asset_types_id' => 1],
            'FROM asset_field_groups WHERE asset_types_id' => ['asset_field_groups_id' => 2],
            'FROM asset_field WHERE asset_types_id' => [['asset_field_id' => 15, 'form_label' => 'Destination'], ['asset_field_id' => 21, 'form_label' => 'Mileage']],
            'FROM assets WHERE asset_types_id' => [['assets_id' => 1, 'title' => 'Ford Fusion', 'is_active' => 1]],
            'FROM asset_log l' => [
                ['asset_log_id' => 11, 'assets_id' => 1, 'submission_instance' => 'a', 'asset_field_id' => 21, 'text' => '38000', 'date_logged' => '2026-10-02 09:00:00'],
                ['asset_log_id' => 13, 'assets_id' => 1, 'submission_instance' => 'b', 'asset_field_id' => 21, 'text' => '38120', 'date_logged' => '2026-10-09 09:00:00'],
            ],
        ]);

        [$name, $header, $rows] = $this->manager($db)->log_csv(1, 2, '2026-10-01', '2026-10-31');

        self::assertSame('ford-fusion-mileage-record-2026-10.csv', $name);
        self::assertSame(['Destination', 'Mileage', 'Logged', 'By', 'Miles counted', 'Why it did not count'], $header);
        self::assertSame([['Annapolis', '38000', '2026-10-02 09:00', 'Anita K', 0.0, ''], ['Baltimore', '38120', '2026-10-09 09:00', 'Anita K', 120.0, '']], $rows);
    }

    public function testNoRequestHandlerWasAdded(): void
    {
        foreach (['rout_reports', 'rout_reportcsv', 'reports_view', 'report_csv', 'rout_assetcsv', 'rout_assetpdf', 'log_csv'] as $method) {
            self::assertNotContains($method, AssetManager::REQUEST_METHODS);
        }
    }

    public function testAnUnknownTabIsInventory(): void
    {
        $db = new FakeDB();
        $view = $this->manager($db)->reports_view('nonsense', [], new \DateTimeImmutable('2026-10-28'));

        self::assertSame('inventory', $view['tab']);
        self::assertStringContainsString('aria-current="page"', $view['head_html']);
        self::assertStringContainsString('/reportcsv/inventory', $view['csv']);
    }

    /* ------------------------------------------------------------ periods */

    public function testTheFiscalYearRunsJulyToJune(): void
    {
        self::assertSame(2026, Period::fiscal_year_of(new \DateTimeImmutable('2026-06-30')));
        self::assertSame(2027, Period::fiscal_year_of(new \DateTimeImmutable('2026-07-01')));
        self::assertSame(['2025-07-01 00:00:00', '2026-07-01 00:00:00'], Period::bounds(2026));
        self::assertSame(0, Period::month_index('2025-07-15'));
        self::assertSame(11, Period::month_index('2026-06-02'));
        self::assertSame([2027, 2026, 2025, 2024, 2023], Period::years('2022-07-27 09:00:00', new \DateTimeImmutable('2026-10-28')));
        self::assertSame(2027, Period::pick('1999', [2027, 2026]));
        self::assertSame("'=SUM(A1)", Period::csv_cell('=SUM(A1)'));
        self::assertSame(['2026-10' => 'October 2026', '2026-09' => 'September 2026', '2026-08' => 'August 2026', '2026-07' => 'July 2026'],
            Period::months(2027, new \DateTimeImmutable('2026-10-28')));
        self::assertCount(12, Period::months(2026, new \DateTimeImmutable('2026-10-28')));
        //a month chart leaves this year's months still to come empty
        self::assertSame(4, Period::elapsed(2027, new \DateTimeImmutable('2026-10-28')));
        self::assertSame(12, Period::elapsed(2026, new \DateTimeImmutable('2026-10-28')));
        self::assertSame(1, Period::elapsed(2027, new \DateTimeImmutable('2026-07-01')));
        self::assertSame(0, Period::elapsed(2028, new \DateTimeImmutable('2026-10-28')));
    }

    /* ------------------------------------------------------------ inventory */

    private static function asset(array $over = []): array
    {
        return $over + ['assets_id' => 1, 'title' => 'MacBook', 'asset_types_id' => 2, 'type_title' => 'Computers', 'status' => 'assigned',
                        'asset_location' => 'Room 1', 'date_ordered' => '2020-03-01 00:00:00', 'Bluesheets_id' => 0, 'account_title' => 'NOAA Omnibus',
                        'co_first' => null, 'co_last' => null, 'co_ext_name' => null, 'owner_first' => 'Ada', 'owner_last' => 'Lovelace'];
    }

    public function testReplacementIsDueFiveYearsAfterOrderingAndSoonAYearAhead(): void
    {
        $inv   = new Inventory(new FakeDB(), ['types' => ['Computers'], 'years' => 5]);
        $today = new \DateTimeImmutable('2026-10-28');

        self::assertSame('due', $inv->replacement(self::asset(['date_ordered' => '2021-10-28']), $today)['state']);
        self::assertSame('soon', $inv->replacement(self::asset(['date_ordered' => '2022-06-01']), $today)['state']);
        self::assertNull($inv->replacement(self::asset(['date_ordered' => '2023-06-01']), $today)['state']);
        //only the named types, only in use, only with a real date
        self::assertNull($inv->replacement(self::asset(['type_title' => 'State Vehicles']), $today)['state']);
        self::assertNull($inv->replacement(self::asset(['status' => 'off']), $today)['state']);
        self::assertNull($inv->replacement(self::asset(['date_ordered' => '0000-00-00 00:00:00']), $today)['state']);
    }

    public function testTheInventoryCountsAndListsWhatIsDue(): void
    {
        $inv  = new Inventory(new FakeDB(), ['types' => ['Computers'], 'years' => 5]);
        $rows = [
            self::asset(['assets_id' => 1, 'date_ordered' => '2019-01-01', 'Bluesheets_id' => 44]),
            self::asset(['assets_id' => 2, 'date_ordered' => '2024-01-01']),
            self::asset(['assets_id' => 3, 'status' => 'off', 'date_ordered' => '2012-01-01']),
            self::asset(['assets_id' => 4, 'type_title' => 'State Vehicles', 'asset_types_id' => 1, 'status' => 'available', 'asset_location' => '']),
        ];

        $r = $inv->report($rows, new \DateTimeImmutable('2026-10-28'));

        self::assertSame(['active' => 3, 'inactive' => 1, 'bluesheet' => 1, 'due' => 1, 'soon' => 0, 'total' => 4], $r['tiles']);
        self::assertSame([1], array_column($r['replace'], 'assets_id'));
        self::assertSame('Ada Lovelace', $r['replace'][0]['holder']);
        self::assertSame(['labels' => ['2019', '2024'], 'values' => [1, 1]], $r['by_year']);
        self::assertSame([['label' => 'Computers', 'active' => 2, 'inactive' => 1], ['label' => 'State Vehicles', 'active' => 1, 'inactive' => 0]], $r['by_type']);
        self::assertContains(['label' => 'No location', 'value' => 1], $r['by_location']);
    }

    public function testInventoryFiltersOnlyNameWhatExists(): void
    {
        $rows = [self::asset(), self::asset(['assets_id' => 2, 'asset_types_id' => 1, 'asset_location' => 'Garage'])];

        self::assertSame(['type' => 1, 'location' => 'Garage'], Inventory::filters(['type' => '1', 'location' => 'Garage'], $rows));
        self::assertSame(['type' => 0, 'location' => ''], Inventory::filters(['type' => '99', 'location' => "x' OR 1=1"], $rows));
        self::assertCount(1, Inventory::apply($rows, ['type' => 1, 'location' => '']));
    }

    /* ------------------------------------------------------------ checkouts */

    public function testABookingIsCountedInItsYearWithItsHours(): void
    {
        $db = new FakeDB();
        $booking = static fn(int $id, string $from, string $to, string $who = 'Ada', ?string $acct = 'NOAA') => [
            'asset_checkout_id' => $id, 'assets_id' => 5, 'user_id' => 28, 'users_external_id' => 0, 'from_date' => $from, 'to_date' => $to,
            'checkout_reason' => 'Meeting', 'mdsg_accounts_id' => 3, 'title' => 'Chevy Impala', 'asset_types_id' => 1, 'type_title' => 'State Vehicles',
            'user_first' => $who, 'user_last' => 'L', 'ext_name' => null, 'account_title' => $acct];
        $db->willReturn('select', [$booking(1, '2025-07-02 09:00:00', '2025-07-02 17:00:00'), $booking(2, '2026-01-10 08:00:00', '2026-01-11 08:00:00', 'Bo', null)]);
        $db->willReturn('select', [$booking(3, '2024-07-05 09:00:00', '2024-07-05 10:00:00')]);

        $r = (new Checkouts($db))->report(2026, [1]);

        self::assertSame(['bookings' => 2, 'prior_bookings' => 1, 'hours' => 32.0, 'people' => 2, 'accounts' => 1, 'no_account' => 1], $r['tiles']);
        self::assertSame(['NOAA'], array_column($r['accounts'], 'label'));
        self::assertSame(1, $r['months']['this'][0]);
        self::assertSame(1, $r['months']['this'][6]);
        self::assertSame(1, $r['months']['prior'][0]);
        self::assertSame(['label' => 'Chevy Impala', 'type' => 'State Vehicles', 'value' => 32.0, 'count' => 2], $r['assets'][0]);

        $sql = $db->calls[0]['query'];
        self::assertStringContainsString('COALESCE(c.indefinite_lease, 0) = 0', $sql);
        self::assertStringContainsString("(c.deny_reason IS NULL OR c.deny_reason = '')", $sql);
        self::assertSame('2025-07-01 00:00:00', $db->calls[0]['params']['from']);
    }

    public function testAssignedIsWhatTheListCallsAssigned(): void
    {
        $out = Checkouts::assigned([self::asset(), self::asset(['assets_id' => 2, 'status' => 'available'])]);

        self::assertSame([['assets_id' => 1, 'title' => 'MacBook', 'type' => 'Computers', 'holder' => 'Ada Lovelace', 'since' => null]], $out);
    }

    /* ------------------------------------------------------------ computers */

    private function compliance(array $log, ?array $computers = null): array
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'FROM asset_types WHERE title' => ['asset_types_id' => 2],
            "FROM asset_field_groups WHERE asset_types_id = :type AND title" => static fn(array $p) => ['asset_field_groups_id' => $p['title'] === 'Computer Checkup' ? 6 : 1],
            'SELECT asset_type_field_ids FROM asset_field_groups' => ['asset_type_field_ids' => '7,8,9'],
            'FROM asset_field WHERE COALESCE(deleted, 0) = 0 AND asset_field_id IN' => [
                ['asset_field_id' => 7, 'form_label' => 'Firewall is Verified Active', 'form_type' => 'checkbox_single'],
                ['asset_field_id' => 8, 'form_label' => 'Date Last Software Update', 'form_type' => 'date_picker'],
                ['asset_field_id' => 9, 'form_label' => 'Date Last Virus Scan', 'form_type' => 'date_picker'],
            ],
            'FROM asset_field WHERE asset_types_id' => [['asset_field_id' => 60, 'form_label' => 'OS Type']],
            'FROM assets WHERE asset_types_id' => $computers ?? [['assets_id' => 1, 'title' => 'A', 'asset_location' => ''], ['assets_id' => 2, 'title' => 'B', 'asset_location' => ''],
                                                                ['assets_id' => 3, 'title' => 'C', 'asset_location' => '']],
            'FROM asset_log l' => $log,
            'FROM asset_log' => [['assets_id' => 1, 'asset_field_id' => 60, 'text' => 'Mac'], ['assets_id' => 2, 'asset_field_id' => 60, 'text' => 'PC']],
        ]);

        return (new Compliance($db, ['type' => 'Computers', 'form' => 'Computer Checkup', 'months' => 12, 'details' => 'Computer Details', 'breakdowns' => ['OS Type']]))
            ->report(new \DateTimeImmutable('2026-10-28'), [1 => 'Ada']);
    }

    private static function entry(int $asset, string $sub, string $logged, ?string $update, ?string $scan, int $firewall = 1): array
    {
        return [
            ['asset_log_id' => 1, 'assets_id' => $asset, 'submission_instance' => $sub, 'asset_field_id' => 7, 'date_value' => null, 'boolean' => $firewall, 'date_logged' => $logged],
            ['asset_log_id' => 2, 'assets_id' => $asset, 'submission_instance' => $sub, 'asset_field_id' => 8, 'date_value' => $update, 'boolean' => 0, 'date_logged' => $logged],
            ['asset_log_id' => 3, 'assets_id' => $asset, 'submission_instance' => $sub, 'asset_field_id' => 9, 'date_value' => $scan, 'boolean' => 0, 'date_logged' => $logged],
        ];
    }

    public function testAComputerIsOverdueWhenItsCheckupOrAnyCheckIsOld(): void
    {
        $r = $this->compliance(array_merge(
            self::entry(1, 'old', '2025-01-01 10:00:00', '2025-01-01 00:00:00', '2025-01-01 00:00:00'),
            self::entry(1, 'new', '2026-09-01 10:00:00', '2026-09-01 00:00:00', '2026-08-30 00:00:00'),
            self::entry(2, 'x', '2026-09-01 10:00:00', '2026-09-01 00:00:00', null, 0),
        ));

        self::assertTrue($r['ready']);
        self::assertSame(['current' => 1, 'overdue' => 1, 'never' => 1, 'total' => 3], $r['tiles']);
        $by = array_column($r['computers'], null, 'assets_id');
        self::assertSame('current', $by[1]['state']);
        self::assertSame('2026-09-01', $by[1]['checked']);
        self::assertSame('Ada', $by[1]['holder']);
        self::assertSame(['Date Last Virus Scan'], $by[2]['stale']);
        self::assertSame('never', $by[3]['state']);
        //never checked first
        self::assertSame(3, $r['computers'][0]['assets_id']);
        self::assertSame([['label' => 'Firewall is Verified Active', 'yes' => 1, 'no' => 1]], $r['flags']);
        self::assertSame([['label' => 'OS Type', 'rows' => [['label' => 'Mac', 'value' => 1], ['label' => 'PC', 'value' => 1], ['label' => 'Not recorded', 'value' => 1]]]], $r['breakdowns']);

        $csv = Compliance::csv_rows($r);
        self::assertStringContainsString('Date Last Virus Scan blank or older', implode('|', array_map(static fn($row) => end($row), $csv)));
    }

    public function testAMissingNameIsSaidNotGuessed(): void
    {
        $db = new FakeDB();
        $r  = (new Compliance($db, ['type' => 'Laptops', 'form' => 'Checkup']))->report(new \DateTimeImmutable('2026-10-28'));

        self::assertFalse($r['ready']);
        self::assertSame(['an asset type called "Laptops"'], $r['missing']);
    }

    /* ------------------------------------------------------------ the templates */

    public static function templates(): array
    {
        return [['inventory'], ['checkouts'], ['vehicles'], ['computers']];
    }

    /** Each tab renders, its head is markup, and a name somebody typed is text. */
    #[DataProvider('templates')]
    public function testEachTabRendersWithItsMarkupAndEscapesText(string $tab): void
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'FROM asset_types WHERE title' => ['asset_types_id' => 1],
            'FROM asset_field_groups WHERE asset_types_id = :type AND title' => ['asset_field_groups_id' => 2],
            'SELECT asset_type_field_ids' => ['asset_type_field_ids' => '21'],
            'FROM asset_field WHERE asset_types_id' => [['asset_field_id' => 21, 'form_label' => 'Mileage']],
            'FROM asset_field WHERE COALESCE' => [['asset_field_id' => 8, 'form_label' => 'Date Last Virus Scan', 'form_type' => 'date_picker']],
            'FROM assets WHERE asset_types_id' => [['assets_id' => 9, 'title' => self::HOSTILE, 'is_active' => 1, 'asset_location' => '']],
            'FROM asset_types' => [['asset_types_id' => 1, 'title' => 'Vehicles', 'deleted' => 0]],
            'MIN(' => ['d' => '2024-01-01 00:00:00'],
            'FROM (' => [self::asset(['title' => self::HOSTILE, 'asset_location' => self::HOSTILE, 'date_ordered' => '2018-01-01', 'asset_types_id' => 1])],
        ]);

        $am   = $this->manager($db);
        $view = $am->reports_view($tab, [], new \DateTimeImmutable('2026-10-28'));
        $html = \estuaries\Templater::fill_template(Paths::module('AssetManager') . '/assets/templates/content-reports-' . $tab . '.twig', null, $view + ['csrf_field' => '', 'csrf_token' => 't']);

        self::assertStringContainsString('class="am-rep-tabs"', $html, 'the head printed as text');
        self::assertStringContainsString('method="get"', $html);
        self::assertStringNotContainsString(self::HOSTILE, $html);
        self::assertStringNotContainsString('&lt;nav', $html);
    }
}
