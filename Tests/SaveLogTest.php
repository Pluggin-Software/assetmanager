<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries_modules\AssetManager\AssetManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\FakeDB;

require_once Paths::web() . '/core/scripts/base_functions.php';

/**
 * What a custom-field log submission is allowed to claim afterwards.
 *
 * save_log() writes one asset_log row per posted field. It used to keep a
 * single $res, reassigned on every insert, and test only the final value — so a
 * submission where four fields failed and the fifth succeeded reported "The
 * information has been successfully logged!". That is the worst available
 * answer, because it is the one that stops anybody looking.
 *
 * The failure branch then called set_message_success() as well, so even a total
 * failure rendered green.
 */
final class SaveLogTest extends TestCase
{
    private FakeDB $db;

    /** asset_field_groups rows by id, as the lookup answers them. */
    private array $groups = [
        2 => ['asset_field_groups_id' => 2, 'asset_types_id' => 9, 'asset_type_field_ids' => '15,16,17', 'featured' => 0],
        //another type's featured group: saving it would first delete entries
        7 => ['asset_field_groups_id' => 7, 'asset_types_id' => 11, 'asset_type_field_ids' => '40', 'featured' => 1],
    ];

    /** asset_types as visible_types() reads them. */
    private array $types = [
        ['asset_types_id' => 9, 'restricted_to_roles' => null, 'deleted' => 0, 'user_id' => 0],
        ['asset_types_id' => 11, 'restricted_to_roles' => null, 'deleted' => 0, 'user_id' => 0],
    ];

    private function manager(): AssetManager
    {
        //the real constructor reads config, resolves roles and builds nav
        $am = (new ReflectionClass(AssetManager::class))->newInstanceWithoutConstructor();

        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->config  = [];
        $core->message = [];

        $this->db = new FakeDB();
        //Since 1.11.6 the asset decides what may be logged against it: it must
        //exist on a type the caller can see, and each group must be one of
        //that type's, made of the fields posted under it.
        $this->db->answerByQuery([
            'SELECT asset_types_id, deleted FROM assets' => ['asset_types_id' => 9, 'deleted' => 0],
            'FROM asset_field_groups WHERE asset_field_groups_id' => fn (array $b) => $this->groups[(int) $b['asset_field_groups_id']] ?? [],
            'SELECT * FROM asset_types ORDER BY title' => fn () => $this->types,
            //can_administer_type() reads the type's own manager
            'SELECT * FROM asset_types WHERE asset_types_id' => fn (array $b) => [
                'asset_types_id' => (int) $b['asset_types_id'], 'user_id' => 0,
                'asset_locations' => '', 'locker_integration' => 0,
            ],
        ]);

        $am->core    = $core;
        $am->db      = $this->db;
        //Signed in with the module's User role: save_log() is a declared
        //request handler since 1.10.5 and refuses anyone else.
        $am->session = ['user' => ['user_id' => 28], 'user_roles' => [3]];
        (new \ReflectionProperty(AssetManager::class, 'is_user'))->setValue($am, true);

        return $am;
    }

    /** Two fields in one group, which is the ordinary shape. */
    private function post(): array
    {
        return [
            'common' => ['assets_id' => 4, 'user_id' => 28],
            'table'  => [
                'asset_log' => [
                    2 => [
                        15 => ['text' => '48210'],
                        16 => ['text' => 'Horn Point and back'],
                    ],
                ],
            ],
        ];
    }

    private function messages(AssetManager $am): array
    {
        return $am->core->message;
    }

    /* =====================================================================
     * The result actually reflects what was written
     * ===================================================================== */

    public function testEverythingSavingIsReportedAsSuccess(): void
    {
        $am = $this->manager();

        self::assertTrue($am->save_log([], $this->post()));

        self::assertArrayHasKey('success', $this->messages($am));
        self::assertArrayNotHasKey('error', $this->messages($am));
        self::assertCount(2, $this->db->callsTo('insert_form'));
    }

