<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Reports;

use estuaries\DB;

/**
 * Computers: is each one's checkup up to date?
 *
 * The checkup is a log form (Computer Checkup) whose date fields are the
 * checks: last software update, virus scan, password change, access verified.
 * A computer is overdue when its latest checkup is older than the allowed
 * months, or never happened, or any of the checkup's dates is blank or older.
 * The form and its fields are found by name (config.php → reports), so a
 * check an admin adds to the form is counted without a code change.
 */
final class Compliance
{
    public function __construct(private DB $db, private array $config)
    {
    }

    /**
     * @param array<int,string> $holders assets_id => who holds it
     */
    public function report(\DateTimeImmutable $today, array $holders = []): array
    {
        $fields = new Fields($this->db);
        $months = max(1, (int) ($this->config['months'] ?? 12));
        $cutoff = $today->modify("-{$months} months")->format('Y-m-d');
        $empty  = ['ready' => false, 'missing' => [], 'months' => $months, 'cutoff' => $cutoff, 'checks' => [], 'computers' => [],
                   'tiles' => ['current' => 0, 'overdue' => 0, 'never' => 0, 'total' => 0], 'breakdowns' => [], 'flags' => []];

        $type = $fields->type((string) ($this->config['type'] ?? ''));
        $form = $type ? $fields->form($type, (string) ($this->config['form'] ?? '')) : null;
        if (!$type || !$form) {
            return ['missing' => $fields->missing] + $empty;
        }

        $checks  = $fields->form_fields($form, ['date_picker']);
        $boxes   = $fields->form_fields($form, ['checkbox_single']);
        $details = trim((string) ($this->config['details'] ?? '')) !== '' ? $fields->form($type, (string) $this->config['details']) : null;
        $break   = $details ? $fields->fields($type, array_combine((array) ($this->config['breakdowns'] ?? []), (array) ($this->config['breakdowns'] ?? [])) ?: []) : [];

        $computers = [];
        foreach ($this->db->select(
            'SELECT assets_id, title, asset_location FROM assets WHERE asset_types_id = :type AND deleted = 0 AND is_active = 1 ORDER BY title, assets_id',
            ['type' => $type]
        ) ?: [] as $row) {
            $computers[(int) $row['assets_id']] = [
                'assets_id' => (int) $row['assets_id'], 'title' => (string) $row['title'], 'location' => (string) ($row['asset_location'] ?? ''),
                'holder' => $holders[(int) $row['assets_id']] ?? '', 'checked' => null, 'values' => [], 'boxes' => [], 'stale' => [], 'state' => 'never',
            ];
        }

        //each computer's latest checkup: the submission with the newest date_logged
        $latest = [];
        foreach ($this->db->select(
            'SELECT l.assets_id, l.submission_instance, l.asset_field_id, l.date_value, l.boolean, l.date_logged, l.asset_log_id
               FROM asset_log l
              WHERE l.asset_field_groups_id = :form AND COALESCE(l.deleted, 0) = 0
              ORDER BY l.date_logged, l.asset_log_id',
            ['form' => $form]
        ) ?: [] as $row) {
            $aid = (int) $row['assets_id'];
            if (!isset($computers[$aid])) {
                continue;
            }
            $sub = (string) ($row['submission_instance'] ?: 'row' . $row['asset_log_id']);
            if (($latest[$aid]['sub'] ?? null) !== $sub && (string) $row['date_logged'] >= (string) ($latest[$aid]['date'] ?? '')) {
                $latest[$aid] = ['sub' => $sub, 'date' => (string) $row['date_logged'], 'values' => [], 'boxes' => []];
            }
            if (($latest[$aid]['sub'] ?? null) === $sub) {
                $latest[$aid]['values'][(int) $row['asset_field_id']] = $row['date_value'] ? substr((string) $row['date_value'], 0, 10) : null;
                $latest[$aid]['boxes'][(int) $row['asset_field_id']]  = (int) $row['boolean'] === 1;
            }
        }

        $tiles = ['current' => 0, 'overdue' => 0, 'never' => 0, 'total' => count($computers)];
        $flags = [];
        foreach ($boxes as $box) {
            $flags[$box['id']] = ['label' => $box['label'], 'yes' => 0, 'no' => 0];
        }

        foreach ($computers as $aid => &$c) {
            if (!isset($latest[$aid])) {
                $tiles['never']++;
                continue;
            }
            $c['checked'] = substr($latest[$aid]['date'], 0, 10);
            foreach ($checks as $check) {
                $value = $latest[$aid]['values'][$check['id']] ?? null;
                $c['values'][$check['id']] = $value;
                if ($value === null || $value < $cutoff) {
                    $c['stale'][] = $check['label'];
                }
            }
            foreach ($boxes as $box) {
                $on = $latest[$aid]['boxes'][$box['id']] ?? false;
                $c['boxes'][$box['id']] = $on;
                $flags[$box['id']][$on ? 'yes' : 'no']++;
            }
            $c['state'] = ($c['checked'] < $cutoff || $c['stale']) ? 'overdue' : 'current';
            $tiles[$c['state']]++;
        }
        unset($c);

        $list = array_values($computers);
        $rank = ['never' => 0, 'overdue' => 1, 'current' => 2];
        usort($list, static fn($a, $b) => [$rank[$a['state']], $a['checked'] ?? '', $a['title']] <=> [$rank[$b['state']], $b['checked'] ?? '', $b['title']]);

        return [
            'ready'      => true,
            'missing'    => $fields->missing,
            'months'     => $months,
            'cutoff'     => $cutoff,
            'checks'     => $checks,
            'boxes'      => $boxes,
            'computers'  => $list,
            'tiles'      => $tiles,
            'flags'      => array_values($flags),
            'breakdowns' => $details ? $this->breakdowns($details, array_filter($break), array_keys($computers)) : [],
        ];
    }

