<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\User;
use estuaries_modules\AssetManager\AssetManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;

require_once Paths::web() . '/core/scripts/base_functions.php';

//User's constructor reads it; bootstrap defines it in a real request
if (!defined('DEFAULT_HOMEPAGE')) {
    define('DEFAULT_HOMEPAGE', '/');
}

/**
 * One log's entries (1.13.2): live search, sortable on every column, 25 a
 * page, and the cells still escaped or sanitized as they always were.
 */
final class LogListTest extends TestCase
{
    private const HOSTILE = '<script>bad()</script>';

    private function manager(FakeDB $db, bool $user = true): AssetManager
    {
        $am = (new ReflectionClass(AssetManager::class))->newInstanceWithoutConstructor();

        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->config  = [];
        $core->message = [];
        //signed in, so a refusal is the short message rather than a sign-in form
        $core->session = ['user' => ['user_id' => 28, 'user_first' => 'Kevin', 'user_last' => 'Bruce']];
        $core->db      = $db;

        $am->core    = $core;
        $am->db      = $db;
        $am->session = ['user' => ['user_id' => 28], 'user_roles' => $user ? [3] : []];
        $am->get     = [];
        $am->post    = [];
        $am->base_url = '/apps/asset-manager/m~';
        $am->internal_links = ['index' => '/apps/asset-manager'];
        $am->module_path = Paths::module('AssetManager');
        (new ReflectionProperty(AssetManager::class, 'is_user'))->setValue($am, $user);
        $am->is_admin = false;

        $users = $this->createStub(User::class);
        $users->method('get_user_link')->willReturnCallback(static fn($id) => '<a href="/people/' . (int) $id . '">Person ' . (int) $id . '</a>');
        $am->userObj = $users;

        return $am;
    }

    /** A Mileage Record of $n entries: destination, odometer, a note in the editor. */
    private static function log(FakeDB $db, int $n = 3): void
    {
        $rows = [];
        for ($i = 1; $i <= $n; $i++) {
            $sub  = 's' . $i;
            $when = sprintf('2026-%02d-%02d 09:00:00', 1 + intdiv($i, 28), 1 + $i % 28);
            $rows[] = ['asset_log_id' => $i * 10, 'assets_id' => 1, 'asset_field_id' => 15, 'asset_field_groups_id' => 2, 'submission_instance' => $sub,
                       'user_id' => $i % 2 ? 14 : 28, 'date_logged' => $when, 'date_value' => null, 'boolean' => 0,
                       'text' => $i === 2 ? self::HOSTILE : 'Trip ' . $i, 'long_text' => null];
            $rows[] = ['asset_log_id' => $i * 10 + 1, 'assets_id' => 1, 'asset_field_id' => 21, 'asset_field_groups_id' => 2, 'submission_instance' => $sub,
                       'user_id' => $i % 2 ? 14 : 28, 'date_logged' => $when, 'date_value' => null, 'boolean' => 0,
                       'text' => number_format(38000 + $i * ($i === 3 ? 1000 : 10), 1), 'long_text' => null];
            $rows[] = ['asset_log_id' => $i * 10 + 2, 'assets_id' => 1, 'asset_field_id' => 22, 'asset_field_groups_id' => 2, 'submission_instance' => $sub,
                       'user_id' => $i % 2 ? 14 : 28, 'date_logged' => $when, 'date_value' => null, 'boolean' => 0,
                       'text' => null, 'long_text' => '<p>Note ' . $i . '</p><img src=x onerror=bad()>'];
        }

        $db->answerByQuery([
            'FROM asset_field_groups WHERE asset_field_groups_id' => ['asset_field_groups_id' => 2, 'title' => 'Mileage Record', 'asset_types_id' => 1,
                                                                     'asset_type_field_ids' => '15,21,22', 'featured' => 0, 'deleted' => 0],
            'FROM asset_field WHERE asset_field_id IN' => [
                ['asset_field_id' => 15, 'form_label' => 'Destination', 'form_type' => 'text'],
                ['asset_field_id' => 21, 'form_label' => 'Mileage', 'form_type' => 'text'],
                ['asset_field_id' => 22, 'form_label' => 'Notes', 'form_type' => 'wysiwyg'],
            ],
            'FROM asset_log WHERE assets_id' => $rows,
            'FROM users WHERE user_id IN' => [['user_id' => 14, 'user_first' => 'Anita', 'user_last' => 'Shelton'], ['user_id' => 28, 'user_first' => 'Kevin', 'user_last' => 'Bruce']],
            'FROM asset_field_groups g JOIN assets a' => ['asset_field_groups_id' => 2],
            'SELECT title, asset_types_id FROM assets' => ['title' => 'Chevy Impala', 'asset_types_id' => 1],
        ]);
    }

    public function testEveryCellIsEscapedOrSanitized(): void
    {
        $db = new FakeDB();
        self::log($db);

        $html = $this->manager($db)->log_table(1, 2);

        self::assertStringNotContainsString(self::HOSTILE, $html);
        self::assertStringContainsString('&lt;script&gt;bad()&lt;/script&gt;', $html);
        self::assertStringContainsString('<p>Note 1</p>', $html);
        self::assertStringNotContainsString('onerror', $html);
        self::assertStringContainsString('<a href="/people/14">Person 14</a>', $html);
    }

