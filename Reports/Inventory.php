<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Reports;

use estuaries\DB;

/**
 * Inventory: what there is, where, how old, and what is due for replacement.
 *
 * The rows come from the module's own list query (AssetManager::list_base()),
 * so an asset's status and holder here are exactly what the asset list shows;
 * this class only adds the purchase account and the BlueSheet, and counts.
 */
final class Inventory
{
    public const STATUS_LABELS = [
        'available' => 'Available',
        'out'       => 'Checked out',
        'assigned'  => 'Assigned',
        'inplace'   => 'In place',
        'off'       => 'Inactive',
    ];

    public function __construct(private DB $db, private array $config)
    {
    }

    /**
     * Every asset the list query yields, with its account and BlueSheet.
     *
     * @param array{0:string,1:array} $base AssetManager::list_base()
     */
    public function rows(array $base): array
    {
        [$sql, $bind] = $base;

        return $this->db->select(
            "SELECT x.*, a2.mdsg_accounts_id, a2.Bluesheets_id, acc.account_title
               FROM ({$sql}) x
               JOIN assets a2 ON a2.assets_id = x.assets_id
               LEFT JOIN mdsg_accounts acc ON acc.mdsg_accounts_id = a2.mdsg_accounts_id AND a2.mdsg_accounts_id > 0
              ORDER BY x.type_title, x.title, x.assets_id",
            $bind
        ) ?: [];
    }

    /** The filters, checked against what the rows hold. */
    public static function filters(array $src, array $rows): array
    {
        $types     = array_unique(array_map(static fn($r) => (int) $r['asset_types_id'], $rows));
        $locations = self::locations($rows);
        $type      = (int) ($src['type'] ?? 0);
        $location  = trim((string) ($src['location'] ?? ''));

        return [
            'type'     => in_array($type, $types, true) ? $type : 0,
            'location' => in_array($location, $locations, true) ? $location : '',
        ];
    }

    public static function locations(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $loc = trim((string) ($r['asset_location'] ?? ''));
            if ($loc !== '') {
                $out[$loc] = true;
            }
        }
        $out = array_keys($out);
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    public static function apply(array $rows, array $f): array
    {
        return array_values(array_filter($rows, static fn(array $r) =>
            ($f['type'] === 0 || (int) $r['asset_types_id'] === $f['type'])
            && ($f['location'] === '' || trim((string) ($r['asset_location'] ?? '')) === $f['location'])));
    }

    /**
     * When it is due: date_ordered plus the configured years, for an asset of
     * a configured type. 'due' once passed, 'soon' within the next year.
     *
     * @return array{state:?string,due:?string,age:?float}
     */
    public function replacement(array $row, \DateTimeImmutable $today): array
    {
        $ordered = self::date($row['date_ordered'] ?? null);
        $age     = $ordered ? round(($today->getTimestamp() - $ordered->getTimestamp()) / (365.25 * 86400), 1) : null;
        $types   = array_map('mb_strtolower', (array) ($this->config['types'] ?? []));
        $years   = (int) ($this->config['years'] ?? 0);

        if (!$ordered || $years < 1 || !in_array(mb_strtolower((string) $row['type_title']), $types, true) || ($row['status'] ?? '') === 'off') {
            return ['state' => null, 'due' => null, 'age' => $age];
        }

        $due = $ordered->modify("+{$years} years");

        return [
            'state' => $due <= $today ? 'due' : ($due <= $today->modify('+1 year') ? 'soon' : null),
            'due'   => $due->format('Y-m-d'),
            'age'   => $age,
        ];
    }

