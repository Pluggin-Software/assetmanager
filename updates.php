<?php
/**
 * database updates for this version
 *
 * $updates = [
 *     "-- version number (1.2.2) --" => [
 *          "table_name" => "-- SQL Statement --",
 *          "table_name2" => "-- another SQL Statement --"
 *      ],
 *     "-- version number (1.2.2) --" => [
 *           "table_name" => "-- SQL Statement --",
 *           "table_name2" => "-- another SQL Statement --"
 *       ],
 * ];
 *
 * NOTE: a keyed statement requires its table to be listed in config.php's
 * db_tables so run_updates() can back it up first, and one key per table means
 * one statement per table per version. A migration needing two statements
 * against the same table — or any logic at all — uses __run_update_function__
 * and takes its own backup.
 */

$updates = [

    // 1.9: a date custom field can be left blank.
    //
    // asset_log.date_logged did double duty. It was the row's own "when
    // logged" AND the value of any date_picker field, and those two meanings
    // pull in opposite directions: "unanswered" wants null, and the stamp can
    // never be null. The stamp won, so Forms::date_picker()'s default of NOW
    // stood, and an optional date field nobody filled in silently recorded
    // today. None of the seven date fields is marked required, so blank was
    // always meant to be a legal answer to some of them.
    //
    // date_value ends the conflation. date_logged goes back to meaning only
    // when the row was written; date_value holds the answer and is nullable.
    '1.9' => [
        '__run_update_function__' => 'assetmanager_update_1_9',
    ],

    // 1.9.1: retire two fields that were half-deleted years ago.
    //
    // ajax_field_deep_delete() removes a field in two steps — strip its id out
    // of every asset_field_groups.asset_type_field_ids, then delete the row.
    // Fields 5 "Date Purchased" and 39 "Storage Location" got the first step
    // and never the second, which leaves a field belonging to no group: it
    // renders nowhere, cannot be edited, and still fills a slot in the field
    // admin list. Nothing warns about it, which is why they sat there.
    //
    // Both were superseded by built-in columns that do the same job —
    // assets.date_ordered and assets.asset_location, whose picklist is
    // asset_types.asset_locations — so being dropped from their groups was
    // right. Only the follow-through was missing.
    '1.9.1' => [
        '__run_update_function__' => 'assetmanager_update_1_9_1',
    ],

    // 1.10.2: asset_managers.deleted defaults to 0 and cannot be NULL.
    //
    // It was nullable with no default, so a row inserted without naming it
    // came out NULL — and NULL = 0 is not true, so every `deleted = 0` lookup
    // would skip a manager nobody had deleted. Function form: the NULLs have
    // to become 0 before the column can be made NOT NULL, and that is two
    // statements against one table.
    '1.10.2' => [
        '__run_update_function__' => 'assetmanager_update_1_10_2',
    ],

    // 1.10.3: assets.user_id's comment said "who made this asset?". It is the
    // asset's OWNER — the Owner field on the asset form, and what
    // assign_asset_to_user() turns into an indefinite checkout. A comment that
    // names the wrong meaning is how somebody ends up reporting on it as one.
    '1.10.3' => [
        '__run_update_function__' => 'assetmanager_update_1_10_3',
    ],

    // 1.10.4: add any column an install script declares that the table lacks.
    //
    // install_tables() creates a table that does not exist and never alters
    // one that does, so a column that reached an install script without a
    // migration exists only on databases built after it. 1.10.1 found four
    // such columns on assets alone — written by save_asset() on every save.
    // Live has them; a server whose tables were built from the older scripts
    // would not, and would say so only as a failed save.
    '1.10.4' => [
        '__run_update_function__' => 'assetmanager_update_1_10_4',
    ],

    // 1.11.0: one search over every asset, and key details on the list.
    //
    // assets.search_text is a plain-text summary of everything known about an
    // asset — name, type, description, location, owner, account, BlueSheet,
    // who has it, every current detail — kept by AssetManager::reindex_asset()
    // on every save and filled in here for every asset. The search used to
    // join every asset_log row and want all of a query's words in ONE row, so
    // two details together never matched, and it never read the description.
    //
    // asset_field.key_detail marks the (up to three) details a type shows in
    // the list. Each type that has none starts with the first fields of its
    // first details section.
    '1.11.0' => [
        '__run_update_function__' => 'assetmanager_update_1_11_0',
    ],

    // Trip miles typed where the odometer goes, put right: the Reports page
    // (1.12.0) found the one on record, the Ford Fusion's "230" for the trip
    // to Shepherdstown on 2025-02-28, which is 38242.7 on the odometer.
    '1.12.0' => [
        '__run_update_function__' => 'assetmanager_update_1_12_0',
    ],
];

