<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\DB;
use estuaries_modules\AssetManager\AssetManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * What a request can reach on AssetManager (1.10.5).
 *
 * Before the module declared REQUEST_METHODS, PostRouter would call any of its
 * public methods by name, and the constructor's sign-in "gate" only set a 401
 * header on an ajax post and let the method run. Anyone, signed in or not,
 * could delete any asset type's field definitions, rewrite its forms, create or
 * overwrite assets, save the asset type edit form, and search every asset.
 */
#[AllowMockObjectsWithoutExpectations]
final class RequestSurfaceTest extends TestCase
{

    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session;
    }

    /* ------------------------------------------------------------ the list */

    public function testEveryDeclaredMethodExistsAndIsPublic(): void
    {
        foreach (AssetManager::REQUEST_METHODS as $method) {
            $this->assertTrue(method_exists(AssetManager::class, $method), "{$method}() is declared but does not exist");
            $this->assertTrue((new ReflectionMethod(AssetManager::class, $method))->isPublic(), $method);
        }
    }

    public function testTheWritesStaffWorkflowUsesAreNotReachable(): void
    {
        foreach (['unassign_asset', 'assign_asset_to_user', 'checkout', 'edit', 'delete', 'add', 'make_pdf',
                  'notify_manager_of_checkout', 'notify_manager_of_checkin', 'create_form_builder_list',
                  'get_asset_checkout_listOLD', 'rout_deletetype'] as $method) {
            $this->assertNotContains($method, AssetManager::REQUEST_METHODS, $method);
        }
    }

    /** Every AssetManager method the pages post is declared. */
    public function testEveryMethodThePagesPostIsDeclared(): void
    {
        $named = [];
        foreach (array_merge(glob(Paths::module('AssetManager') . '/assets/js/*.js'), glob(Paths::module('AssetManager') . '/assets/templates/*.twig')) as $file) {
            $t = file_get_contents($file);
            //a template that posts to another module's class is not ours to declare
            if (preg_match('/useclass"\s+value="estuaries_modules\\\\(Bluesheets|CheckoutLockers)"/', $t)) {
                continue;
            }
            preg_match_all("/usemethod['\"]?\s*:\s*['\"](\w+)['\"]/", $t, $m);
            $named = array_merge($named, $m[1]);
            preg_match_all("/data-usemethod=[\"'](\w+)[\"']/", $t, $m);
            foreach ($m[1] as $i => $method) {
                //data-useclass on the same element decides the class
                if ($method !== 'ajax_lockers_admin') {
                    $named[] = $method;
                }
            }
            preg_match_all('/name="usemethod"\s+value="(\w+)"/', $t, $m);
            $named = array_merge($named, $m[1]);
        }
        $php = file_get_contents(Paths::module('AssetManager') . '/AssetManager.php');
        preg_match_all("/hidden\('usemethod',\s*'(\w+)'/", $php, $m);
        $named = array_merge($named, $m[1]);
        preg_match_all("/\['usemethod'\]\s*=\s*'(\w+)'/", $php, $m);
        $named = array_merge($named, $m[1]);
        preg_match_all("/data-usemethod=[\\\\]?['\"](\w+)/", $php, $m);
        $named = array_merge($named, $m[1]);

        $named = array_values(array_unique($named));
        $this->assertGreaterThan(12, count($named), 'found too few usemethods: the patterns have drifted');

        $missing = [];
        foreach ($named as $method) {
            if (!method_exists(AssetManager::class, $method)) {
                $missing[] = $method;
                continue;
            }
            $this->assertContains($method, AssetManager::REQUEST_METHODS, "the page posts {$method}() but it is not declared");
        }
        $this->assertSame([], $missing, 'every method the pages post exists');
    }

    /**
     * Any public method named in quotes in the module's script or templates is
     * declared, however the page reaches it (1.10.6). The form builder posts
     * two through ajaxPost(class, method, ...), which the patterns above do
     * not read, and 1.10.5 shipped without them.
     */
    public function testEveryPublicMethodTheAssetsNameIsDeclared(): void
    {
        $src = '';
        foreach (array_merge(glob(Paths::module('AssetManager') . '/assets/js/*.js'), glob(Paths::module('AssetManager') . '/assets/templates/*.twig')) as $file) {
            $src .= file_get_contents($file);
        }
        preg_match_all("/['\"](\w+)['\"]/", $src, $m);

        $public = array_map(fn ($r) => $r->name, (new ReflectionClass(AssetManager::class))->getMethods(ReflectionMethod::IS_PUBLIC));
        //input names and an element id, not posts
        $not_posted = ['hidden', 'text', 'radio', 'log_table'];

        $named = array_values(array_diff(array_intersect(array_unique($m[1]), $public), $not_posted));
        $this->assertContains('ajax_get_form_group_selectbox', $named, 'the pattern has drifted');

        foreach ($named as $method) {
            $this->assertContains($method, AssetManager::REQUEST_METHODS, "the page names {$method}() but it is not declared");
        }
    }

    /* ----------------------------------------------------------- anonymous */

    /** @return array<string, array{string, array}> */
    public static function handlers(): array
    {
        $post = ['asset_types_id' => 1, 'asset_id' => 1, 'assets_id' => 1, 'exclude_current' => null, 'from' => 0,
                 'pagedisplaynum' => 10, 'start' => 0, 'limit' => 10, 'is_active' => 1, 'value' => 'a',
                 'Bluesheets_id' => 1, 'common' => ['assets_id' => 1, 'asset_types_id' => 1]];
        $calls = [];
        foreach (AssetManager::REQUEST_METHODS as $method) {
            if (in_array($method, ['process', 'widget'], true)) {
                continue;
            }
            $calls[$method] = [$method, $method === 'ajax_field_deep_delete' ? [7] : [[], $post]];
        }

        return $calls;
    }

    /** Nobody signed in: every handler says no without touching the database. */
    #[DataProvider('handlers')]
    public function testAnAnonymousRequestReachesNothing(string $method, array $args): void
    {
        $module = $this->module([], $this->dbThatMustNotBeUsed());

        $out = $module->$method(...$args);

        $this->assertTrue($out === null || (is_string($out) && preg_match('/permission|Sign in/', $out) === 1), "{$method}() answered something");
    }

    public function testAnAnonymousFormPostChangesNothing(): void
    {
        foreach (['add', 'edit', 'delete'] as $action) {
            $module = $this->module([], $this->dbThatMustNotBeUsed());
            $this->assertStringContainsString('permission', (string) $module->process([], ['action' => $action, 'id' => 1]), $action);
        }
    }

    public function testProcessNoLongerCallsAMethodByName(): void
    {
        $r = new ReflectionMethod(AssetManager::class, 'process');
        $body = implode('', array_slice(file($r->getFileName()), $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));

        $this->assertStringNotContainsString('$this->$method(', $body);
    }

    /* ------------------------------------------- signed in, not the manager */

    public function testAnOrdinaryUserCannotChangeAType(): void
    {
        foreach ([
            ['ajax_field_deep_delete', [7]],
            ['ajax_field_form_save', [[], ['asset_types_id' => 1, 'form_label' => 'x']]],
            ['ajax_form_builder_save', [[], ['asset_types_id' => 1, 'asset_type_field_ids' => [1], 'data_type' => 1]]],
            ['save_asset', [[], ['common' => ['assets_id' => 5, 'asset_types_id' => 1]]]],
            ['ajax_set_is_active', [[], ['assets_id' => 5, 'is_active' => 0]]],
        ] as [$method, $args]) {
            $db = $this->typeWithManager(99);
            $module = $this->module($this->user(), $db);

            $this->assertStringContainsString('permission', (string) $module->$method(...$args), $method);
            $this->assertSame([], $this->writes($db), "{$method}() wrote for someone who does not manage the type");
        }
    }

    public function testAnOrdinaryUserCannotSaveTheTypeEditForm(): void
    {
        $db = $this->typeWithManager(99);
        $module = $this->module($this->user(), $db);

        $this->assertStringContainsString('permission', (string) $module->process([], ['action' => 'edit', 'id' => 1, 'table' => ['asset_types' => ['title' => 'x']]]));
        $this->assertSame([], $this->writes($db));
    }

    /** An asset's own type decides, not the type the post names. */
    public function testSavingAnAssetIsJudgedByItsOwnType(): void
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'SELECT asset_types_id FROM assets WHERE assets_id' => ['asset_types_id' => 2],
            //type 1 is managed by me (28); the asset is type 2, managed by 99
            'SELECT * FROM asset_types WHERE asset_types_id=:asset_types_id' => fn (array $p) => ['asset_types_id' => (int) $p['asset_types_id'], 'user_id' => ((int) $p['asset_types_id'] === 1) ? 28 : 99, 'asset_locations' => '', 'locker_integration' => 0],
        ]);
        $module = $this->module($this->user(), $db);

        $out = $module->save_asset([], ['common' => ['assets_id' => 5, 'asset_types_id' => 1]]);

        $this->assertStringContainsString('permission', (string) $out, 'manages type 1, but asset 5 is type 2');
        $this->assertSame([], $this->writes($db));
    }

    public function testReportsNeedTheReportsRole(): void
    {
        $module = $this->module($this->user(), $this->dbThatMustNotBeUsed());

        $this->assertStringContainsString('permission to run reports', (string) $module->gen_report([], []));
    }

    /** The pagers' start and limit reached LIMIT straight from the post. */
    public function testThePagersCannotPutSqlInTheLimit(): void
    {
        $db = new FakeDB();
        $db->answerByQuery(['COUNT(DISTINCT asset_checkout_id) as count' => ['count' => 0]]);
        $module = $this->module($this->user(), $db);

        $module->get_asset_checkout_list(1, null, '0; DROP TABLE x', '10 UNION SELECT 1');
        $module->search_assets(1, '', 1, '0; DROP TABLE x', '10 UNION SELECT 1');

        foreach ($db->calls as $call) {
            $this->assertStringNotContainsString('DROP', $call['query']);
            $this->assertStringNotContainsString('UNION', $call['query']);
        }
    }

    /* ------------------------------------------------------------- helpers */

    private function user(): array
    {
        return ['user_roles' => [3, 50], 'user' => ['user_id' => 28], 'flags' => ['is_user' => true]];
    }

    private function module(array $persona, DB $db): AssetManager
    {
        $flags = $persona['flags'] ?? [];
        unset($persona['flags']);
        $session = $persona + ['user_roles' => []];

        $core = $this->createStub(Core::class);
        $core->session = $session;

        $module = (new ReflectionClass(AssetManager::class))->newInstanceWithoutConstructor();
        $module->core = $core;
        $module->db = $db;
        $module->session = $session;
        $module->post = ['action' => 'ajax'];
        $module->is_admin = $flags['is_admin'] ?? false;
        foreach (['is_user', 'is_reporter'] as $flag) {
            (new ReflectionProperty(AssetManager::class, $flag))->setValue($module, $flags[$flag] ?? false);
        }
        $module->module_path = Paths::module('AssetManager');
        $module->internal_links = array_fill_keys(['index', 'type', 'asset', 'logger', 'checkout', 'report', 'admin', 'types', 'typeforms', 'lockers'], '/x');

        return $module;
    }

    private function dbThatMustNotBeUsed(): DB
    {
        $db = $this->createMock(DB::class);
        $db->expects($this->never())->method($this->anything());

        return $db;
    }

    /** A type whose named manager is $manager; fields and assets belong to type 1. */
    private function typeWithManager(int $manager): FakeDB
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'SELECT asset_types_id FROM asset_field WHERE' => ['asset_types_id' => 1],
            'SELECT asset_types_id FROM assets WHERE assets_id' => ['asset_types_id' => 1],
            'SELECT * FROM asset_types WHERE asset_types_id=:asset_types_id' => ['asset_types_id' => 1, 'user_id' => $manager, 'asset_locations' => '', 'locker_integration' => 0],
        ]);

        return $db;
    }

    private function writes(FakeDB $db): array
    {
        return array_values(array_filter($db->calls, fn ($c) => in_array($c['method'], ['insert', 'update', 'delete', 'insert_form', 'update_form'], true)));
    }
}
