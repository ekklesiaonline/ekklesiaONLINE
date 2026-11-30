<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Shared aggregation logic for diocesan Sunday attendance weekly and monthly
 * period buckets derived from diocesan_sunday_service_metrics.
 */
final class DiocesanSundayMetricsAggregator
{
    /**
     * Align a Y-m-d date to the Monday (Y-m-d) starting its ISO week.
     */
    public static function alignToWeekStart(string $ymd): string
    {
        $date = DateTimeImmutable::createFromFormat('Y-m-d', $ymd);
        if (! $date) {
            return $ymd;
        }

        $offset = (int) $date->format('N') - 1;

        return $date->modify('-' . $offset . ' days')->format('Y-m-d');
    }

    /**
     * Align a Y-m-d date to the first day of its month (Y-m-01).
     */
    public static function alignToMonthStart(string $ymd): string
    {
        $date = DateTimeImmutable::createFromFormat('Y-m-d', $ymd);
        if (! $date) {
            return substr($ymd, 0, 7) . '-01';
        }

        return $date->format('Y-m-01');
    }

    /**
     * Aggregate weekly Sunday attendance buckets directly from diocesan_sunday_service_metrics.
     *
     * @return list<array{
     *     diocese_id: int,
     *     period_start: string,
     *     sunday_services_count: int,
     *     sunday_attended_total: int,
     *     sunday_communion_total: int
     * }>
     */
    public static function aggregateWeeklyBuckets(
        BaseConnection $db,
        int $dioceseId = 0,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array {
        if ($db->DBDriver === 'MySQLi') {
            return self::aggregateMySqlBuckets($db, 'weekly', $dioceseId, $fromDate, $toDate);
        }

        return self::aggregatePhpBuckets($db, 'weekly', $dioceseId, $fromDate, $toDate);
    }

    /**
     * Aggregate monthly Sunday attendance buckets directly from diocesan_sunday_service_metrics.
     *
     * @return list<array{
     *     diocese_id: int,
     *     period_month: string,
     *     sunday_services_count: int,
     *     sunday_attended_total: int,
     *     sunday_communion_total: int
     * }>
     */
    public static function aggregateMonthlyBuckets(
        BaseConnection $db,
        int $dioceseId = 0,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array {
        if ($db->DBDriver === 'MySQLi') {
            return self::aggregateMySqlBuckets($db, 'monthly', $dioceseId, $fromDate, $toDate);
        }

        return self::aggregatePhpBuckets($db, 'monthly', $dioceseId, $fromDate, $toDate);
    }

    /**
     * Compare persisted weekly and monthly diocesan Sunday rollup rows directly
     * against aggregates recomputed from diocesan_sunday_service_metrics.
     *
     * @return array{
     *     ok: bool,
     *     weekly: array{
     *         expected_count: int,
     *         actual_count: int,
     *         missing: list<array{diocese_id: int, period: string, expected: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}}>,
     *         mismatched: list<array{diocese_id: int, period: string, expected: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}, actual: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}}>,
     *         unbacked: list<array{diocese_id: int, period: string, actual: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}}>
     *     },
     *     monthly: array{
     *         expected_count: int,
     *         actual_count: int,
     *         missing: list<array{diocese_id: int, period: string, expected: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}}>,
     *         mismatched: list<array{diocese_id: int, period: string, expected: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}, actual: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}}>,
     *         unbacked: list<array{diocese_id: int, period: string, actual: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}}>
     *     }
     * }
     */
    public static function verifyRollupParity(
        BaseConnection $db,
        int $dioceseId = 0,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array {
        $expectedWeekly  = self::aggregateWeeklyBuckets($db, $dioceseId, $fromDate, $toDate);
        $expectedMonthly = self::aggregateMonthlyBuckets($db, $dioceseId, $fromDate, $toDate);

        $weeklyFrom = ($fromDate !== null && $fromDate !== '') ? self::alignToWeekStart($fromDate) : null;
        $weeklyTo   = ($toDate !== null && $toDate !== '') ? self::alignToWeekStart($toDate) : null;
        $monthlyFrom = ($fromDate !== null && $fromDate !== '') ? self::alignToMonthStart($fromDate) : null;
        $monthlyTo   = ($toDate !== null && $toDate !== '') ? self::alignToMonthStart($toDate) : null;

        $weekly = self::compareRollupTable(
            $db,
            'diocesan_sunday_weekly_metrics',
            'period_start',
            $expectedWeekly,
            $dioceseId,
            $weeklyFrom,
            $weeklyTo,
        );
        $monthly = self::compareRollupTable(
            $db,
            'diocesan_sunday_monthly_metrics',
            'period_month',
            $expectedMonthly,
            $dioceseId,
            $monthlyFrom,
            $monthlyTo,
        );

        return [
            'ok'      => $weekly['missing'] === [] && $weekly['mismatched'] === []
                && $monthly['missing'] === [] && $monthly['mismatched'] === [],
            'weekly'  => $weekly,
            'monthly' => $monthly,
        ];
    }

    /**
     * @param list<array<string, int|string>> $expectedRows
     * @return array{
     *     expected_count: int,
     *     actual_count: int,
     *     missing: list<array{diocese_id: int, period: string, expected: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}}>,
     *     mismatched: list<array{diocese_id: int, period: string, expected: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}, actual: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}}>,
     *     unbacked: list<array{diocese_id: int, period: string, actual: array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}}>
     * }
     */
    private static function compareRollupTable(
        BaseConnection $db,
        string $table,
        string $periodCol,
        array $expectedRows,
        int $dioceseId,
        ?string $alignedFrom,
        ?string $alignedTo,
    ): array {
        $expectedMap = [];
        foreach ($expectedRows as $row) {
            $rowDioceseId = (int) $row['diocese_id'];
            $period       = (string) ($row[$periodCol] ?? '');
            $expectedMap[$rowDioceseId . '|' . $period] = [
                'diocese_id' => $rowDioceseId,
                'period'     => $period,
                'totals'     => [
                    'sunday_services_count'  => (int) $row['sunday_services_count'],
                    'sunday_attended_total'  => (int) $row['sunday_attended_total'],
                    'sunday_communion_total' => (int) $row['sunday_communion_total'],
                ],
            ];
        }

        $builder = $db->table($table)
            ->select("diocese_id, {$periodCol}, sunday_services_count, sunday_attended_total, sunday_communion_total")
            ->orderBy($periodCol, 'ASC')
            ->orderBy('diocese_id', 'ASC');

        if ($dioceseId > 0) {
            $builder->where('diocese_id', $dioceseId);
        }
        if ($alignedFrom !== null) {
            $builder->where($periodCol . ' >=', $alignedFrom);
        }
        if ($alignedTo !== null) {
            $builder->where($periodCol . ' <=', $alignedTo);
        }

        $actualRows = $builder->get()->getResultArray();
        $actualMap  = [];
        foreach ($actualRows as $row) {
            $rowDioceseId = (int) ($row['diocese_id'] ?? 0);
            $period       = (string) ($row[$periodCol] ?? '');
            $actualMap[$rowDioceseId . '|' . $period] = [
                'diocese_id' => $rowDioceseId,
                'period'     => $period,
                'totals'     => [
                    'sunday_services_count'  => (int) ($row['sunday_services_count'] ?? 0),
                    'sunday_attended_total'  => (int) ($row['sunday_attended_total'] ?? 0),
                    'sunday_communion_total' => (int) ($row['sunday_communion_total'] ?? 0),
                ],
            ];
        }

        $missing    = [];
        $mismatched = [];
        foreach ($expectedMap as $key => $expected) {
            if (! isset($actualMap[$key])) {
                $missing[] = [
                    'diocese_id' => $expected['diocese_id'],
                    'period'     => $expected['period'],
                    'expected'   => $expected['totals'],
                ];
                continue;
            }

            $actualTotals = $actualMap[$key]['totals'];
            if ($actualTotals !== $expected['totals']) {
                $mismatched[] = [
                    'diocese_id' => $expected['diocese_id'],
                    'period'     => $expected['period'],
                    'expected'   => $expected['totals'],
                    'actual'     => $actualTotals,
                ];
            }
        }

        $unbacked = [];
        foreach ($actualMap as $key => $actual) {
            if (! isset($expectedMap[$key])) {
                $unbacked[] = [
                    'diocese_id' => $actual['diocese_id'],
                    'period'     => $actual['period'],
                    'actual'     => $actual['totals'],
                ];
            }
        }

        return [
            'expected_count' => count($expectedMap),
            'actual_count'   => count($actualMap),
            'missing'        => $missing,
            'mismatched'     => $mismatched,
            'unbacked'       => $unbacked,
        ];
    }

    /**
     * @return ($granularity is 'weekly'
     *   ? list<array{diocese_id: int, period_start: string, sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}>
     *   : list<array{diocese_id: int, period_month: string, sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}>)
     */
    private static function aggregateMySqlBuckets(
        BaseConnection $db,
        string $granularity,
        int $dioceseId,
        ?string $fromDate,
        ?string $toDate,
    ): array {
        $periodExpr = $granularity === 'weekly'
            ? 'DATE_SUB(service_date, INTERVAL WEEKDAY(service_date) DAY)'
            : "DATE_FORMAT(service_date, '%Y-%m-01')";
        $periodCol = $granularity === 'weekly' ? 'period_start' : 'period_month';

        $conditions = [];
        $params     = [];
        if ($fromDate !== null && $fromDate !== '') {
            $conditions[] = 'service_date >= ?';
            $params[]     = $fromDate;
        }
        if ($toDate !== null && $toDate !== '') {
            $conditions[] = 'service_date <= ?';
            $params[]     = $toDate;
        }
        if ($dioceseId > 0) {
            $conditions[] = 'diocese_id = ?';
            $params[]     = $dioceseId;
        }

        $whereSql = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) . ' ' : '';

        $sql = "
            SELECT diocese_id,
                   {$periodExpr} AS {$periodCol},
                   COUNT(*) AS sunday_services_count,
                   COALESCE(SUM(present_count), 0) AS sunday_attended_total,
                   COALESCE(SUM(communion_count), 0) AS sunday_communion_total
            FROM diocesan_sunday_service_metrics
            {$whereSql}
            GROUP BY diocese_id, {$periodExpr}
            ORDER BY {$periodCol} ASC, diocese_id ASC
        ";

        $rows = $db->query($sql, $params)->getResultArray();
        $out  = [];

        foreach ($rows as $row) {
            if ($granularity === 'weekly') {
                $out[] = [
                    'diocese_id'             => (int) ($row['diocese_id'] ?? 0),
                    'period_start'           => (string) ($row['period_start'] ?? ''),
                    'sunday_services_count'  => (int) ($row['sunday_services_count'] ?? 0),
                    'sunday_attended_total'  => (int) ($row['sunday_attended_total'] ?? 0),
                    'sunday_communion_total' => (int) ($row['sunday_communion_total'] ?? 0),
                ];
            } else {
                $out[] = [
                    'diocese_id'             => (int) ($row['diocese_id'] ?? 0),
                    'period_month'           => (string) ($row['period_month'] ?? ''),
                    'sunday_services_count'  => (int) ($row['sunday_services_count'] ?? 0),
                    'sunday_attended_total'  => (int) ($row['sunday_attended_total'] ?? 0),
                    'sunday_communion_total' => (int) ($row['sunday_communion_total'] ?? 0),
                ];
            }
        }

        return $out;
    }

    /**
     * @return ($granularity is 'weekly'
     *   ? list<array{diocese_id: int, period_start: string, sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}>
     *   : list<array{diocese_id: int, period_month: string, sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}>)
     */
    private static function aggregatePhpBuckets(
        BaseConnection $db,
        string $granularity,
        int $dioceseId,
        ?string $fromDate,
        ?string $toDate,
    ): array {
        $builder = $db->table('diocesan_sunday_service_metrics')
            ->select('diocese_id, service_date, present_count, communion_count');

        if ($fromDate !== null && $fromDate !== '') {
            $builder->where('service_date >=', $fromDate);
        }
        if ($toDate !== null && $toDate !== '') {
            $builder->where('service_date <=', $toDate);
        }
        if ($dioceseId > 0) {
            $builder->where('diocese_id', $dioceseId);
        }

        $rows = $builder->get()->getResultArray();
        $buckets = [];

        foreach ($rows as $row) {
            $rowDioceseId = (int) ($row['diocese_id'] ?? 0);
            $serviceDate  = (string) ($row['service_date'] ?? '');
            $period       = $granularity === 'weekly'
                ? self::alignToWeekStart($serviceDate)
                : self::alignToMonthStart($serviceDate);
            $key = $period . '|' . $rowDioceseId;

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'diocese_id'             => $rowDioceseId,
                    'period'                 => $period,
                    'sunday_services_count'  => 0,
                    'sunday_attended_total'  => 0,
                    'sunday_communion_total' => 0,
                ];
            }

            $buckets[$key]['sunday_services_count']++;
            $buckets[$key]['sunday_attended_total']  += (int) ($row['present_count'] ?? 0);
            $buckets[$key]['sunday_communion_total'] += (int) ($row['communion_count'] ?? 0);
        }

        ksort($buckets, SORT_STRING);
        $out = [];

        foreach ($buckets as $bucket) {
            if ($granularity === 'weekly') {
                $out[] = [
                    'diocese_id'             => $bucket['diocese_id'],
                    'period_start'           => $bucket['period'],
                    'sunday_services_count'  => $bucket['sunday_services_count'],
                    'sunday_attended_total'  => $bucket['sunday_attended_total'],
                    'sunday_communion_total' => $bucket['sunday_communion_total'],
                ];
            } else {
                $out[] = [
                    'diocese_id'             => $bucket['diocese_id'],
                    'period_month'           => $bucket['period'],
                    'sunday_services_count'  => $bucket['sunday_services_count'],
                    'sunday_attended_total'  => $bucket['sunday_attended_total'],
                    'sunday_communion_total' => $bucket['sunday_communion_total'],
                ];
            }
        }

        return $out;
    }
}
