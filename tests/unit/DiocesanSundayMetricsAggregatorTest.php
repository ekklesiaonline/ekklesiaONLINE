<?php

namespace Tests\Unit;

use App\Commands\SyncDiocesanSundayServiceMetrics;
use App\Libraries\DiocesanSundayMetricsAggregator;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Services;

final class DiocesanSundayMetricsAggregatorTest extends CIUnitTestCase
{
    public function testAlignToWeekStartReturnsMondayForWeekdaySundayAndCrossYear(): void
    {
        $this->assertSame('2024-06-03', DiocesanSundayMetricsAggregator::alignToWeekStart('2024-06-03'));
        $this->assertSame('2024-06-03', DiocesanSundayMetricsAggregator::alignToWeekStart('2024-06-05'));
        $this->assertSame('2024-06-03', DiocesanSundayMetricsAggregator::alignToWeekStart('2024-06-09'));
        $this->assertSame('2025-12-29', DiocesanSundayMetricsAggregator::alignToWeekStart('2026-01-04'));
    }

    public function testAlignToMonthStartNormalizesToFirstOfMonth(): void
    {
        $this->assertSame('2024-06-01', DiocesanSundayMetricsAggregator::alignToMonthStart('2024-06-09'));
        $this->assertSame('2026-01-01', DiocesanSundayMetricsAggregator::alignToMonthStart('2026-01-04'));
    }