/**
 * Add asset_log.date_value and move the existing date_picker answers into it.
 *
 * @param \estuaries_modules\AssetManager $module
 */
/**
 * A Mileage Record reading that is a trip's miles, not the odometer, becomes
 * the odometer it should have been: the last counted reading before it plus
 * the trip. Reports\Mileage::corrections() decides, and only where it is sure
 * (a trip-sized reading that does not fit, whose corrected value does not pass
 * the next reading). Each row is rewritten only while it still holds the value
 * found, so a re-run, or an edit made since, is left alone. The old value is
 * kept in the log line and the backup.
 */
function assetmanager_update_1_12_0($module): string
{
    $config = $module->module_config['reports']['mileage'] ?? null;
    if (!is_array($config)) {
        return "&nbsp;&nbsp;- no reports.mileage in config.php; no mileage to check.<br>";
    }

    $fixes = (new \estuaries_modules\AssetManager\Reports\Mileage($module->core->db, $config))->trip_mile_corrections();
    if ($fixes === []) {
        return "&nbsp;&nbsp;- no mileage readings needed correcting.<br>";
    }

    $log = [];
    if ($bu = $module->core->db->backup_table('asset_log')) {
        $module->core->record_db_table_install($bu, 'backup', 'Backup of asset_log before the 1.12.0 mileage corrections.');
        $log[] = "&nbsp;&nbsp;- Backed asset_log up to {$bu}.<br>";
    } else {
        throw new \RuntimeException('Could not back up asset_log, so no mileage was corrected; the update will run again.');
    }

    foreach ($fixes as $fix) {
        $module->core->db->update(
            'UPDATE asset_log SET text = :to WHERE asset_log_id = :id AND text = :from',
            ['to' => $fix['to'], 'id' => $fix['asset_log_id'], 'from' => $fix['from']]
        );
        $log[] = '&nbsp;&nbsp;- ' . htmlspecialchars($fix['vehicle'], ENT_QUOTES) . ', ' . substr($fix['date'], 0, 10)
            . ": mileage {$fix['from']} was the trip's miles; set to {$fix['to']} (asset_log {$fix['asset_log_id']}).<br>";
    }

    return implode('', $log);
}

