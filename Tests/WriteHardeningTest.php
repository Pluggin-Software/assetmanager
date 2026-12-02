<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries_modules\AssetManager\AssetManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;

require_once Paths::web() . '/core/scripts/base_functions.php';

/**
 * What AssetManager's write handlers take from a request (1.11.6).
 *
 * Each of these was a confirmed finding: an id reaching a write as posted, a
 * posted array becoming the column list, a row identified by an id with no
 * check that it belonged to the caller or to the thing being changed, and
 * names typed into forms printed raw by a flash message.
 */
#[AllowMockObjectsWithoutExpectations]
final class WriteHardeningTest extends TestCase
{

    private FakeDB $db;

    /** asset_types rows by id. Type 9 is managed by user 28, type 11 by user 50. */
    private array $types = [
        9  => ['asset_types_id' => 9, 'title' => '<b>Laptops</b>', 'user_id' => 28, 'can_checkout' => 1,
               'checkout_roles' => null, 'restricted_to_roles' => null, 'locker_integration' => 1,
               'asset_locations' => '', 'deleted' => 0],
        11 => ['asset_types_id' => 11, 'title' => 'Vehicles', 'user_id' => 50, 'can_checkout' => 1,
               'checkout_roles' => null, 'restricted_to_roles' => null, 'locker_integration' => 0,
               'asset_locations' => '', 'deleted' => 0],
    ];

    /** assets rows by id. */
    private array $assets = [
        4 => ['assets_id' => 4, 'asset_types_id' => 9, 'title' => '<img src=x onerror=alert(1)>', 'user_id' => 0,
              'can_checkout' => 1, 'requires_auth' => 0, 'is_active' => 1, 'deleted' => 0,
              'asset_location' => 'Shelf <i>3</i>', 'mdsg_accounts_id' => 2, 'alt_checkout_form' => null],
    ];

    /** open asset_checkout rows by id. */
    private array $checkouts = [
        70 => ['asset_checkout_id' => 70, 'assets_id' => 4, 'user_id' => 28, 'indefinite_lease' => 0],
        71 => ['asset_checkout_id' => 71, 'assets_id' => 4, 'user_id' => 50, 'indefinite_lease' => 0],
        //a Checkout module booking of another asset, same table
        72 => ['asset_checkout_id' => 72, 'assets_id' => 300, 'user_id' => 28, 'indefinite_lease' => 0],
    ];

    /**
     * @param array<int> $roles
     */
    private function manager(int $user_id = 28, array $roles = [3], bool $admin = false, bool $user = true, ?object $locker = null): AssetManager
    {
        $am = (new ReflectionClass(AssetManager::class))->newInstanceWithoutConstructor();

        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->config  = [];
        $core->message = [];
        $core->session = [];

        $this->db = new FakeDB();
        $this->db->answerByQuery([
            'SELECT asset_types_id FROM assets WHERE assets_id' => fn (array $b) => isset($this->assets[(int) $b['id']])
                ? ['asset_types_id' => $this->assets[(int) $b['id']]['asset_types_id']] : [],
            'SELECT assets.*,alt_checkout_form FROM assets' => fn (array $b) => $this->assets[(int) $b['assets_id']] ?? [],
            'SELECT * FROM asset_types WHERE asset_types_id' => fn (array $b) => $this->types[(int) $b['asset_types_id']] ?? [],
            'SELECT * FROM asset_types ORDER BY title' => fn () => array_values($this->types),
            'SELECT asset_types_id FROM asset_field_groups WHERE asset_field_groups_id' => fn (array $b) => [
                2 => ['asset_types_id' => 9],
                7 => ['asset_types_id' => 11],
            ][(int) $b['id']] ?? [],
            'SELECT asset_field_id FROM asset_field WHERE asset_types_id' => fn (array $b) => (int) $b['t'] === 9
                ? [['asset_field_id' => 15], ['asset_field_id' => 16]] : [['asset_field_id' => 40]],
            'SELECT asset_checkout_id, user_id, indefinite_lease FROM asset_checkout' => function (array $b) {
                $row = $this->checkouts[(int) $b['id']] ?? null;

                return $row !== null && $row['assets_id'] === (int) $b['assets_id'] ? $row : [];
            },
        ]);

        $am->core    = $core;
        $am->db      = $this->db;
        $am->session = ['user' => ['user_id' => $user_id, 'user_first' => '<b>Kev</b>'], 'user_roles' => $roles];
        $am->internal_links = array_fill_keys(['index', 'type', 'typeadmin', 'asset', 'assetcheckout'], '/assets/m~/x');
        $am->url_array = [];
        $am->module_path = Paths::module('AssetManager');

        $am->is_admin = $admin;
        (new ReflectionProperty(AssetManager::class, 'is_user'))->setValue($am, $user);
        (new ReflectionProperty(AssetManager::class, 'locker_integration'))->setValue($am, $locker !== null);
        if ($locker !== null) {
            (new ReflectionProperty(AssetManager::class, 'locker'))->setValue($am, $locker);
        }

        return $am;
    }