    public function testAggregateWeeklyAndMonthlyBucketsAcrossHistoryAndWithFilters(): void
    {
        $db = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBDebug'  => true,
        ], false);

        try {
            $db->query(
                'CREATE TABLE diocesan_sunday_service_metrics (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    diocese_id INTEGER NOT NULL,
                    parish_id INTEGER NULL,
                    service_id INTEGER NOT NULL,
                    service_date TEXT NOT NULL,
                    present_count INTEGER NOT NULL DEFAULT 0,
                    communion_count INTEGER NOT NULL DEFAULT 0
                )'
            );

            $db->table('diocesan_sunday_service_metrics')->insertBatch([
                [
                    'diocese_id'      => 10,
                    'parish_id'       => 101,
                    'service_id'      => 1,
                    'service_date'    => '2024-06-09',
                    'present_count'   => 100,
                    'communion_count' => 80,
                ],
                [
                    'diocese_id'      => 10,
                    'parish_id'       => 102,
                    'service_id'      => 2,
                    'service_date'    => '2024-06-09',
                    'present_count'   => 120,
                    'communion_count' => 95,
                ],
                [
                    'diocese_id'      => 10,
                    'parish_id'       => 102,
                    'service_id'      => 3,
                    'service_date'    => '2024-06-16',
                    'present_count'   => 80,
                    'communion_count' => 70,
                ],
                [
                    'diocese_id'      => 10,
                    'parish_id'       => 101,
                    'service_id'      => 4,
                    'service_date'    => '2026-01-04',
                    'present_count'   => 55,
                    'communion_count' => 45,
                ],
                [
                    'diocese_id'      => 20,
                    'parish_id'       => 201,
                    'service_id'      => 5,
                    'service_date'    => '2026-01-04',
                    'present_count'   => 99,
                    'communion_count' => 66,
                ],
            ]);

            $this->assertSame([
                [
                    'diocese_id'             => 10,
                    'period_start'           => '2024-06-03',
                    'sunday_services_count'  => 2,
                    'sunday_attended_total'  => 220,
                    'sunday_communion_total' => 175,
                ],
                [
                    'diocese_id'             => 10,
                    'period_start'           => '2024-06-10',
                    'sunday_services_count'  => 1,
                    'sunday_attended_total'  => 80,
                    'sunday_communion_total' => 70,
                ],
                [
                    'diocese_id'             => 10,
                    'period_start'           => '2025-12-29',
                    'sunday_services_count'  => 1,
                    'sunday_attended_total'  => 55,
                    'sunday_communion_total' => 45,
                ],
            ], DiocesanSundayMetricsAggregator::aggregateWeeklyBuckets($db, 10));

            $this->assertSame([
                [
                    'diocese_id'             => 10,
                    'period_month'           => '2024-06-01',
                    'sunday_services_count'  => 3,
                    'sunday_attended_total'  => 300,
                    'sunday_communion_total' => 245,
                ],
                [
                    'diocese_id'             => 10,
                    'period_month'           => '2026-01-01',
                    'sunday_services_count'  => 1,
                    'sunday_attended_total'  => 55,
                    'sunday_communion_total' => 45,
                ],
            ], DiocesanSundayMetricsAggregator::aggregateMonthlyBuckets($db, 10));

            $this->assertSame([
                [
                    'diocese_id'             => 10,
                    'period_month'           => '2026-01-01',
                    'sunday_services_count'  => 1,
                    'sunday_attended_total'  => 55,
                    'sunday_communion_total' => 45,
                ],
                [
                    'diocese_id'             => 20,
                    'period_month'           => '2026-01-01',
                    'sunday_services_count'  => 1,
                    'sunday_attended_total'  => 99,
                    'sunday_communion_total' => 66,
                ],
            ], DiocesanSundayMetricsAggregator::aggregateMonthlyBuckets($db, 0, '2026-01-01', '2026-01-31'));
        } finally {
            $db->close();
        }
    }

    public function testVerifyRollupParityAndCommandDetectsMissingOrMismatchedHistoricalRollups(): void
    {
        $db = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBDebug'  => true,
        ], false);

        try {
            $db->query(
                'CREATE TABLE diocesan_sunday_service_metrics (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    diocese_id INTEGER NOT NULL,
                    parish_id INTEGER NULL,
                    service_id INTEGER NOT NULL,
                    service_date TEXT NOT NULL,
                    present_count INTEGER NOT NULL DEFAULT 0,
                    communion_count INTEGER NOT NULL DEFAULT 0
                )'
            );
            $db->query(
                'CREATE TABLE diocesan_sunday_weekly_metrics (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    diocese_id INTEGER NOT NULL,
                    period_start TEXT NOT NULL,
                    sunday_services_count INTEGER NOT NULL DEFAULT 0,
                    sunday_attended_total INTEGER NOT NULL DEFAULT 0,
                    sunday_communion_total INTEGER NOT NULL DEFAULT 0
                )'
            );
            $db->query(
                'CREATE TABLE diocesan_sunday_monthly_metrics (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    diocese_id INTEGER NOT NULL,
                    period_month TEXT NOT NULL,
                    sunday_services_count INTEGER NOT NULL DEFAULT 0,
                    sunday_attended_total INTEGER NOT NULL DEFAULT 0,
                    sunday_communion_total INTEGER NOT NULL DEFAULT 0
                )'
            );

            $db->table('diocesan_sunday_service_metrics')->insertBatch([
                [
                    'diocese_id'      => 10,
                    'parish_id'       => 101,
                    'service_id'      => 1,
                    'service_date'    => '2024-06-09',
                    'present_count'   => 100,
                    'communion_count' => 80,
                ],
                [
                    'diocese_id'      => 10,
                    'parish_id'       => 102,
                    'service_id'      => 2,
                    'service_date'    => '2024-06-09',
                    'present_count'   => 200,
                    'communion_count' => 165,
                ],
            ]);

            $db->table('diocesan_sunday_weekly_metrics')->insert([
                'diocese_id'             => 10,
                'period_start'           => '2024-06-03',
                'sunday_services_count'  => 2,
                'sunday_attended_total'  => 300,
                'sunday_communion_total' => 245,
            ]);
            $db->table('diocesan_sunday_monthly_metrics')->insertBatch([
                [
                    'diocese_id'             => 10,
                    'period_month'           => '2023-03-01',
                    'sunday_services_count'  => 1,
                    'sunday_attended_total'  => 40,
                    'sunday_communion_total' => 35,
                ],
                [
                    'diocese_id'             => 10,
                    'period_month'           => '2024-06-01',
                    'sunday_services_count'  => 2,
                    'sunday_attended_total'  => 300,
                    'sunday_communion_total' => 245,
                ],
            ]);

            $report = DiocesanSundayMetricsAggregator::verifyRollupParity($db, 10);
            $this->assertTrue($report['ok']);
            $this->assertCount(1, $report['monthly']['unbacked']);
            $this->assertSame('2023-03-01', $report['monthly']['unbacked'][0]['period']);
            $this->assertSame(0, (int) $this->runVerifyCommand($db, ['--verify-rollups', '--diocese=10']));

            // Corrupt historical monthly total (100 instead of 300) and remove weekly bucket.
            $db->table('diocesan_sunday_monthly_metrics')
                ->where('diocese_id', 10)
                ->where('period_month', '2024-06-01')
                ->update(['sunday_attended_total' => 100]);
            $db->table('diocesan_sunday_weekly_metrics')->where('diocese_id', 10)->delete();

            $broken = DiocesanSundayMetricsAggregator::verifyRollupParity($db, 10);
            $this->assertFalse($broken['ok']);
            $this->assertCount(1, $broken['weekly']['missing']);
            $this->assertSame('2024-06-03', $broken['weekly']['missing'][0]['period']);
            $this->assertCount(1, $broken['monthly']['mismatched']);
            $this->assertSame('2024-06-01', $broken['monthly']['mismatched'][0]['period']);
            $this->assertSame(300, $broken['monthly']['mismatched'][0]['expected']['sunday_attended_total']);
            $this->assertSame(100, $broken['monthly']['mismatched'][0]['actual']['sunday_attended_total']);
            $this->assertSame(1, (int) $this->runVerifyCommand($db, ['--verify-rollups', '--diocese=10']));
        } finally {
            $db->close();
        }
    }

    /**
     * @param list<string> $params
     */
    private function runVerifyCommand(BaseConnection $db, array $params): int
    {
        $cmd = new class($db, Services::logger(), Services::commands()) extends SyncDiocesanSundayServiceMetrics {
            public function __construct(
                private readonly BaseConnection $injectedDb,
                \Psr\Log\LoggerInterface $logger,
                \CodeIgniter\CLI\Commands $commands,
            ) {
                parent::__construct($logger, $commands);
            }

            protected function getConnection(): BaseConnection
            {
                return $this->injectedDb;
            }
        };

        return (int) ($cmd->run($params) ?? 0);
    }
}
