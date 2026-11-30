<?php

namespace App\Commands;

use App\Libraries\DiocesanSundayMetricsAggregator;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\BaseConnection;

class SyncDiocesanSundayServiceMetrics extends BaseCommand
{
    protected $group = 'Maintenance';
    protected $name = 'attendance:sync-sunday-service-metrics';
    protected $description = 'Builds Sunday service-level attendance metrics (present/communion) from service_metric for dASA calculations.';
    protected $usage = 'attendance:sync-sunday-service-metrics [--from 2026-01-01] [--to 2026-12-31] [--rolling-days 35] [--diocese 2] [--parish 9] [--rebuild-period-buckets] [--verify-rollups]';

    protected function getConnection(): BaseConnection
    {
        return db_connect();
    }

    public function run(array $params)
    {
        $db = $this->getConnection();

        if (!$db->tableExists('diocesan_sunday_service_metrics')) {
            CLI::error('Table diocesan_sunday_service_metrics does not exist. Run migrations first.');
            return EXIT_ERROR;
        }

        $fromOpt = trim((string) ($this->optionValue('from', $params) ?? ''));
        $toOpt = trim((string) ($this->optionValue('to', $params) ?? ''));
        $rollingDays = (int) ($this->optionValue('rolling-days', $params) ?? 0);
        $dioceseId = (int) ($this->optionValue('diocese', $params) ?? 0);
        $parishId = (int) ($this->optionValue('parish', $params) ?? 0);
        $rebuildPeriodBuckets = filter_var($this->optionValue('rebuild-period-buckets', $params) ?? false, FILTER_VALIDATE_BOOLEAN);
        $verifyRollups = filter_var($this->optionValue('verify-rollups', $params) ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($verifyRollups) {
            return $this->runRollupVerification($db, $fromOpt, $toOpt, $rollingDays, $dioceseId, $parishId, $rebuildPeriodBuckets);
        }

        // Only snap --rolling-days to a month start when diocesan buckets will be
        // rebuilt; parish-only syncs skip buckets, so they keep the exact window.
        $snapToMonth = \App\Libraries\MonthRangeGuard::rebuildsMonthlyBuckets($rebuildPeriodBuckets, $parishId);
        [$fromDate, $toDate] = $this->resolveDateRange($fromOpt, $toOpt, $rollingDays, $snapToMonth);
        if ($fromDate === null || $toDate === null) {
            CLI::error('Invalid date range. Use --from YYYY-MM-DD and --to YYYY-MM-DD.');
            return EXIT_ERROR;
        }

        if ($fromDate > $toDate) {
            CLI::error('--from cannot be later than --to.');
            return EXIT_ERROR;
        }

        // Diocesan monthly buckets are replaced whole whenever they are rebuilt
        // (explicit --rebuild-period-buckets, or any non-parish-scoped sync).
        // A mid-month start or end would rebuild a month from partial data,
        // so reject it before any write. Parish-only syncs skip bucket rebuilds.
        $willRebuildBuckets = $snapToMonth;
        $rangeError = $willRebuildBuckets ? \App\Libraries\MonthRangeGuard::check($fromDate, $toDate) : null;
        if ($rangeError !== null) {
            CLI::error($rangeError . ' Use --parish for per-service-only updates.');
            return EXIT_ERROR;
        }

        if ($rebuildPeriodBuckets) {
            if ($parishId > 0) {
                CLI::error('--rebuild-period-buckets cannot be combined with --parish because period buckets are diocesan totals.');
                return EXIT_ERROR;
            }

            if (!$db->tableExists('diocesan_sunday_weekly_metrics') || !$db->tableExists('diocesan_sunday_monthly_metrics')) {
                CLI::error('Period bucket tables do not exist. Run migrations first.');
                return EXIT_ERROR;
            }

            CLI::write('Rebuild diocesan weekly/monthly period buckets', 'cyan');
            CLI::write('Range: ' . $fromDate . ' -> ' . $toDate);
            if ($dioceseId > 0) {
                CLI::write('Scope diocese: ' . $dioceseId);
            }

            $result = $this->rebuildPeriodBucketsFromServiceAggregate($db, $fromDate, $toDate, $dioceseId, date('Y-m-d H:i:s'));
            if (!$result['ok']) {
                CLI::error('Period bucket rebuild failed.');
                return EXIT_ERROR;
            }

            CLI::write('Upserted weekly buckets: ' . $result['weekly_count'], 'green');
            CLI::write('Upserted monthly buckets: ' . $result['monthly_count'], 'green');
            CLI::write('Done. Rebuilt period buckets only.', 'green');
            return;
        }

        $scope = $this->resolveScopeParishIds($db, $parishId, $dioceseId);
        $scopeParishIds = $scope['parish_ids'];

        if ($scopeParishIds === []) {
            CLI::write('No parishes found for requested scope. Nothing to sync.', 'yellow');
            return;
        }

        CLI::write('Sync diocesan Sunday service metrics', 'cyan');
        CLI::write('Range: ' . $fromDate . ' -> ' . $toDate);
        CLI::write('Scope parishes: ' . count($scopeParishIds));

        $builder = $db->table('service s')
            ->select('c.diocese_id, s.parish_id, s.id AS service_id, s.service_date AS service_date, COALESCE(sm.reported_present_count, 0) AS present_count, COALESCE(sm.reported_communion_count, 0) AS communion_count', false)
            ->join('parish c', 'c.id = s.parish_id', 'inner')
            ->join('service_metric sm', 'sm.service_id = s.id', 'left')
            ->where('c.diocese_id IS NOT NULL', null, false)
            ->where('s.service_date >=', $fromDate)
            ->where('s.service_date <=', $toDate)
            ->where('DAYOFWEEK(s.service_date)', 1)
            ->whereIn('s.parish_id', $scopeParishIds)
            ->orderBy('s.service_date', 'ASC')
            ->orderBy('s.id', 'ASC');

        $rows = $builder->get()->getResultArray();
        if ($rows === []) {
            CLI::write('No Sunday services found for requested scope/range.', 'yellow');
            return;
        }

        $syncStartedAt = date('Y-m-d H:i:s');
        $upsertSql = 'INSERT INTO diocesan_sunday_service_metrics '
            . '(diocese_id, parish_id, service_id, service_date, present_count, communion_count, generated_at, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'diocese_id = VALUES(diocese_id), '
            . 'parish_id = VALUES(parish_id), '
            . 'service_date = VALUES(service_date), '
            . 'present_count = VALUES(present_count), '
            . 'communion_count = VALUES(communion_count), '
            . 'generated_at = VALUES(generated_at), '
            . 'updated_at = VALUES(updated_at)';

        $db->transStart();

        foreach ($rows as $row) {
            $db->query($upsertSql, [
                (int) ($row['diocese_id'] ?? 0),
                (int) ($row['parish_id'] ?? 0),
                (int) ($row['service_id'] ?? 0),
                (string) ($row['service_date'] ?? ''),
                (int) ($row['present_count'] ?? 0),
                (int) ($row['communion_count'] ?? 0),
                $syncStartedAt,
                $syncStartedAt,
                $syncStartedAt,
            ]);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            CLI::error('Sync failed. Transaction rolled back.');
            return EXIT_ERROR;
        }

        // Build and persist diocesan weekly/monthly buckets for fast chart reads.
        // Skip when syncing a single parish to avoid partial overwrite of diocesan totals.
        if ($parishId > 0) {
            CLI::write('Skipped weekly/monthly diocesan aggregate refresh due to --parish scope.', 'yellow');
        } elseif ($db->tableExists('diocesan_sunday_weekly_metrics') && $db->tableExists('diocesan_sunday_monthly_metrics')) {
            $result = $this->rebuildPeriodBucketsFromServiceAggregate($db, $fromDate, $toDate, $dioceseId, $syncStartedAt);
            if (!$result['ok']) {
                CLI::error('Weekly/monthly diocesan aggregate upsert failed.');
                return EXIT_ERROR;
            }

            CLI::write('Upserted weekly buckets: ' . $result['weekly_count'], 'green');
            CLI::write('Upserted monthly buckets: ' . $result['monthly_count'], 'green');
        }

        CLI::write('Done. Upserted rows: ' . count($rows), 'green');
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveDateRange(string $fromOpt, string $toOpt, int $rollingDays, bool $snapToMonth = true): array
    {
        if ($fromOpt !== '' || $toOpt !== '') {
            if (!$this->isValidDate($fromOpt) || !$this->isValidDate($toOpt)) {
                return [null, null];
            }

            // Explicit ranges are used as given (the caller owns month
            // alignment); only --rolling-days is snapped to a month start.
            return [$fromOpt, $toOpt];
        }

        if ($rollingDays > 0) {
            $toDate = date('Y-m-d');
            $fromDate = \App\Libraries\MonthRangeGuard::rollingStart($rollingDays, $snapToMonth, $toDate);

            return [$fromDate, $toDate];
        }

        // Default cron window requested by product: Jan 1 -> today. Anchor the
        // year on a week ago so the first run(s) of January still cover the
        // previous year's final Sunday (e.g. a Dec 31 service whose cron fires
        // on Jan 1 in the app timezone). Still starts on a month boundary.
        $anchorYear = date('Y', strtotime('-7 days'));

        return [$anchorYear . '-01-01', date('Y-m-d')];
    }

    private function isValidDate(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        return $dt !== false && $dt->format('Y-m-d') === $value;
    }

    /**
     * Resolve an option from command params first, then fallback to CLI options.
     *
     * @param array<int|string, mixed> $params
     * @return mixed
     */
    private function optionValue(string $name, array $params)
    {
        $needle = '--' . $name;

        foreach ($params as $index => $param) {
            if (!is_string($param)) {
                continue;
            }

            if (str_starts_with($param, $needle . '=')) {
                return substr($param, strlen($needle . '='));
            }

            if ($param === $needle) {
                $next = $params[$index + 1] ?? true;
                if (is_string($next) && !str_starts_with($next, '--')) {
                    return $next;
                }

                return true;
            }
        }

        return CLI::getOption($name);
    }

    /**
     * @return array{parish_ids: int[]}
     */
    private function resolveScopeParishIds($db, int $parishId, int $dioceseId): array
    {
        if ($parishId > 0) {
            $row = $db->table('parish')
                ->select('id')
                ->where('id', $parishId)
                ->get()
                ->getRowArray();

            return empty($row) ? ['parish_ids' => []] : ['parish_ids' => [(int) $row['id']]];
        }

        $builder = $db->table('parish')->select('id');
        if ($dioceseId > 0) {
            $builder->where('diocese_id', $dioceseId);
        }

        $rows = $builder->get()->getResultArray();
        $parishIds = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $parishIds[] = $id;
            }
        }

        return ['parish_ids' => array_values(array_unique($parishIds))];
    }

