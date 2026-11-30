<?php

use App\Commands\SyncDiocesanSundayServiceMetrics;
use App\Commands\SyncUeidDirectory;
use App\Database\Migrations\AlignSusquehannaDioceseReunion;
use App\Libraries\DiocesanSundayMetricsAggregator;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Services;

/**
 * Rehearses AlignSusquehannaDioceseReunion against a real MySQL 8 InnoDB schema
 * with production foreign keys, unique constraints, ON DELETE RESTRICT checks,
 * non-destructive rollback, and bundled 117-parish UEID directory sync.
 *
 * @internal
 */
final class SusquehannaReunionMySqlUpgradeTest extends CIUnitTestCase
{
    private ?BaseConnection $mysqlConnection = null;

    /** @var list<string> */
    private array $tempFiles = [];

    /** @var list<string> */
    private array $generatedReports = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'Database/Migrations/2026-11-29-005159_AlignSusquehannaDioceseReunion.php';
    }

    protected function tearDown(): void
    {
        foreach (array_unique($this->tempFiles) as $file) {
            if ($file !== '' && is_file($file)) {
                @unlink($file);
            }
        }

        foreach (array_unique($this->generatedReports) as $report) {
            if ($report !== '' && is_file($report)) {
                @unlink($report);
            }
        }

        if ($this->mysqlConnection !== null) {
            $this->dropTestTables($this->mysqlConnection);
            $this->mysqlConnection->close();
            $this->mysqlConnection = null;
        }

        Services::reset(true);
        parent::tearDown();
    }

    public function testPopulatedMySqlSusquehannaReunionReparentsEnforcesRestrictDeletesRollsBackSafelyAndSyncsBundledUeids(): void
    {
        $db = $this->getIsolatedMySqlConnection();
        $this->dropTestTables($db);
        $this->createProductionLikeTables($db);

        $now = date('Y-m-d H:i:s');

        // Seed Province III + legacy Bethlehem & Central Pennsylvania dioceses.
        $db->table('province')->insert([
            'id'              => 3,
            'province_number' => 'III',
            'name'            => 'Province III',
            'sort_order'      => 3,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        $db->table('diocese')->insertBatch([
            [
                'id'          => 31,
                'province_id' => 3,
                'name'        => 'Bethlehem',
                'alias_norm'  => 'bethlehem',
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
            [
                'id'          => 32,
                'province_id' => 3,
                'name'        => 'Central Pennsylvania',
                'alias_norm'  => 'central pennsylvania',
                'created_at'  => $now,
                'updated_at'  => $now,
            ],
        ]);

        // Seed active, inactive-with-UEID, and soft-deleted parishes (with real Susquehanna UEIDs).
        $db->table('parish')->insertBatch([
            [
                'id'                => 101,
                'name'              => 'All Saints Church',
                'parish_ueid'       => '7577-1931',
                'is_active'         => 1,
                'diocese_id'        => 32,
                'city'              => 'Hanover',
                'state'             => 'Pennsylvania',
                'county'            => 'York',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
                'deleted_at'        => null,
            ],
            [
                'id'                => 102,
                'name'              => 'All Saints Episcopal Church',
                'parish_ueid'       => '2777-3753',
                'is_active'         => 1,
                'diocese_id'        => 31,
                'city'              => 'Lehighton',
                'state'             => 'Pennsylvania',
                'county'            => 'Carbon',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
                'deleted_at'        => null,
            ],
            [
                'id'                => 103,
                'name'              => 'Archived Bethlehem Chapel',
                'parish_ueid'       => null,
                'is_active'         => 0,
                'diocese_id'        => 31,
                'city'              => 'Bethlehem',
                'state'             => 'Pennsylvania',
                'county'            => 'Northampton',
                'public_token'      => null,
                'congregation_type' => 'mission',
                'created_at'        => $now,
                'updated_at'        => $now,
                'deleted_at'        => $now,
            ],
            [
                'id'                => 104,
                'name'              => 'All Saints Episcopal Church',
                'parish_ueid'       => '8283-3237',
                'is_active'         => 0,
                'diocese_id'        => 32,
                'city'              => 'Old Hershey',
                'state'             => 'Pennsylvania',
                'county'            => 'Dauphin',
                'public_token'      => bin2hex(random_bytes(32)),
                'congregation_type' => 'parish',
                'created_at'        => $now,
                'updated_at'        => $now,
                'deleted_at'        => null,
            ],
        ]);

        // Seed colliding deaneries + deanery_parish_membership (RESTRICT on deanery_id).
        $db->table('deanery')->insertBatch([
            ['id' => 201, 'diocese_id' => 31, 'code' => 'NORTH', 'name' => 'Northern Convocation', 'active' => 1],
            ['id' => 202, 'diocese_id' => 32, 'code' => 'NORTH', 'name' => 'Northern Tier Deanery', 'active' => 1],
        ]);
        $db->table('deanery_parish_membership')->insert([
            'id'         => 301,
            'deanery_id' => 201,
            'parish_id'  => 102,
            'started_at' => '2024-01-01',
        ]);

        // Seed colliding + distinct diocese_setting and diocese_admin_primary rows.
        $db->table('diocese_setting')->insertBatch([
            ['id' => 1, 'diocese_id' => 31, 'key' => 'email.from_name', 'value' => 'Bethlehem Office'],
            ['id' => 2, 'diocese_id' => 32, 'key' => 'email.from_name', 'value' => 'Central PA Office'],
            ['id' => 3, 'diocese_id' => 32, 'key' => 'report.notice_email', 'value' => 'reports@centralpa.example'],
        ]);
        // Bethlehem (31) has a deactivated primary (1001); Central Pennsylvania (32) has an active primary (1002).
        $db->table('users')->insertBatch([
            ['id' => 1001, 'username' => 'bethlehem.disabled', 'status' => null, 'active' => 0, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null],
            ['id' => 1002, 'username' => 'centralpa.active', 'status' => null, 'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null],
            ['id' => 2099, 'username' => 'duplicate.active', 'status' => null, 'active' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null],
        ]);
        $db->table('auth_groups_users')->insertBatch([
            ['user_id' => 1001, 'group' => 'dioceseadmin', 'created_at' => $now],
            ['user_id' => 1002, 'group' => 'dioceseadmin', 'created_at' => $now],
            ['user_id' => 2099, 'group' => 'dioceseadmin', 'created_at' => $now],
        ]);
        $db->table('diocese_admin_primary')->insertBatch([
            ['id' => 1, 'diocese_id' => 31, 'user_id' => 1001],
            ['id' => 2, 'diocese_id' => 32, 'user_id' => 1002],
        ]);
        $primaryPerms = [
            'diocese.primary',
            'diocese.admin.create',
            'diocese.admin.update',
            'diocese.admin.delete',
            'diocese.admin.reset_password',
        ];
        foreach ([1001, 1002] as $uid) {
            foreach (array_merge(['diocese.admin'], $primaryPerms) as $perm) {
                $db->table('auth_permissions_users')->insert([
                    'user_id'    => $uid,
                    'permission' => $perm,
                    'created_at' => $now,
                ]);
            }
        }

        // Seed operational, governance, and clergy rows across both predecessors.
        $db->table('profile')->insert([
            'id'          => 1,
            'user_id'     => 1001,
            'province_id' => 3,
            'diocese_id'  => 31,
            'parish_id'   => 102,
        ]);
        $db->table('user_registration_requests')->insert([
            'id'          => 1,
            'user_id'     => 1002,
            'province_id' => 3,
            'diocese_id'  => 32,
            'parish_id'   => 101,
            'status'      => 'pending_review',
        ]);
        $db->table('leadership_position')->insert([
            'id'          => 1,
            'user_id'     => 1001,
            'scope_type'  => 'diocese',
            'province_id' => 3,
            'diocese_id'  => 31,
            'active'      => 1,
        ]);
        $db->table('event_calendar')->insert([
            'id'         => 1,
            'scope_level' => 'diocese',
            'diocese_id' => 32,
            'name'       => 'Diocesan Convention',
        ]);
        $db->table('event')->insert([
            'id'                   => 1,
            'calendar_id'          => 1,
            'scope_level'          => 'diocese',
            'scope_diocese_id'     => 32,
            'organizer_diocese_id' => 32,
            'title'                => 'Annual Convention',
        ]);
        $db->table('followup_sequence')->insert([
            'id'         => 1,
            'diocese_id' => 31,
            'name'       => 'Diocesan Welcome',
        ]);
        $db->table('followup_template')->insert([
            'id'         => 1,
            'diocese_id' => 32,
            'name'       => 'Diocesan Email',
        ]);
        $db->table('liturgical_calendar_entries')->insert([
            'id'               => 1,
            'owner_diocese_id' => 31,
            'title'            => 'Diocesan Feast',
        ]);
        $db->table('clergy_canonical_status')->insert([
            'id'             => 1,
            'person_id'      => 501,
            'diocese_id'     => 31,
            'status_code'    => 'active',
            'effective_from' => '2025-01-01',
        ]);
        $db->table('clergy_appointment_request')->insert([
            'id'         => 1,
            'person_id'  => 501,
            'diocese_id' => 32,
        ]);
        $db->table('clergy_access_grant')->insert([
            'id'         => 1,
            'user_id'    => 1001,
            'permission' => 'clergy.appointment.manage',
            'scope_type' => 'diocese',
            'scope_id'   => 31,
        ]);
        $db->table('clergy_transition_candidate')->insert([
            'id'         => 1,
            'user_id'    => 1002,
            'scope_type' => 'diocese',
            'scope_id'   => 32,
        ]);
        $db->table('parish_report')->insert([
            'id'            => 1,
            'parish_id'     => 101,
            'report_year'   => 2025,
            'report_status' => 'submitted',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $db->table('parish_report_signature')->insert([
            'id'              => 1,
            'report_id'       => 1,
            'revision_number' => 1,
            'stage_code'      => 'diocese',
            'actor_user_id'   => 1001,
            'diocese_id'      => 32,
            'was_delegated'   => 0,
            'snapshot_sha256' => str_repeat('a', 64),
            'signed_at'       => $now,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        // Seed colliding & non-colliding derived diocesan metrics (including older periods outside the cron window).
        $db->table('diocesan_attendance_monthly')->insertBatch([
            ['id' => 1, 'diocese_id' => 31, 'parish_id' => 102, 'period_month' => '2026-01-01'],
            ['id' => 2, 'diocese_id' => 32, 'parish_id' => 101, 'period_month' => '2026-01-01'],
        ]);
        $db->table('diocesan_sunday_service_metrics')->insertBatch([
            [
                'id'              => 1,
                'diocese_id'      => 31,
                'parish_id'       => 102,
                'service_id'      => 9001,
                'service_date'    => '2024-06-09',
                'present_count'   => 100,
                'communion_count' => 80,
                'created_at'      => $now,
                'updated_at'      => $now,
            ],
            [
                'id'              => 2,
                'diocese_id'      => 32,
                'parish_id'       => 101,
                'service_id'      => 9002,
                'service_date'    => '2024-06-09',
                'present_count'   => 120,
                'communion_count' => 95,
                'created_at'      => $now,
                'updated_at'      => $now,
            ],
            [
                'id'              => 3,
                'diocese_id'      => 32,
                'parish_id'       => 101,
                'service_id'      => 9003,
                'service_date'    => '2024-06-16',
                'present_count'   => 80,
                'communion_count' => 70,
                'created_at'      => $now,
                'updated_at'      => $now,
            ],
            [
                'id'              => 4,
                'diocese_id'      => 31,
                'parish_id'       => 102,
                'service_id'      => 9004,
                'service_date'    => '2026-01-04',
                'present_count'   => 55,
                'communion_count' => 45,
                'created_at'      => $now,
                'updated_at'      => $now,
            ],
            [
                'id'              => 5,
                'diocese_id'      => 32,
                'parish_id'       => 101,
                'service_id'      => 9005,
                'service_date'    => '2026-01-04',
                'present_count'   => 95,
                'communion_count' => 75,
                'created_at'      => $now,
                'updated_at'      => $now,
            ],
        ]);
        $db->table('diocesan_sunday_monthly_metrics')->insertBatch([
            ['id' => 1, 'diocese_id' => 31, 'period_month' => '2023-03-01', 'sunday_services_count' => 1, 'sunday_attended_total' => 40, 'sunday_communion_total' => 35],
            ['id' => 2, 'diocese_id' => 32, 'period_month' => '2023-03-01', 'sunday_services_count' => 1, 'sunday_attended_total' => 60, 'sunday_communion_total' => 50],
            ['id' => 3, 'diocese_id' => 31, 'period_month' => '2024-06-01', 'sunday_services_count' => 1, 'sunday_attended_total' => 100, 'sunday_communion_total' => 80],
            ['id' => 4, 'diocese_id' => 32, 'period_month' => '2024-06-01', 'sunday_services_count' => 2, 'sunday_attended_total' => 200, 'sunday_communion_total' => 165],
            ['id' => 5, 'diocese_id' => 31, 'period_month' => '2026-01-01', 'sunday_services_count' => 1, 'sunday_attended_total' => 55, 'sunday_communion_total' => 45],
            ['id' => 6, 'diocese_id' => 32, 'period_month' => '2026-01-01', 'sunday_services_count' => 1, 'sunday_attended_total' => 95, 'sunday_communion_total' => 75],
        ]);
        $db->table('diocesan_sunday_weekly_metrics')->insertBatch([
            ['id' => 1, 'diocese_id' => 31, 'period_start' => '2024-06-03', 'sunday_services_count' => 1, 'sunday_attended_total' => 100, 'sunday_communion_total' => 80],
            ['id' => 2, 'diocese_id' => 32, 'period_start' => '2024-06-03', 'sunday_services_count' => 1, 'sunday_attended_total' => 120, 'sunday_communion_total' => 95],
            ['id' => 3, 'diocese_id' => 32, 'period_start' => '2024-06-10', 'sunday_services_count' => 1, 'sunday_attended_total' => 80, 'sunday_communion_total' => 70],
            ['id' => 4, 'diocese_id' => 31, 'period_start' => '2025-12-29', 'sunday_services_count' => 1, 'sunday_attended_total' => 55, 'sunday_communion_total' => 45],
            ['id' => 5, 'diocese_id' => 32, 'period_start' => '2025-12-29', 'sunday_services_count' => 1, 'sunday_attended_total' => 95, 'sunday_communion_total' => 75],
        ]);

        // 1. Forward migration rehearsal under real MySQL FOREIGN_KEY_CHECKS=1.
        $migration = new AlignSusquehannaDioceseReunion(Database::forge($db));
        $migration->up();

        $susquehanna = $db->table('diocese')->where('name', 'Susquehanna')->get()->getRowArray();
        $this->assertIsArray($susquehanna);
        $susquehannaId = (int) $susquehanna['id'];
        $this->assertSame(3, (int) $susquehanna['province_id']);
        $this->assertSame('susquehanna', $susquehanna['alias_norm']);
        $this->assertSame(0, $db->table('diocese')->whereIn('id', [31, 32])->countAllResults());

        // Parishes (active, inactive-with-UEID, and soft-deleted) preserve IDs and UEIDs and move to Susquehanna.
        $p101 = $db->table('parish')->where('id', 101)->get()->getRowArray();
        $p102 = $db->table('parish')->where('id', 102)->get()->getRowArray();
        $p103 = $db->table('parish')->where('id', 103)->get()->getRowArray();
        $p104 = $db->table('parish')->where('id', 104)->get()->getRowArray();
        $this->assertSame($susquehannaId, (int) $p101['diocese_id']);
        $this->assertSame('7577-1931', $p101['parish_ueid']);
        $this->assertSame($susquehannaId, (int) $p102['diocese_id']);
        $this->assertSame('2777-3753', $p102['parish_ueid']);
        $this->assertSame($susquehannaId, (int) $p103['diocese_id']);
        $this->assertNotNull($p103['deleted_at']);
        $this->assertSame($susquehannaId, (int) $p104['diocese_id']);
        $this->assertSame('8283-3237', $p104['parish_ueid']);
        $this->assertSame(0, (int) $p104['is_active']);
        $this->assertNull($p104['deleted_at']);

        // Colliding deanery codes disambiguated and membership preserved.
        $deaneries = $db->table('deanery')->where('diocese_id', $susquehannaId)->orderBy('id', 'ASC')->get()->getResultArray();
        $this->assertCount(2, $deaneries);
        $this->assertNotSame($deaneries[0]['code'], $deaneries[1]['code']);
        $membership = $db->table('deanery_parish_membership')->where('id', 301)->get()->getRowArray();
        $this->assertSame(201, (int) $membership['deanery_id']);

        // Settings, primary admin, clergy, operational, and metrics rows reparented cleanly.
        $this->assertSame(2, $db->table('diocese_setting')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('diocese_admin_primary')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1002, (int) $db->table('diocese_admin_primary')->where('diocese_id', $susquehannaId)->get()->getRowArray()['user_id']);
        $this->assertSame(5, $db->table('auth_permissions_users')->where('user_id', 1002)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(1, $db->table('auth_permissions_users')->where('user_id', 1002)->where('permission', 'diocese.admin')->countAllResults());
        $this->assertSame(0, $db->table('auth_permissions_users')->where('user_id', 1001)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(1, $db->table('auth_permissions_users')->where('user_id', 1001)->where('permission', 'diocese.admin')->countAllResults());
        $this->assertSame(1, $db->table('clergy_canonical_status')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('clergy_appointment_request')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('clergy_access_grant')->where('scope_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('clergy_transition_candidate')->where('scope_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('profile')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('leadership_position')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('event')->where('scope_diocese_id', $susquehannaId)->where('organizer_diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('event_calendar')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('followup_sequence')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('followup_template')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('liturgical_calendar_entries')->where('owner_diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('user_registration_requests')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1, $db->table('parish_report_signature')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(2, $db->table('diocesan_attendance_monthly')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(5, $db->table('diocesan_sunday_service_metrics')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(0, $db->table('diocesan_sunday_service_metrics')->whereIn('diocese_id', [31, 32])->countAllResults());
        $this->assertRebuiltSundayRollupTotals($db, $susquehannaId);
        $this->assertSame(0, $this->runVerifyRollupsCommand($db, $susquehannaId));

        $parity = DiocesanSundayMetricsAggregator::verifyRollupParity($db, $susquehannaId);
        $this->assertTrue($parity['ok']);
        $this->assertSame([], $parity['weekly']['missing']);
        $this->assertSame([], $parity['weekly']['mismatched']);
        $this->assertSame([], $parity['monthly']['missing']);
        $this->assertSame([], $parity['monthly']['mismatched']);
        $this->assertCount(1, $parity['monthly']['unbacked']);
        $this->assertSame('2023-03-01', $parity['monthly']['unbacked'][0]['period']);

        // 2. Idempotency rehearsal.
        $migration->up();
        $this->assertSame(1, $db->table('diocese')->countAllResults());
        $this->assertSame(4, $db->table('parish')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertRebuiltSundayRollupTotals($db, $susquehannaId);

        // 3. Deletion rehearsal: MySQL ON DELETE RESTRICT must block deleting Susquehanna, Province III, or signed parish_report.
        $this->assertDeleteBlocked($db, "DELETE FROM `diocese` WHERE `id` = {$susquehannaId}");
        $this->assertDeleteBlocked($db, 'DELETE FROM `province` WHERE `id` = 3');
        $this->assertDeleteBlocked($db, 'DELETE FROM `parish_report` WHERE `id` = 1');
        $this->assertNotNull($db->table('diocese')->where('id', $susquehannaId)->get()->getRowArray());

        // 4. Rollback rehearsal: down() must be non-destructive and keep FKs/data intact.
        $migration->down();
        $this->assertNotNull($db->table('diocese')->where('id', $susquehannaId)->get()->getRowArray());
        $this->assertSame(4, $db->table('parish')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertDeleteBlocked($db, "DELETE FROM `diocese` WHERE `id` = {$susquehannaId}");

        // 5. Bundled 117-parish Susquehanna sync rehearsal against MySQL 8.
        $allBundled = json_decode((string) file_get_contents(ROOTPATH . 'docs/UEID.json'), true, 512, JSON_THROW_ON_ERROR);
        $susquehannaRows = array_values(array_filter(
            $allBundled,
            static fn(array $row): bool => ($row['Diocese'] ?? '') === 'Susquehanna'
        ));
        $this->assertCount(117, $susquehannaRows);

        $susquehannaJsonPath = WRITEPATH . 'ueid_mysql_susquehanna_' . uniqid('', true) . '.json';
        $this->tempFiles[]   = $susquehannaJsonPath;
        file_put_contents($susquehannaJsonPath, json_encode($susquehannaRows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $dryExit = $this->runSyncCommand($db, ['source' => $susquehannaJsonPath]);
        $this->assertSame(0, $dryExit);

        $applyExit = $this->runSyncCommand($db, [
            'source'            => $susquehannaJsonPath,
            'apply'             => null,
            'preserve-inactive' => null,
        ]);
        $this->assertSame(0, $applyExit);

        $this->assertSame(
            116,
            $db->table('parish')->where('diocese_id', $susquehannaId)->where('is_active', 1)->countAllResults()
        );
        $this->assertSame(
            118,
            $db->table('parish')->where('diocese_id', $susquehannaId)->countAllResults()
        );
        $this->assertSame(101, (int) $db->table('parish')->where('parish_ueid', '7577-1931')->get()->getRowArray()['id']);
        $this->assertSame(102, (int) $db->table('parish')->where('parish_ueid', '2777-3753')->get()->getRowArray()['id']);
        $synced104 = $db->table('parish')->where('parish_ueid', '8283-3237')->get()->getRowArray();
        $this->assertIsArray($synced104);
        $this->assertSame(104, (int) $synced104['id']);
        $this->assertSame('Hershey', $synced104['city']);
        $this->assertSame(0, (int) $synced104['is_active']);
        $this->assertSame(1, $db->table('parish')->where('id', 103)->where('is_active', 0)->countAllResults());

        // 6. Misplaced existing Susquehanna diocese under wrong province reconciles back to Province III.
        $db->table('province')->insert([
            'id'              => 1,
            'province_number' => 'I',
            'name'            => 'Province I',
            'sort_order'      => 1,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $db->table('diocese')->where('id', $susquehannaId)->update(['province_id' => 1]);
        $this->assertSame(1, (int) $db->table('diocese')->where('id', $susquehannaId)->get()->getRowArray()['province_id']);

        $db->table('users')->insertBatch([
            [
                'id'         => 3001,
                'username'   => 'applicant.misplaced',
                'status'     => null,
                'active'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id'         => 3050,
                'username'   => 'prov1.nonprimary.susqhome',
                'status'     => null,
                'active'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id'         => 3060,
                'username'   => 'parishioner.approved',
                'status'     => null,
                'active'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);
        $db->table('auth_groups_users')->insert([
            'user_id'    => 3050,
            'group'      => 'provinceadmin',
            'created_at' => $now,
        ]);
        $db->table('profile')->insertBatch([
            [
                'user_id'     => 3001,
                'province_id' => 1,
                'diocese_id'  => $susquehannaId,
                'parish_id'   => 101,
            ],
            [
                'user_id'     => 3050,
                'province_id' => 1,
                'diocese_id'  => $susquehannaId,
                'parish_id'   => 101,
            ],
            [
                'user_id'     => 3060,
                'province_id' => 1,
                'diocese_id'  => $susquehannaId,
                'parish_id'   => 101,
            ],
        ]);
        $db->table('user_registration_requests')->insertBatch([
            [
                'user_id'     => 3001,
                'province_id' => 1,
                'diocese_id'  => $susquehannaId,
                'parish_id'   => 101,
                'status'      => 'pending_profile',
            ],
            [
                'user_id'     => 3060,
                'province_id' => 1,
                'diocese_id'  => $susquehannaId,
                'parish_id'   => 101,
                'status'      => 'approved',
            ],
        ]);

        $migration->up();

        $approvedParishionerProfile = $db->table('profile')->where('user_id', 3060)->get()->getRowArray();
        $this->assertSame(3, (int) $approvedParishionerProfile['province_id']);
        $this->assertSame($susquehannaId, (int) $approvedParishionerProfile['diocese_id']);
        $approvedParishionerReq = $db->table('user_registration_requests')->where('user_id', 3060)->get()->getRowArray();
        $this->assertSame(3, (int) $approvedParishionerReq['province_id']);

        $this->assertSame(3, (int) $db->table('diocese')->where('id', $susquehannaId)->get()->getRowArray()['province_id']);
        $movedApplicantProfile = $db->table('profile')->where('user_id', 3001)->get()->getRowArray();
        $this->assertSame(3, (int) $movedApplicantProfile['province_id']);
        $this->assertSame($susquehannaId, (int) $movedApplicantProfile['diocese_id']);
        $movedApplicantReq = $db->table('user_registration_requests')->where('user_id', 3001)->get()->getRowArray();
        $this->assertSame(3, (int) $movedApplicantReq['province_id']);
        $this->assertSame($susquehannaId, (int) $movedApplicantReq['diocese_id']);
        $provAdmin3050Profile = $db->table('profile')->where('user_id', 3050)->get()->getRowArray();
        $this->assertSame(1, (int) $provAdmin3050Profile['province_id']);
        $this->assertSame($susquehannaId, (int) $provAdmin3050Profile['diocese_id']);

        // 7. Duplicate Susquehanna diocese merge & constrained deletion under real MySQL FKs.
        $db->table('diocese')->insert([
            'province_id' => 1,
            'name'        => 'Susquehanna',
            'alias_norm'  => 'susquehanna',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $duplicateSusquehannaId = (int) $db->insertID();
        $this->assertGreaterThan(0, $duplicateSusquehannaId);
        $this->assertNotSame($susquehannaId, $duplicateSusquehannaId);

        $db->table('parish')->insert([
            'name'              => 'Duplicate Province I Mission',
            'parish_ueid'       => '9999-0001',
            'is_active'         => 1,
            'diocese_id'        => $duplicateSusquehannaId,
            'city'              => 'Harrisburg',
            'state'             => 'Pennsylvania',
            'county'            => 'Dauphin',
            'public_token'      => bin2hex(random_bytes(32)),
            'congregation_type' => 'mission',
            'created_at'        => $now,
            'updated_at'        => $now,
            'deleted_at'        => null,
        ]);
        $duplicateParishId = (int) $db->insertID();
        $this->assertGreaterThan(0, $duplicateParishId);

        $db->table('users')->insertBatch([
            [
                'id'         => 3002,
                'username'   => 'applicant.duplicate',
                'status'     => null,
                'active'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id'         => 3051,
                'username'   => 'prov1.primary.duphome',
                'status'     => null,
                'active'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);
        $db->table('auth_groups_users')->insert([
            'user_id'    => 3051,
            'group'      => 'provinceadmin',
            'created_at' => $now,
        ]);
        $db->table('province_admin_primary')->insert([
            'province_id' => 1,
            'user_id'     => 3051,
        ]);
        $db->table('profile')->insertBatch([
            [
                'user_id'     => 3002,
                'province_id' => 1,
                'diocese_id'  => $duplicateSusquehannaId,
                'parish_id'   => $duplicateParishId,
            ],
            [
                'user_id'     => 3051,
                'province_id' => 1,
                'diocese_id'  => $duplicateSusquehannaId,
                'parish_id'   => $duplicateParishId,
            ],
        ]);
        $db->table('user_registration_requests')->insert([
            'user_id'     => 3002,
            'province_id' => 1,
            'diocese_id'  => $duplicateSusquehannaId,
            'parish_id'   => $duplicateParishId,
            'status'      => 'pending_profile',
        ]);
        // Set incumbent primary (1002) registration to pending_profile while duplicate primary (2099) is approved; incumbent must still be retained.
        $db->table('user_registration_requests')->where('user_id', 1002)->update(['status' => 'pending_profile']);
        $db->table('user_registration_requests')->insert([
            'user_id'     => 2099,
            'province_id' => 1,
            'diocese_id'  => $duplicateSusquehannaId,
            'parish_id'   => $duplicateParishId,
            'status'      => 'approved',
        ]);

        $db->table('deanery')->insert([
            'diocese_id' => $duplicateSusquehannaId,
            'code'       => 'NORTH',
            'name'       => 'Duplicate Northern Convocation',
            'active'     => 1,
        ]);
        $db->table('diocese_admin_primary')->insert([
            'diocese_id' => $duplicateSusquehannaId,
            'user_id'    => 2099,
        ]);
        foreach (array_merge(['diocese.admin'], $primaryPerms) as $perm) {
            $db->table('auth_permissions_users')->insert([
                'user_id'    => 2099,
                'permission' => $perm,
                'created_at' => $now,
            ]);
        }
        $db->table('clergy_canonical_status')->insert([
            'person_id'      => 599,
            'diocese_id'     => $duplicateSusquehannaId,
            'status_code'    => 'active',
            'effective_from' => '2025-06-01',
        ]);
        $db->table('diocese_setting')->insertBatch([
            ['diocese_id' => $duplicateSusquehannaId, 'key' => 'email.from_name', 'value' => 'Duplicate Office'],
            ['diocese_id' => $duplicateSusquehannaId, 'key' => 'duplicate.only', 'value' => 'Preserved'],
        ]);
        $db->table('diocesan_sunday_service_metrics')->insert([
            'diocese_id'      => $duplicateSusquehannaId,
            'parish_id'       => $duplicateParishId,
            'service_id'      => 9999,
            'service_date'    => '2024-06-09',
            'present_count'   => 25,
            'communion_count' => 20,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $db->table('diocesan_sunday_monthly_metrics')->insert([
            'diocese_id'             => $duplicateSusquehannaId,
            'period_month'           => '2024-06-01',
            'sunday_services_count'  => 1,
            'sunday_attended_total'  => 25,
            'sunday_communion_total' => 20,
        ]);
        $db->table('diocesan_sunday_weekly_metrics')->insert([
            'diocese_id'             => $duplicateSusquehannaId,
            'period_start'           => '2024-06-03',
            'sunday_services_count'  => 1,
            'sunday_attended_total'  => 25,
            'sunday_communion_total' => 20,
        ]);

        // Deleting the duplicate diocese directly must fail under ON DELETE RESTRICT before migration reparents it.
        $this->assertDeleteBlocked($db, "DELETE FROM `diocese` WHERE `id` = {$duplicateSusquehannaId}");

        // Conflicting active approved diocesan_bishop offices across merging dioceses must abort reunion without partial writes.
        $db->table('leadership_position')->insertBatch([
            [
                'user_id'     => 2001,
                'scope_type'  => 'diocese',
                'diocese_id'  => $susquehannaId,
                'role_code'   => 'diocesan_bishop',
                'active'      => 1,
                'started_at'  => '2025-01-01',
                'ended_at'    => null,
                'approved_at' => $now,
                'revoked_at'  => null,
            ],
            [
                'user_id'     => 2002,
                'scope_type'  => 'diocese',
                'diocese_id'  => $duplicateSusquehannaId,
                'role_code'   => 'diocesan_bishop',
                'active'      => 1,
                'started_at'  => '2025-02-01',
                'ended_at'    => null,
                'approved_at' => $now,
                'revoked_at'  => null,
            ],
        ]);
        $duplicateBishopPosId = (int) $db->table('leadership_position')
            ->where('diocese_id', $duplicateSusquehannaId)
            ->where('role_code', 'diocesan_bishop')
            ->get()
            ->getRowArray()['id'];

        $db->table('clergy_access_grant')->insert([
            'user_id'            => 2002,
            'permission'         => 'clergy.appointment.manage',
            'scope_type'         => 'diocese',
            'scope_id'           => $duplicateSusquehannaId,
            'source_position_id' => $duplicateBishopPosId,
            'revoked_at'         => null,
        ]);

        try {
            $migration->up();
            $this->fail('Expected RuntimeException when merging dioceses have conflicting diocesan_bishop offices.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('diocesan_bishop', $e->getMessage());
        }

        // Duplicate diocese, its parish, pending registration, and the ordinary grant remain untouched after preflight abort.
        $this->assertNotNull($db->table('diocese')->where('id', $duplicateSusquehannaId)->get()->getRowArray());
        $this->assertSame(
            $duplicateSusquehannaId,
            (int) $db->table('parish')->where('parish_ueid', '9999-0001')->get()->getRowArray()['diocese_id']
        );
        $abortedDupReq = $db->table('user_registration_requests')->where('user_id', 3002)->get()->getRowArray();
        $this->assertSame(1, (int) $abortedDupReq['province_id']);
        $this->assertSame($duplicateSusquehannaId, (int) $abortedDupReq['diocese_id']);
        $this->assertSame(
            1,
            $db->table('clergy_access_grant')
                ->where('scope_type', 'diocese')
                ->where('scope_id', $duplicateSusquehannaId)
                ->where('source_position_id', $duplicateBishopPosId)
                ->where('revoked_at', null)
                ->countAllResults()
        );

        // End the outgoing ordinary on the duplicate diocese (and revoke their grant), then verify merge + reconciliation succeed.
        $db->table('leadership_position')->where('id', $duplicateBishopPosId)->update([
            'active'     => 0,
            'ended_at'   => date('Y-m-d', strtotime('-1 day')),
            'revoked_at' => $now,
        ]);
        $db->table('clergy_access_grant')
            ->where('source_position_id', $duplicateBishopPosId)
            ->update(['revoked_at' => $now]);

        $migration->up();

        $this->assertNull($db->table('diocese')->where('id', $duplicateSusquehannaId)->get()->getRowArray());
        $this->assertSame(1, $db->table('diocese')->countAllResults());
        $this->assertSame(3, (int) $db->table('diocese')->where('id', $susquehannaId)->get()->getRowArray()['province_id']);

        $movedDuplicateParish = $db->table('parish')->where('parish_ueid', '9999-0001')->get()->getRowArray();
        $this->assertIsArray($movedDuplicateParish);
        $this->assertSame($duplicateParishId, (int) $movedDuplicateParish['id']);
        $this->assertSame($susquehannaId, (int) $movedDuplicateParish['diocese_id']);

        $mergedDupProfile = $db->table('profile')->where('user_id', 3002)->get()->getRowArray();
        $this->assertSame(3, (int) $mergedDupProfile['province_id']);
        $this->assertSame($susquehannaId, (int) $mergedDupProfile['diocese_id']);
        $mergedDupReq = $db->table('user_registration_requests')->where('user_id', 3002)->get()->getRowArray();
        $this->assertSame(3, (int) $mergedDupReq['province_id']);
        $this->assertSame($susquehannaId, (int) $mergedDupReq['diocese_id']);
        $mergedAdmin3051Profile = $db->table('profile')->where('user_id', 3051)->get()->getRowArray();
        $this->assertSame(1, (int) $mergedAdmin3051Profile['province_id']);
        $this->assertSame($susquehannaId, (int) $mergedAdmin3051Profile['diocese_id']);

        $mergedDeaneries = $db->table('deanery')->where('diocese_id', $susquehannaId)->orderBy('id', 'ASC')->get()->getResultArray();
        $this->assertCount(3, $mergedDeaneries);
        $this->assertCount(3, array_unique(array_column($mergedDeaneries, 'code')));

        $this->assertSame(1, $db->table('diocese_admin_primary')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(1002, (int) $db->table('diocese_admin_primary')->where('diocese_id', $susquehannaId)->get()->getRowArray()['user_id']);
        $this->assertSame(0, $db->table('diocese_admin_primary')->where('diocese_id', $duplicateSusquehannaId)->countAllResults());
        $this->assertSame(5, $db->table('auth_permissions_users')->where('user_id', 1002)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(0, $db->table('auth_permissions_users')->where('user_id', 2099)->whereIn('permission', $primaryPerms)->countAllResults());
        $this->assertSame(1, $db->table('auth_permissions_users')->where('user_id', 2099)->where('permission', 'diocese.admin')->countAllResults());
        $this->assertSame(2, $db->table('clergy_canonical_status')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(0, $db->table('clergy_canonical_status')->where('diocese_id', $duplicateSusquehannaId)->countAllResults());
        $this->assertSame(3, $db->table('diocese_setting')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(0, $db->table('diocese_setting')->where('diocese_id', $duplicateSusquehannaId)->countAllResults());
        $this->assertSame(
            'Preserved',
            $db->table('diocese_setting')->where('diocese_id', $susquehannaId)->where('key', 'duplicate.only')->get()->getRowArray()['value']
        );

        $this->assertSame(6, $db->table('diocesan_sunday_service_metrics')->where('diocese_id', $susquehannaId)->countAllResults());
        $this->assertSame(0, $db->table('diocesan_sunday_service_metrics')->where('diocese_id', $duplicateSusquehannaId)->countAllResults());

        $mergedJuneMonth = $db->table('diocesan_sunday_monthly_metrics')
            ->where('diocese_id', $susquehannaId)
            ->where('period_month', '2024-06-01')
            ->get()
            ->getRowArray();
        $this->assertSame(4, (int) $mergedJuneMonth['sunday_services_count']);
        $this->assertSame(325, (int) $mergedJuneMonth['sunday_attended_total']);
        $this->assertSame(265, (int) $mergedJuneMonth['sunday_communion_total']);

        $mergedJuneWeek = $db->table('diocesan_sunday_weekly_metrics')
            ->where('diocese_id', $susquehannaId)
            ->where('period_start', '2024-06-03')
            ->get()
            ->getRowArray();
        $this->assertSame(3, (int) $mergedJuneWeek['sunday_services_count']);
        $this->assertSame(245, (int) $mergedJuneWeek['sunday_attended_total']);
        $this->assertSame(195, (int) $mergedJuneWeek['sunday_communion_total']);

        $this->assertSame(0, $this->runVerifyRollupsCommand($db, $susquehannaId));
        $this->assertSame(
            1,
            $db->table('leadership_position')
                ->where('diocese_id', $susquehannaId)
                ->where('role_code', 'diocesan_bishop')
                ->where('active', 1)
                ->where('revoked_at', null)
                ->countAllResults()
        );
    }

    private function runSyncCommand(BaseConnection $db, array $params): int
    {
        $cmd = new class($db, Services::logger(), Services::commands()) extends SyncUeidDirectory {
            public function __construct(
                private readonly BaseConnection $mysqlDb,
                \Psr\Log\LoggerInterface $logger,
                \CodeIgniter\CLI\Commands $commands,
            ) {
                parent::__construct($logger, $commands);
            }

            protected function getConnection(): BaseConnection
            {
                return $this->mysqlDb;
            }
        };

        $exitCode = (int) $cmd->run($params);
        $reportPath = $cmd->getLastReportPath();
        if ($reportPath !== '') {
            $this->generatedReports[] = $reportPath;
        }

        return $exitCode;
    }

    private function runVerifyRollupsCommand(BaseConnection $db, int $dioceseId): int
    {
        $cmd = new class($db, Services::logger(), Services::commands()) extends SyncDiocesanSundayServiceMetrics {
            public function __construct(
                private readonly BaseConnection $mysqlDb,
                \Psr\Log\LoggerInterface $logger,
                \CodeIgniter\CLI\Commands $commands,
            ) {
                parent::__construct($logger, $commands);
            }

            protected function getConnection(): BaseConnection
            {
                return $this->mysqlDb;
            }
        };

        return (int) ($cmd->run(['--verify-rollups', '--diocese=' . $dioceseId]) ?? 0);
    }

    private function getIsolatedMySqlConnection(): BaseConnection
    {
        $db = Database::connect('tests', false);
        if ($db->DBDriver !== 'MySQLi') {
            $db->close();
            $this->markTestSkipped('Susquehanna reunion MySQL rehearsal requires MySQLi fixture');
        }

        $dbName = (string) $db->getDatabase();
        $this->assertStringContainsString(
            'upgrade_test',
            $dbName,
            'Refusing to run destructive upgrade test outside an isolated *upgrade_test* database.'
        );

        $this->mysqlConnection = $db;

        return $db;
    }

    private function createProductionLikeTables(BaseConnection $db): void
    {
        $db->query(
            'CREATE TABLE `province` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `province_number` varchar(10) NOT NULL,
                `name` varchar(150) NOT NULL,
                `sort_order` tinyint unsigned DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `province_number` (`province_number`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `diocese` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `province_id` int unsigned NOT NULL,
                `name` varchar(255) NOT NULL,
                `alias_norm` varchar(255) DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `province_id_name` (`province_id`,`name`),
                KEY `idx_dioceses_province_id` (`province_id`),
                KEY `idx_dioceses_alias_norm` (`alias_norm`),
                CONSTRAINT `fk_diocese_province` FOREIGN KEY (`province_id`) REFERENCES `province` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            "CREATE TABLE `parish` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `name` varchar(255) NOT NULL,
                `parish_ueid` varchar(32) DEFAULT NULL,
                `is_active` tinyint(1) NOT NULL DEFAULT '1',
                `diocese_id` int unsigned DEFAULT NULL,
                `city` varchar(100) DEFAULT NULL,
                `state` varchar(50) DEFAULT NULL,
                `county` varchar(100) DEFAULT NULL,
                `public_token` varchar(64) DEFAULT NULL,
                `congregation_type` varchar(16) NOT NULL DEFAULT 'parish',
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `idx_parish_parish_ueid` (`parish_ueid`),
                UNIQUE KEY `uniq_parish_public_token` (`public_token`),
                KEY `idx_parish_diocese_id` (`diocese_id`),
                CONSTRAINT `fk_parish_diocese` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            "CREATE TABLE `deanery` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `diocese_id` int unsigned NOT NULL,
                `code` varchar(64) NOT NULL,
                `name` varchar(150) NOT NULL,
                `active` tinyint(1) NOT NULL DEFAULT '1',
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_deanery_diocese_code` (`diocese_id`,`code`),
                CONSTRAINT `fk_deanery_diocese` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            'CREATE TABLE `deanery_parish_membership` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `deanery_id` int unsigned NOT NULL,
                `parish_id` int unsigned NOT NULL,
                `started_at` date NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `parish_id_started_at` (`parish_id`,`started_at`),
                CONSTRAINT `fk_dpm_deanery` FOREIGN KEY (`deanery_id`) REFERENCES `deanery` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_dpm_parish` FOREIGN KEY (`parish_id`) REFERENCES `parish` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `diocese_setting` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `diocese_id` int unsigned NOT NULL,
                `key` varchar(255) NOT NULL,
                `value` text NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_diocese_setting_diocese_id_key` (`diocese_id`,`key`),
                CONSTRAINT `diocese_setting_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `diocese_admin_primary` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `diocese_id` int unsigned NOT NULL,
                `user_id` int unsigned NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_diocese_admin_primary` (`diocese_id`),
                CONSTRAINT `fk_dap_diocese` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `province_admin_primary` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `province_id` int unsigned NOT NULL,
                `user_id` int unsigned NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_province_admin_primary` (`province_id`),
                CONSTRAINT `fk_pap_province` FOREIGN KEY (`province_id`) REFERENCES `province` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            "CREATE TABLE `users` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `username` varchar(30) DEFAULT NULL,
                `status` varchar(255) DEFAULT NULL,
                `active` tinyint(1) NOT NULL DEFAULT '0',
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            'CREATE TABLE `auth_groups_users` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `group` varchar(255) NOT NULL,
                `created_at` datetime NOT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `auth_permissions_users` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `permission` varchar(255) NOT NULL,
                `created_at` datetime NOT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `profile` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `province_id` int unsigned DEFAULT NULL,
                `diocese_id` int unsigned DEFAULT NULL,
                `parish_id` int unsigned DEFAULT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `profiles_province_id_foreign` FOREIGN KEY (`province_id`) REFERENCES `province` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
                CONSTRAINT `profiles_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `user_registration_requests` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `province_id` int unsigned NOT NULL,
                `diocese_id` int unsigned DEFAULT NULL,
                `parish_id` int unsigned DEFAULT NULL,
                `status` varchar(32) DEFAULT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `user_registration_requests_province_id_foreign` FOREIGN KEY (`province_id`) REFERENCES `province` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `user_registration_requests_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            "CREATE TABLE `leadership_position` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `scope_type` varchar(16) NOT NULL DEFAULT 'diocese',
                `province_id` int unsigned DEFAULT NULL,
                `diocese_id` int unsigned DEFAULT NULL,
                `role_code` varchar(64) DEFAULT NULL,
                `active` tinyint(1) NOT NULL DEFAULT '1',
                `started_at` date DEFAULT NULL,
                `ended_at` date DEFAULT NULL,
                `approved_at` datetime DEFAULT NULL,
                `revoked_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `leadership_positions_province_id_foreign` FOREIGN KEY (`province_id`) REFERENCES `province` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
                CONSTRAINT `leadership_positions_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            "CREATE TABLE `event_calendar` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `scope_level` varchar(16) NOT NULL DEFAULT 'diocese',
                `diocese_id` int unsigned DEFAULT NULL,
                `name` varchar(150) NOT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `event_calendars_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            "CREATE TABLE `event` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `calendar_id` int unsigned DEFAULT NULL,
                `scope_level` varchar(16) NOT NULL DEFAULT 'diocese',
                `scope_diocese_id` int unsigned DEFAULT NULL,
                `organizer_diocese_id` int unsigned DEFAULT NULL,
                `title` varchar(200) NOT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `fk_events_scope_diocese_id` FOREIGN KEY (`scope_diocese_id`) REFERENCES `diocese` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
                CONSTRAINT `fk_events_organizer_diocese_id` FOREIGN KEY (`organizer_diocese_id`) REFERENCES `diocese` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            'CREATE TABLE `followup_sequence` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `diocese_id` int unsigned DEFAULT NULL,
                `name` varchar(150) NOT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `followup_sequences_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `followup_template` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `diocese_id` int unsigned DEFAULT NULL,
                `name` varchar(150) NOT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `followup_templates_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `liturgical_calendar_entries` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `owner_diocese_id` int unsigned DEFAULT NULL,
                `title` varchar(150) NOT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `fk_liturgical_owner_diocese` FOREIGN KEY (`owner_diocese_id`) REFERENCES `diocese` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `clergy_canonical_status` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `person_id` int unsigned NOT NULL,
                `diocese_id` int unsigned NOT NULL,
                `status_code` varchar(20) NOT NULL,
                `effective_from` date NOT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `fk_ccs_diocese` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `clergy_appointment_request` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `person_id` int unsigned NOT NULL,
                `diocese_id` int unsigned NOT NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `fk_car_diocese` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `clergy_access_grant` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `permission` varchar(100) NOT NULL,
                `scope_type` varchar(16) NOT NULL,
                `scope_id` int unsigned NOT NULL,
                `source_position_id` int unsigned DEFAULT NULL,
                `revoked_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            'CREATE TABLE `clergy_transition_candidate` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `scope_type` varchar(16) DEFAULT NULL,
                `scope_id` int unsigned DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            "CREATE TABLE `parish_report` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `parish_id` int unsigned NOT NULL,
                `report_year` smallint unsigned NOT NULL,
                `report_status` varchar(20) NOT NULL DEFAULT 'draft',
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `parish_id_report_year` (`parish_id`,`report_year`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            "CREATE TABLE `parish_report_signature` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `report_id` int unsigned NOT NULL,
                `revision_number` int unsigned NOT NULL,
                `stage_code` varchar(24) NOT NULL,
                `actor_user_id` int unsigned NOT NULL,
                `source_position_id` int unsigned DEFAULT NULL,
                `source_grant_id` int unsigned DEFAULT NULL,
                `diocese_id` int unsigned NOT NULL,
                `was_delegated` int unsigned NOT NULL DEFAULT '0',
                `snapshot_sha256` varchar(64) NOT NULL,
                `signed_at` datetime NOT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `report_id_revision_number_stage_code` (`report_id`,`revision_number`,`stage_code`),
                CONSTRAINT `parish_report_signature_report_id_foreign` FOREIGN KEY (`report_id`) REFERENCES `parish_report` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            'CREATE TABLE `diocesan_attendance_monthly` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `diocese_id` int unsigned NOT NULL,
                `parish_id` int unsigned DEFAULT NULL,
                `period_month` date NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_da_diocese_parish_month` (`diocese_id`,`parish_id`,`period_month`),
                CONSTRAINT `diocesan_attendance_monthly_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
        );

        $db->query(
            "CREATE TABLE `diocesan_sunday_monthly_metrics` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `diocese_id` int unsigned NOT NULL,
                `period_month` date NOT NULL,
                `sunday_services_count` int unsigned NOT NULL DEFAULT '0',
                `sunday_attended_total` int unsigned NOT NULL DEFAULT '0',
                `sunday_communion_total` int unsigned NOT NULL DEFAULT '0',
                `generated_at` datetime DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_dsmm_diocese_period` (`diocese_id`,`period_month`),
                CONSTRAINT `diocesan_sunday_monthly_metrics_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            "CREATE TABLE `diocesan_sunday_service_metrics` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `diocese_id` int unsigned NOT NULL,
                `parish_id` int unsigned DEFAULT NULL,
                `service_id` int unsigned NOT NULL,
                `service_date` date NOT NULL,
                `present_count` int unsigned NOT NULL DEFAULT '0',
                `communion_count` int unsigned NOT NULL DEFAULT '0',
                `generated_at` datetime DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_dssm_service` (`service_id`),
                CONSTRAINT `diocesan_sunday_service_metrics_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );

        $db->query(
            "CREATE TABLE `diocesan_sunday_weekly_metrics` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `diocese_id` int unsigned NOT NULL,
                `period_start` date NOT NULL,
                `sunday_services_count` int unsigned NOT NULL DEFAULT '0',
                `sunday_attended_total` int unsigned NOT NULL DEFAULT '0',
                `sunday_communion_total` int unsigned NOT NULL DEFAULT '0',
                `generated_at` datetime DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_dswm_diocese_period` (`diocese_id`,`period_start`),
                CONSTRAINT `diocesan_sunday_weekly_metrics_diocese_id_foreign` FOREIGN KEY (`diocese_id`) REFERENCES `diocese` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    }

    private function dropTestTables(BaseConnection $db): void
    {
        $tables = [
            'diocesan_sunday_weekly_metrics',
            'diocesan_sunday_service_metrics',
            'diocesan_sunday_monthly_metrics',
            'diocesan_attendance_monthly',
            'parish_report_signature',
            'parish_report',
            'clergy_transition_candidate',
            'clergy_access_grant',
            'clergy_appointment_request',
            'clergy_canonical_status',
            'liturgical_calendar_entries',
            'followup_template',
            'followup_sequence',
            'event',
            'event_calendar',
            'leadership_position',
            'user_registration_requests',
            'profile',
            'auth_permissions_users',
            'auth_groups_users',
            'users',
            'diocese_admin_primary',
            'province_admin_primary',
            'diocese_setting',
            'deanery_parish_membership',
            'deanery',
            'parish',
            'diocese',
            'province',
        ];

        $db->query('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $db->query("DROP TABLE IF EXISTS `{$table}`");
            }
        } finally {
            $db->query('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function assertDeleteBlocked(BaseConnection $db, string $sql): void
    {
        $thrown = null;
        try {
            $db->query($sql);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(\Throwable::class, $thrown, "Expected FK RESTRICT to block: {$sql}");
        $code = (int) $thrown->getCode();
        if ($code === 0 && $thrown->getPrevious() !== null) {
            $code = (int) $thrown->getPrevious()->getCode();
        }
        if ($code === 0) {
            $code = (int) ($db->error()['code'] ?? 0);
        }
        $this->assertSame(1451, $code);
    }

    private function assertRebuiltSundayRollupTotals(BaseConnection $db, int $susquehannaId): void
    {
        $monthlyRows = $db->table('diocesan_sunday_monthly_metrics')
            ->where('diocese_id', $susquehannaId)
            ->orderBy('period_month', 'ASC')
            ->get()
            ->getResultArray();
        $this->assertCount(3, $monthlyRows);
        $monthlyMap = [];
        foreach ($monthlyRows as $row) {
            $monthlyMap[(string) $row['period_month']] = [
                (int) $row['sunday_services_count'],
                (int) $row['sunday_attended_total'],
                (int) $row['sunday_communion_total'],
            ];
        }
        $this->assertSame([
            '2023-03-01' => [2, 100, 85],
            '2024-06-01' => [3, 300, 245],
            '2026-01-01' => [2, 150, 120],
        ], $monthlyMap);

        $weeklyRows = $db->table('diocesan_sunday_weekly_metrics')
            ->where('diocese_id', $susquehannaId)
            ->orderBy('period_start', 'ASC')
            ->get()
            ->getResultArray();
        $this->assertCount(3, $weeklyRows);
        $weeklyMap = [];
        foreach ($weeklyRows as $row) {
            $weeklyMap[(string) $row['period_start']] = [
                (int) $row['sunday_services_count'],
                (int) $row['sunday_attended_total'],
                (int) $row['sunday_communion_total'],
            ];
        }
        $this->assertSame([
            '2024-06-03' => [2, 220, 175],
            '2024-06-10' => [1, 80, 70],
            '2025-12-29' => [2, 150, 120],
        ], $weeklyMap);
    }
}
