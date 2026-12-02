<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use PHPUnit\Framework\TestCase;

require_once Paths::module('AssetManager') . '/updates.php';

/**
 * AssetManager 1.10.4 — add any column an install script declares that its
 * table lacks.
 *
 * The migration lets the database parse the install SQL (each script is built
 * as a temporary table and read back with SHOW CREATE TABLE), so what is left
 * to get wrong is the plumbing either side of that: finding the statement,
 * renaming it, and reading the normalized output. The dangerous failure for
 * every one of them is reading too LITTLE, which reports a healthy database.
 */
final class MissingColumnRepairTest extends TestCase
{

    /** @return array<string,array{0:string}> */
    public static function installScripts(): array
    {
        $out = [];
        foreach (glob((Paths::module('AssetManager') . '/assets/install') . '/*.sql') ?: [] as $file) {
            $out[basename($file)] = [$file];
        }

        return $out;
    }

    public function testThereAreInstallScriptsToRead(): void
    {
        $this->assertGreaterThanOrEqual(9, count(self::installScripts()));
    }

    /** @dataProvider installScripts */
    #[\PHPUnit\Framework\Attributes\DataProvider('installScripts')]
    public function testEveryScriptYieldsItsTableAndAWholeStatement(string $file): void
    {
        $statement = assetmanager_first_statement((string) file_get_contents($file));

        $this->assertSame(basename($file, '.sql'), assetmanager_install_table_name($statement));
        //Each script holds exactly one statement, so the whole file less its
        //closing semicolon is the only right answer. Anything shorter was cut.
        $this->assertSame(rtrim(trim((string) file_get_contents($file)), ';'), $statement,
            'the statement was cut short or ran past its end');

        $probe = assetmanager_probe_statement($statement, 'zz_probe');
        $this->assertStringStartsWith('CREATE TEMPORARY TABLE `zz_probe`', $probe);
        $this->assertStringNotContainsString(basename($file, '.sql') . "\n", substr($probe, 0, 60),
            'the real table name must not survive the rename');
    }

    public function testASemicolonInsideACommentDoesNotEndTheStatement(): void
    {
        //assets.user_id's comment carries one.
        $statement = assetmanager_first_statement((string) file_get_contents((Paths::module('AssetManager') . '/assets/install') . '/assets.sql'));

        $this->assertStringContainsString('deleted', $statement, 'cut at the semicolon in the user_id comment');
    }

    public function testCommentsAndOtherStatementsAreLeftBehind(): void
    {
        $sql = "-- a note; with a semicolon\ncreate table t\n(\n    a int not null comment 'x;y'\n);\n"
             . "create index boom on t (a);";

        $this->assertSame("-- a note; with a semicolon\ncreate table t\n(\n    a int not null comment 'x;y'\n)",
            assetmanager_first_statement($sql));
    }

    public function testBothDialectsAreNamed(): void
    {
        $this->assertSame('assets', assetmanager_install_table_name("create table assets\n("));
        $this->assertSame('X', assetmanager_install_table_name("CREATE TABLE IF NOT EXISTS `X` ("));
        $this->assertNull(assetmanager_install_table_name('<FilesMatch "\.sql$">'));
    }

    public function testShowCreateOutputIsReadColumnByColumn(): void
    {
        //Verbatim shape of MariaDB's SHOW CREATE TABLE for assets.
        $create = "CREATE TABLE `assets` (\n"
            . "  `assets_id` int(11) NOT NULL AUTO_INCREMENT,\n"
            . "  `Bluesheets_id` int(11) DEFAULT NULL COMMENT 'connected bluesheet, if any',\n"
            . "  `user_id` int(11) NOT NULL COMMENT 'owner; 0 = nobody, it''s not the creator',\n"
            . "  `date_updated` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),\n"
            . "  PRIMARY KEY (`assets_id`),\n"
            . "  KEY `user_id` (`user_id`)\n"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3";

        $columns = assetmanager_create_table_columns($create);

        $this->assertSame(['assets_id', 'Bluesheets_id', 'user_id', 'date_updated'], array_keys($columns),
            'keys and table options are not columns');
        $this->assertSame("`user_id` int(11) NOT NULL COMMENT 'owner; 0 = nobody, it''s not the creator'", $columns['user_id']);
        $this->assertStringEndsWith('ON UPDATE current_timestamp()', $columns['date_updated'], 'no trailing comma');
    }

    public function testTheRepairIsRegisteredAndChecksItsOwnWork(): void
    {
        $src = (string) file_get_contents((Paths::module('AssetManager') . '/updates.php'));

        $this->assertStringContainsString("'1.10.4' => [", $src);

        $body = substr($src, (int) strpos($src, 'function assetmanager_update_1_10_4'));
        $body = substr($body, 0, (int) strpos($body, "\n}"));

        //once to see what is there, once after each ALTER: DB collects errors
        //instead of throwing, so an unchecked ALTER reports a column it never added
        $this->assertSame(2, preg_match_all('/SHOW COLUMNS FROM/i', $body));
        $this->assertStringContainsString('TEMPORARY', $body . assetmanager_probe_statement('create table t (a int)', 'p'));
        $this->assertStringNotContainsString('MODIFY', $body, 'the repair adds columns; it never reshapes one');
    }
}
