<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Reports;

use estuaries\DB;

/**
 * Finds the types, forms and fields a report names in config.php, by title
 * and label. Their ids are a database's own and admins made them, so a name
 * that matches nothing is reported back rather than guessed at.
 */
final class Fields
{
    /** @var list<string> what could not be found, in words */
    public array $missing = [];

    public function __construct(private DB $db)
    {
    }

    public function type(string $title): ?int
    {
        $row = $this->db->select(
            'SELECT asset_types_id FROM asset_types WHERE title = :title AND COALESCE(deleted, 0) = 0 ORDER BY asset_types_id LIMIT 1',
            ['title' => $title],
            true
        );
        if (empty($row['asset_types_id'])) {
            $this->missing[] = "an asset type called \"{$title}\"";
            return null;
        }

        return (int) $row['asset_types_id'];
    }

    public function form(int $type_id, string $title): ?int
    {
        $row = $this->db->select(
            'SELECT asset_field_groups_id FROM asset_field_groups WHERE asset_types_id = :type AND title = :title AND COALESCE(deleted, 0) = 0
              ORDER BY asset_field_groups_id LIMIT 1',
            ['type' => $type_id, 'title' => $title],
            true
        );
        if (empty($row['asset_field_groups_id'])) {
            $this->missing[] = "a form called \"{$title}\"";
            return null;
        }

        return (int) $row['asset_field_groups_id'];
    }

    /**
     * Field ids by label within a type, keyed as asked.
     *
     * @param array<string,string> $labels key => form label
     * @return array<string,?int>
     */
    public function fields(int $type_id, array $labels): array
    {
        $by_label = [];
        foreach ($this->db->select(
            'SELECT asset_field_id, form_label FROM asset_field WHERE asset_types_id = :type AND COALESCE(deleted, 0) = 0 ORDER BY asset_field_id',
            ['type' => $type_id]
        ) ?: [] as $row) {
            $by_label[mb_strtolower(trim((string) $row['form_label']))] ??= (int) $row['asset_field_id'];
        }

        $out = [];
        foreach ($labels as $key => $label) {
            $out[$key] = $by_label[mb_strtolower(trim($label))] ?? null;
            if ($out[$key] === null) {
                $this->missing[] = "a field labelled \"{$label}\"";
            }
        }

        return $out;
    }

    /**
     * A form's fields of the given types, in the form's own order: the checks
     * a checkup records.
     *
     * @param list<string> $types form_type values
     * @return list<array{id:int,label:string,type:string}>
     */
    public function form_fields(int $form_id, array $types): array
    {
        $group = $this->db->select('SELECT asset_type_field_ids FROM asset_field_groups WHERE asset_field_groups_id = :id', ['id' => $form_id], true);
        $order = array_values(array_filter(array_map('intval', explode(',', (string) ($group['asset_type_field_ids'] ?? '')))));
        if ($order === [] || $types === []) {
            return [];
        }

        [$in, $bind] = self::in($order, 'f');
        $rows = [];
        foreach ($this->db->select(
            "SELECT asset_field_id, form_label, form_type FROM asset_field WHERE COALESCE(deleted, 0) = 0 AND asset_field_id IN ({$in})",
            $bind
        ) ?: [] as $row) {
            if (in_array((string) $row['form_type'], $types, true)) {
                $rows[(int) $row['asset_field_id']] = ['label' => (string) $row['form_label'], 'type' => (string) $row['form_type']];
            }
        }

        $out = [];
        foreach ($order as $id) {
            if (isset($rows[$id])) {
                $out[] = ['id' => $id] + $rows[$id];
            }
        }

        return $out;
    }

    /** The holders of an IN list: [':p0, :p1', ['p0' => 1, 'p1' => 2]]. */
    public static function in(array $ids, string $prefix): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return ['0', []];
        }
        $holders = [];
        $bind    = [];
        foreach ($ids as $i => $id) {
            $holders[]           = ':' . $prefix . $i;
            $bind[$prefix . $i]  = $id;
        }

        return [implode(', ', $holders), $bind];
    }
}
