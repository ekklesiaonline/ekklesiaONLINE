<?php

use App\Services\PersonConversionService;
use App\Services\VisitorDirectoryService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Phase 3: consolidated visitor→member promotion.
 *
 * PersonConversionService::convertToMember() is the single conversion path:
 * it transitions the affiliation through the pathway, marks conversion
 * bookkeeping, and skips pending follow-ups. The retired surface —
 * the mutating GET convertToMember route, the visitor_data flashdata
 * handoff into Members::create, and recordManualConversion() — is gone.
 * VisitorDirectoryService::delete refuses converted/register rows.
 *
 * @internal
 */
final class VisitorConversionPrefillTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        CanonicalTestSchema::ensure($this->db);
        foreach ([
            'parish_affiliation',
            'person_status_history',
            'person',
            'person_visit',
            'followup_log',
            'call_task',
            'user_person',
            'profile',
            'users',
            'auth_identities',
            'auth_groups_users',
            'parish',
        ] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }

        session()->set('selected_parish_id', 301);
        $this->seedParish(301);
    }

    private function seedParish(int $parishId): void
    {
        $this->db->table('parish')->insert([
            'id'         => $parishId,
            'name'       => 'Test Parish ' . $parishId,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function testConvertToMemberMarksVisitorConverted(): void
    {
        $personId = $this->insertVisitorPerson(301);

        $ok = PersonConversionService::convertToMember($personId, 301, null, null, null, 7);

        $this->assertTrue($ok);

        $row = $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->where('parish_id', 301)
            ->get()
            ->getRowArray();

        $this->assertSame('member', $row['membership_status']);
        $this->assertSame(1, (int) $row['followed_up']);
        $this->assertNotNull($row['converted_to_member_at']);
        $this->assertSame(7, (int) $row['converted_by_user_id']);
    }

    public function testConvertToMemberSkipsPendingFollowups(): void
    {
        $personId  = $this->insertVisitorPerson(301);
        $pendingId = $this->insertFollowup($personId, 'pending');
        $doneId    = $this->insertFollowup($personId, 'sent');
        $otherId   = $this->insertFollowup($this->insertVisitorPerson(301), 'pending');

        $this->assertTrue(PersonConversionService::convertToMember($personId, 301, null, null, null, 7));

        $pending = $this->db->table('followup_log')->where('id', $pendingId)->get()->getRowArray();
        $done    = $this->db->table('followup_log')->where('id', $doneId)->get()->getRowArray();
        $other   = $this->db->table('followup_log')->where('id', $otherId)->get()->getRowArray();

        $this->assertSame('skipped', $pending['status']);
        $this->assertSame('sent', $done['status']);
        $this->assertSame('pending', $other['status']);
    }

    public function testConvertToMemberCancelsAllPendingTasksOnlyInParish(): void
    {
        $personId = $this->insertVisitorPerson(301);
        $sentLogId = $this->insertFollowup($personId, 'sent');
        $now = date('Y-m-d H:i:s');

        $taskIds = [];
        foreach ([
            ['log_id' => $sentLogId, 'parish_id' => 301, 'status' => 'pending'],
            ['log_id' => null, 'parish_id' => 301, 'status' => 'pending'],
            ['log_id' => $sentLogId, 'parish_id' => 302, 'status' => 'pending'],
            ['log_id' => $sentLogId, 'parish_id' => 301, 'status' => 'completed'],
        ] as $task) {
            $this->db->table('call_task')->insert(array_merge([
                'person_id'      => $personId,
                'task_type'      => 'call',
                'scheduled_date' => date('Y-m-d'),
                'created_at'     => $now,
                'updated_at'     => $now,
            ], $task));
            $taskIds[] = (int) $this->db->insertID();
        }

        $this->assertTrue(PersonConversionService::convertToMember($personId, 301, null, null, null, 7));

        $statuses = [];
        foreach ($taskIds as $taskId) {
            $statuses[] = $this->db->table('call_task')->where('id', $taskId)->get()->getRowArray()['status'];
        }

        $this->assertSame(['cancelled', 'cancelled', 'pending', 'completed'], $statuses);
        $this->assertSame('sent', $this->db->table('followup_log')->where('id', $sentLogId)->get()->getRowArray()['status']);
    }

    public function testConvertToMemberRecordsPathwayHistory(): void
    {
        $personId = $this->insertVisitorPerson(301);

        $this->assertTrue(PersonConversionService::convertToMember($personId, 301, null, null, null, 7));

        $history = $this->db->table('person_status_history')
            ->where('person_id', $personId)
            ->where('status_type', 'affiliation')
            ->get()
            ->getResultArray();

        $this->assertCount(1, $history);
        $this->assertSame('visitor', $history[0]['from_status']);
        $this->assertSame('member', $history[0]['to_status']);
    }

    public function testDeleteRefusesConvertedRow(): void
    {
        $personId = $this->insertVisitorPerson(301);
        $this->assertTrue(PersonConversionService::convertToMember($personId, 301, null, null, null, 7));

        $directory = new VisitorDirectoryService();
        $this->assertFalse($directory->delete($personId, 301));

        $row = $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->get()
            ->getRowArray();
        $this->assertNull($row['deleted_at']);
    }

    public function testDeleteRefusesRegisterMemberRow(): void
    {
        $personId = $this->insertVisitorPerson(301, 'member');

        $directory = new VisitorDirectoryService();
        $this->assertFalse($directory->delete($personId, 301));
    }

    public function testDeleteStillWorksForPlainVisitor(): void
    {
        $personId = $this->insertVisitorPerson(301);

        $directory = new VisitorDirectoryService();
        $this->assertTrue($directory->delete($personId, 301));

        $row = $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->get()
            ->getRowArray();
        $this->assertNotNull($row['deleted_at']);
    }

    public function testConvertToMemberLinksExistingUser(): void
    {
        $personId = $this->insertVisitorPerson(301);
        $userId   = $this->insertLinkedUser(301);

        $this->assertTrue(PersonConversionService::convertToMember($personId, 301, $userId, null, null, 7));

        $row = $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->where('parish_id', 301)
            ->get()
            ->getRowArray();

        $this->assertSame('member', $row['membership_status']);
        $this->assertSame($userId, (int) $row['linked_user_id']);

        $this->assertSame(1, $this->db->table('user_person')
            ->where('user_id', $userId)
            ->where('person_id', $personId)
            ->countAllResults());
    }

    public function testConvertToMemberCreatesPortalAccount(): void
    {
        $personId = $this->insertVisitorPerson(301);

        $this->assertTrue(PersonConversionService::convertToMember(
            $personId, 301, null, 'new.member@example.com', 'Str0ng!Pass', 7
        ));

        $affiliation = $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->where('parish_id', 301)
            ->get()
            ->getRowArray();

        $this->assertSame('member', $affiliation['membership_status']);
        $this->assertGreaterThan(0, (int) $affiliation['linked_user_id']);

        $userId = (int) $affiliation['linked_user_id'];

        $this->assertSame(1, $this->db->table('auth_identities')
            ->where('user_id', $userId)
            ->where('type', 'email_password')
            ->where('secret', 'new.member@example.com')
            ->countAllResults());

        $this->assertSame(1, $this->db->table('auth_groups_users')
            ->where('user_id', $userId)
            ->where('group', 'member')
            ->countAllResults());

        $this->assertSame(1, $this->db->table('profile')
            ->where('user_id', $userId)
            ->where('person_id', $personId)
            ->countAllResults());
    }

    public function testLinkToUserUpdatesExistingProfileWithoutViolatingUniqueConstraint(): void
    {
        $personId = $this->insertVisitorPerson(301);

        // Pre-create user and existing profile without person_id
        $this->db->table('users')->insert([
            'username'   => 'unlinked_user',
            'active'     => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $userId = (int) $this->db->insertID();

        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'person_id'     => null,
            'parish_id'     => 301,
            'first_name'    => 'Unlinked',
            'last_name'     => 'User',
            'portal_access' => 'disabled',
            'created_at'    => date('Y-m-d H:i:s'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);

        $service = new PersonConversionService();
        $ref = new \ReflectionClass($service);
        $method = $ref->getMethod('linkToUser');

        $person = $this->db->table('person')->where('id', $personId)->get()->getRowArray();
        $method->invoke(null, $userId, $personId, 301, $person, date('Y-m-d H:i:s'));

        // Verify profile was updated in place, person_id linked, portal_access enabled, and no duplicate profiles created
        $profiles = $this->db->table('profile')->where('user_id', $userId)->get()->getResultArray();
        $this->assertCount(1, $profiles);
        $this->assertSame($personId, (int) $profiles[0]['person_id']);
        $this->assertSame('enabled', $profiles[0]['portal_access']);
    }

    /**
     * Wiring contract: the consolidated POST promote/revert endpoints exist,
     * and the retired GET mutation + flashdata handoff are gone.
     */
    public function testPromoteEndpointContract(): void
    {
        $visitors = (string) file_get_contents(ROOTPATH . 'Clergy/Controllers/VisitorLifecycle.php');
        $members  = (string) file_get_contents(ROOTPATH . 'Clergy/Controllers/Members.php');
        $view     = (string) file_get_contents(ROOTPATH . 'Clergy/Views/Members/create.php');
        $routes   = (string) file_get_contents(ROOTPATH . 'Clergy/Config/Routes.php');

        $this->assertStringContainsString('promote/(:num)', $routes);
        $this->assertStringContainsString('revert-conversion/(:num)', $routes);
        $this->assertStringNotContainsString('get(\'convertToMember', $routes);
        $this->assertStringNotContainsString('get(\'create-account', $routes);

        $this->assertStringContainsString('function promote(', $visitors);
        $this->assertStringContainsString('function revertConversion(', $visitors);
        $this->assertStringNotContainsString('function convertToMember(', $visitors);
        $this->assertStringNotContainsString('function createAccountFromVisitor(', $visitors);

        $this->assertStringNotContainsString("session('visitor_data')", $members);
        $this->assertStringNotContainsString("getPost('visitor_id')", $members);
        $this->assertStringNotContainsString('name="visitor_id"', $view);
    }

    public function testConvertAndRevertSucceedForSecondaryParishWhenSessionDiffers(): void
    {
        $this->seedParish(302);
        $personId = $this->insertVisitorPerson(302);

        // Session selected_parish_id remains 301 from setUp(), while target is in 302.
        $this->assertTrue(PersonConversionService::convertToMember($personId, 302, null, null, null, 7));

        $convertedRow = $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->where('parish_id', 302)
            ->get()
            ->getRowArray();
        $this->assertSame('member', $convertedRow['membership_status']);
        $this->assertNotNull($convertedRow['converted_to_member_at']);

        $directory = new VisitorDirectoryService();
        $this->assertTrue($directory->revertConversion($personId, 302, 7));

        $revertedRow = $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->where('parish_id', 302)
            ->get()
            ->getRowArray();
        $this->assertSame('visitor', $revertedRow['membership_status']);
        $this->assertNull($revertedRow['converted_to_member_at']);
        $this->assertNull($revertedRow['converted_by_user_id']);

        // Missing affiliation in parish 301 returns false rather than silently succeeding.
        $this->assertFalse($directory->revertConversion($personId, 301, 7));
    }

    public function testClearConversionMarkersNeverErasesActiveMemberAndRevertRepairsStaleVisitor(): void
    {
        $personId = $this->insertVisitorPerson(301);
        $this->assertTrue(PersonConversionService::convertToMember($personId, 301, null, null, null, 7));

        $memberRow = $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->where('parish_id', 301)
            ->get()
            ->getRowArray();
        $affiliationId = (int) $memberRow['id'];
        $this->assertNotNull($memberRow['converted_to_member_at']);

        // Late post-commit cleanup must not erase markers on a newly promoted member.
        PersonConversionService::clearVisitorConversionMarkers($affiliationId, 301);

        $afterLateClear = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('member', $afterLateClear['membership_status']);
        $this->assertNotNull($afterLateClear['converted_to_member_at']);
        $this->assertSame(7, (int) $afterLateClear['converted_by_user_id']);

        $directory = new VisitorDirectoryService();
        $this->assertNotNull($directory->findByPerson($personId, 301));

        // Stale conversion markers on an already-visitor row are still repaired by revertConversion().
        $staleVisitorId = $this->insertVisitorPerson(301, 'visitor');
        $this->db->table('parish_affiliation')
            ->where('person_id', $staleVisitorId)
            ->where('parish_id', 301)
            ->update([
                'converted_to_member_at' => date('Y-m-d H:i:s'),
                'converted_by_user_id'   => 7,
            ]);

        $this->assertTrue($directory->revertConversion($staleVisitorId, 301, 9));

        $repairedRow = $this->db->table('parish_affiliation')
            ->where('person_id', $staleVisitorId)
            ->where('parish_id', 301)
            ->get()
            ->getRowArray();
        $this->assertSame('visitor', $repairedRow['membership_status']);
        $this->assertNull($repairedRow['converted_to_member_at']);
        $this->assertNull($repairedRow['converted_by_user_id']);
    }

    public function testRevertConversionClearsStaleMarkersOnRegularAttenderInSingleCall(): void
    {
        $personId = $this->insertVisitorPerson(301, 'regular_attender');
        $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->where('parish_id', 301)
            ->update([
                'converted_to_member_at' => date('Y-m-d H:i:s'),
                'converted_by_user_id'   => 7,
            ]);

        $directory = new VisitorDirectoryService();
        $this->assertTrue($directory->revertConversion($personId, 301, 9));

        $row = $this->db->table('parish_affiliation')
            ->where('person_id', $personId)
            ->where('parish_id', 301)
            ->get()
            ->getRowArray();
        $this->assertSame('visitor', $row['membership_status']);
        $this->assertNull($row['converted_to_member_at']);
        $this->assertNull($row['converted_by_user_id']);
    }

    private function insertVisitorPerson(int $parishId, string $status = 'visitor'): int
    {
        $this->db->table('person')->insert([
            'first_name' => 'Ana',
            'last_name'  => 'Perez',
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $personId = (int) $this->db->insertID();

        $this->db->table('parish_affiliation')->insert([
            'person_id'        => $personId,
            'parish_id'        => $parishId,
            'membership_status'=> $status,
            'followed_up'      => 0,
            'created_at'       => date('Y-m-d H:i:s'),
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);

        return $personId;
    }

    private function insertLinkedUser(int $parishId): int
    {
        $this->db->table('users')->insert([
            'username'   => 'linked_user_' . bin2hex(random_bytes(3)),
            'active'     => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $userId = (int) $this->db->insertID();

        // A parish affiliation makes the account linkable in-scope.
        $this->db->table('person')->insert([
            'first_name' => 'Linked',
            'last_name'  => 'User',
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $linkedPersonId = (int) $this->db->insertID();

        $this->db->table('parish_affiliation')->insert([
            'person_id'         => $linkedPersonId,
            'parish_id'         => $parishId,
            'linked_user_id'    => $userId,
            'membership_status' => 'visitor',
            'followed_up'       => 0,
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        return $userId;
    }

    private function insertFollowup(int $personId, string $status): int
    {
        $this->db->table('followup_log')->insert([
            'person_id'      => $personId,
            'parish_id'      => 301,
            'action_type'    => 'call',
            'status'         => $status,
            'scheduled_date' => date('Y-m-d'),
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }
}