    /** Writes of any kind, for "nothing was written". */
    private function writes(): array
    {
        return array_values(array_filter($this->db->calls, fn ($c) => in_array($c['method'], ['insert', 'update', 'delete', 'insert_form', 'update_form'], true)));
    }

    /* =================================================================
     * edit(): the asset type form
     * ================================================================= */

    private function typePost(array $table): array
    {
        return ['action' => 'edit', 'id' => '9 OR 1=1', 'table' => ['asset_types' => $table]];
    }

    public function testEditUsesTheTypeIdAsAnInteger(): void
    {
        $am = $this->manager(admin: true);

        $am->edit('9 OR 1=1', [], $this->typePost(['title' => 'Laptops']));

        $update = $this->db->callsTo('update_form');
        self::assertCount(1, $update);
        self::assertSame(['asset_types_id' => 9], $update[0]['params']['where']);
    }

    public function testEditWritesOnlyTheColumnsTheTypeFormPosts(): void
    {
        $am = $this->manager(admin: true);

        $posted = [
            'title' => 'Laptops', 'description' => '<p>x</p>', 'fa_icon' => 'fa fa-laptop', 'user_id' => '28',
            'restricted_to_roles' => ['3', '7'], 'can_checkout' => '1', 'alt_checkout_form' => '',
            'asset_locations' => "A\nB", 'checkout_roles' => ['3'], 'locker_integration' => '1',
            //none of these is on the form
            'deleted' => '1', 'date_added' => '1970-01-01', 'asset_types_id' => '11',
        ];
        $am->edit(9, [], $this->typePost($posted));

        $values = $this->db->callsTo('update_form')[0]['params']['values'];
        $expected = ['title', 'description', 'fa_icon', 'user_id', 'restricted_to_roles', 'can_checkout',
                     'alt_checkout_form', 'asset_locations', 'checkout_roles', 'locker_integration'];
        $keys = array_keys($values);
        sort($keys);
        sort($expected);
        self::assertSame($expected, $keys, 'every form field saves, and nothing else');
        self::assertSame('3,7', $values['restricted_to_roles'], 'pre_save_prep() still joins the roles');
    }

    public function testEditEscapesTheTypeTitleInItsMessage(): void
    {
        $am = $this->manager(admin: true);

        $am->edit(9, [], $this->typePost(['title' => 'Laptops']));

        self::assertStringContainsString('&lt;b&gt;Laptops&lt;/b&gt;', $am->core->message['success']);
        self::assertStringNotContainsString('<b>Laptops', $am->core->message['success']);
    }

    /* =================================================================
     * save_asset()
     * ================================================================= */

    private function assetPost(string $assets_id, int $type = 9, string $title = 'MacBook <script>x</script>'): array
    {
        return [
            'common' => ['assets_id' => $assets_id, 'asset_types_id' => $type],
            'table'  => ['assets' => ['title' => $title, 'user_id' => '', 'mdsg_accounts_id' => 2]],
        ];
    }

    public function testSaveAssetUpdatesTheRowItCheckedNotThePostedString(): void
    {
        $am = $this->manager(roles: [3]);

        $am->save_asset([], $this->assetPost('4 OR 1=1'));

        $update = $this->db->callsTo('update_form');
        self::assertCount(1, $update);
        self::assertSame(['assets_id' => 4], $update[0]['params']['where']);
        self::assertSame(9, $update[0]['params']['values']['asset_types_id']);
    }

