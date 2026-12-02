<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Reports;

/**
 * The reports' fiscal year (July to June, named for the June it ends in, as
 * BlueSheets and UMD count it) and their CSV.
 */
final class Period
{
    public const MONTHS = ['Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun'];

    public static function fiscal_year_of(\DateTimeInterface $date): int
    {
        $year = (int) $date->format('Y');

        return (int) $date->format('n') >= 7 ? $year + 1 : $year;
    }

    /** @return array{0:string,1:string} [first day, first day after], as Y-m-d H:i:s */
    public static function bounds(int $fy): array
    {
        return [sprintf('%04d-07-01 00:00:00', $fy - 1), sprintf('%04d-07-01 00:00:00', $fy)];
    }

    /** 0 for July … 11 for June. */
    public static function month_index(string $date): int
    {
        return ((int) substr($date, 5, 2) + 5) % 12;
    }

    /** Is this Y-m-d… inside the fiscal year? */
    public static function in_year(string $date, int $fy): bool
    {
        [$from, $to] = self::bounds($fy);

        return $date >= $from && $date < $to;
    }

    /**
     * The years a report may show: this one, and back to the first year with
     * data, newest first.
     *
     * @return list<int>
     */
    public static function years(?string $earliest, \DateTimeInterface $today): array
    {
        $now   = self::fiscal_year_of($today);
        $first = $earliest ? self::fiscal_year_of(new \DateTimeImmutable($earliest)) : $now;

        return range($now, min($first, $now));
    }

    /** A requested year when it is one of $years, else the newest. */
    public static function pick(mixed $requested, array $years): int
    {
        $fy = (int) $requested;

        return in_array($fy, $years, true) ? $fy : $years[0];
    }

    /**
     * The months of a fiscal year that have begun, newest first:
     * '2026-10' => 'October 2026'.
     *
     * @return array<string,string>
     */
    public static function months(int $fy, \DateTimeInterface $today): array
    {
        $out  = [];
        $now  = $today->format('Y-m');
        $date = new \DateTimeImmutable(sprintf('%04d-07-01', $fy - 1));
        for ($i = 0; $i < 12; $i++, $date = $date->modify('+1 month')) {
            if ($date->format('Y-m') > $now) {
                break;
            }
            $out[$date->format('Y-m')] = $date->format('F Y');
        }

        return array_reverse($out, true);
    }

    /**
     * How many of a fiscal year's months have begun: 12 for a year that is
     * over, 4 in October of the current one, 0 for one not yet started. A
     * month chart leaves this year's later months empty, rather than drawing
     * them as nothing having happened.
     */
    public static function elapsed(int $fy, \DateTimeInterface $today): int
    {
        $now = self::fiscal_year_of($today);
        if ($fy < $now) {
            return 12;
        }
        if ($fy > $now) {
            return 0;
        }

        return self::month_index($today->format('Y-m-d')) + 1;
    }

    public static function label(int $fy): string
    {
        return 'FY' . $fy . ' (Jul ' . ($fy - 1) . ' – Jun ' . $fy . ')';
    }

    public static function csv(array $header, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header, escape: '');
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'csv_cell'], array_values($row)), escape: '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** A cell a spreadsheet will not run as a formula. */
    public static function csv_cell(mixed $value): string
    {
        $value = (string) $value;

        return (!is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value) === 1) ? "'" . $value : $value;
    }

    /**
     * The first $keep rows, and the rest as one "Other" row, so a chart of
     * many small slices still adds up to the whole.
     *
     * @param list<array{label:string,value:float|int}> $rows sorted largest first
     */
    public static function top(array $rows, int $keep, string $other = 'Everything else'): array
    {
        if (count($rows) <= $keep + 1) {
            return $rows;
        }

        $rest = array_slice($rows, $keep);

        return array_merge(array_slice($rows, 0, $keep), [['label' => $other, 'value' => array_sum(array_column($rest, 'value'))]]);
    }
}