function assetmanager_update_1_11_0(\estuaries\Modules $module): string
{
    $db  = $module->core->db;
    $log = [];

    $has = static function (string $table, string $column) use ($db): bool {
        $row = $db->select(
            "SELECT COUNT(*) AS n FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c",
            ['t' => $table, 'c' => $column],
            1
        );
        return (int) ($row['n'] ?? 0) > 0;
    };

    //re-runnable: each column is added only when it is missing
    if (!$has('assets', 'search_text')) {
        $db->install_script("ALTER TABLE assets ADD COLUMN search_text LONGTEXT NULL COMMENT 'plain text of everything known about the asset, for search; rebuilt by AssetManager::reindex_asset() on every save'");
        $log[] = '&nbsp;&nbsp;- Added assets.search_text.<br>';
    }
    if (!$has('asset_field', 'key_detail')) {
        $db->install_script("ALTER TABLE asset_field ADD COLUMN key_detail TINYINT NOT NULL DEFAULT 0 COMMENT '1 = one of the (up to three) details its type shows in the asset list'");
        $log[] = '&nbsp;&nbsp;- Added asset_field.key_detail.<br>';
    }

    //defaults, only for a type that has pinned nothing yet
    $types = $db->select('SELECT asset_types_id FROM asset_types', []) ?: [];
    foreach ($types as $type) {
        $id = (int) $type['asset_types_id'];
        $pinned = $db->select('SELECT COUNT(*) AS n FROM asset_field WHERE asset_types_id = :t AND key_detail = 1', ['t' => $id], 1);
        if ((int) ($pinned['n'] ?? 0) > 0) {
            continue;
        }
        $section = $db->select(
            'SELECT asset_type_field_ids FROM asset_field_groups
              WHERE asset_types_id = :t AND featured = 1 AND deleted = 0
              ORDER BY asset_field_groups_id LIMIT 1',
            ['t' => $id],
            1
        );
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($section['asset_type_field_ids'] ?? '')))));
        $n = 0;
        foreach ($ids as $fid) {
            if ($n >= 3) {
                break;
            }
            $field = $db->select('SELECT asset_field_id FROM asset_field WHERE asset_field_id = :f AND asset_types_id = :t AND deleted = 0', ['f' => $fid, 't' => $id], 1);
            if (!empty($field['asset_field_id'])) {
                $db->update('UPDATE asset_field SET key_detail = 1 WHERE asset_field_id = :f', ['f' => $fid]);
                $n++;
            }
        }
        if ($n > 0) {
            $log[] = "&nbsp;&nbsp;- Type {$id}: pinned {$n} key detail(s).<br>";
        }
    }

    //the index, for every asset
    // Static (AssetManager.php): reindex_all() is an instance method a
    // ModuleInstaller (Modules Admin's Install/Turn on, bin/estuaries
    // migrate) cannot answer.
    $count = \estuaries_modules\AssetManager\AssetManager::reindex_all_for($db);
    $log[] = "&nbsp;&nbsp;- Built the search text for {$count} assets.<br>";

    return implode('', $log);
}

function assetmanager_update_1_9($module): string
{
    $log = [];

    // __run_update_function__ gets no automatic pre-flight backup — that only
    // comes with a keyed statement — and this both alters a table and rewrites
    // rows in it, which is exactly when one is worth having.
    if ($bu = $module->core->db->backup_table('asset_log')) {
        $module->core->record_db_table_install($bu, 'backup', 'Backup of asset_log.');
        $log[] = "&nbsp;&nbsp;- Backed asset_log up to {$bu}.<br>";
    } else {
        $log[] = "<span style='color:red'>&nbsp;&nbsp;- Could not back up asset_log.</span><br>";
    }

    // datetime, not timestamp: this is a calendar date somebody typed, and
    // timestamp converts on the way in and out against the session time zone,
    // which can move a date across midnight. It also stops at 2038, and
    // "Date Purchased" is exactly the sort of field that would want a date
    // outside a timestamp's range.
    $log[] = add_column_if_missing(
        $module,
        'asset_log',
        'date_value',
        "date_value DATETIME NULL DEFAULT NULL COMMENT 'the answer to a date_picker field; NULL means unanswered' AFTER date_logged"
    );

    // Carry the existing answers across. Every date_picker row's answer is
    // currently sitting in date_logged, because save_log() wrote it there.
    //
    // Only rows whose field is still a date_picker, and only where date_value
    // has nothing in it — so a re-run cannot overwrite an answer given after
    // the column was added.
    //
    // What this cannot recover: for these rows date_logged was overwritten by
    // the posted answer, so the true write time is already gone and the copy
    // leaves date_logged holding the same date. That is the best available
    // reading of both fields and it is what was displayed all along.
    try {
        $module->core->db->update(
            "UPDATE asset_log l
                JOIN asset_field f ON f.asset_field_id = l.asset_field_id
                SET l.date_value = l.date_logged
              WHERE f.form_type = 'date_picker'
                AND l.date_value IS NULL
                AND l.date_logged IS NOT NULL",
            []
        );

        $moved = $module->core->db->select(
            "SELECT COUNT(*) AS num
               FROM asset_log l
               JOIN asset_field f ON f.asset_field_id = l.asset_field_id
              WHERE f.form_type = 'date_picker' AND l.date_value IS NOT NULL",
            [],
            1
        );

        $log[] = "&nbsp;&nbsp;- Moved {$moved['num']} date field answers into asset_log.date_value.<br>";
    } catch (\Throwable $e) {
        $log[] = "<span style='color:red'>&nbsp;&nbsp;- Could not move the date answers: "
               . $e->getMessage() . "</span><br>";
    }

    return implode('', $log);
}