    /**
     * The bug, in one test. The LAST insert succeeds and an earlier one does
     * not, which is precisely the arrangement the old code called a success.
     */
    public function testAPartialFailureIsNotReportedAsSuccess(): void
    {
        $am = $this->manager();

        $this->db->willReturn('insert_form', false);   // field 15 fails
        $this->db->willReturn('insert_form', 101);     // field 16 saves

        self::assertFalse($am->save_log([], $this->post()));

        $messages = $this->messages($am);

        self::assertArrayNotHasKey('success', $messages, 'nothing may say this went well');
        self::assertStringContainsString('Only 1 of 2', $messages['error'], 'and it says how much was lost');
    }

    public function testATotalFailureIsReportedAsAFailure(): void
    {
        $am = $this->manager();

        $this->db->willReturn('insert_form', false);
        $this->db->willReturn('insert_form', false);

        self::assertFalse($am->save_log([], $this->post()));
        self::assertArrayNotHasKey('success', $this->messages($am));
        self::assertArrayHasKey('error', $this->messages($am));
    }

    /** The flag that suppresses the form on the way back is only set on success. */
    public function testTheSubmittedFlagIsNotSetWhenSomethingFailed(): void
    {
        $am = $this->manager();
        $this->db->willReturn('insert_form', false);

        $am->save_log([], $this->post());

        self::assertArrayNotHasKey('log_submitted', $am->session);
    }

    /* =====================================================================
     * Every row carries the columns that identify it
     * ===================================================================== */

    /**
     * $row used to be assembled once per field and blanked at the END of the
     * inner loop, so a field posting a second column would have written a row
     * holding only that column — no assets_id, and no submission_instance,
     * which is NOT NULL with no default. Nothing posts two columns today, so
     * this guards the shape rather than a live failure.
     */
    public function testEveryWrittenRowIsFullyIdentified(): void
    {
        $am = $this->manager();

        $post = $this->post();
        $post['table']['asset_log'][2][15] = ['text' => '48210', 'boolean' => '1'];

        $am->save_log([], $post);

        $inserts = $this->db->callsTo('insert_form');

        self::assertCount(3, $inserts, 'two columns on one field means two rows');

        foreach ($inserts as $i => $call) {
            self::assertSame('asset_log', $call['query']);

            foreach (['asset_field_id', 'asset_field_groups_id', 'submission_instance', 'assets_id', 'user_id', 'date_logged'] as $column) {
                self::assertArrayHasKey($column, $call['params'], "row {$i} is missing {$column}");
            }

            self::assertNotSame('', $call['params']['submission_instance'], 'the column is NOT NULL');
            self::assertSame(4, $call['params']['assets_id']);
        }
    }

    /** One submission binds its rows together, and the ids are per-group. */
    public function testRowsFromOneSubmissionShareAnInstanceId(): void
    {
        $am = $this->manager();

        $am->save_log([], $this->post());

        $ids = array_column(array_column($this->db->callsTo('insert_form'), 'params'), 'submission_instance');

        self::assertCount(2, $ids);
        self::assertSame($ids[0], $ids[1], 'both fields belong to the same submission');
    }

    /* =====================================================================
     * Malformed posts are refused, not fatal
     * ===================================================================== */

    /**
     * dump() used to be the else branch for a missing 'common' — it var_dumps
     * the whole $post and DIES, in production, on somebody's submission.
     */
    public function testAPostWithNoCommonValuesIsRefusedRatherThanFatal(): void
    {
        $am = $this->manager();

        self::assertFalse($am->save_log([], ['table' => ['asset_log' => []]]));
        self::assertArrayHasKey('error', $this->messages($am));
        self::assertSame([], $this->db->callsTo('insert_form'));
    }

    /**
     * The log form posts straight to this method, and save_asset() — the only
     * caller that checks the key exists — is not in that path. An absent key
     * used to be an undefined-key warning followed by a foreach over null.
     */
    public function testAPostWithNothingToLogIsRefused(): void
    {
        $am = $this->manager();

        self::assertFalse($am->save_log([], ['common' => ['assets_id' => 4, 'user_id' => 28]]));
        self::assertArrayHasKey('error', $this->messages($am));
        self::assertSame([], $this->db->callsTo('insert_form'));
    }

    /** A group or field posting something that is not a list is skipped, not fatal. */
    public function testMalformedNestingIsSkipped(): void
    {
        $am = $this->manager();

        $post = $this->post();
        $post['table']['asset_log'][3] = 'not a group';
        $post['table']['asset_log'][2][17] = 'not a field';

        self::assertTrue($am->save_log([], $post), 'the well-formed fields still save');
        self::assertCount(2, $this->db->callsTo('insert_form'));
    }