    public function testSaveAssetEscapesTheTitleInItsMessage(): void
    {
        $am = $this->manager(roles: [3]);

        $am->save_asset([], $this->assetPost('4'));

        self::assertStringContainsString('&lt;script&gt;', $am->core->message['success']);
        self::assertStringNotContainsString('<script>', $am->core->message['success']);
    }

    public function testATypeManagerCannotMoveTheirAssetIntoAnotherType(): void
    {
        $am = $this->manager(roles: [3]);   // manages type 9 only

        $am->save_asset([], $this->assetPost('4', 11));

        self::assertSame([], $this->writes());
    }

    public function testAnIdThatNamesNoAssetIsNotAnUpdate(): void
    {
        $am = $this->manager(admin: true, roles: [2, 3]);

        $am->save_asset([], $this->assetPost('999'));

        self::assertSame([], $this->writes());
    }

    /* =================================================================
     * ajax_form_builder_save()
     * ================================================================= */

    public function testAManagerCannotRewriteAnotherTypesForm(): void
    {
        $am = $this->manager(roles: [3]);   // manages type 9; group 7 is type 11's

        $out = $am->ajax_form_builder_save([], [
            'asset_types_id' => 9, 'asset_field_groups_id' => '7', 'title' => 'mine now',
            'data_type' => 2, 'asset_type_field_ids' => ['15'],
        ]);

        self::assertStringContainsString('permission', (string) $out);
        self::assertSame([], $this->writes());
    }

    public function testTheBuilderSavesItsOwnTypesFormWithItsOwnFields(): void
    {
        $am = $this->manager(roles: [3]);

        $am->ajax_form_builder_save([], [
            'asset_types_id' => 9, 'asset_field_groups_id' => '2 OR 1=1', 'title' => 'Service',
            'data_type' => 1, 'asset_type_field_ids' => ['16', '40', '15', '16'],
        ]);

        $update = $this->db->callsTo('update_form');
        self::assertCount(1, $update);
        self::assertSame(['asset_field_groups_id' => 2], $update[0]['params']['where']);
        self::assertSame(9, $update[0]['params']['values']['asset_types_id']);
        self::assertSame('16,15', $update[0]['params']['values']['asset_type_field_ids'], 'ids of this type, in order, once each');
        self::assertSame(1, $update[0]['params']['values']['featured']);
    }

    public function testTheBuilderStillAddsANewForm(): void
    {
        $am = $this->manager(roles: [3]);

        $am->ajax_form_builder_save([], [
            'asset_types_id' => 9, 'asset_field_groups_id' => '', 'title' => 'New',
            'data_type' => 2, 'asset_type_field_ids' => ['15'],
        ]);

        $insert = $this->db->callsTo('insert_form');
        self::assertCount(1, $insert);
        self::assertSame(9, $insert[0]['params']['asset_types_id']);
        self::assertSame('15', $insert[0]['params']['asset_type_field_ids']);
        self::assertSame(1, $insert[0]['params']['is_loggable']);
    }

    /* =================================================================
     * save_checkin_out()
     * ================================================================= */

    private function checkinPost(int $checkout_id, int $assets_id = 4): array
    {
        return ['assets_id' => $assets_id, 'asset_checkout_id' => $checkout_id, 'checkin' => $assets_id, 'confirm' => 'u'];
    }

    private function checkoutPost(): array
    {
        return ['assets_id' => 4, 'checkout' => 4, 'confirm' => 'u', 'checkout_reason' => 'field day', 'mdsg_accounts_id' => 2];
    }

    private function checkinWrites(): array
    {
        return array_values(array_filter($this->db->callsTo('insert'), fn ($c) => str_contains($c['query'], 'UPDATE asset_checkout')));
    }

    public function testAUserCannotEndSomebodyElsesCheckout(): void
    {
        $am = $this->manager(user_id: 28, roles: [3]);
        $this->types[9]['user_id'] = 50;   // and 28 does not manage the type

        $am->save_checkin_out([], $this->checkinPost(71));

        self::assertSame([], $this->checkinWrites());
        self::assertArrayHasKey('error', $am->core->message);
    }

    /** A Checkout booking of another asset, named beside an asset the caller can see. */
    public function testACheckoutOfAnotherAssetCannotBeEndedThroughThisOne(): void
    {
        $am = $this->manager(user_id: 28, roles: [3]);

        $am->save_checkin_out([], $this->checkinPost(72));

        self::assertSame([], $this->checkinWrites());
    }