/**
 * Finish the deletion of the two fields that belong to no field group.
 *
 * Identified by id AND by label, type and asset type together. An id alone is
 * not safe to delete on: this runs on three environments whose asset_field
 * tables were seeded independently, and deleting "whatever is row 5 here"
 * would be destroying a stranger's field. Anything that does not match all
 * four is left alone and said so out loud.
 *
 * @param \estuaries_modules\AssetManager $module
 */
function assetmanager_update_1_9_1($module): string
{
    // asset_field_id => the row it must be, or this migration is not talking
    // about the same thing and does nothing.
    $retire = [
        5  => ['form_label' => 'Date Purchased',   'form_type' => 'date_picker',       'asset_types_id' => 2],
        39 => ['form_label' => 'Storage Location', 'form_type' => 'type_ahead_select', 'asset_types_id' => 6],
    ];

    $log = [];

    // Both tables, before anything is deleted. These are hard deletes and
    // __run_update_function__ gets no automatic pre-flight backup, so this is
    // the only thing standing between a wrong match and lost rows.
    foreach (['asset_field', 'asset_log'] as $table) {
        if ($bu = $module->core->db->backup_table($table)) {
            $module->core->record_db_table_install($bu, 'backup', "Backup of {$table}.");
            $log[] = "&nbsp;&nbsp;- Backed {$table} up to {$bu}.<br>";
        } else {
            $log[] = "<span style='color:red'>&nbsp;&nbsp;- Could not back up {$table}; stopping.</span><br>";

            return implode('', $log);
        }
    }

    foreach ($retire as $fid => $must_be) {

        $field = $module->core->db->select(
            "SELECT * FROM asset_field WHERE asset_field_id = :id",
            ['id' => $fid],
            1
        );

        if (!$field) {
            $log[] = "&nbsp;&nbsp;- Field {$fid} is not here; nothing to retire.<br>";
            continue;
        }

        foreach ($must_be as $column => $expected) {
            if ((string) ($field[$column] ?? '') !== (string) $expected) {
                $log[] = "&nbsp;&nbsp;- Field {$fid} is '{$field['form_label']}', not '{$must_be['form_label']}'"
                       . " — left alone.<br>";
                // 2, not 1: skip to the next FIELD, not the next column check
                continue 2;
            }
        }

        // Re-checked at migration time rather than trusted from when this was
        // written. If somebody has since put the field back into a group it is
        // in use again, and the reason for retiring it is gone.
        $groups = $module->core->db->select(
            "SELECT asset_field_groups_id FROM asset_field_groups
              WHERE FIND_IN_SET(:id, asset_type_field_ids) > 0",
            ['id' => $fid]
        );

        if ($groups) {
            $log[] = "&nbsp;&nbsp;- Field {$fid} '{$field['form_label']}' belongs to "
                   . count($groups) . " group(s) now — left alone.<br>";
            continue;
        }

        // A row against a real asset is somebody's data, and deleting the
        // field out from under it would not merely lose the label: log_table()
        // reads $log_arr['fields'][asset_field_id]['form_type'] for every row
        // it prints, so an absent field is an undefined index on a page that
        // still has rows to show. If there is any real history here, this
        // migration is not describing the same field any more and stops.
        //
        // assets_id = 0 is what makes these two build-out scratch entries
        // rather than history — the row hangs off no asset at all. Both were
        // written by the module's author in June 2023 while the field editor
        // was being built.
        $kept_rows = $module->core->db->select(
            "SELECT COUNT(*) AS num FROM asset_log
              WHERE asset_field_id = :id AND assets_id > 0",
            ['id' => $fid],
            1
        );

        if ($kept_rows['num'] > 0) {
            $log[] = "&nbsp;&nbsp;- Field {$fid} '{$field['form_label']}' has {$kept_rows['num']}"
                   . " log row(s) against real assets — left alone.<br>";
            continue;
        }

        $orphan_rows = $module->core->db->select(
            "SELECT COUNT(*) AS num FROM asset_log WHERE asset_field_id = :id",
            ['id' => $fid],
            1
        );

        $module->core->db->delete(
            "DELETE FROM asset_log WHERE asset_field_id = :id",
            ['id' => $fid]
        );

        // Hard, matching ajax_field_deep_delete(). A soft delete would be
        // theatre: get_asset_type_fields(), which builds the admin list, does
        // not filter on `deleted` at all, so the field would go on appearing
        // exactly as it does now.
        $module->core->db->delete(
            "DELETE FROM asset_field WHERE asset_field_id = :id",
            ['id' => $fid]
        );

        $log[] = "&nbsp;&nbsp;- Retired field {$fid} '{$field['form_label']}'"
               . " and {$orphan_rows['num']} unreachable log row(s).<br>";
    }

    return implode('', $log);
}

