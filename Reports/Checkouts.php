<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Reports;

use estuaries\DB;

/**
 * Checkouts: what was booked, how much, by whom, and against which project.
 *
 * A booking is a check-out that was not removed, not an indefinite
 * assignment and not turned down, counted in the fiscal year its from_date
 * falls in. Nothing records when a thing came back, so its length is the
 * time it was booked for.
 */
final class Checkouts
{
    public function __construct(private DB $db)
    {
    }

    /** The earliest booking, for the year picker. */
    public function earliest(): ?string
    {
        $row = $this->db->select("SELECT MIN(from_date) AS d FROM asset_checkout WHERE COALESCE(deleted, 0) = 0 AND from_date > '1971-01-01'", [], true);

        return $row['d'] ?? null;
    }

    /** The bookings of one fiscal year, for these types. */
    public function bookings(int $fy, array $type_ids): array
    {
        [$from, $to] = Period::bounds($fy);
        [$in, $bind] = Fields::in($type_ids, 't');

        return $this->db->select(
            "SELECT c.asset_checkout_id, c.assets_id, c.user_id, c.users_external_id, c.from_date, c.to_date, c.checkout_reason,
                    c.mdsg_accounts_id, a.title, a.asset_types_id, t.title AS type_title,
                    u.user_first, u.user_last, ue.username AS ext_name, acc.account_title
               FROM asset_checkout c
               JOIN assets a ON a.assets_id = c.assets_id AND a.deleted = 0
               JOIN asset_types t ON t.asset_types_id = a.asset_types_id
               LEFT JOIN users u ON u.user_id = c.user_id AND c.user_id > 0
               LEFT JOIN users_external ue ON ue.users_external_id = c.users_external_id AND c.users_external_id > 0
               LEFT JOIN mdsg_accounts acc ON acc.mdsg_accounts_id = c.mdsg_accounts_id AND c.mdsg_accounts_id > 0
              WHERE COALESCE(c.deleted, 0) = 0 AND COALESCE(c.indefinite_lease, 0) = 0
                AND (c.deny_reason IS NULL OR c.deny_reason = '')
                AND c.from_date >= :from AND c.from_date < :to
                AND a.asset_types_id IN ({$in})
              ORDER BY c.from_date, c.asset_checkout_id",
            ['from' => $from, 'to' => $to] + $bind
        ) ?: [];
    }

    /** Hours booked: from to to, never negative, none for a booking with no end. */
    public static function hours(array $b): float
    {
        $from = strtotime((string) ($b['from_date'] ?? ''));
        $to   = strtotime((string) ($b['to_date'] ?? ''));

        return ($from && $to && $to > $from) ? round(($to - $from) / 3600, 2) : 0.0;
    }

    public static function who(array $b): string
    {
        $name = trim(($b['user_first'] ?? '') . ' ' . ($b['user_last'] ?? ''));

        return $name !== '' ? $name : (trim((string) ($b['ext_name'] ?? '')) !== '' ? $b['ext_name'] . ' (guest)' : 'Unknown');
    }

    /** What the Checkouts tab draws. */
    public function report(int $fy, array $type_ids): array
    {
        $this_year  = $this->bookings($fy, $type_ids);
        $prior_year = $this->bookings($fy - 1, $type_ids);

        $months = ['this' => array_fill(0, 12, 0), 'prior' => array_fill(0, 12, 0)];
        foreach ($prior_year as $b) {
            $months['prior'][Period::month_index((string) $b['from_date'])]++;
        }

        $assets = $types = $accounts = $people = [];
        $hours  = 0.0;
        foreach ($this_year as $b) {
            $h = self::hours($b);
            $hours += $h;
            $months['this'][Period::month_index((string) $b['from_date'])]++;

            $aid = (int) $b['assets_id'];
            $assets[$aid] ??= ['label' => (string) $b['title'], 'type' => (string) $b['type_title'], 'value' => 0.0, 'count' => 0];
            $assets[$aid]['value'] += $h;
            $assets[$aid]['count']++;

            $t = (string) $b['type_title'];
            $types[$t] ??= ['label' => $t, 'value' => 0, 'hours' => 0.0];
            $types[$t]['value']++;
            $types[$t]['hours'] += $h;

            $acct = trim((string) ($b['account_title'] ?? '')) ?: 'No account';
            $accounts[$acct] ??= ['label' => $acct, 'value' => 0, 'hours' => 0.0];
            $accounts[$acct]['value']++;
            $accounts[$acct]['hours'] += $h;

            $who = self::who($b);
            $people[$who] ??= ['label' => $who, 'value' => 0, 'hours' => 0.0];
            $people[$who]['value']++;
            $people[$who]['hours'] += $h;
        }

        $by = static function (array $rows): array {
            $rows = array_values($rows);
            usort($rows, static fn($a, $b) => $b['value'] <=> $a['value'] ?: strcasecmp($a['label'], $b['label']));
            return $rows;
        };

        //"No account" is most bookings; it is said beneath the chart, not drawn as its biggest bar
        $no_account = $accounts['No account'] ?? ['value' => 0, 'hours' => 0.0];
        unset($accounts['No account']);
        $accounts_sorted = $by($accounts);

        return [
            'tiles'    => [
                'bookings'       => count($this_year),
                'prior_bookings' => count($prior_year),
                'hours'          => $hours,
                'people'         => count($people),
                'accounts'       => count($accounts),
                'no_account'     => (int) $no_account['value'],
            ],
            'months'   => $months,
            'assets'   => array_slice($by($assets), 0, 10),
            'types'    => $by($types),
            'accounts' => array_slice($accounts_sorted, 0, 8),
            'people'   => array_slice($by($people), 0, 8),
            'rows'     => $this_year,
        ];
    }

    /**
     * Who holds what indefinitely, from the list query's rows: an assignment
     * (indefinite check-out, or an owner on the asset) that is in force now.
     */
    public static function assigned(array $inventory_rows): array
    {
        $out = [];
        foreach ($inventory_rows as $r) {
            if (($r['status'] ?? '') !== 'assigned') {
                continue;
            }
            $out[] = [
                'assets_id' => (int) $r['assets_id'],
                'title'     => (string) $r['title'],
                'type'      => (string) $r['type_title'],
                'holder'    => Inventory::holder($r) ?: 'Unknown',
                'since'     => !empty($r['co_indef']) ? Inventory::date($r['co_from'] ?? null)?->format('Y-m-d') : null,
            ];
        }
        usort($out, static fn($a, $b) => [$a['holder'], $a['title']] <=> [$b['holder'], $b['title']]);

        return $out;
    }

    public const CSV = ['Booking #', 'From', 'To', 'Hours', 'Asset', 'Type', 'Booked by', 'Reason', 'Project account'];

    public static function csv_rows(array $bookings): array
    {
        return array_map(static fn(array $b) => [
            (int) $b['asset_checkout_id'], (string) $b['from_date'], (string) $b['to_date'], self::hours($b),
            (string) $b['title'], (string) $b['type_title'], self::who($b), (string) ($b['checkout_reason'] ?? ''), (string) ($b['account_title'] ?? ''),
        ], $bookings);
    }
}