    public function testAUserStillReturnsTheirOwnCheckout(): void
    {
        $am = $this->manager(user_id: 28, roles: [3]);
        $this->types[9]['user_id'] = 50;

        $am->save_checkin_out([], $this->checkinPost(70));

        $writes = $this->checkinWrites();
        self::assertCount(1, $writes);
        self::assertSame(['asset_checkout_id' => 70], $writes[0]['params']);
        self::assertStringContainsString('&lt;img', $am->core->message['success']);
        self::assertStringNotContainsString('<img', $am->core->message['success']);
        self::assertStringNotContainsString('<i>3</i>', $am->session['checkedin']);
    }

    /** The lockered asset's PIN is the prize: no check-out, no locker call. */
    public function testCheckoutIsRefusedWhenTheAssetCannotBeCheckedOut(): void
    {
        $locker = new class {
            public function checkout(): never
            {
                throw new \LogicException('no locker call may be made');
            }
        };

        $am = $this->manager(user_id: 50, roles: [3], locker: $locker);
        $this->assets[4]['can_checkout'] = 0;

        $am->save_checkin_out([], $this->checkoutPost());

        self::assertSame([], $this->writes());
        self::assertArrayHasKey('error', $am->core->message);
    }

    public function testCheckoutIsRefusedWhenItNeedsTheManagersAuthorization(): void
    {
        $locker = new class {
            public function checkout(): never
            {
                throw new \LogicException('no locker call may be made');
            }
        };

        $am = $this->manager(user_id: 50, roles: [3], locker: $locker);
        $this->assets[4]['requires_auth'] = 1;

        $am->save_checkin_out([], $this->checkoutPost());

        self::assertSame([], $this->writes());
    }

    public function testCheckoutIsRefusedToSomebodyNotInTheCheckoutRoles(): void
    {
        $am = $this->manager(user_id: 50, roles: [3]);
        $this->types[9]['checkout_roles'] = '61,62';

        $am->save_checkin_out([], $this->checkoutPost());

        self::assertSame([], $this->writes());
    }

    public function testCheckoutIsRefusedForAnAssignedAsset(): void
    {
        $am = $this->manager(user_id: 50, roles: [3]);
        $this->assets[4]['user_id'] = 12;

        $am->save_checkin_out([], $this->checkoutPost());

        self::assertSame([], $this->writes());
    }

    public function testAnAvailableAssetIsStillCheckedOutToTheCaller(): void
    {
        $am = $this->manager(user_id: 50, roles: [3]);

        $am->save_checkin_out([], $this->checkoutPost() + ['user_id' => 1]);

        $inserts = array_values(array_filter($this->db->callsTo('insert'), fn ($c) => str_contains($c['query'], 'INSERT INTO asset_checkout')));
        self::assertCount(1, $inserts);
        self::assertSame(50, $inserts[0]['params']['user_id'], 'the signed-in user, never a posted one');
        self::assertSame(4, $inserts[0]['params']['assets_id']);
        self::assertStringContainsString('&lt;img', $am->core->message['success']);
    }

    /* =================================================================
     * Flash messages
     * ================================================================= */

    /**
     * set_message_*() print raw HTML. A message that interpolates a variable
     * straight into a double-quoted string is how a title reached the page
     * unescaped; every one now goes through self::esc() or is code's own text.
     */
    public function testNoFlashMessageInterpolatesAVariableRaw(): void
    {
        $src = file_get_contents((Paths::module('AssetManager') . '/AssetManager.php'));

        preg_match_all('/set_message_(?:error|success|info)\(\s*"([^"]*)"/', $src, $m);
        foreach ($m[1] as $text) {
            self::assertDoesNotMatchRegularExpression('/\{\$(?!what\})|\$(?!what\b|person\b)[a-z_]/', $text, "raw variable in: {$text}");
        }
    }

    public function testAnUnknownPageDoesNotEchoTheUrl(): void
    {
        $src = file_get_contents((Paths::module('AssetManager') . '/AssetManager.php'));

        self::assertStringNotContainsString('does not exist in the {$this_class} class', $src);
        self::assertStringContainsString("set_message_error('That page does not exist.')", $src);
    }
}
