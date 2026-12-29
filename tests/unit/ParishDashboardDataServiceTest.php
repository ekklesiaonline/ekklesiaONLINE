<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\CallTaskModel;
use App\Services\ParishDashboardDataService;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\AuthGroups;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * @internal
 */
final class ParishDashboardDataServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        CanonicalTestSchema::ensure($this->db);
        foreach ([
            'province',
            'diocese',
            'parish',
            'users',
            'auth_groups_users',
            'profile',
            'parish_affiliation',
        ] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }
    }

    public function testCountBirthdaysExcludesDioceseAdmin(): void
    {
        $this->db->table('parish')->insert([
            'id'          => 1,
            'name'        => 'Test Parish',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        $this->db->table('users')->insert(['id' => 10, 'username' => 'member1', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('users')->insert(['id' => 20, 'username' => 'diocese_admin', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);

        $today = new \DateTimeImmutable('now');
        $birthDate = '1990-' . $today->format('m-d');

        // Ordinary member
        $this->db->table('profile')->insert([
            'user_id'    => 10,
            'parish_id'  => 1,
            'first_name' => 'Ordinary',
            'last_name'  => 'Member',
            'birth_date' => $birthDate,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => 1,
            'linked_user_id'    => 10,
            'membership_status' => 'member',
            'created_at'        => date('Y-m-d H:i:s'),
        ]);

        // Diocese Admin
        $this->db->table('profile')->insert([
            'user_id'    => 20,
            'parish_id'  => 1,
            'first_name' => 'Diocese',
            'last_name'  => 'Admin',
            'birth_date' => $birthDate,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => 1,
            'linked_user_id'    => 20,
            'membership_status' => 'member',
            'created_at'        => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => 20,
            'group'      => AuthGroups::DIOCESE_ADMIN,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $service = new ParishDashboardDataService();
        $ref = new \ReflectionClass($service);
        $method = $ref->getMethod('countBirthdaysThisWeek');

        $weekStart = $today->modify('monday this week')->setTime(0, 0, 0);
        $weekEnd = $weekStart->modify('+6 days')->setTime(23, 59, 59);

        $count = $method->invoke($service, $this->db, 1, $weekStart, $weekEnd);

        // Only user 10 should be counted; dioceseadmin user 20 should be excluded!
        $this->assertSame(1, $count);
    }

    public function testCountBirthdaysHandlesYearBoundary(): void
    {
        $this->db->table('parish')->insert([
            'id' => 1,
            'name' => 'Test Parish',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        foreach ([10 => '1990-12-31', 20 => '1990-01-02', 30 => '1990-02-01'] as $userId => $birthDate) {
            $this->db->table('users')->insert([
                'id' => $userId,
                'username' => 'member' . $userId,
                'active' => 1,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $this->db->table('profile')->insert([
                'user_id' => $userId,
                'parish_id' => 1,
                'first_name' => 'Member',
                'last_name' => (string) $userId,
                'birth_date' => $birthDate,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $this->db->table('parish_affiliation')->insert([
                'parish_id' => 1,
                'linked_user_id' => $userId,
                'membership_status' => 'member',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $service = new ParishDashboardDataService();
        $method = (new \ReflectionClass($service))->getMethod('countBirthdaysThisWeek');

        $count = $method->invoke(
            $service,
            $this->db,
            1,
            new \DateTimeImmutable('2025-12-29 00:00:00'),
            new \DateTimeImmutable('2026-01-04 23:59:59')
        );

        $this->assertSame(2, $count);
    }

    public function testCallTaskModelDueTodayQueriesScopeToParishAndDate(): void
    {
        CanonicalTestSchema::reset($this->db, 'person');
        CanonicalTestSchema::reset($this->db, 'call_task');

        $now = date('Y-m-d H:i:s');
        $this->db->table('parish')->insert(['id' => 1, 'name' => 'Parish One', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->table('parish')->insert(['id' => 2, 'name' => 'Parish Two', 'created_at' => $now, 'updated_at' => $now]);

        foreach ([101 => ['Doris', 'Almonte', 1], 102 => ['Roberto', 'Santana', 1], 103 => ['Future', 'Visitor', 1], 201 => ['Other', 'Parish', 2]] as $pid => [$first, $last, $parishId]) {
            $this->db->table('person')->insert([
                'id'         => $pid,
                'first_name' => $first,
                'last_name'  => $last,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->db->table('parish_affiliation')->insert([
                'parish_id'         => $parishId,
                'person_id'         => $pid,
                'membership_status' => 'visitor',
                'created_at'        => $now,
            ]);
        }

        $today     = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $tomorrow  = date('Y-m-d', strtotime('+1 day'));

        // Due yesterday (included)
        $this->db->table('call_task')->insert([
            'parish_id'      => 1,
            'person_id'      => 101,
            'task_type'      => 'call',
            'title'          => 'Overdue welcome call',
            'status'         => 'pending',
            'scheduled_date' => $yesterday,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        // Due today (included)
        $this->db->table('call_task')->insert([
            'parish_id'      => 1,
            'person_id'      => 102,
            'task_type'      => 'call',
            'title'          => 'Hospital check-in',
            'status'         => 'pending',
            'scheduled_date' => $today,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        // Due tomorrow (excluded from due-today)
        $this->db->table('call_task')->insert([
            'parish_id'      => 1,
            'person_id'      => 103,
            'task_type'      => 'call',
            'title'          => 'Future call',
            'status'         => 'pending',
            'scheduled_date' => $tomorrow,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        // Other parish (excluded)
        $this->db->table('call_task')->insert([
            'parish_id'      => 2,
            'person_id'      => 201,
            'task_type'      => 'call',
            'title'          => 'Other parish call',
            'status'         => 'pending',
            'scheduled_date' => $today,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        $model = new CallTaskModel();
        $this->assertSame(2, $model->countDueToday(1, 'call'));

        $dueTasks = $model->getDueTodayForParish(1, 5, 'call');
        $this->assertCount(2, $dueTasks);
        $this->assertSame('Doris', $dueTasks[0]['first_name']);
        $this->assertSame('Roberto', $dueTasks[1]['first_name']);

        // Removed/soft-deleted visitor with an unfinished dispatched call must be excluded
        $this->db->table('person')->insert([
            'id'         => 104,
            'first_name' => 'Removed',
            'last_name'  => 'Visitor',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => 1,
            'person_id'         => 104,
            'membership_status' => 'visitor',
            'deleted_at'        => $now,
            'created_at'        => $now,
        ]);
        $this->db->table('call_task')->insert([
            'parish_id'      => 1,
            'person_id'      => 104,
            'task_type'      => 'call',
            'title'          => 'Stale call for removed visitor',
            'status'         => 'pending',
            'scheduled_date' => $yesterday,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        // Overdue manual tasks must not crowd out phone calls when taskType='call'
        for ($i = 1; $i <= 5; $i++) {
            $this->db->table('call_task')->insert([
                'parish_id'      => 1,
                'person_id'      => 101,
                'task_type'      => 'manual',
                'title'          => 'Manual social invite #' . $i,
                'status'         => 'pending',
                'scheduled_date' => $yesterday,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
        }

        $this->assertSame(2, $model->countDueToday(1, 'call'));
        $filteredCalls = $model->getDueTodayForParish(1, 5, 'call');
        $this->assertCount(2, $filteredCalls);
        $this->assertSame('Doris', $filteredCalls[0]['first_name']);
        $this->assertSame('Roberto', $filteredCalls[1]['first_name']);
    }

    public function testParishDashboardViewRendersRefinedVariantAOrderAndBootstrapCompliance(): void
    {
        helper('auth');
        Services::reset(true);

        $user = new class extends User {
            public function can(string ...$permissions): bool
            {
                return true;
            }
        };
        $user->id       = 1;
        $user->username = 'parishadmin';

        $auth = new class ($user) extends Auth {
            public function __construct(private User $mockUser)
            {
                parent::__construct(config('Auth'));
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function user(): ?User
            {
                return $this->mockUser;
            }

            public function id(): ?int
            {
                return (int) $this->mockUser->id;
            }
        };
        Services::injectMock('auth', $auth);

        $html = view('Parish\Views\Dashboard\index', [
            'title'                                => 'Parish Dashboard',
            'page_title'                           => 'Parish Dashboard',
            'total_people'                         => 412,
            'total_members'                        => 286,
            'active_members'                       => 286,
            'good_standing_members'                => 214,
            'leadership_members'                   => 18,
            'total_visitors'                       => 11,
            'total_families'                       => 148,
            'birthdays_this_week'                  => 7,
            'pending_visitor_followups'            => 11,
            'done_followups_this_month_admins'     => 19,
            'default_followup_sequence_missing'    => false,
            'events_this_month'                    => 9,
            'can_moderate_registrations'           => true,
            'pending_registrations_count'          => 1,
            'pending_registrations'                => [
                [
                    'id'                   => 99,
                    'first_name'           => 'Mateo',
                    'last_name'            => 'Valdez',
                    'requested_role'       => 'member',
                    'profile_completed_at' => '2026-12-27 10:00:00',
                ],
            ],
            'can_view_followup'                    => true,
            'pending_call_tasks_today_count'       => 1,
            'pending_call_tasks_today'             => [
                [
                    'id'             => 55,
                    'first_name'     => 'Doris',
                    'last_name'      => 'Almonte',
                    'title'          => 'First-time visitor call',
                    'scheduled_date' => date('Y-m-d'),
                ],
            ],
            'recent_services'                      => [
                [
                    'service_date'       => '2026-12-24',
                    'service'            => 'Christmas Eve Holy Eucharist II',
                    'total_attended'     => 198,
                    'total_communicants' => 176,
                ],
            ],
            'sunday_attendance_labels'             => ['Dec 21'],
            'sunday_attendance_averages'           => [142.0],
            'communion_attendance_averages'        => [128.0],
            'sunday_attendance_has_data'           => true,
        ]);

        // Verify refined Variant A order: 6 KPI tiles -> Worship + Services -> 3 bottom sections
        $posKpis     = strpos($html, '412');
        $posWorship  = strpos($html, 'id="parishAttendanceChart"');
        $posServices = strpos($html, 'Christmas Eve Holy Eucharist II');
        $posRegs     = strpos($html, 'Mateo Valdez');
        $posCalls    = strpos($html, 'Doris Almonte');
        $posFollowup = strpos($html, 'id="followupStatsSection"');

        $this->assertNotFalse($posKpis);
        $this->assertNotFalse($posWorship);
        $this->assertNotFalse($posServices);
        $this->assertNotFalse($posRegs);
        $this->assertNotFalse($posCalls);
        $this->assertNotFalse($posFollowup);

        $this->assertLessThan($posWorship, $posKpis);
        $this->assertLessThan($posServices, $posWorship);
        $this->assertLessThan($posRegs, $posServices);
        $this->assertLessThan($posCalls, $posRegs);
        $this->assertLessThan($posFollowup, $posCalls);

        // Verify Bootstrap 5 + views.md + dark/light theme compliance on the dashboard content
        $contentStart = strpos($html, '<!-- Top 6 Congregation KPI Tiles -->');
        $contentEnd   = strpos($html, '<!-- Bootstrap 5 JS Bundle -->');
        $this->assertNotFalse($contentStart);
        $this->assertNotFalse($contentEnd);
        $dashboardContent = substr($html, $contentStart, $contentEnd - $contentStart);

        $this->assertStringNotContainsString('style="', $dashboardContent);
        $this->assertStringNotContainsString('table-light', $dashboardContent);
        $this->assertStringNotContainsString('table-dark', $dashboardContent);
        $this->assertStringNotContainsString('bg-white', $dashboardContent);
        $this->assertStringNotContainsString('alert-light', $dashboardContent);
        $this->assertStringNotContainsString('badge bg-', $dashboardContent);
        $this->assertStringContainsString('followup-workflow/tasks?status=pending&type=call', $dashboardContent);
        $this->assertStringContainsString('id="newVisitorsPerWeekChart"', $html);

        Services::reset(true);
    }
}
