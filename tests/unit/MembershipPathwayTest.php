<?php

use App\Services\MembershipPathwayService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * T3.3: membership pathway transitions.
 *
 * Affiliation status changes go through MembershipPathwayService so the
 * canonical status vocabulary, is_member / end_date
 * consistency, person_status_history audit rows (keyed by person_id), and
 * terminal-status reason requirements are enforced in one place.
 *
 * @internal
 */
final class MembershipPathwayTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private MembershipPathwayService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new MembershipPathwayService();
        $this->seedParish(301);
        session()->set('selected_parish_id', 301);
    }

    public function testClassifyForwardAndBackward(): void
    {
        $this->assertSame(MembershipPathwayService::MOVE_FORWARD, $this->service->classify('visitor', 'member'));
        $this->assertSame(MembershipPathwayService::MOVE_FORWARD, $this->service->classify('visitor', 'regular_attender'));
        $this->assertSame(MembershipPathwayService::MOVE_BACKWARD, $this->service->classify('member', 'visitor'));
        $this->assertSame(MembershipPathwayService::MOVE_BACKWARD, $this->service->classify('member', 'regular_attender'));
    }

    public function testClassifyLifecycleMoves(): void
    {
        $this->assertSame(MembershipPathwayService::MOVE_DEACTIVATION, $this->service->classify('member', 'inactive'));
        $this->assertSame(MembershipPathwayService::MOVE_REACTIVATION, $this->service->classify('inactive', 'member'));
        $this->assertSame(MembershipPathwayService::MOVE_TERMINAL, $this->service->classify('member', 'deceased'));
        $this->assertSame(MembershipPathwayService::MOVE_TERMINAL, $this->service->classify('visitor', 'transferred'));
        $this->assertSame(MembershipPathwayService::MOVE_CORRECTION, $this->service->classify('deceased', 'member'));
        $this->assertSame(MembershipPathwayService::MOVE_NONE, $this->service->classify('member', 'member'));
    }

    public function testRequiresReasonOnlyAcrossTerminalBoundary(): void
    {
        $this->assertTrue($this->service->requiresReason('member', 'deceased'));
        $this->assertTrue($this->service->requiresReason('visitor', 'transferred'));
        $this->assertTrue($this->service->requiresReason('deceased', 'member'));
        $this->assertFalse($this->service->requiresReason('visitor', 'member'));
        $this->assertFalse($this->service->requiresReason('member', 'inactive'));
        $this->assertFalse($this->service->requiresReason('member', 'member'));
    }

    public function testAllowedTransitionsExcludesCurrentStatus(): void
    {
        $targets = $this->service->allowedTransitions('member');

        $this->assertNotContains('member', $targets);
        $this->assertContains('regular_attender', $targets);
        $this->assertContains('inactive', $targets);
        $this->assertContains('deceased', $targets);
    }

    public function testTransitionUpdatesAffiliationAndRecordsHistoryUnderPersonId(): void
    {
        $affiliationId = $this->insertAffiliation(501, 9001, 'visitor');

        $result = $this->service->transitionForUser(501, 301, 'member', 77, 'Completed new member class');

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(MembershipPathwayService::MOVE_FORWARD, $result['classification']);

        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('member', $row['membership_status']);
        $this->assertSame(1, (int) $row['is_member']);

        $history = $this->db->table('person_status_history')
            ->where('person_id', 9001)
            ->where('status_type', 'affiliation')
            ->get()
            ->getResultArray();

        $this->assertCount(1, $history);
        $this->assertSame('visitor', $history[0]['from_status']);
        $this->assertSame('member', $history[0]['to_status']);
        $this->assertSame(301, (int) $history[0]['parish_id']);
        $this->assertSame(77, (int) $history[0]['changed_by']);
        $this->assertSame('Completed new member class', $history[0]['reason']);
    }

    public function testTerminalTransitionRequiresReason(): void
    {
        $affiliationId = $this->insertAffiliation(502, 9002, 'member');

        $result = $this->service->transitionForUser(502, 301, 'deceased', 77, '');

        $this->assertFalse($result['ok']);
        $this->assertSame('reason_required', $result['code']);

        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('member', $row['membership_status']);
    }

    public function testTerminalTransitionSetsEndDate(): void
    {
        $affiliationId = $this->insertAffiliation(503, 9003, 'member');

        $result = $this->service->transitionForUser(503, 301, 'transferred', 77, 'Moved to another parish');

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(MembershipPathwayService::MOVE_TERMINAL, $result['classification']);

        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('transferred', $row['membership_status']);
        $this->assertSame(0, (int) $row['is_member']);
        $this->assertNotEmpty($row['end_date']);
    }

    public function testCorrectionOutOfTerminalAllowedWithReason(): void
    {
        $affiliationId = $this->insertAffiliation(504, 9004, 'deceased');

        $result = $this->service->transitionForUser(504, 301, 'member', 77, 'Recorded in error');

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(MembershipPathwayService::MOVE_CORRECTION, $result['classification']);

        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('member', $row['membership_status']);
        $this->assertNull($row['end_date']);
    }

    public function testInvalidStatusRejected(): void
    {
        $this->insertAffiliation(505, 9005, 'visitor');

        $result = $this->service->transitionForUser(505, 301, 'superstar', 77, 'test');

        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_status', $result['code']);
    }

    public function testSameStatusIsNoOpWithoutHistory(): void
    {
        $this->insertAffiliation(506, 9006, 'member');

        $result = $this->service->transitionForUser(506, 301, 'member', 77, null);

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(MembershipPathwayService::MOVE_NONE, $result['classification']);

        $count = $this->db->table('person_status_history')
            ->where('person_id', 9006)
            ->countAllResults();
        $this->assertSame(0, $count);
    }

    public function testMissingAffiliationReturnsNotFound(): void
    {
        $result = $this->service->transitionForUser(599, 301, 'member', 77, null);

        $this->assertFalse($result['ok']);
        $this->assertSame('affiliation_not_found', $result['code']);
    }

    public function testExplicitParishTransitionDoesNotDependOnSessionTenant(): void
    {
        $this->seedParish(302);
        $affiliationId = $this->insertAffiliation(508, 9008, 'visitor', 302);

        // The current session tenant remains 301, but the reviewed elevated
        // workflow explicitly verified that this affiliation belongs to 302.
        $result = $this->service->transitionAffiliationInParish($affiliationId, 302, 'member', 77, 'Bootstrap verification');

        $this->assertTrue($result['ok'], json_encode($result));

        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('member', $row['membership_status']);
    }

    public function testExplicitParishTransitionRejectsMismatchedParish(): void
    {
        $this->seedParish(302);
        $affiliationId = $this->insertAffiliation(509, 9009, 'visitor', 302);

        $result = $this->service->transitionAffiliationInParish($affiliationId, 301, 'member', 77, null);

        $this->assertFalse($result['ok']);
        $this->assertSame('affiliation_not_found', $result['code']);

        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('visitor', $row['membership_status']);
    }

    public function testCrossParishAffiliationIsNotTransitionable(): void
    {
        $this->seedParish(302);
        $affiliationId = $this->insertAffiliation(507, 9007, 'visitor', 302);

        // The model is tenant-scoped: an affiliation in parish 302 is not
        // reachable while operating in parish 301, even when addressed by id.
        $result = $this->service->transition($affiliationId, 'member', 77, null);

        $this->assertFalse($result['ok']);
        $this->assertSame('affiliation_not_found', $result['code']);

        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('visitor', $row['membership_status']);
    }

    public function testTransitionForPersonAndUserUseExplicitParishScopeWhenSessionDiffers(): void
    {
        $this->seedParish(302);
        $personAffiliationId = $this->insertAffiliation(510, 9010, 'member', 302);
        $userAffiliationId   = $this->insertAffiliation(511, 9011, 'visitor', 302);

        // Session tenant remains 301, while callers pass verified parish 302.
        $personResult = $this->service->transitionForPerson(9010, 302, 'inactive', 77, 'Switched parish deactivation');
        $this->assertTrue($personResult['ok'], json_encode($personResult));

        $personRow = $this->db->table('parish_affiliation')->where('id', $personAffiliationId)->get()->getRowArray();
        $this->assertSame('inactive', $personRow['membership_status']);

        $personHistory = $this->db->table('person_status_history')
            ->where('person_id', 9010)
            ->where('parish_id', 302)
            ->get()
            ->getResultArray();
        $this->assertCount(1, $personHistory);
        $this->assertSame('member', $personHistory[0]['from_status']);
        $this->assertSame('inactive', $personHistory[0]['to_status']);

        $userResult = $this->service->transitionForUser(511, 302, 'member', 77, 'Switched parish promotion');
        $this->assertTrue($userResult['ok'], json_encode($userResult));

        $userRow = $this->db->table('parish_affiliation')->where('id', $userAffiliationId)->get()->getRowArray();
        $this->assertSame('member', $userRow['membership_status']);

        $userHistory = $this->db->table('person_status_history')
            ->where('person_id', 9011)
            ->where('parish_id', 302)
            ->get()
            ->getResultArray();
        $this->assertCount(1, $userHistory);
        $this->assertSame('visitor', $userHistory[0]['from_status']);
        $this->assertSame('member', $userHistory[0]['to_status']);

        // Mismatched parish still returns affiliation_not_found.
        $mismatch = $this->service->transitionForPerson(9010, 301, 'member', 77, null);
        $this->assertFalse($mismatch['ok']);
        $this->assertSame('affiliation_not_found', $mismatch['code']);

        // Non-positive parish rejects with parish_scope_required.
        $invalidPersonScope = $this->service->transitionForPerson(9010, 0, 'member', 77, null);
        $this->assertFalse($invalidPersonScope['ok']);
        $this->assertSame('parish_scope_required', $invalidPersonScope['code']);

        $invalidUserScope = $this->service->transitionForUser(511, 0, 'inactive', 77, null);
        $this->assertFalse($invalidUserScope['ok']);
        $this->assertSame('parish_scope_required', $invalidUserScope['code']);
    }

    public function testVisitorAdmissionToMemberStopsPendingOutreachPreservesReasonAndMarksConverted(): void
    {
        $affiliationId = $this->insertAffiliation(512, 9012, 'regular_attender', 301);
        $now = date('Y-m-d H:i:s');

        $this->db->table('followup_log')->insert([
            'person_id'      => 9012,
            'parish_id'      => 301,
            'action_id'      => null,
            'status'         => 'pending',
            'scheduled_date' => date('Y-m-d', strtotime('+1 day')),
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        $logId = (int) $this->db->insertID();

        $this->db->table('followup_log')->insert([
            'person_id'      => 9012,
            'parish_id'      => 301,
            'action_id'      => null,
            'status'         => 'pending',
            'notes'          => 'Family asked us to call after their move.',
            'scheduled_date' => date('Y-m-d', strtotime('+2 days')),
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        $notedLogId = (int) $this->db->insertID();

        $this->db->table('call_task')->insert([
            'parish_id'      => 301,
            'person_id'      => 9012,
            'log_id'         => $logId,
            'task_type'      => 'call',
            'status'         => 'pending',
            'scheduled_date' => date('Y-m-d', strtotime('+1 day')),
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        $taskId = (int) $this->db->insertID();

        $result = $this->service->transitionForPerson(9012, 301, 'member', 77, 'Received by confirmation');
        $this->assertTrue($result['ok'], json_encode($result));

        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('member', $row['membership_status']);
        $this->assertSame(1, (int) $row['followed_up']);
        $this->assertNotNull($row['converted_to_member_at']);
        $this->assertSame(77, (int) $row['converted_by_user_id']);

        $history = $this->db->table('person_status_history')
            ->where('person_id', 9012)
            ->where('parish_id', 301)
            ->get()
            ->getResultArray();
        $this->assertCount(1, $history);
        $this->assertSame('regular_attender', $history[0]['from_status']);
        $this->assertSame('member', $history[0]['to_status']);
        $this->assertSame('Received by confirmation', $history[0]['reason']);

        $log = $this->db->table('followup_log')->where('id', $logId)->get()->getRowArray();
        $this->assertSame('skipped', $log['status']);
        $this->assertSame('Converted to member', $log['notes']);

        $notedLog = $this->db->table('followup_log')->where('id', $notedLogId)->get()->getRowArray();
        $this->assertSame('skipped', $notedLog['status']);
        $this->assertSame('Family asked us to call after their move.', $notedLog['notes']);

        $task = $this->db->table('call_task')->where('id', $taskId)->get()->getRowArray();
        $this->assertSame('cancelled', $task['status']);

        // Reactivating an inactive member must NOT stamp visitor conversion markers.
        $inactiveAffiliationId = $this->insertAffiliation(513, 9013, 'inactive', 301);
        $reactivate = $this->service->transitionForPerson(9013, 301, 'member', 77, 'Returned to active membership');
        $this->assertTrue($reactivate['ok'], json_encode($reactivate));

        $inactiveRow = $this->db->table('parish_affiliation')->where('id', $inactiveAffiliationId)->get()->getRowArray();
        $this->assertSame('member', $inactiveRow['membership_status']);
        $this->assertNull($inactiveRow['converted_to_member_at']);
    }

    public function testCorrectionBackToPreMemberClearsConversionMarkersAndRetainsHistory(): void
    {
        $affiliationId = $this->insertAffiliation(514, 9014, 'regular_attender', 301);

        $admit = $this->service->transitionForPerson(9014, 301, 'member', 77, 'Admitted in error');
        $this->assertTrue($admit['ok'], json_encode($admit));

        $admittedRow = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertNotNull($admittedRow['converted_to_member_at']);
        $this->assertSame(77, (int) $admittedRow['converted_by_user_id']);

        $correct = $this->service->transitionForPerson(9014, 301, 'regular_attender', 88, 'Corrected back to regular attender');
        $this->assertTrue($correct['ok'], json_encode($correct));

        $correctedRow = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        $this->assertSame('regular_attender', $correctedRow['membership_status']);
        $this->assertNull($correctedRow['converted_to_member_at']);
        $this->assertNull($correctedRow['converted_by_user_id']);

        $history = $this->db->table('person_status_history')
            ->where('person_id', 9014)
            ->where('parish_id', 301)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        $this->assertCount(2, $history);
        $this->assertSame('regular_attender', $history[0]['from_status']);
        $this->assertSame('member', $history[0]['to_status']);
        $this->assertSame('Admitted in error', $history[0]['reason']);
        $this->assertSame('member', $history[1]['from_status']);
        $this->assertSame('regular_attender', $history[1]['to_status']);
        $this->assertSame('Corrected back to regular attender', $history[1]['reason']);
    }

    private function seedParish(int $parishId): void
    {
        $exists = $this->db->table('parish')->where('id', $parishId)->countAllResults();
        if ($exists > 0) {
            return;
        }

        $this->db->table('parish')->insert([
            'id'         => $parishId,
            'name'       => 'Test Parish ' . $parishId,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertAffiliation(int $userId, int $personId, string $status, int $parishId = 301): int
    {
        $this->db->table('parish_affiliation')->insert([
            'linked_user_id'    => $userId,
            'person_id'         => $personId,
            'parish_id'         => $parishId,
            'membership_status' => $status,
            'start_date'        => date('Y-m-d'),
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }
}