/**
 * Give asset_managers.deleted a default of 0 and take NULL away from it.
 *
 * Re-runnable: both statements describe an end state rather than a step, and
 * the result is read back from information_schema rather than trusted — DB
 * collects errors instead of throwing, so a refused ALTER would otherwise
 * report success.
 *
 * @param \estuaries_modules\AssetManager $module
 */
function assetmanager_update_1_10_2($module): string
{
    $db  = $module->core->db;
    $log = [];

    $column = fn() => $db->select(
        "SELECT IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asset_managers' AND COLUMN_NAME = 'deleted'",
        [],
        1
    ) ?: [];

    $before = $column();

    if (!$before) {
        return "&nbsp;&nbsp;- asset_managers has no deleted column here; nothing to change.<br>";
    }

    if ($before['IS_NULLABLE'] === 'NO' && (string) $before['COLUMN_DEFAULT'] === '0') {
        return "&nbsp;&nbsp;- asset_managers.deleted already defaults to 0.<br>";
    }

    if ($bu = $db->backup_table('asset_managers')) {
        $module->core->record_db_table_install($bu, 'backup', 'Backup of asset_managers.');
        $log[] = "&nbsp;&nbsp;- Backed asset_managers up to {$bu}.<br>";
    }

    // Counted before, because DB::update() returns a bool, not a row count.
    $nulls = (int) ($db->select("SELECT COUNT(*) AS n FROM asset_managers WHERE deleted IS NULL", [], 1)['n'] ?? 0);

    if ($nulls > 0) {
        // A NULL here was never a decision to delete; it is what an insert
        // that did not name the column produced. 0 is what it always meant.
        $db->update("UPDATE asset_managers SET deleted = 0 WHERE deleted IS NULL", []);
    }

    $log[] = "&nbsp;&nbsp;- Set {$nulls} NULL deleted value" . ($nulls === 1 ? '' : 's') . " to 0.<br>";

    $db->install_script("ALTER TABLE asset_managers MODIFY deleted INT NOT NULL DEFAULT 0");

    $after = $column();

    if (($after['IS_NULLABLE'] ?? '') !== 'NO' || (string) ($after['COLUMN_DEFAULT'] ?? '') !== '0') {
        $log[] = "<span style='color:red'>&nbsp;&nbsp;- Tried to make asset_managers.deleted NOT NULL DEFAULT 0 "
               . "and it is still not. Check that the database user can ALTER.</span><br>";
    } else {
        $log[] = "&nbsp;&nbsp;- asset_managers.deleted is now NOT NULL DEFAULT 0.<br>";
    }

    return implode('', $log);
}

/**
 * Correct the comment on assets.user_id.
 *
 * A comment can only be changed by restating the whole column, so the MODIFY
 * repeats exactly what the column already is — int, NOT NULL, no default —
 * and checks that first: on a database where the column is anything else this
 * stops rather than quietly reshaping it to match the statement.
 *
 * @param \estuaries_modules\AssetManager $module
 */