    /**
     * Rebuild weekly/monthly diocesan period buckets directly from diocesan_sunday_service_metrics.
     *
     * @return array{ok: bool, weekly_count: int, monthly_count: int}
     */
    private function rebuildPeriodBucketsFromServiceAggregate($db, string $fromDate, string $toDate, int $dioceseId, string $generatedAt): array
    {
        $weeklyFrom = DiocesanSundayMetricsAggregator::alignToWeekStart($fromDate);
        $weeklyTo = DiocesanSundayMetricsAggregator::alignToWeekStart($toDate);
        $monthlyFrom = DiocesanSundayMetricsAggregator::alignToMonthStart($fromDate);
        $monthlyTo = DiocesanSundayMetricsAggregator::alignToMonthStart($toDate);

        $weeklyDelete = $db->table('diocesan_sunday_weekly_metrics')
            ->where('period_start >=', $weeklyFrom)
            ->where('period_start <=', $weeklyTo);
        $monthlyDelete = $db->table('diocesan_sunday_monthly_metrics')
            ->where('period_month >=', $monthlyFrom)
            ->where('period_month <=', $monthlyTo);

        if ($dioceseId > 0) {
            $weeklyDelete->where('diocese_id', $dioceseId);
            $monthlyDelete->where('diocese_id', $dioceseId);
        }

        $weeklyDelete->delete();
        $monthlyDelete->delete();

        $weeklyRows = DiocesanSundayMetricsAggregator::aggregateWeeklyBuckets($db, $dioceseId, $fromDate, $toDate);
        $monthlyRows = DiocesanSundayMetricsAggregator::aggregateMonthlyBuckets($db, $dioceseId, $fromDate, $toDate);

        $weeklyUpsertSql = 'INSERT INTO diocesan_sunday_weekly_metrics '
            . '(diocese_id, period_start, sunday_services_count, sunday_attended_total, sunday_communion_total, generated_at, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'sunday_services_count = VALUES(sunday_services_count), '
            . 'sunday_attended_total = VALUES(sunday_attended_total), '
            . 'sunday_communion_total = VALUES(sunday_communion_total), '
            . 'generated_at = VALUES(generated_at), '
            . 'updated_at = VALUES(updated_at)';

        $monthlyUpsertSql = 'INSERT INTO diocesan_sunday_monthly_metrics '
            . '(diocese_id, period_month, sunday_services_count, sunday_attended_total, sunday_communion_total, generated_at, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'sunday_services_count = VALUES(sunday_services_count), '
            . 'sunday_attended_total = VALUES(sunday_attended_total), '
            . 'sunday_communion_total = VALUES(sunday_communion_total), '
            . 'generated_at = VALUES(generated_at), '
            . 'updated_at = VALUES(updated_at)';

        $db->transStart();

        foreach ($weeklyRows as $row) {
            $db->query($weeklyUpsertSql, [
                (int) ($row['diocese_id'] ?? 0),
                (string) ($row['period_start'] ?? ''),
                (int) ($row['sunday_services_count'] ?? 0),
                (int) ($row['sunday_attended_total'] ?? 0),
                (int) ($row['sunday_communion_total'] ?? 0),
                $generatedAt,
                $generatedAt,
                $generatedAt,
            ]);
        }

        foreach ($monthlyRows as $row) {
            $db->query($monthlyUpsertSql, [
                (int) ($row['diocese_id'] ?? 0),
                (string) ($row['period_month'] ?? ''),
                (int) ($row['sunday_services_count'] ?? 0),
                (int) ($row['sunday_attended_total'] ?? 0),
                (int) ($row['sunday_communion_total'] ?? 0),
                $generatedAt,
                $generatedAt,
                $generatedAt,
            ]);
        }

        $db->transComplete();

        return [
            'ok' => $db->transStatus() !== false,
            'weekly_count' => count($weeklyRows),
            'monthly_count' => count($monthlyRows),
        ];
    }