    /**
     * The latest answer each active computer has for these details, counted.
     *
     * @param array<string,int> $field_ids label => field id
     */
    private function breakdowns(int $form, array $field_ids, array $assets): array
    {
        if ($field_ids === [] || $assets === []) {
            return [];
        }

        [$fin, $fbind] = Fields::in(array_values($field_ids), 'f');
        [$ain, $abind] = Fields::in($assets, 'a');
        $answer = [];
        foreach ($this->db->select(
            "SELECT assets_id, asset_field_id, text FROM asset_log
              WHERE asset_field_groups_id = :form AND COALESCE(deleted, 0) = 0
                AND asset_field_id IN ({$fin}) AND assets_id IN ({$ain})
              ORDER BY asset_log_id",
            ['form' => $form] + $fbind + $abind
        ) ?: [] as $row) {
            //the newest row wins
            $answer[(int) $row['asset_field_id']][(int) $row['assets_id']] = trim((string) $row['text']);
        }

        $out = [];
        foreach ($field_ids as $label => $id) {
            $counts = [];
            foreach ($assets as $aid) {
                $value = ($answer[$id][$aid] ?? '') !== '' ? $answer[$id][$aid] : 'Not recorded';
                $counts[$value] = ($counts[$value] ?? 0) + 1;
            }
            arsort($counts);
            $out[] = ['label' => $label, 'rows' => array_map(static fn($k, $v) => ['label' => (string) $k, 'value' => $v], array_keys($counts), $counts)];
        }

        return $out;
    }

    public static function csv_header(array $report): array
    {
        return array_merge(['Asset ID', 'Computer', 'Held by', 'Location', 'Status', 'Last checkup'],
            array_column($report['checks'], 'label'), array_column($report['boxes'] ?? [], 'label'), ['Overdue because']);
    }

    public static function csv_rows(array $report): array
    {
        $state = ['current' => 'Up to date', 'overdue' => 'Overdue', 'never' => 'Never checked'];
        $out   = [];
        foreach ($report['computers'] as $c) {
            $row = [$c['assets_id'], $c['title'], $c['holder'], $c['location'], $state[$c['state']], $c['checked'] ?? ''];
            foreach ($report['checks'] as $check) {
                $row[] = $c['values'][$check['id']] ?? '';
            }
            foreach ($report['boxes'] ?? [] as $box) {
                $row[] = isset($c['boxes'][$box['id']]) ? ($c['boxes'][$box['id']] ? 'Yes' : 'No') : '';
            }
            $why = $c['state'] === 'never' ? 'no checkup on record'
                 : implode('; ', array_merge(($c['checked'] ?? '') < $report['cutoff'] ? ['checkup older than ' . $report['months'] . ' months'] : [],
                       array_map(static fn($l) => $l . ' blank or older', $c['stale'])));
            $row[] = $why;
            $out[] = $row;
        }

        return $out;
    }
}