    /* =====================================================================
     * What a post may claim (1.11.6)
     * ===================================================================== */

    /**
     * The inner key of a posted field is the column its value is written to.
     * It used to be any key at all, so a post could set user_id, assets_id or
     * deleted on the row it wrote.
     */
    public function testOnlyTheLogValueColumnsCanBeWritten(): void
    {
        $am = $this->manager();

        $post = $this->post();
        $post['table']['asset_log'][2][15] = ['user_id' => '1', 'deleted' => '1', 'assets_id' => '99', 'text' => 'ok'];

        $am->save_log([], $post);

        $inserts = $this->db->callsTo('insert_form');
        self::assertCount(2, $inserts, 'the text answer and field 16 save; the three foreign keys do not');
        foreach ($inserts as $call) {
            self::assertSame(28, $call['params']['user_id']);
            self::assertSame(4, $call['params']['assets_id']);
            self::assertArrayNotHasKey('deleted', $call['params']);
        }
    }

    public function testEveryStorageColumnTheFieldTypesUseIsStillWritten(): void
    {
        $am = $this->manager();

        $post = $this->post();
        $post['table']['asset_log'][2] = [
            15 => ['text' => 'a'],
            16 => ['long_text' => '<p>b</p>'],
            17 => ['boolean' => '1'],
        ];
        $post['table']['asset_log'][2][15]['date_value'] = '2026-10-01';

        self::assertTrue($am->save_log([], $post));

        $columns = [];
        foreach ($this->db->callsTo('insert_form') as $call) {
            $columns = array_merge($columns, array_intersect(array_keys($call['params']), ['text', 'long_text', 'boolean', 'date_value']));
        }
        sort($columns);
        self::assertSame(['boolean', 'date_value', 'long_text', 'text'], $columns);
    }

    /** The author is whoever is signed in, never the hidden common[user_id]. */
    public function testTheAuthorComesFromTheSession(): void
    {
        $am = $this->manager();

        $post = $this->post();
        $post['common']['user_id'] = 1;

        $am->save_log([], $post);

        foreach ($this->db->callsTo('insert_form') as $call) {
            self::assertSame(28, $call['params']['user_id']);
        }
    }

    /**
     * A group of another type is not this asset's form. A featured one used
     * to delete the asset's earlier entries for it before writing.
     */
    public function testAnotherTypesGroupIsRefusedAndDeletesNothing(): void
    {
        $am = $this->manager();

        $post = $this->post();
        $post['table']['asset_log'] = [7 => [40 => ['text' => 'planted']]];

        self::assertFalse($am->save_log([], $post));
        self::assertSame([], $this->db->callsTo('insert_form'));
        self::assertSame([], $this->db->callsTo('update'), 'no earlier entry was deleted');
        self::assertSame([], $this->db->callsTo('delete'));
        self::assertArrayNotHasKey('success', $this->messages($am));
    }

    public function testAFieldThatIsNotInTheGroupIsRefused(): void
    {
        $am = $this->manager();

        $post = $this->post();
        $post['table']['asset_log'][2][40] = ['text' => 'not one of its fields'];

        self::assertFalse($am->save_log([], $post));
        $ids = array_column(array_column($this->db->callsTo('insert_form'), 'params'), 'asset_field_id');
        self::assertNotContains(40, $ids);
    }

    public function testAnAssetThatDoesNotExistIsRefused(): void
    {
        $am = $this->manager();
        $this->db->answerByQuery(['SELECT asset_types_id, deleted FROM assets' => []]);

        self::assertFalse($am->save_log([], $this->post()));
        self::assertSame([], $this->db->callsTo('insert_form'));
    }

    public function testAnAssetOfATypeTheCallerCannotSeeIsRefused(): void
    {
        $this->types[0]['restricted_to_roles'] = '77';
        $am = $this->manager();

        self::assertFalse($am->save_log([], $this->post()));
        self::assertSame([], $this->db->callsTo('insert_form'));
        self::assertStringContainsString('not one you can see', $this->messages($am)['error']);
    }
}