    /** A real date, or null for empty and MySQL's zero dates. */
    public static function date(mixed $value): ?\DateTimeImmutable
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000')) {
            return null;
        }
        try {
            return new \DateTimeImmutable(substr($value, 0, 10));
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function holder(array $r): string
    {
        $name = trim(($r['co_first'] ?? '') . ' ' . ($r['co_last'] ?? ''));
        if ($name === '' && !empty($r['co_ext_name'])) {
            $name = (string) $r['co_ext_name'];
        }
        if ($name === '') {
            $name = trim(($r['owner_first'] ?? '') . ' ' . ($r['owner_last'] ?? ''));
        }

        return $name;
    }

    /** What the Inventory tab draws, for the filtered rows. */
    public function report(array $rows, \DateTimeImmutable $today): array
    {
        $by_type = [];
        $by_location = [];
        $by_year = [];
        $replace = [];
        $tiles = ['active' => 0, 'inactive' => 0, 'bluesheet' => 0, 'due' => 0, 'soon' => 0, 'total' => count($rows)];
        $types = array_map('mb_strtolower', (array) ($this->config['types'] ?? []));

        foreach ($rows as $r) {
            $off = ($r['status'] ?? '') === 'off';
            $off ? $tiles['inactive']++ : $tiles['active']++;
            if ((int) ($r['Bluesheets_id'] ?? 0) > 0) {
                $tiles['bluesheet']++;
            }

            $type = (string) $r['type_title'];
            $by_type[$type] ??= ['label' => $type, 'active' => 0, 'inactive' => 0];
            $by_type[$type][$off ? 'inactive' : 'active']++;

            if (!$off) {
                $loc = trim((string) ($r['asset_location'] ?? '')) ?: 'No location';
                $by_location[$loc] ??= ['label' => $loc, 'value' => 0];
                $by_location[$loc]['value']++;
            }

            $ordered = self::date($r['date_ordered'] ?? null);
            if ($ordered && !$off && in_array(mb_strtolower($type), $types, true)) {
                $y = (int) $ordered->format('Y');
                $by_year[$y] = ($by_year[$y] ?? 0) + 1;
            }

            $rep = $this->replacement($r, $today);
            if ($rep['state'] !== null) {
                $tiles[$rep['state']]++;
                $replace[] = [
                    'assets_id' => (int) $r['assets_id'], 'title' => (string) $r['title'], 'type' => $type,
                    'ordered' => $ordered?->format('Y-m-d'), 'age' => $rep['age'], 'due' => $rep['due'], 'state' => $rep['state'],
                    'holder' => self::holder($r), 'location' => (string) ($r['asset_location'] ?? ''), 'account' => (string) ($r['account_title'] ?? ''),
                ];
            }
        }

        usort($replace, static fn($a, $b) => [$a['due'], $a['title']] <=> [$b['due'], $b['title']]);
        ksort($by_type, SORT_NATURAL | SORT_FLAG_CASE);
        $locations = array_values($by_location);
        usort($locations, static fn($a, $b) => $b['value'] <=> $a['value'] ?: strcasecmp($a['label'], $b['label']));
        ksort($by_year);

        return [
            'tiles'       => $tiles,
            'by_type'     => array_values($by_type),
            'by_location' => Period::top($locations, 8),
            'by_year'     => ['labels' => array_map('strval', array_keys($by_year)), 'values' => array_values($by_year)],
            'replace'     => $replace,
            'types_named' => (array) ($this->config['types'] ?? []),
            'years'       => (int) ($this->config['years'] ?? 0),
        ];
    }

    public const CSV = ['Asset ID', 'Asset', 'Type', 'Status', 'Location', 'Ordered', 'Age (years)', 'Replacement due',
                        'Purchase account', 'BlueSheet #', 'Held by', 'Details'];

    /** @param array<int,array<int,array{label:string,value:string}>> $details key details by asset */
    public function csv_rows(array $rows, array $details, \DateTimeImmutable $today): array
    {
        $out = [];
        foreach ($rows as $r) {
            $rep  = $this->replacement($r, $today);
            $bits = array_map(static fn($d) => $d['label'] . ': ' . $d['value'], $details[(int) $r['assets_id']] ?? []);
            $out[] = [
                (int) $r['assets_id'], $r['title'], $r['type_title'], self::STATUS_LABELS[$r['status']] ?? $r['status'],
                (string) ($r['asset_location'] ?? ''), self::date($r['date_ordered'] ?? null)?->format('Y-m-d') ?? '',
                $rep['age'] ?? '', $rep['due'] ?? '', (string) ($r['account_title'] ?? ''),
                (int) ($r['Bluesheets_id'] ?? 0) ?: '', self::holder($r), implode('; ', $bits),
            ];
        }

        return $out;
    }
}