function assetmanager_update_1_10_3($module): string
{
    $db      = $module->core->db;
    $comment = 'owner: the user this asset is permanently assigned to; 0 = nobody. NOT who created it';

    $column = fn() => $db->select(
        "SELECT DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND COLUMN_NAME = 'user_id'",
        [],
        1
    ) ?: [];

    $before = $column();

    if (!$before) {
        return "&nbsp;&nbsp;- assets has no user_id column here; nothing to change.<br>";
    }

    if ($before['COLUMN_COMMENT'] === $comment) {
        return "&nbsp;&nbsp;- assets.user_id already describes the owner.<br>";
    }

    if ($before['DATA_TYPE'] !== 'int' || $before['IS_NULLABLE'] !== 'NO' || $before['COLUMN_DEFAULT'] !== null) {
        return "<span style='color:red'>&nbsp;&nbsp;- assets.user_id is not the int NOT NULL column this expects "
             . "({$before['DATA_TYPE']}, nullable {$before['IS_NULLABLE']}), so its comment was left alone.</span><br>";
    }

    $db->install_script("ALTER TABLE assets MODIFY user_id INT NOT NULL COMMENT 'owner: the user this asset is permanently assigned to; 0 = nobody. NOT who created it'");

    if (($column()['COLUMN_COMMENT'] ?? '') !== $comment) {
        return "<span style='color:red'>&nbsp;&nbsp;- Tried to correct the comment on assets.user_id and it is unchanged. "
             . "Check that the database user can ALTER.</span><br>";
    }

    return "&nbsp;&nbsp;- assets.user_id is now described as the asset's owner.<br>";
}

/**
 * Add every column an install script declares that its live table lacks.
 *
 * The same repair as StaffWorkflow 1.26.3, but it does NOT parse the install
 * SQL itself. These scripts are written in a different dialect from
 * StaffWorkflow's (lowercase, no backticks, `primary key` on a line of its
 * own), and a parser that reads too little is the dangerous failure: it finds
 * nothing missing, adds nothing, and reports a healthy database. So the
 * database does the parsing. Each script is built as a TEMPORARY table, and
 * SHOW CREATE TABLE on that gives every column back in one normalized form,
 * one per line, definition and comment intact.
 *
 * What it does not do, on purpose:
 *  - change a column that exists. Type, NULL and default differences are left
 *    alone; turning one column into another is a decision, not a repair.
 *  - add an AUTO_INCREMENT column. That is a primary key, and a table without
 *    its primary key is not something to patch in passing. Reported instead.
 *  - create tables. install_tables() does that, with the keys.
 *
 * Each column goes AFTER the last column confirmed present, never the previous
 * name in the script, so two missing in a row cannot anchor on each other. And
 * every ALTER is checked with a second SHOW COLUMNS: DB collects errors rather
 * than throwing, so an ALTER that failed would otherwise be reported as done.
 *
 * @param \estuaries_modules\AssetManager $module
 */
