<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\Authenticators\Session as SessionAuthenticator;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * Route-level regression suite verifying that when a parish staff user's
 * home parish moves from Parish A to Parish B while `session('selected_parish_id')`
 * still holds valid Parish A, all Wave 2 migrated models and controllers operate
 * on Parish B and reject Parish A.
 *
 * @internal
 */
final class BaseTenantModelParishMoveRegressionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form']);
        Services::reset(true);
        session()->remove('selected_parish_id');
        session()->remove('default_parish_id');
        $this->ensureFeatureTablesExist();

        $this->withRoutes([
            ['GET', 'volunteers/view/(:num)', '\\Volunteer\\Controllers\\Volunteer::viewTeam/$1', ['filter' => 'permission:volunteer.manage']],
            ['POST', 'volunteers/schedules/store', '\\Volunteer\\Controllers\\Volunteer::storeSchedule', ['filter' => 'permission:volunteer.schedule']],
            ['GET', 'attendance/service/(:num)', '\\Worship\\Controllers\\Attendance::service/$1', ['filter' => 'permission:attendance.mark']],
            ['GET', 'worship-planning/service/(:num)', '\\Worship\\Controllers\\WorshipPlanning::service/$1', ['filter' => 'permission:worship.view']],
            ['POST', 'worship-planning/songs/deactivate/(:num)', '\\Worship\\Controllers\\WorshipPlanning::deactivateSong/$1', ['filter' => 'permission:worship.manage']],
            ['POST', 'events/store', '\\Clergy\\Controllers\\Events::store', ['filter' => 'permission:event.create']],
            ['POST', 'followup-workflow/tasks/complete/(:num)', '\\Clergy\\Controllers\\FollowupTasks::completeCallTask/$1', ['filter' => 'permission:followup.manage']],
            ['GET', 'families/view/(:num)', '\\MemberPortal\\Controllers\\FamiliesPages::view/$1', ['filter' => 'permission:family.view']],
        ]);
    }

    protected function tearDown(): void
    {
        session()->remove('selected_parish_id');
        session()->remove('default_parish_id');
        Services::reset(true);

        parent::tearDown();
    }

    public function testMovedParishStaffOperatesOnParishBDespiteStaleSessionParishA(): void
    {
        $provinceId = $this->insertProvince('Move Province');
        $dioceseId  = $this->insertDiocese($provinceId, 'Move Diocese');
        $parishA    = $this->insertParish($dioceseId, 'Previous Parish A');
        $parishB    = $this->insertParish($dioceseId, 'Current Home Parish B');

        // User was previously in Parish A, now moved to Parish B (affiliation + profile).
        $staffId = $this->insertUser('moved.staff.user');
        $this->insertProfile($staffId, $parishB, $dioceseId, 'Moved', 'Coordinator');
        $this->insertAffiliation($staffId, $parishA, 'member', 0);
        $this->insertAffiliation($staffId, $parishB, 'member', 1);

        $this->injectParishStaffAuth($staffId, [
            'volunteer.manage',
            'volunteer.schedule',
            'attendance.mark',
            'worship.view',
            'worship.manage',
            'event.create',
            'followup.manage',
        ]);

        // Seed Parish A & Parish B teams + team memberships
        $teamA = $this->insertTeam($parishA, 'Choir A');
        $teamB = $this->insertTeam($parishB, 'Choir B');
        $this->insertTeamMember($teamA, $staffId);
        $this->insertTeamMember($teamB, $staffId);

        // Seed Parish A & Parish B services
        $serviceA = $this->insertService($parishA, '2026-12-20');
        $serviceB = $this->insertService($parishB, '2026-12-20');

        // Seed Parish A & Parish B worship songs
        $songA = $this->insertWorshipSong($parishA, 'Hymn A');
        $songB = $this->insertWorshipSong($parishB, 'Hymn B');

        // Seed Parish B event calendar
        $calendarB = $this->insertEventCalendar($parishB, $dioceseId, 'Parish B Calendar');

        // Seed Parish A & Parish B visitors + call tasks
        $visitorA = $this->insertVisitor($parishA, 'Alice', 'VisitorA');
        $visitorB = $this->insertVisitor($parishB, 'Bob', 'VisitorB');
        $taskA    = $this->insertCallTask($parishA, $visitorA, 'Call Alice');
        $taskB    = $this->insertCallTask($parishB, $visitorB, 'Call Bob');

        $staleSession = ['selected_parish_id' => $parishA];

        // 1. Volunteers::viewTeam
        $viewB = $this->withSession($staleSession)
            ->get('volunteers/view/' . $teamB);
        $viewB->assertOK();
        $viewB->assertSee('Choir B');

        $this->withSession($staleSession)
            ->get('volunteers/view/' . $teamA)
            ->assertRedirectTo('/volunteers');

        // 2. VolunteerSchedules::storeSchedule + resolveLinkedService
        $this->withSession($staleSession)
            ->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('volunteers/schedules/store', [
                'team_id'    => $teamB,
                'user_id'    => $staffId,
                'service_id' => $serviceB,
                'status'     => 'scheduled',
            ]);

        $scheduleB = $this->db->table('volunteer_schedule')
            ->where('team_id', $teamB)
            ->where('service_id', $serviceB)
            ->get()
            ->getRowArray();
        $this->assertNotNull($scheduleB, 'Schedule for Parish B should persist despite stale session Parish A');

        $this->withSession($staleSession)
            ->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('volunteers/schedules/store', [
                'team_id'    => $teamA,
                'user_id'    => $staffId,
                'service_id' => $serviceA,
                'status'     => 'scheduled',
            ]);

        $scheduleA = $this->db->table('volunteer_schedule')
            ->where('team_id', $teamA)
            ->get()
            ->getRowArray();
        $this->assertNull($scheduleA, 'Schedule for stale Parish A must be rejected');

        // 3. Attendance::service
        $this->withSession($staleSession)
            ->get('attendance/service/' . $serviceB)
            ->assertRedirectTo('/attendance/manual?service_id=' . $serviceB);

        $this->withSession($staleSession)
            ->get('attendance/service/' . $serviceA)
            ->assertRedirectTo('/services');

        // 4. WorshipPlanning::service + deactivateSong
        $this->withSession($staleSession)
            ->get('worship-planning/service/' . $serviceB)
            ->assertOK();

        $this->withSession($staleSession)
            ->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('worship-planning/songs/deactivate/' . $songB);

        $songBRow = $this->db->table('worship_song')->where('id', $songB)->get()->getRowArray();
        $this->assertSame(0, (int) ($songBRow['is_active'] ?? 1));

        $this->withSession($staleSession)
            ->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('worship-planning/songs/deactivate/' . $songA);

        $songARow = $this->db->table('worship_song')->where('id', $songA)->get()->getRowArray();
        $this->assertSame(1, (int) ($songARow['is_active'] ?? 0), 'Song in stale Parish A must remain active');

        // 5. Events::store with volunteers audience
        $eventResp = $this->withSession($staleSession)
            ->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('events/store', [
                'title'            => 'Parish B Choir Rehearsal',
                'calendar_id'      => $calendarB,
                'status'           => 'published',
                'scope_level'      => 'parish',
                'schedule_mode'    => 'all_day',
                'single_date'      => '2026-12-22',
                'visibility'       => 'volunteers',
                'audience_team_id' => $teamB,
            ]);
        $eventResp->assertRedirectTo('/events');
        $this->assertNull(session('error'), (string) session('error'));

        $eventB = $this->db->table('event')
            ->where('host_parish_id', $parishB)
            ->where('audience_team_id', $teamB)
            ->where('title', 'Parish B Choir Rehearsal')
            ->get()
            ->getRowArray();
        $this->assertNotNull($eventB, 'Event targeting Parish B team should succeed');

        $this->withSession($staleSession)
            ->withHeaders($this->withCsrfHeaders([]))
            ->withBodyFormat('form')
            ->post('events/store', [
                'title'            => 'Rejected Parish A Team Event',
                'calendar_id'      => $calendarB,
                'status'           => 'published',
                'scope_level'      => 'parish',
                'schedule_mode'    => 'all_day',
                'single_date'      => '2026-12-22',
                'visibility'       => 'volunteers',
                'audience_team_id' => $teamA,
            ]);

        $rejectedEvent = $this->db->table('event')
            ->where('title', 'Rejected Parish A Team Event')
            ->get()
            ->getRowArray();
        $this->assertNull($rejectedEvent, 'Event targeting stale Parish A team must be rejected');

        // 6. FollowupTasks::completeCallTask
        $completeB = $this->withSession($staleSession)
            ->withHeaders($this->withCsrfHeaders(['X-Requested-With' => 'XMLHttpRequest']))
            ->withBodyFormat('form')
            ->post('followup-workflow/tasks/complete/' . $taskB, [
                'notes' => 'Spoke with Bob in Parish B',
            ]);
        $completeB->assertOK();

        $taskBRow = $this->db->table('call_task')->where('id', $taskB)->get()->getRowArray();
        $this->assertSame('completed', (string) ($taskBRow['status'] ?? ''));
        $this->assertSame('Spoke with Bob in Parish B', (string) ($taskBRow['notes'] ?? ''));

        $completeA = $this->withSession($staleSession)
            ->withHeaders($this->withCsrfHeaders(['X-Requested-With' => 'XMLHttpRequest']))
            ->withBodyFormat('form')
            ->post('followup-workflow/tasks/complete/' . $taskA, [
                'notes' => 'Should not update Parish A',
            ]);
        $completeA->assertStatus(404);

        $taskARow = $this->db->table('call_task')->where('id', $taskA)->get()->getRowArray();
        $this->assertSame('pending', (string) ($taskARow['status'] ?? ''));
    }

    public function testDetachedParishAdminCannotViewFormerParishFamilyDetails(): void
    {
        $provinceId = $this->insertProvince('Detach Province');
        $dioceseId  = $this->insertDiocese($provinceId, 'Detach Diocese');
        $parishA    = $this->insertParish($dioceseId, 'Former Parish A');
        $parishB    = $this->insertParish($dioceseId, 'Remaining Parish B');

        // Case A: detached primary affiliation (even with legacy is_primary = 1 left on row)
        // and stale profile/session pointing to Parish A while Parish B remains active.
        $staffId = $this->insertUser('detached.family.admin');
        $this->insertProfile($staffId, $parishA, $dioceseId, 'Detached', 'Admin');
        $this->insertAffiliation($staffId, $parishA, 'visitor', 1, date('Y-m-d'));
        $this->insertAffiliation($staffId, $parishB, 'member', 0, null);

        $this->injectParishStaffAuth($staffId, ['family.view']);

        $familyA = $this->insertFamily($parishA, 'Household A');
        $familyB = $this->insertFamily($parishB, 'Household B');

        $staleSession = ['selected_parish_id' => $parishA];

        $this->withSession($staleSession)
            ->get('families/view/' . $familyA)
            ->assertRedirectTo('/families');

        $viewB = $this->withSession($staleSession)
            ->get('families/view/' . $familyB);
        $viewB->assertOK();
        $viewB->assertSee('Household B');

        // Case B: sole parish admin detached via MemberAffiliationService::detachFromParish()
        $soleUserId = $this->insertUser('sole.detached.admin');
        $this->insertProfile($soleUserId, $parishA, $dioceseId, 'Sole', 'Detached');
        $this->db->table('profile')->where('user_id', $soleUserId)->update(['administrative_parish_id' => $parishA]);
        $profileRow = $this->db->table('profile')->where('user_id', $soleUserId)->get()->getRowArray();
        $profileId  = (int) ($profileRow['id'] ?? 0);

        $this->insertAffiliation($soleUserId, $parishA, 'member', 1, null);
        $this->injectParishStaffAuth($soleUserId, ['family.view']);
        $service = new \App\Services\MemberAffiliationService($this->db);
        $this->assertNull($service->detachFromParish($soleUserId, $parishA, $profileId, $provinceId, $dioceseId));

        $detachedRow = $this->db->table('parish_affiliation')
            ->where('linked_user_id', $soleUserId)
            ->where('parish_id', $parishA)
            ->get()
            ->getRowArray();
        $this->assertSame(0, (int) ($detachedRow['is_primary'] ?? -1));
        $this->assertNotNull($detachedRow['end_date'] ?? null);

        $soleResp = $this->withSession($staleSession)
            ->get('families/view/' . $familyA);
        $soleResp->assertRedirect();
        $this->assertStringNotContainsString('Household A', (string) $soleResp->getBody());
    }

    public function testDetachedParishAdminDoesNotInheritAccessViaSecondaryVisitorLink(): void
    {
        $provinceId = $this->insertProvince('Visitor Link Province');
        $dioceseId  = $this->insertDiocese($provinceId, 'Visitor Link Diocese');
        $parishA    = $this->insertParish($dioceseId, 'Former Admin Parish A');
        $parishB    = $this->insertParish($dioceseId, 'Secondary Visitor Parish B');

        $staffId = $this->insertUser('visitor.link.admin');
        $this->insertProfile($staffId, $parishA, $dioceseId, 'Visitor', 'Admin');
        $profileRow = $this->db->table('profile')->where('user_id', $staffId)->get()->getRowArray();
        $profileId  = (int) ($profileRow['id'] ?? 0);

        $this->insertAffiliation($staffId, $parishA, 'member', 1, null);
        $this->insertAffiliation($staffId, $parishB, 'visitor', 0, null);
        $this->injectParishStaffAuth($staffId, ['family.view']);

        $familyB = $this->insertFamily($parishB, 'Household B');

        // Detach the admin from their primary parish A while the self-service
        // secondary visitor affiliation in parish B remains active.
        $service = new \App\Services\MemberAffiliationService($this->db);
        $this->assertNull($service->detachFromParish($staffId, $parishA, $profileId, $provinceId, $dioceseId));

        foreach ([
            [],
            ['selected_parish_id' => $parishA],
            ['selected_parish_id' => $parishB],
        ] as $sessionData) {
            $resp = $this->withSession($sessionData)
                ->get('families/view/' . $familyB);
            $resp->assertRedirect();
            $this->assertStringNotContainsString('Household B', (string) $resp->getBody());
        }

        $this->assertNull(model(\App\Models\FamilyModel::class)->getFamilyWithMembers($familyB));
    }

    private function withCsrfHeaders(array $headers): array
    {
        $headers[csrf_header()] = csrf_hash();

        return $headers;
    }

    private function ensureFeatureTablesExist(): void
    {
        $prefix = $this->db->getPrefix();
        if (! $this->db->tableExists('volunteer_schedule')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'volunteer_schedule (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                team_id INTEGER NOT NULL,
                service_id INTEGER NULL,
                user_id INTEGER NOT NULL,
                service_date TEXT NULL,
                service_time_slot TEXT NULL,
                status TEXT NOT NULL DEFAULT "scheduled",
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (! $this->db->tableExists('event_invitee')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'event_invitee (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        if (! $this->db->tableExists('event_attachment')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'event_attachment (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id INTEGER NOT NULL,
                file_name TEXT NULL,
                file_path TEXT NULL,
                created_at TEXT NULL
            )');
        }

        if (! $this->db->tableExists('worship_song')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'worship_song (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                parish_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                artist TEXT NULL,
                key_signature TEXT NULL,
                tempo TEXT NULL,
                ccli TEXT NULL,
                notes TEXT NULL,
                lyrics TEXT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        if (! $this->db->tableExists('service_worship_item')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'service_worship_item (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                service_id INTEGER NOT NULL,
                parish_id INTEGER NOT NULL,
                song_id INTEGER NULL,
                item_type TEXT NOT NULL DEFAULT "song",
                title TEXT NOT NULL,
                leader_name TEXT NULL,
                notes TEXT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )');
        }

        if (! $this->db->tableExists('family')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'family (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                parish_id INTEGER NOT NULL,
                family_name TEXT NOT NULL,
                head_of_household_id INTEGER NULL,
                address TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }

        if (! $this->db->tableExists('family_member')) {
            $this->db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'family_member (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                family_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                relationship TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL
            )');
        }
    }

    /**
     * @param array<int, string> $permissions
     */
    private function injectParishStaffAuth(int $userId, array $permissions): void
    {
        $fakeUser = new class($userId, $permissions) extends User {
            /**
             * @param array<int, string> $permissions
             */
            public function __construct(private int $testUserId, private array $permissions)
            {
                parent::__construct([
                    'id'       => $testUserId,
                    'username' => 'moved.staff.' . $testUserId,
                    'email'    => 'moved.staff.' . $testUserId . '@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (! in_array($permission, $this->permissions, true)) {
                        return false;
                    }
                }

                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array('parishadmin', $groups, true);
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $testUserId)
            {
                parent::__construct($config);
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): int
            {
                return $this->testUserId;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->fakeUser) extends SessionAuthenticator {
                    public function __construct(private User $fakeUser) {}

                    public function loggedIn(): bool
                    {
                        return true;
                    }

                    public function getUser(): ?User
                    {
                        return $this->fakeUser;
                    }

                    public function check(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }
                };
            }
        };

        Services::injectMock('auth', $auth);
    }

    private function insertProvince(string $name): int
    {
        $this->db->table('province')->insert([
            'name'            => $name,
            'province_number' => '1',
            'created_at'      => date('Y-m-d H:i:s'),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDiocese(int $provinceId, string $name): int
    {
        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name'        => $name,
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertParish(int $dioceseId, string $name): int
    {
        $this->db->table('parish')->insert([
            'diocese_id' => $dioceseId,
            'name'       => $name,
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertUser(string $username): int
    {
        $this->db->table('users')->insert([
            'username'   => $username,
            'active'     => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertProfile(int $userId, int $parishId, int $dioceseId, string $first, string $last): void
    {
        $this->db->table('profile')->insert([
            'user_id'    => $userId,
            'parish_id'  => $parishId,
            'diocese_id' => $dioceseId,
            'first_name' => $first,
            'last_name'  => $last,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertAffiliation(int $userId, int $parishId, string $status, int $isPrimary, ?string $endDate = null): void
    {
        $this->db->table('person')->insert([
            'first_name' => 'Staff',
            'last_name'  => 'User',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $personId = (int) $this->db->insertID();

        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => $parishId,
            'person_id'         => $personId,
            'linked_user_id'    => $userId,
            'membership_status' => $status,
            'is_primary'        => $isPrimary,
            'end_date'          => $endDate,
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertFamily(int $parishId, string $familyName): int
    {
        $this->db->table('family')->insert([
            'parish_id'   => $parishId,
            'family_name' => $familyName,
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertTeam(int $parishId, string $name): int
    {
        $this->db->table('team')->insert([
            'parish_id'  => $parishId,
            'name'       => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertTeamMember(int $teamId, int $userId): void
    {
        $this->db->table('team_member')->insert([
            'team_id'    => $teamId,
            'user_id'    => $userId,
            'role'       => 'member',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertService(int $parishId, string $date): int
    {
        $this->db->table('service')->insert([
            'parish_id'    => $parishId,
            'service_date' => $date,
            'service'      => 'Holy Eucharist',
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertWorshipSong(int $parishId, string $title): int
    {
        $this->db->table('worship_song')->insert([
            'parish_id'  => $parishId,
            'title'      => $title,
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertEventCalendar(int $parishId, int $dioceseId, string $name): int
    {
        $this->db->table('event_calendar')->insert([
            'parish_id'   => $parishId,
            'diocese_id'  => $dioceseId,
            'scope_level' => 'parish',
            'name'        => $name,
            'is_active'   => 1,
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertVisitor(int $parishId, string $first, string $last): int
    {
        $this->db->table('person')->insert([
            'first_name' => $first,
            'last_name'  => $last,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $personId = (int) $this->db->insertID();

        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => $parishId,
            'person_id'         => $personId,
            'membership_status' => 'visitor',
            'is_primary'        => 1,
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        return $personId;
    }

    private function insertCallTask(int $parishId, int $personId, string $title): int
    {
        $this->db->table('call_task')->insert([
            'parish_id'      => $parishId,
            'person_id'      => $personId,
            'task_type'      => 'call',
            'title'          => $title,
            'status'         => 'pending',
            'scheduled_date' => date('Y-m-d'),
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }
}