    public function testEveryColumnSortsAndNewestComesFirst(): void
    {
        $db = new FakeDB();
        self::log($db);
        $html = $this->manager($db)->log_table(1, 2);

        foreach (['f15', 'f21', 'f22', 'logged', 'user'] as $key) {
            self::assertStringContainsString('data-sort="' . $key . '"', $html, $key);
        }
        self::assertLessThan(strpos($html, 'Trip 1'), strpos($html, 'Trip 3'), 'newest first');
    }

    /** "38,000.0" sorts as a number, not as text where "9" beats "38". */
    public function testANumberSortsAsANumber(): void
    {
        $db = new FakeDB();
        self::log($db);
        $html = $this->manager($db)->log_table(1, 2, ['sort' => 'f21', 'dir' => 'desc']);

        self::assertLessThan(strpos($html, '38,010.0'), strpos($html, '41,000.0'));
    }

    public function testTheSearchFindsAnAnswerOrWhoLoggedIt(): void
    {
        $db = new FakeDB();
        self::log($db);
        $am = $this->manager($db);

        //a phrase: as two words "trip" and "3", Trip 1 matches too (its odometer has a 3)
        $html = $am->log_table(1, 2, ['value' => '"trip 3"']);
        self::assertStringContainsString('Trip 3', $html);
        self::assertStringNotContainsString('Trip 1', $html);

        $html = $am->log_table(1, 2, ['value' => 'anita']);
        self::assertStringContainsString('Trip 1', $html);
        self::assertStringNotContainsString('Trip 2<', $html);

        self::assertStringContainsString('No entry matches that search.', $am->log_table(1, 2, ['value' => 'zanzibar']));
    }

    public function testTwentyFiveAPage(): void
    {
        $db = new FakeDB();
        self::log($db, 30);
        $am = $this->manager($db);

        $html = $am->log_table(1, 2);
        self::assertSame(25, substr_count($html, 'data-label="Logged by"'));
        self::assertStringContainsString('Page 1 of 2', $html);
        self::assertStringContainsString('data-log_id="2"', $html, 'the pager carries the log');

        self::assertSame(5, substr_count($am->log_table(1, 2, ['page' => '2']), 'data-label="Logged by"'));
    }

    /** Export this list (1.13.3): every entry the search finds, in the list's order, not one page. */
    public function testTheExportIsTheListAsShown(): void
    {
        $db = new FakeDB();
        self::log($db, 30);
        $am = $this->manager($db);

        [$name, $mime, $csv] = $am->log_export(1, 2, ['q' => 'anita', 'sort' => 'f21', 'dir' => 'asc'], 'csv');
        $lines = array_map(static fn(string $l) => str_getcsv($l, ',', '"', ''), explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv))));

        self::assertStringStartsWith('text/csv', $mime);
        self::assertMatchesRegularExpression('/^chevy-impala-mileage-record-anita-\d{4}-\d{2}-\d{2}\.csv$/', $name);
        self::assertSame(['Destination', 'Mileage', 'Notes', 'Logged', 'Logged by'], $lines[0]);
        self::assertCount(16, $lines, 'fifteen of thirty were Anita\'s, all of them, not a page');
        self::assertSame(['Anita Shelton'], array_values(array_unique(array_column(array_slice($lines, 1), 4))));
        $miles = array_map(static fn($l) => (float) str_replace(',', '', $l[1]), array_slice($lines, 1));
        $sorted = $miles;
        sort($sorted);
        self::assertSame($sorted, $miles, 'in the list\'s order: Mileage, low to high');
        self::assertStringNotContainsString('<p>', $csv, 'an editor note is plain text in a CSV');
    }

    public function testTheListOffersItsOwnExport(): void
    {
        $db = new FakeDB();
        self::log($db);
        $html = $this->manager($db)->log_table(1, 2, ['value' => 'trip', 'sort' => 'user', 'dir' => 'asc']);

        self::assertStringContainsString('Export this list:', $html);
        self::assertStringContainsString('/logexport/1?log_id=2&amp;q=trip&amp;sort=user&amp;dir=asc&amp;format=csv', $html);
        self::assertStringContainsString('&amp;format=pdf', $html);
    }

    public function testTheExportIsForWhoeverMaySeeTheList(): void
    {
        $db = new FakeDB();
        $am = $this->manager($db, user: false);
        $am->get = ['log_id' => '2', 'format' => 'csv'];

        self::assertSame('', @$am->rout_logexport(['id' => '1']));
        self::assertSame([], array_filter($db->calls, static fn($c) => str_contains($c['query'], 'asset_log')));
        self::assertNotContains('rout_logexport', AssetManager::REQUEST_METHODS);
    }

    public function testTheLiveUpdateIsForAssetManagerUsersAndThisAssetsLogs(): void
    {
        $db = new FakeDB();
        $refused = $this->manager($db, user: false)->ajax_log_table([], ['assets_id' => '1', 'log_id' => '2']);
        self::assertStringNotContainsString('<table', $refused);
        self::assertSame([], array_filter($db->calls, static fn($c) => str_contains($c['query'], 'asset_log') || str_contains($c['query'], 'asset_field_groups')),
            'nothing of the log was read for someone who may not see it');

        $db = new FakeDB();
        self::assertStringContainsString("doesn't exist", $this->manager($db)->ajax_log_table([], ['assets_id' => '1', 'log_id' => '99']));
        self::assertSame(['log' => 99, 'asset' => 1], $db->calls[0]['params']);

        self::assertContains('ajax_log_table', AssetManager::REQUEST_METHODS);
    }
}
