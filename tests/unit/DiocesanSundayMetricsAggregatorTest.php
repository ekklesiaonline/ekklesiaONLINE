<?php

namespace Tests\Unit;

use App\Libraries\DiocesanSundayMetricsAggregator;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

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
}