function assetmanager_update_1_10_4($module): string
{
    $db  = $module->core->db;
    $dir = $module->module_path . '/assets/install';

    $files = glob($dir . '/*.sql') ?: [];

    if (!$files) {
        return "<span style='color:red'>&nbsp;&nbsp;- No install scripts at {$dir}; nothing could be checked.</span><br>";
    }

    $out     = [];
    $checked = 0;

    foreach ($files as $file) {
        $statement = assetmanager_first_statement((string) file_get_contents($file));
        $table     = assetmanager_install_table_name($statement);

        if ($table === null) {
            continue;
        }

        $exists = $db->select(
            "SELECT TABLE_NAME FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1",
            ['t' => $table],
            1
        );

        //install_tables() builds a missing table whole; only existing ones drift
        if (empty($exists)) {
            continue;
        }

        $probe = 'zz_column_probe_' . $table;

        $db->install_script("DROP TEMPORARY TABLE IF EXISTS `{$probe}`");
        $db->install_script(assetmanager_probe_statement($statement, $probe));
        $create = (string) (($db->select("SHOW CREATE TABLE `{$probe}`", [], 1) ?: [])['Create Table'] ?? '');
        $db->install_script("DROP TEMPORARY TABLE IF EXISTS `{$probe}`");

        $declared = assetmanager_create_table_columns($create);

        //A script the database would not build, or that yielded almost nothing,
        //must say so: silence here would read as "nothing missing".
        if (count($declared) < 2) {
            $out[] = "<span style='color:red'>&nbsp;&nbsp;- Could not read the columns of " . basename($file)
                   . "; {$table} was not checked.</span><br>";
            continue;
        }

        $checked++;
        $have = array_column($db->select("SHOW COLUMNS FROM `{$table}`") ?: [], 'Field');

        $added  = [];
        $failed = [];
        $after  = '';

        foreach ($declared as $name => $definition) {
            if (in_array($name, $have, true)) {
                $after = $name;
                continue;
            }

            if (stripos($definition, 'AUTO_INCREMENT') !== false) {
                $failed[] = "{$name} (a primary key; add it by hand)";
                continue;
            }

            $position = $after !== '' ? " AFTER `{$after}`" : ' FIRST';

            $db->install_script("ALTER TABLE `{$table}` ADD COLUMN {$definition}{$position}");

            $now = $db->select("SHOW COLUMNS FROM `{$table}` LIKE :c", ['c' => $name], 1);

            if (!empty($now)) {
                $added[] = $name;
                $after   = $name;
            } else {
                $failed[] = $name;
            }
        }

        if ($added) {
            $out[] = "&nbsp;&nbsp;- {$table} was missing " . count($added) . ' column(s) its install script declares: <strong>'
                   . implode(', ', $added) . '</strong>. Added.<br>';
        }

        if ($failed) {
            $out[] = "<span style='color:red'>&nbsp;&nbsp;- {$table}: could NOT add " . implode(', ', $failed)
                   . '. Add from ' . basename($file) . ' by hand.</span><br>';
        }
    }

    if (!$out) {
        return "&nbsp;&nbsp;- All {$checked} existing tables already have every column their install scripts declare.<br>";
    }

    return implode('', $out);
}

/**
 * The first statement in an install script, up to its first semicolon that is
 * not inside a quoted string or a comment. A column comment may contain one —
 * assets.user_id's does — so a plain strpos(';') cuts the table in half.
 */
function assetmanager_first_statement(string $sql): string
{
    $len   = strlen($sql);
    $quote = null;

    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];

        if ($quote !== null) {
            if ($c === $quote) {
                $quote = null;   // a doubled '' closes and reopens, which comes out the same
            } elseif ($c === '\\') {
                $i++;
            }
            continue;
        }

        if ($c === "'" || $c === '"' || $c === '`') {
            $quote = $c;
        } elseif ($c === '-' && substr($sql, $i, 3) === '-- ') {
            $end = strpos($sql, "\n", $i);
            $i   = $end === false ? $len : $end;
        } elseif ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $i   = $end === false ? $len : $end + 1;
        } elseif ($c === ';') {
            return trim(substr($sql, 0, $i));
        }
    }

    return trim($sql);
}

/** The table a CREATE TABLE statement makes, in either dialect, or null. */
function assetmanager_install_table_name(string $statement): ?string
{
    return preg_match('/^\s*create\s+table\s+(?:if\s+not\s+exists\s+)?`?(\w+)`?/i', $statement, $m) ? $m[1] : null;
}

/** The same statement, renamed to a temporary table. */
function assetmanager_probe_statement(string $statement, string $probe): string
{
    return (string) preg_replace(
        '/^\s*create\s+table\s+(?:if\s+not\s+exists\s+)?`?\w+`?/i',
        "CREATE TEMPORARY TABLE `{$probe}`",
        $statement,
        1
    );
}

/**
 * Column name => full definition, read from SHOW CREATE TABLE output, in order.
 *
 * That output is the database's own: every column on one line, the name
 * backticked, a comment's quotes and newlines escaped. Lines that do not start
 * with a backtick are keys and table options.
 *
 * @return array<string,string>
 */
function assetmanager_create_table_columns(string $create): array
{
    preg_match_all('/^\s*(`(\w+)`\s+.+?),?$/m', $create, $m, PREG_SET_ORDER);

    $columns = [];
    foreach ($m as $line) {
        $columns[$line[2]] = $line[1];
    }

    return $columns;
}

