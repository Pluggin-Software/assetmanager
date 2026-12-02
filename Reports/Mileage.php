<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Reports;

use estuaries\DB;

/**
 * Vehicles: miles, fuel and destinations from the Mileage Record log.
 *
 * Drivers write the odometer at the end of a trip, and the log is untidy:
 * entries saved twice, logged days late, "15,751", a trip's miles typed where
 * the odometer goes. trips() is the rule that turns readings into miles, and
 * it says why each reading it would not count did not count, so a typo is
 * something to fix rather than a thousand imaginary miles.
 */
final class Mileage
{
    public function __construct(private DB $db, private array $config)
    {
    }

    /**
     * Readings to miles, for one vehicle.
     *
     * An odometer only goes up, so the readings are taken in order of VALUE,
     * not of when they were logged: date_logged is when someone filled in the
     * form, often days after the trip and out of turn, and a single reading
     * typed too high would otherwise hold back every honest one after it. In
     * value order a vehicle's miles are its highest reading less its lowest,
     * whatever order the log was kept in, and each step up is credited to the
     * entry it reaches.
     *
     * Readings fall into runs where each is within $max_trip of the one below.
     * The biggest run is the odometer, and so is any other run of at least
     * three readings (the log resuming after a long gap, whose jump is not
     * counted). A reading in a smaller run does not fit (trip miles typed where
     * the odometer goes, a digit too many) and counts nothing.
     *
     * @param list<array{id:int,date:string,value:string,destination?:string}> $readings
     * @return list<array{id:int,date:string,value:string,destination:string,reading:?float,miles:float,problem:?string}> in date order
     */
    public static function trips(array $readings, float $max_trip): array
    {
        $rows = [];
        foreach ($readings as $r) {
            $v = self::reading((string) $r['value']);
            $rows[] = [
                'id'          => (int) $r['id'],
                'date'        => (string) $r['date'],
                'value'       => (string) $r['value'],
                'destination' => (string) ($r['destination'] ?? ''),
                'reading'     => $v,
                'miles'       => 0.0,
                'problem'     => $v !== null ? null : (trim((string) $r['value']) === '' ? 'no reading' : 'not a number'),
            ];
        }

        //the readings in value order, split into runs at every step over $max_trip
        $order = array_keys(array_filter($rows, static fn(array $r) => $r['reading'] !== null));
        usort($order, static fn(int $a, int $b) => [$rows[$a]['reading'], $rows[$a]['date'], $rows[$a]['id']]
                                                 <=> [$rows[$b]['reading'], $rows[$b]['date'], $rows[$b]['id']]);
        $runs = [];
        foreach ($order as $k) {
            $run = count($runs) - 1;
            if ($run < 0 || $rows[$k]['reading'] - $rows[end($runs[$run])]['reading'] > $max_trip) {
                $runs[] = [$k];
            } else {
                $runs[$run][] = $k;
            }
        }

        $biggest = 0;
        foreach ($runs as $i => $run) {
            if (count($run) > count($runs[$biggest])) {
                $biggest = $i;
            }
        }

        $below = null;
        foreach ($runs as $i => $run) {
            if ($i !== $biggest && count($run) < 3) {
                foreach ($run as $k) {
                    $rows[$k]['problem'] = "does not fit this vehicle's other readings";
                }
                continue;
            }
            foreach ($run as $n => $k) {
                if ($n === 0) {
                    if ($below !== null) {
                        $rows[$k]['problem'] = 'a jump of ' . number_format($rows[$k]['reading'] - $below) . ' miles from the reading below it, not counted';
                    }
                } else {
                    $rows[$k]['miles'] = $rows[$k]['reading'] - $rows[$run[$n - 1]]['reading'];
                }
            }
            $below = $rows[end($run)]['reading'];
        }

        usort($rows, static fn(array $a, array $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return $rows;
    }

    /**
     * Readings that are a trip's miles typed where the odometer goes, and the
     * odometer they should have been: the last counted reading before them
     * plus the trip. Only a reading trips() set aside as not fitting, smaller
     * than one trip can be, whose corrected value does not pass the next
     * counted reading. Anything less certain is left for a person.
     *
     * @return list<array{id:int,date:string,from:string,to:string}>
     */
    public static function corrections(array $readings, float $max_trip): array
    {
        $trips   = self::trips($readings, $max_trip);
        $counted = array_values(array_filter($trips, static fn($t) => $t['reading'] !== null
            && ($t['problem'] === null || str_starts_with($t['problem'], 'a jump'))));
        $out = [];

        foreach ($trips as $t) {
            if ($t['problem'] !== "does not fit this vehicle's other readings" || $t['reading'] === null || $t['reading'] <= 0 || $t['reading'] > $max_trip) {
                continue;
            }
            $before = null;
            $after  = null;
            foreach ($counted as $c) {
                if ([$c['date'], $c['id']] < [$t['date'], $t['id']]) {
                    $before = $c;
                } elseif ($after === null) {
                    $after = $c;
                }
            }
            if ($before === null) {
                continue;
            }
            $fixed = $before['reading'] + $t['reading'];
            if ($after !== null && $fixed > $after['reading']) {
                continue;
            }
            $out[] = ['id' => $t['id'], 'date' => $t['date'], 'from' => $t['value'], 'to' => self::format_reading($fixed)];
        }

        return $out;
    }

    /** 38242.7 stays 38242.7; 38243.0 is written 38243. */
    public static function format_reading(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }

    /** An odometer reading: digits with commas, or null. */
    public static function reading(string $value): ?float
    {
        $value = str_replace([',', ' '], '', trim($value));

        return preg_match('/^\d+(\.\d+)?$/', $value) ? (float) $value : null;
    }

    /** A positive amount of gallons or dollars ("$30", "1,234.5"), else null. */
    public static function number(string $value): ?float
    {
        $value = str_replace([',', '$', ' '], '', trim($value));
        if (!preg_match('/^\d+(\.\d+)?$/', $value) || (float) $value <= 0) {
            return null;
        }

        return (float) $value;
    }

    public static function is_motor_pool(string $value): bool
    {
        return (bool) preg_match('/motor\s*pool/i', $value);
    }

    /**
     * Everything the Vehicles tab shows for one fiscal year, against the year
     * before. With a month ('2026-10'), the tiles, the vehicles, the
     * destinations and the entries are that month's, against the same month a
     * year before (a month-end report); the month-by-month charts stay the
     * whole year, which is where a month is seen in context.
     */
    public function report(int $fy, ?string $month = null): array
    {
        $month = self::is_month($month) ? $month : null;
        $prior_month = $month !== null ? self::year_before($month) : null;

        $empty  = ['ready' => false, 'missing' => [], 'vehicles' => [], 'months' => ['this' => array_fill(0, 12, 0), 'prior' => array_fill(0, 12, 0)],
                   'gallons' => array_fill(0, 12, 0), 'totals' => ['miles' => 0, 'prior_miles' => 0, 'gallons' => 0, 'cost' => 0, 'motor_pool' => 0, 'entries' => 0],
                   'destinations' => [], 'to_check' => [], 'entries' => []];

        $loaded = $this->load();
        if ($loaded['vehicles'] === null) {
            return ['missing' => $loaded['missing']] + $empty;
        }
        $vehicles = $loaded['vehicles'];
        $entries  = $loaded['entries'];

        $by_vehicle = [];
        foreach ($entries as $entry) {
            if (isset($vehicles[$entry['assets_id']])) {
                $by_vehicle[$entry['assets_id']][] = $entry;
            }
        }

        $out   = $empty;
        $out['ready'] = true;
        $out['missing'] = $loaded['missing'];
        $places = [];
        $max    = (float) ($this->config['max_trip'] ?? 1500);

        foreach ($by_vehicle as $assets_id => $list) {
            $extra = [];
            foreach ($list as $e) {
                $extra[$e['id']] = $e;
            }
            foreach (self::trips($list, $max) as $trip) {
                $e        = $extra[$trip['id']];
                $this_fy  = Period::in_year($trip['date'], $fy);
                $prior_fy = Period::in_year($trip['date'], $fy - 1);
                $ym       = substr($trip['date'], 0, 7);
                $in_view  = $month === null ? $this_fy : $ym === $month;
                $in_prior = $month === null ? $prior_fy : $ym === $prior_month;
                $m        = Period::month_index($trip['date']);
                $gallons  = self::number($e['gallons']);
                $cost     = self::number($e['cost']);

                if ($prior_fy) {
                    $out['months']['prior'][$m] += $trip['miles'];
                }
                if ($in_prior) {
                    $vehicles[$assets_id]['prior_miles'] += $trip['miles'];
                    $out['totals']['prior_miles'] += $trip['miles'];
                }
                if ($this_fy) {
                    $out['months']['this'][$m] += $trip['miles'];
                    $out['gallons'][$m]        += $gallons ?? 0;
                }
                if (!$in_view) {
                    continue;
                }

                $v = &$vehicles[$assets_id];
                $v['miles']   += $trip['miles'];
                $v['entries']++;
                $v['gallons'] += $gallons ?? 0;
                if ($cost !== null) {
                    $v['cost']         += $cost;
                    $v['costed_miles'] += $trip['miles'];
                }
                unset($v);

                $out['totals']['miles']    += $trip['miles'];
                $out['totals']['gallons']  += $gallons ?? 0;
                $out['totals']['cost']     += $cost ?? 0;
                $out['totals']['entries']++;
                if (self::is_motor_pool($e['cost'])) {
                    $out['totals']['motor_pool']++;
                }

                $place = trim(preg_replace('/\s+/', ' ', $trip['destination']) ?? '');
                if ($place !== '' && !self::is_motor_pool($place) && strcasecmp($place, 'gas') !== 0) {
                    $places[mb_strtolower($place)] ??= ['label' => $place, 'value' => 0];
                    $places[mb_strtolower($place)]['value']++;
                }

                $row = ['vehicle' => $vehicles[$assets_id]['title'], 'assets_id' => $assets_id, 'gallons' => $gallons, 'cost' => $cost,
                        'submission' => $e['submission'],
                        'cost_text' => $e['cost'], 'gallons_text' => $e['gallons']] + $trip;
                $out['entries'][] = $row;
                if ($trip['problem'] !== null) {
                    $out['to_check'][] = $row;
                }
            }
        }

        usort($places, static fn($a, $b) => $b['value'] <=> $a['value'] ?: strcasecmp($a['label'], $b['label']));
        $out['destinations'] = array_slice(array_values($places), 0, 10);
        $out['vehicles'] = array_values(array_map(static function (array $v): array {
            $v['cost_per_mile'] = $v['costed_miles'] > 0 ? $v['cost'] / $v['costed_miles'] : null;
            return $v;
        }, $vehicles));
        usort($out['entries'], static fn($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        usort($out['to_check'], static fn($a, $b) => [$b['date'], $b['id']] <=> [$a['date'], $a['id']]);

        $out['month'] = $month;
        $out['form']  = $loaded['form'];

        return $out;
    }

    public static function is_month(?string $month): bool
    {
        return $month !== null && preg_match('/^(19|20)\d\d-(0[1-9]|1[0-2])$/', $month) === 1;
    }

    /** '2026-10' → '2025-10'. */
    public static function year_before(string $month): string
    {
        return ((int) substr($month, 0, 4) - 1) . substr($month, 4);
    }

    /**
     * Each Mileage Record entry of one vehicle, keyed by its submission, with
     * the miles trips() counts for it and why not, when it counts none: what a
     * single vehicle's CSV adds to its log. Empty for any other form.
     *
     * @return array<string,array{miles:float,problem:?string}>
     */
    public function miles_by_submission(int $assets_id, int $form_id): array
    {
        $loaded = $this->load();
        if ($loaded['vehicles'] === null || $loaded['form'] !== $form_id || !isset($loaded['vehicles'][$assets_id])) {
            return [];
        }

        $list = array_values(array_filter($loaded['entries'], static fn(array $e) => $e['assets_id'] === $assets_id));
        $subs = [];
        foreach ($list as $e) {
            $subs[$e['id']] = $e['submission'];
        }

        $out = [];
        foreach (self::trips($list, (float) ($this->config['max_trip'] ?? 1500)) as $trip) {
            $out[$subs[$trip['id']]] = ['miles' => $trip['miles'], 'problem' => $trip['problem']];
        }

        return $out;
    }

    /**
     * The vehicles and their mileage entries, one per submission with its
     * readings side by side. 'vehicles' is null when config.php names a type,
     * form or odometer field this database does not have.
     *
     * @return array{vehicles:?array,entries:array,missing:list<string>,form:?int,odometer:?int}
     */
    private function load(): array
    {
        $fields = new Fields($this->db);
        $type   = $fields->type((string) ($this->config['type'] ?? ''));
        $form   = $type ? $fields->form($type, (string) ($this->config['form'] ?? '')) : null;
        $ids    = $type ? $fields->fields($type, [
            'odometer'    => (string) ($this->config['odometer'] ?? ''),
            'gallons'     => (string) ($this->config['gallons'] ?? ''),
            'cost'        => (string) ($this->config['cost'] ?? ''),
            'destination' => (string) ($this->config['destination'] ?? ''),
        ]) : [];

        if (!$type || !$form || empty($ids['odometer'])) {
            return ['vehicles' => null, 'entries' => [], 'missing' => $fields->missing, 'form' => null, 'odometer' => null];
        }

        $vehicles = [];
        foreach ($this->db->select(
            'SELECT assets_id, title, is_active FROM assets WHERE asset_types_id = :type AND deleted = 0 ORDER BY title',
            ['type' => $type]
        ) ?: [] as $row) {
            $vehicles[(int) $row['assets_id']] = ['id' => (int) $row['assets_id'], 'title' => (string) $row['title'], 'active' => (int) $row['is_active'] === 1,
                                                  'miles' => 0.0, 'prior_miles' => 0.0, 'gallons' => 0.0, 'cost' => 0.0, 'costed_miles' => 0.0, 'entries' => 0];
        }

        $field_ids = array_filter($ids);
        [$in, $bind] = Fields::in(array_values($field_ids), 'f');
        $entries = [];
        foreach ($this->db->select(
            "SELECT l.asset_log_id, l.assets_id, l.submission_instance, l.asset_field_id, l.text, l.date_logged
               FROM asset_log l
              WHERE l.asset_field_groups_id = :form AND COALESCE(l.deleted, 0) = 0 AND l.asset_field_id IN ({$in})
              ORDER BY l.asset_log_id",
            ['form' => $form] + $bind
        ) ?: [] as $row) {
            $key = (int) $row['assets_id'] . '|' . ($row['submission_instance'] ?: 'row' . $row['asset_log_id']);
            $entries[$key] ??= ['id' => (int) $row['asset_log_id'], 'assets_id' => (int) $row['assets_id'], 'date' => (string) $row['date_logged'],
                                'submission' => (string) ($row['submission_instance'] ?: 'row' . $row['asset_log_id']),
                                'value' => '', 'gallons' => '', 'cost' => '', 'destination' => '', 'odometer_log_id' => null];
            $name = array_search((int) $row['asset_field_id'], $field_ids, true);
            if ($name === 'odometer') {
                $entries[$key]['value'] = (string) $row['text'];
                $entries[$key]['odometer_log_id'] = (int) $row['asset_log_id'];
            } elseif ($name !== false) {
                $entries[$key][$name] = (string) $row['text'];
            }
        }

        return ['vehicles' => $vehicles, 'entries' => $entries, 'missing' => $fields->missing, 'form' => $form, 'odometer' => (int) $ids['odometer']];
    }

    /**
     * Every reading in the log that is a trip's miles rather than the odometer
     * (corrections()), with the asset_log row that holds it. For the 1.12.0
     * migration.
     *
     * @return list<array{asset_log_id:int,vehicle:string,date:string,from:string,to:string}>
     */
    public function trip_mile_corrections(): array
    {
        $loaded = $this->load();
        if ($loaded['vehicles'] === null) {
            return [];
        }

        $by_vehicle = [];
        foreach ($loaded['entries'] as $e) {
            if (isset($loaded['vehicles'][$e['assets_id']]) && $e['odometer_log_id']) {
                $by_vehicle[$e['assets_id']][] = $e;
            }
        }

        $out = [];
        foreach ($by_vehicle as $assets_id => $list) {
            $rows = [];
            foreach ($list as $e) {
                $rows[$e['id']] = $e;
            }
            foreach (self::corrections($list, (float) ($this->config['max_trip'] ?? 1500)) as $fix) {
                $out[] = ['asset_log_id' => (int) $rows[$fix['id']]['odometer_log_id'], 'vehicle' => $loaded['vehicles'][$assets_id]['title']] + $fix;
            }
        }

        return $out;
    }

    /** The earliest entry, for the year picker. */
    public function earliest(): ?string
    {
        $row = $this->db->select('SELECT MIN(date_logged) AS d FROM asset_log WHERE COALESCE(deleted, 0) = 0', [], true);

        return $row['d'] ?? null;
    }

    public const CSV = ['Date', 'Vehicle', 'Odometer', 'Miles counted', 'Why it did not count', 'Destination', 'Gallons', 'Gas cost'];

    /** The report's entries as CSV rows; one vehicle's only when $vehicle is an asset id. */
    public static function csv_rows(array $report, int $vehicle = 0): array
    {
        $entries = $vehicle > 0 ? array_filter($report['entries'], static fn(array $e) => $e['assets_id'] === $vehicle) : $report['entries'];

        return array_map(static fn(array $e) => [
            substr($e['date'], 0, 10), $e['vehicle'], $e['value'], $e['problem'] === null ? $e['miles'] : 0, (string) $e['problem'],
            $e['destination'], $e['gallons_text'], $e['cost_text'],
        ], array_values($entries));
    }
}