    private function runRollupVerification(
        BaseConnection $db,
        string $fromOpt,
        string $toOpt,
        int $rollingDays,
        int $dioceseId,
        int $parishId,
        bool $rebuildPeriodBuckets,
    ): int {
        if ($parishId > 0) {
            CLI::error('--verify-rollups cannot be combined with --parish because period buckets are diocesan totals.');
            return EXIT_ERROR;
        }

        if ($rebuildPeriodBuckets) {
            CLI::error('--verify-rollups cannot be combined with --rebuild-period-buckets.');
            return EXIT_ERROR;
        }

        if (!$db->tableExists('diocesan_sunday_weekly_metrics') || !$db->tableExists('diocesan_sunday_monthly_metrics')) {
            CLI::error('Period bucket tables do not exist. Run migrations first.');
            return EXIT_ERROR;
        }

        $fromDate = null;
        $toDate = null;
        if ($fromOpt !== '' || $toOpt !== '' || $rollingDays > 0) {
            [$fromDate, $toDate] = $this->resolveDateRange($fromOpt, $toOpt, $rollingDays, false);
            if ($fromDate === null || $toDate === null) {
                CLI::error('Invalid date range. Use --from YYYY-MM-DD and --to YYYY-MM-DD.');
                return EXIT_ERROR;
            }
            if ($fromDate > $toDate) {
                CLI::error('--from cannot be later than --to.');
                return EXIT_ERROR;
            }
        }

        CLI::write('Verify diocesan weekly/monthly Sunday rollups', 'cyan');
        CLI::write('Range: ' . ($fromDate !== null && $toDate !== null ? $fromDate . ' -> ' . $toDate : 'all history'));
        if ($dioceseId > 0) {
            CLI::write('Scope diocese: ' . $dioceseId);
        }

        $report = DiocesanSundayMetricsAggregator::verifyRollupParity($db, $dioceseId, $fromDate, $toDate);

        foreach (['weekly' => 'Weekly', 'monthly' => 'Monthly'] as $key => $label) {
            $summary = $report[$key];
            CLI::write(sprintf(
                '%s rollups — expected: %d | actual: %d | missing: %d | mismatched: %d | legacy_unbacked: %d',
                $label,
                $summary['expected_count'],
                $summary['actual_count'],
                count($summary['missing']),
                count($summary['mismatched']),
                count($summary['unbacked']),
            ));

            foreach ($summary['missing'] as $item) {
                CLI::error(sprintf(
                    '[%s missing] diocese_id=%d period=%s expected=(services:%d, present:%d, communion:%d)',
                    $label,
                    $item['diocese_id'],
                    $item['period'],
                    $item['expected']['sunday_services_count'],
                    $item['expected']['sunday_attended_total'],
                    $item['expected']['sunday_communion_total'],
                ));
            }

            foreach ($summary['mismatched'] as $item) {
                CLI::error(sprintf(
                    '[%s mismatch] diocese_id=%d period=%s expected=(%d,%d,%d) actual=(%d,%d,%d)',
                    $label,
                    $item['diocese_id'],
                    $item['period'],
                    $item['expected']['sunday_services_count'],
                    $item['expected']['sunday_attended_total'],
                    $item['expected']['sunday_communion_total'],
                    $item['actual']['sunday_services_count'],
                    $item['actual']['sunday_attended_total'],
                    $item['actual']['sunday_communion_total'],
                ));
            }
        }

        if (!$report['ok']) {
            CLI::error('Sunday rollup verification failed.');
            return EXIT_ERROR;
        }

        CLI::write('Sunday rollup verification PASSED.', 'green');
        return EXIT_SUCCESS;
    }
}
