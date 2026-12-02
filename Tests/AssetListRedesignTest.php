<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries_modules\AssetManager\AssetManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;

require_once Paths::web() . '/core/scripts/base_functions.php';

/**
 * Asset Manager 1.11.0: one list, one search, setup in place.
 *
 * The search was the reason for it. It joined every asset_log row and wanted
 * all of a query's words in ONE row, so two details together ("Jamf Mac")
 * never matched — 0 results where 22 computers match — and it never read the
 * description, which 87 assets have. Each asset now carries search_text, a
 * plain summary of everything known about it, rebuilt on every save.
 *
 * And the stickers. Kevin, 2026-10-20: "the checkout links can't change, as we
 * have existing assets with stickers using the current checkout QR codes."
 * The addresses the QR codes encode are pinned below.
 */
final class AssetListRedesignTest extends TestCase
{

    private function manager(?FakeDB $db = null, array $roles = [3], bool $admin = false): AssetManager
    {
        $am = (new ReflectionClass(AssetManager::class))->newInstanceWithoutConstructor();

        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->config  = [];
        $core->message = [];
        $core->session = [];

        $am->core    = $core;
        $am->db      = $db ?? new FakeDB();
        $am->session = ['user' => ['user_id' => 28], 'user_roles' => $roles];
        $am->internal_links = [
            'index' => '/apps/asset-manager', 'asset' => '/apps/asset-manager/m~/asset',
            'assetcheckout' => '/apps/asset-manager/m~/assetcheckout', 'typeadmin' => '/apps/asset-manager/m~/typeadmin',
        ];
        $am->module_path = Paths::module('AssetManager');
        (new ReflectionProperty(AssetManager::class, 'is_user'))->setValue($am, true);
        $am->is_admin = $admin;

        return $am;
    }

    private function call(AssetManager $am, string $method, array $args = []): mixed
    {
        return (new ReflectionMethod(AssetManager::class, $method))->invokeArgs($am, $args);
    }

    private static function body(string $method): string
    {
        $m = new ReflectionMethod(AssetManager::class, $method);

        return implode('', array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    }

    private static function source(string $file): string
    {
        return (string) file_get_contents(Paths::module('AssetManager') . '/' . $file);
    }

    /* ------------------------------------------------------ the QR stickers */

    /** The check-out sticker opens /m~/assetcheckout/{id}; that route must keep its name. */
    public function testTheCheckoutQrAddressIsUnchanged(): void
    {
        $this->assertTrue(method_exists(AssetManager::class, 'rout_assetcheckout'), 'stickers open /m~/assetcheckout/{id}');
        $this->assertTrue(method_exists(AssetManager::class, 'rout_logger'), 'log codes open /m~/logger');

        //get_asset() still builds the same link the asset page's QR code uses
        $this->assertStringContainsString("\$asset['checkout_link'] = \$this->internal_links['assetcheckout'] . \"/\" . \$asset['assets_id'];", self::body('get_asset'));
        $this->assertStringContainsString("\$this->core->full_base_web_url . \$asset_arr['checkout_link']", self::body('rout_asset'));
        //and the log codes' link is built the way it always was
        $this->assertStringContainsString("internal_links['logger']", self::body('create_logger_link'));
    }

    /* ---------------------------------------------------------- the search */

    /** One column, every word anywhere in it: never one log row per word. */
    public function testTheSearchReadsTheIndexNotTheLogRows(): void
    {
        [$sql, $bind] = $this->call($this->manager(), 'list_base', [[2, 4], 'jamf mac']);

        $this->assertStringContainsString('a.search_text LIKE', $sql);
        $this->assertStringNotContainsString('JOIN asset_log', $sql);
        $this->assertSame(2, substr_count($sql, 'a.search_text LIKE'), 'each word is its own condition on the same column');
        $this->assertSame([2, 4], [$bind['type0'], $bind['type1']]);
    }

    /** Status is worked out in SQL, so it can be filtered, counted and sorted. */
    public function testStatusIsDerivedInOnePlace(): void
    {
        [$sql] = $this->call($this->manager(), 'list_base', [[2], '']);

        foreach (["THEN 'off'", "THEN 'assigned'", "THEN 'out'", "THEN 'available'", "ELSE 'inplace'"] as $case) {
            $this->assertStringContainsString($case, $sql);
        }
        $this->assertStringContainsString('c2.to_date IS NULL OR c2.to_date > NOW()', $sql, 'a current check-out has not ended');
    }

    /** The index is rebuilt from the asset and its CURRENT details, and an index write is not an edit. */
    public function testReindexSummarisesTheAssetAndKeepsDateUpdated(): void
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'FROM assets a' => ['assets_id' => 102, 'title' => 'Jeannette 16" MBP', 'description' => '<p>Screen <b>flickering</b></p>',
                'asset_location' => '102', 'Bluesheets_id' => 8063, 'user_id' => 41, 'type_title' => 'Computers',
                'user_first' => 'Jeannette', 'user_last' => 'Connors', 'account_title' => 'State Account', 'account_number' => '07-1-338010'],
            'FROM asset_checkout c' => [],
            'FROM asset_log l' => [
                ['asset_field_id' => 59, 'form_label' => 'Compliance Software', 'form_type' => 'radiobuttons', 'text' => 'Jamf', 'long_text' => null, 'date_value' => null, 'boolean' => 0],
                ['asset_field_id' => 60, 'form_label' => 'OS Type', 'form_type' => 'radiobuttons', 'text' => 'Mac', 'long_text' => null, 'date_value' => null, 'boolean' => 0],
                ['asset_field_id' => 24, 'form_label' => 'Chrome Browser', 'form_type' => 'checkbox_single', 'text' => null, 'long_text' => null, 'date_value' => null, 'boolean' => 1],
            ],
        ]);

        $this->assertTrue($this->manager($db)->reindex_asset(102));

        $update = $db->callsTo('update')[0];
        $text   = $update['params']['t'];
        foreach (['Jeannette 16" MBP', 'Computers', 'flickering', 'Jeannette Connors', 'BlueSheet 8063', 'Compliance Software: Jamf', 'OS Type: Mac', 'Chrome Browser'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertStringNotContainsString('<b>', $text, 'the description is read as text, not markup');
        $this->assertStringContainsString('date_updated = date_updated', $update['query']);
    }

    /** Every save path rebuilds the index. */
    public function testEverySavePathReindexes(): void
    {
        foreach (['save_asset', 'save_log', 'checkout', 'checkin', 'assign_asset_to_user'] as $method) {
            $this->assertStringContainsString('reindex_asset(', self::body($method), $method);
        }
    }

    /** Marks are made in one pass, so a mark is never searched again. */
    public function testMarkEscapesAndMarksInOnePass(): void
    {
        $out = $this->call($this->manager(), 'mark', ['Mac <mini> & mark', ['mar', 'mac']]);

        $this->assertSame('<mark>Mac</mark> &lt;mini&gt; &amp; <mark>mar</mark>k', $out);
    }

    /** A type restricted to roles you do not hold is not in your list. */
    public function testRestrictedTypesStayHidden(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', [
            ['asset_types_id' => 1, 'title' => 'Vehicles', 'restricted_to_roles' => '24', 'deleted' => 0],
            ['asset_types_id' => 2, 'title' => 'Computers', 'restricted_to_roles' => '25', 'deleted' => 0],
            ['asset_types_id' => 7, 'title' => 'Old', 'restricted_to_roles' => '', 'deleted' => 1],
        ]);

        $types = $this->call($this->manager($db, [3, 24]), 'visible_types');

        $this->assertSame([1], array_keys($types));
    }

    /* ---------------------------------------------------------- setup */

    private function sectionDb(string $ids = '12,13,58'): FakeDB
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'FROM asset_field_groups WHERE asset_field_groups_id' => ['asset_field_groups_id' => 1, 'asset_types_id' => 2, 'asset_type_field_ids' => $ids, 'featured' => 1, 'title' => 'Computer Details'],
            'FROM asset_types' => ['asset_types_id' => 2, 'user_id' => 28],
            'FROM asset_field_groups WHERE asset_types_id' => [],
            'FROM asset_field f' => [],
        ]);

        return $db;
    }

    public function testMovingAFieldSwapsItWithItsNeighbor(): void
    {
        $db = $this->sectionDb();
        $this->manager($db, [3], true)->ajax_section_field_move([], ['asset_field_groups_id' => 1, 'asset_field_id' => 58, 'direction' => 'up']);

        $this->assertSame('12,58,13', $db->callsTo('update')[0]['params']['ids']);
    }

    /** Taking a field out keeps the field and its answers: only the section's list changes. */
    public function testRemovingAFieldOnlyChangesTheSectionsList(): void
    {
        $db = $this->sectionDb();
        $this->manager($db, [3], true)->ajax_section_field_remove([], ['asset_field_groups_id' => 1, 'asset_field_id' => 13]);

        $this->assertSame('12,58', $db->callsTo('update')[0]['params']['ids']);
        $this->assertSame([], $db->callsTo('delete'));
    }

    /** A fourth key detail is refused with the reason, not by unpinning another. */
    public function testAFourthKeyDetailIsRefused(): void
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'SELECT asset_types_id FROM asset_field' => ['asset_types_id' => 2],
            'key_detail = 1' => ['n' => 3],
            'FROM asset_field_groups WHERE asset_types_id' => [],
            'FROM asset_field f' => [],
        ]);

        $out = $this->manager($db, [3], true)->ajax_field_key_detail([], ['asset_field_id' => 59, 'pin' => 1]);

        $this->assertStringContainsString('at most 3 key details', $out);
        $this->assertSame([], $db->callsTo('update'));
    }

    /* ---------------------------------------------------------- the fixes */

    /** Saving a TYPE assigned the asset whose id matched the type's id to its manager. */
    public function testSavingATypeAssignsNothing(): void
    {
        $this->assertStringNotContainsString('$this->assign_asset_to_user(', self::body('edit'));
        $this->assertStringNotContainsString('$this->unassign_asset(', self::body('edit'));
    }

    /** The statement named :to_date and bound indefinite_lease, so PDO refused it every time. */
    public function testAssignToTheCurrentHolderBindsWhatItNames(): void
    {
        $body = self::body('assign_asset_to_user');

        $this->assertStringNotContainsString("['indefinite_lease' => 1, 'acid'", $body);
        $this->assertStringContainsString('SET indefinite_lease = 1, to_date = NULL WHERE asset_checkout_id=:acid', $body);
    }

    /** The form builder's type came from a module session copy that never persisted. */
    public function testTheBuilderReadsTheTypeFromTheRequestOrCoreSession(): void
    {
        $src = self::source('AssetManager.php');

        foreach (['ajax_field_groups_form', 'ajax_get_form_group_selectbox', 'ajax_form_builder_add_newly_created_field'] as $method) {
            $this->assertStringNotContainsString("\$this->session['asset_types_id']", self::body($method), $method);
        }
        $this->assertStringContainsString("\$this->core->session['asset_types_id'] = \$asset_types_id;", self::body('rout_typeadmin'));
    }

    /** Debug dumps that stopped the page on a malformed request. */
    public function testNoDumpAndDieInRequestPaths(): void
    {
        $this->assertStringNotContainsString('dump($this->get);', self::body('rout_logger'));
        $this->assertStringNotContainsString("?? dump(", self::body('save_checkin_out'));
    }

    /** A checklist answer reads ✓ and a date, not a bare date. */
    public function testATickedChecklistReadsAsATick(): void
    {
        $this->assertStringContainsString('✓', self::body('get_log_featured'));
    }

    /** Text the templates print is escaped there or in PHP. */
    public function testTemplatesEscapeWhatPeopleType(): void
    {
        foreach (['content-asset-list.twig', 'content-asset.twig', 'content-setup-sections.twig', 'widget.twig', 'widget-results.twig', 'content-assetcheckout.twig'] as $file) {
            $twig = self::source('assets/templates/' . $file);
            foreach (['title', 'label', 'with', 'type_title', 'checkout_reason', 'what'] as $field) {
                $this->assertDoesNotMatchRegularExpression('/\{\{\s*(\w+\.)?' . $field . '\s*\}\}/', $twig, "{$file} prints {$field} unescaped");
            }
        }
    }

    /* ---------------------------------------------------------- the guide (1.11.1) */

    /** How to use shows the same guide the welcome email sends. */
    public function testHowToUseRendersTheGuide(): void
    {
        $this->assertTrue(method_exists(AssetManager::class, 'rout_guide'));
        $this->assertStringContainsString('$this->guide_parts_html(', self::body('rout_guide'));
        $this->assertStringContainsString('How to use', self::source('assets/templates/page.twig'));
    }

    /**
     * The on-screen guide is a tab per role; every guide partial is in exactly
     * one tab, so nothing the email says is missing from the screen.
     */
    public function testTheGuideTabsCoverEveryPartOnce(): void
    {
        $tabs  = (new \ReflectionClassConstant(AssetManager::class, 'GUIDE_TABS'))->getValue();
        $parts = array_merge(...array_column($tabs, 'parts'));

        sort($parts);
        $sections = array_keys((new \ReflectionClassConstant(AssetManager::class, 'GUIDE_SECTIONS'))->getValue());
        sort($sections);

        $this->assertSame($sections, $parts);
        $this->assertSame([], $tabs['everyone']['roles'], 'everyone sees the everyday tab');
        $this->assertContains('[Asset Manager] Reports Manager', $tabs['reports']['roles']);
        $this->assertContains('[Asset Manager] Type Manager', $tabs['types']['roles']);
    }

    /** The guide describes the screens that exist: the tabs, the search, Setup's sections. */
    public function testTheGuideDescribesTheNewScreens(): void
    {
        $guide = '';
        foreach (['paths', 'user', 'admin', 'types', 'reports'] as $part) {
            $guide .= self::source("assets/templates/guide-{$part}.twig");
        }

        foreach (['All assets', 'Mine', 'Checked out', 'Check it out to me', 'Return it', 'Key details', 'Rename or add fields', 'Create a new field', 'Download PDF', 'Download CSV'] as $words) {
            $this->assertStringContainsStringIgnoringCase($words, $guide, $words);
        }
        $this->assertStringNotContainsString('icon bar', $guide, 'the type icons are gone');
        $this->assertStringNotContainsString('side navigation', $guide, 'the side list is gone');
    }

    /** The per-log report link was a placeholder pointing at starwars.com. */
    public function testTheReportLinkIsReal(): void
    {
        $this->assertStringNotContainsString("return 'https://www.starwars.com'", self::body('create_report_log_link'));
        $this->assertStringContainsString("'reports_url'", self::body('rout_asset'));
    }

    /** TinyMCE is gone; the BlueSheet fill threw before it reached the date and account. */
    public function testTheBluesheetFillUsesSummernote(): void
    {
        $js = self::source('assets/js/javascript.js');

        $this->assertStringNotContainsString('tinyMCE.activeEditor.setContent(', $js);
        $this->assertStringContainsString(".summernote('code', bls.description)", $js);
    }

    /* ---------------------------------------------------------- report dates (core 2.63.2) */

    /** The report's dates are bound, and the end date includes that whole day. */
    public function testReportDatesAreBoundAndIncludeTheLastDay(): void
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'FROM asset_field_groups WHERE asset_field_groups_id' => ['asset_field_groups_id' => 2, 'asset_type_field_ids' => '15,21'],
            'FROM asset_field WHERE asset_field_id IN' => [['asset_field_id' => 15, 'form_label' => 'Destination'], ['asset_field_id' => 21, 'form_label' => 'Mileage']],
            'FROM asset_log WHERE' => [],
        ]);

        $am   = $this->manager($db);
        $logs = fn () => array_values(array_filter($db->callsTo('select'), fn ($c) => str_contains($c['query'], 'FROM asset_log WHERE')));

        $this->call($am, 'get_log', [2, 2, '2025-09-01', '2025-09-30']);
        $call = $logs()[0];
        $this->assertStringContainsString('date_logged >= :from_day AND date_logged < :after_day', $call['query']);
        $this->assertSame('2025-09-01 00:00:00', $call['params']['from_day']);
        $this->assertSame('2025-10-01 00:00:00', $call['params']['after_day'], 'the 30th is included');

        //a posted string that is not a date never reaches the SQL text
        $this->call($am, 'get_log', [2, 2, "2025-09-01' OR '1'='1", '2025-09-30']);
        $this->assertStringNotContainsString("'1'='1", $logs()[1]['query']);
    }

    /** Changing the year in a date picker sets the date, not just the calendar's page. */
    public function testChangingTheYearSetsTheDate(): void
    {
        $src  = (string) file_get_contents(Paths::web() . '/core/classes/Forms.php');

        $this->assertStringContainsString('onYearChange: function (selected, str, fp)', $src);
        $this->assertStringContainsString('fp.setDate(d, true);', $src);
    }

    /** ?new=rand() made every page download the module's CSS and JS again. */
    public function testAssetsAreCacheable(): void
    {
        $this->assertDoesNotMatchRegularExpression('/\?new="\s*\.\s*rand\(/', self::source('config.php'));
    }

    /* ------------------------------------------------ widget live search (1.11.2) */

    /**
     * The widget searches as you type: the debounced .es_livesearch box, posting
     * a declared handler, with the box OUTSIDE the div it replaces so typing
     * keeps focus. Enter still goes to the full list.
     */
    public function testTheWidgetSearchesLive(): void
    {
        $twig = self::source('assets/templates/widget.twig');

        $this->assertStringContainsString('es_livesearch', $twig);
        $this->assertStringContainsString('data-usemethod="ajax_widget_search"', $twig);
        $this->assertStringContainsString('data-targetdiv="#am_widget_results"', $twig);
        $this->assertContains('ajax_widget_search', AssetManager::REQUEST_METHODS);
        $this->assertLessThan(strpos($twig, 'id="am_widget_results"'), strpos($twig, 'es_livesearch'), 'the box comes before, not inside, its target');
        $this->assertStringContainsString('</form>', substr($twig, 0, strpos($twig, 'id="am_widget_results"')));
        $this->assertMatchesRegularExpression('/<form[^>]*action="\{\{ links\.index/', $twig);
    }

    /** One fragment serves the page load and every search, through the same list query. */
    public function testTheWidgetHasOneRenderPath(): void
    {
        $this->assertStringContainsString('$this->widget_results(', self::body('widget_get_my_assets'));
        $this->assertStringContainsString('$this->widget_results(', self::body('ajax_widget_search'));
        $this->assertStringContainsString('$this->list_base(', self::body('widget_results'));
        $this->assertStringContainsString('Search::has_terms(', self::body('widget_results'));
        $this->assertStringContainsString('may_see_widget()', self::body('ajax_widget_search'));
    }
}
