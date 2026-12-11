<?php

declare(strict_types=1);

namespace Tests;

use App\Services\ClergyAuthorizationService;
use App\Services\ClergyReviewService;
use App\Services\ClergyTransferService;
use App\Services\EcclesiasticalAuthorityService;
use App\Services\StandingCommitteeService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

final class ClergyTransferTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private int $seq = 1;
    /** @var list<array{event: string, transfer_id: int}> */
    private array $notifications = [];
    /** @var array<string, list<int>> */
    private array $created = [];

    protected function tearDown(): void
    {
        $dioceseIds = array_values(array_unique($this->created['diocese'] ?? []));
        $userIds = array_values(array_unique($this->created['users'] ?? []));
        $personIds = array_values(array_unique($this->created['person'] ?? []));

        if ($dioceseIds !== []) {
            $tIds = array_column($this->db->table('clergy_transfer')->select('id')
                ->whereIn('from_diocese_id', $dioceseIds)->orWhereIn('to_diocese_id', $dioceseIds)
                ->get()->getResultArray(), 'id');
            if ($tIds !== []) {
                $this->db->table('clergy_transfer_attestation')->whereIn('transfer_id', $tIds)->delete();
                $this->db->table('clergy_transfer')->whereIn('id', $tIds)->delete();
            }
            $this->db->table('leadership_position')->whereIn('diocese_id', $dioceseIds)->delete();
        }
        if ($userIds !== []) {
            foreach (['clergy_access_grant', 'permission_role_sync_managed', 'auth_permissions_users',
                'auth_groups_users', 'user_person', 'profile', 'auth_identities', 'leadership_position'] as $t) {
                $this->db->table($t)->whereIn('user_id', $userIds)->delete();
            }
        }
        if ($personIds !== []) {
            foreach (['clergy_ordination', 'clergy_canonical_status', 'leadership_position'] as $t) {
                $this->db->table($t)->whereIn('person_id', $personIds)->delete();
            }
        }
        foreach (['users', 'person', 'parish', 'diocese', 'province'] as $t) {
            if (! empty($this->created[$t])) {
                $this->db->table($t)->whereIn('id', array_values(array_unique($this->created[$t])))->delete();
            }
        }
        $this->created = [];
        parent::tearDown();
    }

    public function testFullOrdinaryTransferFlowAndCompletionCascade(): void
    {
        $fromDiocese = $this->seedDiocese('Sending Diocese');
        $toDiocese = $this->seedDiocese('Receiving Diocese');
        $thirdDiocese = $this->seedDiocese('Third Diocese');
        $fromParish = $this->seedParish($fromDiocese, 'St. Mark Sending');
        $toParish = $this->seedParish($toDiocese, 'St. Luke Receiving');
        $sysAdmin = $this->seedUser($fromDiocese, 'sys.admin')['user_id'];

        $fromOrd = $this->seedOrdinary($fromDiocese, $sysAdmin);
        $toOrd = $this->seedOrdinary($toDiocese, $sysAdmin);

        // Seed a priest resident in Sending Diocese, also licensed in Third Diocese,
        // serving as Rector of fromParish AND on Sending Diocese's Standing Committee.
        $priest = $this->seedCleric($fromDiocese, 'priest', 'resident', $fromParish);
        $this->seedStanding($priest['person_id'], $thirdDiocese, 'licensed', date('Y-m-d', strtotime('-6 months')));
        $rectorPosId = $this->seedRectorOffice($fromParish, $priest['user_id'], $priest['person_id'], $fromOrd['user_id']);
        $committee = new StandingCommitteeService($this->db);
        $scSeatId = $committee->addMember($fromDiocese, $priest['user_id'], StandingCommitteeService::ROLE_MEMBER, 'clerical', '2026-01-01', null, 'Conv 2026', $sysAdmin);

        // Pre-condition: parish is NOT vacant before transfer.
        $authz = $this->authz();
        self::assertFalse($authz->isVacantParish($fromParish));

        $service = $this->transferService();

        // 1. Cleric initiates transfer request (called to a cure in toParish).
        $transferId = $service->requestTransfer($priest['user_id'], $toDiocese, true, $toParish, 'Vestry Call 2026');
        self::assertNotNull($transferId);

        // Duplicate open transfer blocked.
        self::assertNull($service->requestTransfer($priest['user_id'], $toDiocese, false, null, null));
        self::assertSame('OPEN_TRANSFER_EXISTS', $service->lastErrorCode());

        // Optional non-blocking receiving pre-clearance acknowledgement.
        self::assertTrue($service->acknowledgeIntent($transferId, $toOrd['user_id']));

        // 2. Sending Ordinary issues Letters Dimissory (requires pension ref + certification).
        self::assertFalse($service->issueLetters($transferId, $fromOrd['user_id'], 'LD-2026-01', '', true));
        self::assertSame('PENSION_STATEMENT_REQUIRED', $service->lastErrorCode());

        self::assertFalse($service->issueLetters($transferId, $fromOrd['user_id'], 'LD-2026-01', 'CPG-2026-01', false));
        self::assertSame('GOOD_STANDING_CERTIFICATION_REQUIRED', $service->lastErrorCode());

        // Wrong diocese cannot issue.
        self::assertFalse($service->issueLetters($transferId, $toOrd['user_id'], 'LD-2026-01', 'CPG-2026-01', true));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());

        self::assertTrue($service->issueLetters($transferId, $fromOrd['user_id'], 'LD-2026-01', 'CPG-2026-01', true));

        $issued = $service->findDetailed($transferId);
        self::assertSame('issued', $issued['status_code']);
        self::assertSame(EcclesiasticalAuthorityService::TYPE_ORDINARY, $issued['issued_authority_type']);
        self::assertNotEmpty($issued['valid_until']);
        self::assertStringContainsString('in regular standing', $service->renderLettersDimissoryText($issued));

        // 3. Receiving Ordinary records presentation date -> sets accept_by (+3 months because called_to_cure).
        $today = date('Y-m-d');
        self::assertTrue($service->markReceived($transferId, $toOrd['user_id'], $today));
        $received = $service->findDetailed($transferId);
        self::assertSame($today, $received['received_on']);
        self::assertSame((new \DateTimeImmutable($today))->modify('+3 months')->format('Y-m-d'), $received['accept_by']);

        // Canon III.9.4.d: while called_to_cure, cannot decline for no_ministry_need.
        self::assertFalse($service->declineLetters($transferId, $toOrd['user_id'], 'no_ministry_need', 'No need'));
        self::assertSame('CURE_DECLINE_DISALLOWED', $service->lastErrorCode());

        // 4. Receiving Ordinary accepts Letters Dimissory (requires prior refusal clearance).
        self::assertFalse($service->acceptLetters($transferId, $toOrd['user_id'], 'ACC-2026-01', false));
        self::assertSame('PRIOR_REFUSAL_CLEARANCE_REQUIRED', $service->lastErrorCode());

        self::assertTrue($service->acceptLetters($transferId, $toOrd['user_id'], 'ACC-2026-01', true));

        // Replay / second acceptance fails.
        self::assertFalse($service->acceptLetters($transferId, $toOrd['user_id'], 'ACC-2026-02', true));
        self::assertSame('INVALID_STATE', $service->lastErrorCode());

        // Verify transfer record; Canon III.9.4.e certificate is NOT auto-issued on acceptance.
        $accepted = $service->findDetailed($transferId);
        self::assertSame('accepted', $accepted['status_code']);
        self::assertSame($today, $accepted['accepted_on']);
        self::assertNull($accepted['certificate_issued_on']);

        // Explicitly issue Canon III.9.4.e Certificate of Canonical Transfer.
        self::assertTrue($service->issueTransferCertificate($transferId, $toOrd['user_id'], $today));
        $certified = $service->findDetailed($transferId);
        self::assertSame($today, $certified['certificate_issued_on']);
        self::assertSame($toOrd['user_id'], (int) $certified['certificate_issued_by_user_id']);
        self::assertStringContainsString('canonically transferred', $service->renderTransferCertificateText($certified));

        // Verify standing rows: sending resident closed on accepted_on - 1 day, sending transferred + receiving resident active today, third-diocese license untouched.
        $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $oldResident = $this->db->table('clergy_canonical_status')
            ->where('person_id', $priest['person_id'])->where('diocese_id', $fromDiocese)->where('status_code', 'resident')->get()->getRowArray();
        self::assertSame($yesterday, $oldResident['effective_to']);

        self::assertSame(1, $this->db->table('clergy_canonical_status')
            ->where('person_id', $priest['person_id'])->where('diocese_id', $fromDiocese)->where('status_code', 'transferred')->where('effective_from', $today)->countAllResults());
        self::assertSame(1, $this->db->table('clergy_canonical_status')
            ->where('person_id', $priest['person_id'])->where('diocese_id', $toDiocese)->where('status_code', 'resident')->where('effective_from', $today)->countAllResults());

        // Third-diocese license survives untouched!
        $thirdLicense = $this->db->table('clergy_canonical_status')
            ->where('person_id', $priest['person_id'])->where('diocese_id', $thirdDiocese)->where('status_code', 'licensed')->get()->getRowArray();
        self::assertNull($thirdLicense['effective_to']);

        // Sending Rector office ended + grants revoked + managed permissions removed + parish now vacant!
        $rectorRow = $this->db->table('leadership_position')->where('id', $rectorPosId)->get()->getRowArray();
        self::assertSame(0, (int) $rectorRow['active']);
        self::assertSame($today, substr((string) $rectorRow['ended_at'], 0, 10));
        self::assertSame(0, $this->db->table('clergy_access_grant')->where('source_position_id', $rectorPosId)->where('revoked_at IS NULL', null, false)->countAllResults());
        self::assertSame(0, $this->db->table('permission_role_sync_managed')->where('source_type', 'office')->where('source_key', (string) $rectorPosId)->countAllResults());
        self::assertSame(0, $this->db->table('auth_permissions_users')->where('user_id', $priest['user_id'])->where('permission', 'pastoral.parish.manage')->countAllResults());
        self::assertTrue($authz->isVacantParish($fromParish));

        // Sending Standing Committee seat ended.
        $scRow = $this->db->table('leadership_position')->where('id', $scSeatId)->get()->getRowArray();
        self::assertSame(0, (int) $scRow['active']);

        // Profile flipped to receiving diocese and sending parish cleared.
        $profile = $this->db->table('profile')->where('user_id', $priest['user_id'])->get()->getRowArray();
        self::assertSame($toDiocese, (int) $profile['diocese_id']);
        self::assertNull($profile['parish_id']);

        // Notifications fired for requested, issued, accepted, and certificate_issued.
        $events = array_column($this->notifications, 'event');
        self::assertSame(['requested', 'issued', 'accepted', 'certificate_issued'], $events);
    }

    public function testEligibilityGatesRetiredDeaconBishopDriftAndElevatedAdmin(): void
    {
        $d1 = $this->seedDiocese('Diocese One');
        $d2 = $this->seedDiocese('Diocese Two');
        $d3 = $this->seedDiocese('Diocese Three');
        $sysAdmin = $this->seedUser($d1, 'gate.admin')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $sysAdmin);
        $ord2 = $this->seedOrdinary($d2, $sysAdmin);
        $service = $this->transferService();

        // 1. Unverified order blocked.
        $unverified = $this->seedUser($d1, 'unverified.cleric');
        $this->seedStanding($unverified['person_id'], $d1, 'resident', date('Y-m-d', strtotime('-1 year')));
        self::assertNull($service->requestTransfer($unverified['user_id'], $d2));
        self::assertSame('UNVERIFIED_ORDER', $service->lastErrorCode());

        // 2. Elevated admin fail-fast blocked.
        $elevated = $this->seedCleric($d1, 'priest', 'resident');
        $this->db->table('auth_groups_users')->insert(['user_id' => $elevated['user_id'], 'group' => 'dioceseadmin', 'created_at' => date('Y-m-d H:i:s')]);
        self::assertNull($service->requestTransfer($elevated['user_id'], $d2));
        self::assertSame('ELEVATED_ADMIN_BLOCKED', $service->lastErrorCode());

        // 3. Retired bishop (has verified priest + verified bishop row) excluded in v1.
        $retiredBishop = $this->seedCleric($d1, 'priest', 'retired');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $retiredBishop['person_id'], 'order_code' => 'bishop',
            'verification_status' => 'verified', 'verified_by_user_id' => $sysAdmin,
            'verified_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        self::assertNull($service->requestTransfer($retiredBishop['user_id'], $d2));
        self::assertSame('BISHOP_EXCLUDED', $service->lastErrorCode());

        // 4. Multi-resident drift refused.
        $drifted = $this->seedCleric($d1, 'priest', 'resident');
        $this->seedStanding($drifted['person_id'], $d3, 'resident', date('Y-m-d', strtotime('-6 months')));
        self::assertNull($service->requestTransfer($drifted['user_id'], $d2));
        self::assertSame('MULTIPLE_RESIDENCE_DRIFT', $service->lastErrorCode());

        // 5. Same-diocese transfer refused.
        $normal = $this->seedCleric($d1, 'deacon', 'resident');
        self::assertNull($service->requestTransfer($normal['user_id'], $d1));
        self::assertSame('SAME_DIOCESE_TRANSFER', $service->lastErrorCode());

        // 6. Retired deacon CAN transfer and receives 'retired' standing (not 'resident') in receiving diocese!
        $retiredDeacon = $this->seedCleric($d1, 'deacon', 'retired');
        $tid = $service->requestTransfer($retiredDeacon['user_id'], $d2);
        self::assertNotNull($tid);
        self::assertTrue($service->issueLetters($tid, $ord1['user_id'], 'LD-RET-1', 'CPG-RET-1', true));
        self::assertTrue($service->acceptLetters($tid, $ord2['user_id'], 'ACC-RET-1', true));

        self::assertSame(1, $this->db->table('clergy_canonical_status')
            ->where('person_id', $retiredDeacon['person_id'])->where('diocese_id', $d2)->where('status_code', 'retired')->countAllResults());
        self::assertSame(0, $this->db->table('clergy_canonical_status')
            ->where('person_id', $retiredDeacon['person_id'])->where('diocese_id', $d2)->where('status_code', 'resident')->countAllResults());
    }

    public function testStandingCommitteeVacancyExecutionAndSnapshotInvariant(): void
    {
        $fromDiocese = $this->seedDiocese('Vacant Sending');
        $toDiocese = $this->seedDiocese('Vacant Receiving');
        $admin = $this->seedUser($fromDiocese, 'vac.admin')['user_id'];
        $committee = new StandingCommitteeService($this->db);

        // 3 members in sending Standing Committee (majority = 2 of 3).
        $sMembers = [];
        for ($i = 1; $i <= 3; $i++) {
            $u = $this->seedUser($fromDiocese, 'sc.send.' . $i);
            $sMembers[] = $u;
            $committee->addMember($fromDiocese, $u['user_id'], StandingCommitteeService::ROLE_MEMBER, $i === 1 ? 'clerical' : 'lay', '2026-01-01', null, 'Conv 2026', $admin);
        }

        // 2 members in receiving Standing Committee (majority = 2 of 2).
        $rMembers = [];
        for ($i = 1; $i <= 2; $i++) {
            $u = $this->seedUser($toDiocese, 'sc.recv.' . $i);
            $rMembers[] = $u;
            $committee->addMember($toDiocese, $u['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $admin);
        }

        $priest = $this->seedCleric($fromDiocese, 'priest', 'resident');
        $service = $this->transferService();
        $tid = $service->requestTransfer($priest['user_id'], $toDiocese);
        self::assertNotNull($tid);

        $meetingDate = date('Y-m-d');
        // 1st attestation (lay member allowed!) snapshots committee_size_snapshot = 3 (threshold = 2).
        $r1 = $service->attest($tid, 'issue', $sMembers[1]['user_id'], $meetingDate, 'SC-MIN-1', 'LD-SC-1', [
            'pension_statement_reference' => 'CPG-SC-1',
            'good_standing_certified'     => true,
        ]);
        self::assertTrue($r1['ok']);
        self::assertFalse($r1['executed']);
        self::assertSame(1, $r1['attestation_count']);
        self::assertSame(2, $r1['threshold']);
        self::assertSame(3, $r1['snapshot_size']);

        // Duplicate attestation by same member blocked.
        $dup = $service->attest($tid, 'issue', $sMembers[1]['user_id'], $meetingDate, 'SC-MIN-1', 'LD-SC-1');
        self::assertFalse($dup['ok']);
        self::assertSame('DUPLICATE_ATTESTATION', $dup['code']);

        // Mismatched minutes reference blocked (Canon III.5.2.a).
        $mismatch = $service->attest($tid, 'issue', $sMembers[0]['user_id'], $meetingDate, 'DIFFERENT-MIN', 'LD-SC-1');
        self::assertFalse($mismatch['ok']);
        self::assertSame('MEETING_MISMATCH', $mismatch['code']);

        // Roster grows mid-act (4th and 5th members added), yet snapshot threshold MUST stay 2 of 3!
        for ($i = 4; $i <= 5; $i++) {
            $extra = $this->seedUser($fromDiocese, 'sc.extra.' . $i);
            $committee->addMember($fromDiocese, $extra['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $admin);
        }

        // 2nd attestation reaches snapshot threshold 2 -> executes issuance atomically!
        $r2 = $service->attest($tid, 'issue', $sMembers[0]['user_id'], $meetingDate, 'SC-MIN-1', 'LD-SC-1');
        self::assertTrue($r2['ok']);
        self::assertTrue($r2['executed']);
        self::assertSame('issued', $r2['status_code']);
        self::assertSame(3, $r2['snapshot_size']);

        $afterIssueRow = $service->findDetailed($tid);
        self::assertSame(3, (int) $afterIssueRow['issued_committee_size_snapshot']);
        self::assertNull($afterIssueRow['accepted_committee_size_snapshot']);

        // Now test receiving Standing Committee (2 of 2) acceptance:
        $a1 = $service->attest($tid, 'accept', $rMembers[0]['user_id'], $meetingDate, 'SC-RECV-MIN', 'ACC-SC-1', [
            'prior_refusal_cleared' => true,
        ]);
        self::assertTrue($a1['ok']);
        self::assertFalse($a1['executed']);
        self::assertSame(2, $a1['threshold']);

        // If an Ordinary is installed mid-attestation, committee attestations become inert!
        $ordPosId = $this->seedOrdinary($toDiocese, $admin)['position_id'];
        $blockedByOrd = $service->attest($tid, 'accept', $rMembers[1]['user_id'], $meetingDate, 'SC-RECV-MIN', 'ACC-SC-1');
        self::assertFalse($blockedByOrd['ok']);
        self::assertSame('STANDING_COMMITTEE_NOT_AUTHORITY', $blockedByOrd['code']);

        // End the Ordinary to restore vacancy -> 2nd committee member completes acceptance!
        $this->db->table('leadership_position')->where('id', $ordPosId)->update(['active' => 0, 'revoked_at' => date('Y-m-d H:i:s')]);
        $a2 = $service->attest($tid, 'accept', $rMembers[1]['user_id'], $meetingDate, 'SC-RECV-MIN', 'ACC-SC-1');
        self::assertTrue($a2['ok']);
        self::assertTrue($a2['executed']);
        self::assertSame('accepted', $a2['status_code']);

        $afterAcceptRow = $service->findDetailed($tid);
        self::assertSame(3, (int) $afterAcceptRow['issued_committee_size_snapshot']);
        self::assertSame(2, (int) $afterAcceptRow['accepted_committee_size_snapshot']);
    }

    public function testSixMonthPresentationExpiryHoldResumePostIssuanceSuspensionAndCertificateGuard(): void
    {
        $d1 = $this->seedDiocese('Diocese Exp1');
        $d2 = $this->seedDiocese('Diocese Exp2');
        $toParish = $this->seedParish($d2, 'St. Jude Receiving');
        $admin = $this->seedUser($d1, 'exp.admin')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $admin);
        $ord2 = $this->seedOrdinary($d2, $admin);
        $service = $this->transferService();

        // Case A: Unpresented letter past valid_until is swept to void.
        $p1 = $this->seedCleric($d1, 'priest', 'resident');
        $t1 = $service->requestTransfer($p1['user_id'], $d2);
        $sevenMonthsAgo = (new \DateTimeImmutable('today'))->modify('-7 months')->format('Y-m-d');
        self::assertTrue($service->issueLetters((int) $t1, $ord1['user_id'], 'LD-OLD', 'CPG-OLD', true, $sevenMonthsAgo));

        // Acceptance fails because unpresented and past valid_until.
        self::assertFalse($service->acceptLetters((int) $t1, $ord2['user_id'], 'ACC-LATE', true));
        self::assertSame('LETTERS_VOID', $service->lastErrorCode());

        // Case B: Timely presented letter is NOT voided by sweep and CAN be accepted after valid_until!
        $p2 = $this->seedCleric($d1, 'priest', 'resident');
        $t2 = $service->requestTransfer($p2['user_id'], $d2);
        self::assertTrue($service->issueLetters((int) $t2, $ord1['user_id'], 'LD-TIMELY', 'CPG-TIMELY', true, $sevenMonthsAgo));
        $fiveMonthsAgo = (new \DateTimeImmutable('today'))->modify('-5 months')->format('Y-m-d');
        self::assertTrue($service->markReceived((int) $t2, $ord2['user_id'], $fiveMonthsAgo));

        // Sweep voids t1 ONLY (not t2).
        self::assertSame(1, $service->expireVoidLetters());
        self::assertSame('void', $service->findDetailed((int) $t1)['status_code']);
        self::assertSame('issued', $service->findDetailed((int) $t2)['status_code']);

        // Place t2 on hold -> acceptance blocked while on_hold -> resume -> post-issuance suspension blocks acceptance -> lift -> accept succeeds!
        self::assertTrue($service->placeOnHold((int) $t2, $ord2['user_id'], 'Title IV inquiry opened'));
        self::assertSame('on_hold', $service->findDetailed((int) $t2)['status_code']);
        self::assertFalse($service->acceptLetters((int) $t2, $ord2['user_id'], 'ACC-HOLD', true));
        self::assertSame('INVALID_STATE', $service->lastErrorCode());

        self::assertTrue($service->resumeFromHold((int) $t2, $ord2['user_id'], 'Exculpated per Title IV panel'));
        self::assertSame('issued', $service->findDetailed((int) $t2)['status_code']);

        // Post-issuance suspension blocks acceptance.
        $suspId = $this->seedStanding($p2['person_id'], $d1, 'suspended', date('Y-m-d'));
        self::assertFalse($service->acceptLetters((int) $t2, $ord2['user_id'], 'ACC-SUSP', true));
        self::assertSame('DISQUALIFYING_STANDING', $service->lastErrorCode());

        // Lift suspension (close before today) -> acceptance now succeeds even after valid_until because received_on <= valid_until!
        $this->db->table('clergy_canonical_status')->where('id', $suspId)->update([
            'effective_from' => date('Y-m-d', strtotime('-10 days')),
            'effective_to'   => date('Y-m-d', strtotime('-1 day')),
        ]);
        self::assertTrue($service->acceptLetters((int) $t2, $ord2['user_id'], 'ACC-OK', true));

        // Canon III.9.4.e guard on ClergyReviewService::approveOffice():
        // Because certificate_issued_on is NULL immediately after acceptLetters(), approving Rector in d2 fails organically;
        // once issueTransferCertificate() is called, approveOffice() succeeds!
        $stagedPosId = $this->stageRectorOffice($toParish, $p2['user_id'], $p2['person_id'], $ord2['user_id']);
        $review = new ClergyReviewService($this->db, $this->authz());
        self::assertFalse($review->approveOffice($stagedPosId, $ord2['user_id'], 'Rector Call Approval'));

        self::assertTrue($service->issueTransferCertificate((int) $t2, $ord2['user_id']));
        self::assertTrue($review->approveOffice($stagedPosId, $ord2['user_id'], 'Rector Call Approval'));
    }

    public function testWithdrawAndRefuseTerminalStates(): void
    {
        $d1 = $this->seedDiocese('Diocese Term1');
        $d2 = $this->seedDiocese('Diocese Term2');
        $admin = $this->seedUser($d1, 'term.admin')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $admin);
        $service = $this->transferService();

        $p1 = $this->seedCleric($d1, 'priest', 'resident');
        $t1 = $service->requestTransfer($p1['user_id'], $d2);
        self::assertTrue($service->withdraw((int) $t1, $p1['user_id']));
        self::assertSame('withdrawn', $service->findDetailed((int) $t1)['status_code']);

        // After terminal state, cleric may open a fresh request!
        $t2 = $service->requestTransfer($p1['user_id'], $d2);
        self::assertNotNull($t2);
        self::assertTrue($service->refuseIssuance((int) $t2, $ord1['user_id'], 'discipline_pending', 'Refusal memo #1'));
        self::assertSame('refused', $service->findDetailed((int) $t2)['status_code']);
    }

    public function testPlaceOnHoldRequiresReceiptAndClearsPreHoldAcceptAttestations(): void
    {
        $d1 = $this->seedDiocese('Hold From');
        $d2 = $this->seedDiocese('Hold To');
        $admin = $this->seedUser($d1, 'hold.admin')['user_id'];
        $committee = new StandingCommitteeService($this->db);

        // Vacant sending (1-member SC) and vacant receiving (2-member SC -> threshold 2).
        $s1 = $this->seedUser($d1, 'hold.sc.send');
        $committee->addMember($d1, $s1['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, 'Conv 2026', $admin);

        $r1 = $this->seedUser($d2, 'hold.sc.recv1');
        $r2 = $this->seedUser($d2, 'hold.sc.recv2');
        $r3 = $this->seedUser($d2, 'hold.sc.recv3');
        $committee->addMember($d2, $r1['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, 'Conv 2026', $admin);
        $committee->addMember($d2, $r2['user_id'], StandingCommitteeService::ROLE_SECRETARY, 'lay', '2026-01-01', null, 'Conv 2026', $admin);
        $committee->addMember($d2, $r3['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $admin);

        $priest = $this->seedCleric($d1, 'priest', 'resident');
        $service = $this->transferService();
        $tid = (int) $service->requestTransfer($priest['user_id'], $d2);

        $meetingA = date('Y-m-d', strtotime('-2 days'));
        $issueRes = $service->attest($tid, 'issue', $s1['user_id'], $meetingA, 'SEND-MIN-1', 'LD-HOLD-1', [
            'pension_statement_reference' => 'CPG-HOLD-1',
            'good_standing_certified'     => true,
            'issued_on'                   => $meetingA,
        ]);
        self::assertTrue($issueRes['executed']);

        // Cannot place on hold before received_on is recorded.
        self::assertFalse($service->placeOnHold($tid, $r1['user_id'], 'Hold before receipt'));
        self::assertSame('RECEIPT_REQUIRED', $service->lastErrorCode());

        // Record receipt -> now 1 of 2 accept attestation is cast in Meeting A.
        self::assertTrue($service->markReceived($tid, $r1['user_id'], $meetingA));
        $att1 = $service->attest($tid, 'accept', $r1['user_id'], $meetingA, 'RECV-MIN-A', 'ACC-PARTIAL', [
            'prior_refusal_cleared' => true,
        ]);
        self::assertTrue($att1['ok']);
        self::assertFalse($att1['executed']);
        self::assertCount(1, $service->listAttestations($tid, 'accept'));

        // Non-officer Standing Committee member CANNOT unilaterally place a canonical hold.
        self::assertFalse($service->placeOnHold($tid, $r3['user_id'], 'Unauthorized member hold'));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());

        // President places hold -> clears unexecuted 'accept' attestations while preserving 'issue' attestations.
        self::assertTrue($service->placeOnHold($tid, $r1['user_id'], 'Title IV inquiry opened'));
        self::assertSame(1, $service->lastClearedAttestationCount());
        self::assertCount(0, $service->listAttestations($tid, 'accept'));
        self::assertCount(1, $service->listAttestations($tid, 'issue'));

        $heldRow = $service->findDetailed($tid);
        self::assertSame(1, (int) $heldRow['issued_committee_size_snapshot']);
        self::assertNull($heldRow['accepted_committee_size_snapshot']);
        self::assertSame(0, (int) $heldRow['prior_refusal_cleared']);

        // Direct resumeFromHold() is blocked during a vacancy (requires committee majority attestation).
        self::assertFalse($service->resumeFromHold($tid, $r1['user_id'], 'Unilateral resume blocked'));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());

        // Collegial attest('resume') (2 of 3) resumes transfer to 'issued', then Meeting B accepts.
        $meetingResume = date('Y-m-d', strtotime('-1 day'));
        $res1 = $service->attest($tid, 'resume', $r1['user_id'], $meetingResume, 'RECV-MIN-RES', 'EXCULPATED-1');
        self::assertTrue($res1['ok']);
        self::assertFalse($res1['executed']);
        $res2 = $service->attest($tid, 'resume', $r3['user_id'], $meetingResume, 'RECV-MIN-RES', 'EXCULPATED-2');
        self::assertTrue($res2['ok']);
        self::assertTrue($res2['executed']);
        self::assertSame('issued', $res2['status_code']);

        $meetingB = date('Y-m-d');
        $b1 = $service->attest($tid, 'accept', $r1['user_id'], $meetingB, 'RECV-MIN-B', 'ACC-B1', [
            'prior_refusal_cleared' => true,
        ]);
        self::assertTrue($b1['ok']);
        self::assertFalse($b1['executed']);

        $b2 = $service->attest($tid, 'accept', $r2['user_id'], $meetingB, 'RECV-MIN-B', 'ACC-B2');
        self::assertTrue($b2['ok']);
        self::assertTrue($b2['executed']);
        self::assertSame('accepted', $b2['status_code']);
    }

    public function testAttestAcceptPersistsReceivedOnBeforeFinalQuorumAndValidatesDate(): void
    {
        $d1 = $this->seedDiocese('Attest Recv From');
        $d2 = $this->seedDiocese('Attest Recv To');
        $toParish = $this->seedParish($d2, 'St. Attest Cure');
        $admin = $this->seedUser($d1, 'att.recv.adm')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $admin);
        $committee = new StandingCommitteeService($this->db);

        $r1 = $this->seedUser($d2, 'att.recv.m1');
        $r2 = $this->seedUser($d2, 'att.recv.m2');
        $committee->addMember($d2, $r1['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, 'Conv 2026', $admin);
        $committee->addMember($d2, $r2['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $admin);

        $priest = $this->seedCleric($d1, 'priest', 'resident');
        $service = $this->transferService();
        $tid = (int) $service->requestTransfer($priest['user_id'], $d2, true, $toParish);

        $sevenMonthsAgo = (new \DateTimeImmutable('today'))->modify('-7 months')->format('Y-m-d');
        self::assertTrue($service->issueLetters($tid, $ord1['user_id'], 'LD-ATT-OLD', 'CPG-ATT-OLD', true, $sevenMonthsAgo));

        $today = date('Y-m-d');
        $fiveMonthsAgo = (new \DateTimeImmutable('today'))->modify('-5 months')->format('Y-m-d');
        $lateDate = (new \DateTimeImmutable('today'))->modify('-2 days')->format('Y-m-d');

        // Late received_on (> valid_until) fails with LETTERS_VOID.
        $late = $service->attest($tid, 'accept', $r1['user_id'], $today, 'MIN-ATT-1', 'EV-1', [
            'prior_refusal_cleared' => true,
            'received_on'           => $lateDate,
        ]);
        self::assertFalse($late['ok']);
        self::assertSame('LETTERS_VOID', $late['code']);

        // Future received_on fails with INVALID_DATE.
        $futureDate = (new \DateTimeImmutable('today'))->modify('+1 day')->format('Y-m-d');
        $future = $service->attest($tid, 'accept', $r1['user_id'], $today, 'MIN-ATT-1', 'EV-1', [
            'prior_refusal_cleared' => true,
            'received_on'           => $futureDate,
        ]);
        self::assertFalse($future['ok']);
        self::assertSame('INVALID_DATE', $future['code']);

        // Timely received_on on attestation #1 persists received_on and accept_by on the row.
        $a1 = $service->attest($tid, 'accept', $r1['user_id'], $today, 'MIN-ATT-1', 'EV-1', [
            'prior_refusal_cleared' => true,
            'received_on'           => $fiveMonthsAgo,
        ]);
        self::assertTrue($a1['ok']);
        self::assertFalse($a1['executed']);

        $staged = $service->findDetailed($tid);
        self::assertSame($fiveMonthsAgo, $staged['received_on']);
        self::assertSame((new \DateTimeImmutable($fiveMonthsAgo))->modify('+3 months')->format('Y-m-d'), $staged['accept_by']);

        // Attestation #2 omits received_on and completes acceptance after valid_until!
        $a2 = $service->attest($tid, 'accept', $r2['user_id'], $today, 'MIN-ATT-1', 'EV-2');
        self::assertTrue($a2['ok']);
        self::assertTrue($a2['executed']);
        self::assertSame('accepted', $a2['status_code']);
    }

    public function testFutureDatedSendingStandingAndOfficeCascadeFailureRollBackCleanly(): void
    {
        $d1 = $this->seedDiocese('Rollback From');
        $d2 = $this->seedDiocese('Rollback To');
        $fromParish = $this->seedParish($d1, 'St. Rollback');
        $admin = $this->seedUser($d1, 'rb.admin')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $admin);
        $ord2 = $this->seedOrdinary($d2, $admin);

        $priest = $this->seedCleric($d1, 'priest', 'resident', $fromParish);
        $rectorPosId = $this->seedRectorOffice($fromParish, $priest['user_id'], $priest['person_id'], $ord1['user_id']);
        $service = $this->transferService();

        $tid = (int) $service->requestTransfer($priest['user_id'], $d2);
        self::assertTrue($service->issueLetters($tid, $ord1['user_id'], 'LD-RB-1', 'CPG-RB-1', true));

        // 1. Future-dated positive standing row in sending diocese blocks acceptance cleanly.
        $futureId = $this->seedStanding($priest['person_id'], $d1, 'resident', date('Y-m-d', strtotime('+10 days')));
        self::assertFalse($service->acceptLetters($tid, $ord2['user_id'], 'ACC-FUT', true));
        self::assertSame('FUTURE_STANDING_CONFLICT', $service->lastErrorCode());
        self::assertSame('issued', $service->findDetailed($tid)['status_code']);
        self::assertSame(0, $this->db->table('clergy_canonical_status')
            ->where('person_id', $priest['person_id'])->where('status_code', 'transferred')->countAllResults());

        // Remove anomalous future row before testing office cascade rollback.
        $this->db->table('clergy_canonical_status')->where('id', $futureId)->delete();

        // 2. If endOfficeForCanonicalTransfer() fails (0 affected rows via TEMP trigger), entire acceptance rolls back!
        $lpTable = $this->db->prefixTable('leadership_position');
        $this->db->query(
            'CREATE TEMP TRIGGER block_rector_cascade BEFORE UPDATE ON ' . $lpTable . ' '
            . 'WHEN OLD.id = ' . $rectorPosId . ' BEGIN SELECT RAISE(IGNORE); END;'
        );
        try {
            self::assertFalse($service->acceptLetters($tid, $ord2['user_id'], 'ACC-FAIL-OFF', true));
            self::assertSame('OFFICE_CASCADE_FAILED', $service->lastErrorCode());
        } finally {
            $this->db->query('DROP TRIGGER IF EXISTS block_rector_cascade');
        }

        // Verify complete rollback: still 'issued', no transferred/receiving resident row, profile still in d1.
        self::assertSame('issued', $service->findDetailed($tid)['status_code']);
        self::assertSame(0, $this->db->table('clergy_canonical_status')
            ->where('person_id', $priest['person_id'])->where('status_code', 'transferred')->countAllResults());
        self::assertSame(0, $this->db->table('clergy_canonical_status')
            ->where('person_id', $priest['person_id'])->where('diocese_id', $d2)->countAllResults());
        $profile = $this->db->table('profile')->where('user_id', $priest['user_id'])->get()->getRowArray();
        self::assertSame($d1, (int) $profile['diocese_id']);
        self::assertSame($fromParish, (int) $profile['parish_id']);
    }

    public function testStandingCommitteeNegativeActsExplicitCertificateAndDelegationSeparation(): void
    {
        $d1 = $this->seedDiocese('Neg From');
        $d2 = $this->seedDiocese('Neg To');
        $d3 = $this->seedDiocese('Neg Third');
        $sysAdmin = $this->seedUser($d1, 'neg.sys')['user_id'];
        $committee = new StandingCommitteeService($this->db);

        // 1. Vacant sending diocese (2 members -> threshold 2) collegially refuses a suspended cleric.
        $s1 = $this->seedUser($d1, 'neg.sc.s1');
        $s2 = $this->seedUser($d1, 'neg.sc.s2');
        $committee->addMember($d1, $s1['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, 'Conv 2026', $sysAdmin);
        $committee->addMember($d1, $s2['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $sysAdmin);

        $priest1 = $this->seedCleric($d1, 'priest', 'resident');
        $service = $this->transferService();
        $tRefuse = (int) $service->requestTransfer($priest1['user_id'], $d2);

        // Cleric becomes suspended post-request; committee can STILL collegially refuse!
        $this->seedStanding($priest1['person_id'], $d1, 'suspended', date('Y-m-d'));
        $today = date('Y-m-d');
        $ref1 = $service->attest($tRefuse, 'refuse', $s1['user_id'], $today, 'SC-REF-1', 'REF-EV-1', ['reason_code' => 'discipline_pending']);
        self::assertTrue($ref1['ok']);
        self::assertFalse($ref1['executed']);
        $ref2 = $service->attest($tRefuse, 'refuse', $s2['user_id'], $today, 'SC-REF-1', 'REF-EV-2', ['reason_code' => 'discipline_pending']);
        self::assertTrue($ref2['ok']);
        self::assertTrue($ref2['executed']);
        self::assertSame('refused', $ref2['status_code']);

        // 2. Vacant receiving diocese (3 members -> threshold 2) collegially declines while called_to_cure blocks no_ministry_need.
        $r1 = $this->seedUser($d2, 'neg.sc.r1');
        $r2 = $this->seedUser($d2, 'neg.sc.r2');
        $r3 = $this->seedUser($d2, 'neg.sc.r3');
        $committee->addMember($d2, $r1['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, 'Conv 2026', $sysAdmin);
        $committee->addMember($d2, $r2['user_id'], StandingCommitteeService::ROLE_SECRETARY, 'lay', '2026-01-01', null, 'Conv 2026', $sysAdmin);
        $committee->addMember($d2, $r3['user_id'], StandingCommitteeService::ROLE_MEMBER, 'lay', '2026-01-01', null, 'Conv 2026', $sysAdmin);

        $priest2 = $this->seedCleric($d1, 'priest', 'resident');
        $toParish = $this->seedParish($d2, 'St. Cure');
        $tDecline = (int) $service->requestTransfer($priest2['user_id'], $d2, true, $toParish);
        self::assertTrue($service->attest($tDecline, 'issue', $s1['user_id'], $today, 'SC-ISS-1', 'LD-1', [
            'pension_statement_reference' => 'CPG-1',
            'good_standing_certified'     => true,
        ])['ok']);
        self::assertTrue($service->attest($tDecline, 'issue', $s2['user_id'], $today, 'SC-ISS-1', 'LD-2')['executed']);

        // CURE_DECLINE_DISALLOWED enforced inside attest('decline').
        $badDecline = $service->attest($tDecline, 'decline', $r1['user_id'], $today, 'SC-DEC-1', 'DEC-1', ['reason_code' => 'no_ministry_need']);
        self::assertFalse($badDecline['ok']);
        self::assertSame('CURE_DECLINE_DISALLOWED', $badDecline['code']);

        $dec1 = $service->attest($tDecline, 'decline', $r1['user_id'], $today, 'SC-DEC-1', 'DEC-1', ['reason_code' => 'other_canonical']);
        self::assertTrue($dec1['ok']);
        self::assertFalse($dec1['executed']);
        $dec2 = $service->attest($tDecline, 'decline', $r3['user_id'], $today, 'SC-DEC-1', 'DEC-2', ['reason_code' => 'other_canonical']);
        self::assertTrue($dec2['ok']);
        self::assertTrue($dec2['executed']);
        self::assertSame('declined', $dec2['status_code']);

        // 3. Explicit post-acceptance Certificate of Transfer rules (Standing Committee officer vs non-officer, validation, duplicate).
        $priest3 = $this->seedCleric($d1, 'priest', 'resident');
        $tCert = (int) $service->requestTransfer($priest3['user_id'], $d2);
        self::assertTrue($service->attest($tCert, 'issue', $s1['user_id'], $today, 'SC-ISS-2', 'LD-3', [
            'pension_statement_reference' => 'CPG-3',
            'good_standing_certified'     => true,
        ])['ok']);
        self::assertTrue($service->attest($tCert, 'issue', $s2['user_id'], $today, 'SC-ISS-2', 'LD-4')['executed']);
        self::assertTrue($service->attest($tCert, 'accept', $r1['user_id'], $today, 'SC-ACC-2', 'ACC-1', ['prior_refusal_cleared' => true])['ok']);
        self::assertTrue($service->attest($tCert, 'accept', $r2['user_id'], $today, 'SC-ACC-2', 'ACC-2')['executed']);

        // Non-officer member cannot issue certificate; pre-acceptance date invalid; officer succeeds; duplicate blocked.
        self::assertFalse($service->issueTransferCertificate($tCert, $r3['user_id']));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());

        self::assertFalse($service->issueTransferCertificate($tCert, $r2['user_id'], date('Y-m-d', strtotime('-1 day'))));
        self::assertSame('INVALID_DATE', $service->lastErrorCode());

        self::assertTrue($service->issueTransferCertificate($tCert, $r2['user_id']));
        self::assertFalse($service->issueTransferCertificate($tCert, $r1['user_id']));
        self::assertSame('CERTIFICATE_ALREADY_ISSUED', $service->lastErrorCode());

        // 4. Delegation separation: clergy.ordination.verify delegate CANNOT issue/sign transfers; clergy.transfer.sign delegate CAN.
        $ord3 = $this->seedOrdinary($d3, $sysAdmin);
        $verifyOnly = $this->seedUser($d3, 'verify.only');
        $transferDelegate = $this->seedUser($d3, 'transfer.del');
        $review = new ClergyReviewService($this->db, $this->authz());
        self::assertNotNull($review->issueDelegation($ord3['user_id'], $verifyOnly['user_id'], $d3, 'clergy.ordination.verify', date('Y-m-d', strtotime('+7 days')), 'Del Verify'));
        self::assertNotNull($review->issueDelegation($ord3['user_id'], $transferDelegate['user_id'], $d3, 'clergy.transfer.sign', date('Y-m-d', strtotime('+7 days')), 'Del Transfer'));

        $priest4 = $this->seedCleric($d3, 'priest', 'resident');
        $tDel = (int) $service->requestTransfer($priest4['user_id'], $d2);
        self::assertFalse($service->issueLetters($tDel, $verifyOnly['user_id'], 'LD-DENY', 'CPG-DENY', true));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());
        self::assertTrue($service->issueLetters($tDel, $transferDelegate['user_id'], 'LD-ALLOW', 'CPG-ALLOW', true));
    }

    public function testTransferProcessDelegationAndBoundary(): void
    {
        $d1 = $this->seedDiocese('Diocese Process A');
        $sysAdmin = $this->seedUser($d1, 'sysadmin.proc')['user_id'];
        $ord = $this->seedOrdinary($d1, $sysAdmin);
        $canon = $this->seedUser($d1, 'canon.proc');
        $secretary = $this->seedUser($d1, 'sec.proc');

        $authz = $this->authz();
        $committee = new StandingCommitteeService($this->db);
        $authority = new EcclesiasticalAuthorityService($this->db, $authz, $committee);
        $review = new ClergyReviewService($this->db, $authz);

        // 1. Installed Diocesan Bishop automatically holds clergy.transfer.process and clergy.transfer.sign.
        self::assertTrue($authz->allows($ord['user_id'], 'clergy.transfer.process', 'diocese', $d1));
        self::assertTrue($authz->allows($ord['user_id'], 'clergy.transfer.sign', 'diocese', $d1));

        // 2. Ordinary can delegate clergy.transfer.process to Canon / Diocesan Secretary without granting signing authority.
        self::assertNotNull($review->issueDelegation(
            $ord['user_id'],
            $canon['user_id'],
            $d1,
            'clergy.transfer.process',
            date('Y-m-d', strtotime('+14 days')),
            'Canon Transfer Intake Delegation'
        ));
        self::assertNotNull($review->issueDelegation(
            $ord['user_id'],
            $secretary['user_id'],
            $d1,
            'clergy.transfer.process',
            date('Y-m-d', strtotime('+14 days')),
            'Secretary Transfer Intake Delegation'
        ));

        self::assertTrue($authz->allows($canon['user_id'], 'clergy.transfer.process', 'diocese', $d1));
        self::assertFalse($authz->allows($canon['user_id'], 'clergy.transfer.sign', 'diocese', $d1));
        self::assertFalse($authority->canActDirectly($canon['user_id'], $d1));

        self::assertTrue($authz->allows($secretary['user_id'], 'clergy.transfer.process', 'diocese', $d1));
        self::assertFalse($authz->allows($secretary['user_id'], 'clergy.transfer.sign', 'diocese', $d1));
        self::assertFalse($authority->canActDirectly($secretary['user_id'], $d1));

        // 3. Migration backfill is idempotent for existing installed Diocesan Bishops.
        $this->db->table('clergy_access_grant')
            ->where('user_id', $ord['user_id'])
            ->where('permission', 'clergy.transfer.process')
            ->delete();
        self::assertFalse($authz->allows($ord['user_id'], 'clergy.transfer.process', 'diocese', $d1));

        require_once APPPATH . 'Database/Migrations/2026-12-11-001807_AddDiocesanIntakeAndDeliveryToClergyTransfer.php';
        $migration = new \App\Database\Migrations\AddDiocesanIntakeAndDeliveryToClergyTransfer();
        $migration->up();
        $migration->up();

        $grantCount = $this->db->table('clergy_access_grant')
            ->where('user_id', $ord['user_id'])
            ->where('permission', 'clergy.transfer.process')
            ->where('scope_type', 'diocese')
            ->where('scope_id', $d1)
            ->where('revoked_at IS NULL', null, false)
            ->countAllResults();
        self::assertSame(1, $grantCount);
        self::assertTrue($authz->allows($ord['user_id'], 'clergy.transfer.process', 'diocese', $d1));
    }

    public function testTransferProcessBackfillSkipsIncompleteApprovals(): void
    {
        $diocese = $this->seedDiocese('Backfill Diocese');
        $approver = $this->seedUser($diocese, 'backfill.approver')['user_id'];
        $valid = $this->seedOrdinary($diocese, $approver);
        $missing = $this->seedOrdinary($this->seedDiocese('Missing Approver Diocese'), $approver);
        $zero = $this->seedOrdinary($this->seedDiocese('Zero Approver Diocese'), $approver);

        foreach ([$valid, $missing, $zero] as $ordinary) {
            $this->db->table('clergy_access_grant')
                ->where('user_id', $ordinary['user_id'])
                ->where('permission', 'clergy.transfer.process')
                ->delete();
        }
        $this->db->table('leadership_position')->where('id', $missing['position_id'])
            ->update(['approved_by_user_id' => null]);
        $this->db->table('leadership_position')->where('id', $zero['position_id'])
            ->update(['approved_by_user_id' => 0]);

        require_once APPPATH . 'Database/Migrations/2026-12-11-001807_AddDiocesanIntakeAndDeliveryToClergyTransfer.php';
        $migration = new \App\Database\Migrations\AddDiocesanIntakeAndDeliveryToClergyTransfer();
        $migration->up();
        $migration->up();

        $grants = $this->db->table('clergy_access_grant')
            ->where('user_id', $valid['user_id'])
            ->where('permission', 'clergy.transfer.process')
            ->get()->getResultArray();
        self::assertCount(1, $grants);
        self::assertSame($approver, (int) $grants[0]['granted_by_user_id']);

        foreach ([$missing, $zero] as $ordinary) {
            foreach (['clergy_access_grant', 'auth_permissions_users', 'permission_role_sync_managed'] as $table) {
                self::assertSame(0, $this->db->table($table)
                    ->where('user_id', $ordinary['user_id'])
                    ->where('permission', 'clergy.transfer.process')
                    ->countAllResults());
            }
        }
    }

    public function testDiocesanIntakeNonPortalClericDraftDeliveryAndBoundarySegregation(): void
    {
        $d1 = $this->seedDiocese('Diocese Intake Send');
        $d2 = $this->seedDiocese('Diocese Intake Recv');
        $sysUser = $this->seedUser($d1, 'sys.admin.excl');
        $provUser = $this->seedUser($d1, 'prov.admin.excl');
        $dioAdmin1 = $this->seedUser($d1, 'dio.admin.send');
        $dioAdmin2 = $this->seedUser($d2, 'dio.admin.recv');

        $now = date('Y-m-d H:i:s');
        $this->db->table('auth_groups_users')->insert(['user_id' => $sysUser['user_id'], 'group' => 'systemadmin', 'created_at' => $now]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $provUser['user_id'], 'group' => 'provinceadmin', 'created_at' => $now]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dioAdmin1['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dioAdmin2['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now]);

        $ord1 = $this->seedOrdinary($d1, $sysUser['user_id']);
        $ord2 = $this->seedOrdinary($d2, $sysUser['user_id']);
        $canon1 = $this->seedUser($d1, 'canon.send');
        $sec1 = $this->seedUser($d1, 'sec.send');
        $canon2 = $this->seedUser($d2, 'canon.recv');

        $authz = $this->authz();
        $committee = new StandingCommitteeService($this->db);
        $authority = new EcclesiasticalAuthorityService($this->db, $authz, $committee);
        $review = new ClergyReviewService($this->db, $authz);

        self::assertNotNull($review->issueDelegation($ord1['user_id'], $canon1['user_id'], $d1, 'clergy.transfer.process', date('Y-m-d', strtotime('+30 days')), 'Canon Intake'));
        self::assertNotNull($review->issueDelegation($ord1['user_id'], $sec1['user_id'], $d1, 'clergy.transfer.process', date('Y-m-d', strtotime('+30 days')), 'Sec Intake'));
        self::assertNotNull($review->issueDelegation($ord2['user_id'], $canon2['user_id'], $d2, 'clergy.transfer.process', date('Y-m-d', strtotime('+30 days')), 'Recv Canon Intake'));

        // Elevated admins (systemadmin / provinceadmin) are strictly excluded even when profile.diocese_id matches.
        self::assertTrue($authority->isExcludedElevatedAdmin($sysUser['user_id']));
        self::assertTrue($authority->isExcludedElevatedAdmin($provUser['user_id']));
        self::assertFalse($authority->canViewTransfers($sysUser['user_id'], $d1));
        self::assertFalse($authority->canProcessTransfers($sysUser['user_id'], $d1));
        self::assertFalse($authority->canViewTransfers($provUser['user_id'], $d1));
        self::assertFalse($authority->canProcessTransfers($provUser['user_id'], $d1));

        // Scoped dioceseadmin can process/view own diocese only.
        self::assertTrue($authority->canProcessTransfers($dioAdmin1['user_id'], $d1));
        self::assertFalse($authority->canProcessTransfers($dioAdmin1['user_id'], $d2));

        // Seed a pure registry-only verified resident priest (no users or profile row; user_id = null on transfer).
        $this->db->table('person')->insert([
            'first_name' => 'NonPortal', 'last_name' => 'Priest',
            'email' => 'nonportal.priest@example.org',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $npPersonId = (int) $this->db->insertID();
        $this->created['person'][] = $npPersonId;
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $npPersonId, 'order_code' => 'priest',
            'verification_status' => 'verified', 'verified_by_user_id' => $ord1['user_id'], 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->seedStanding($npPersonId, $d1, 'resident', date('Y-m-d', strtotime('-1 year')));

        $service = $this->transferService();

        // Validation on intake: missing evidence or invalid signification method fails.
        self::assertNull($service->initiateByDiocese($canon1['user_id'], $d1, $npPersonId, $d2, date('Y-m-d'), 'invalid_method', 'Signed Letter'));
        self::assertSame('INVALID_SIGNIFICATION_METHOD', $service->lastErrorCode());

        // Canon to the Ordinary initiates transfer for non-portal priest.
        $transferId = $service->initiateByDiocese(
            $canon1['user_id'],
            $d1,
            $npPersonId,
            $d2,
            date('Y-m-d', strtotime('-2 days')),
            'written_letter',
            'Signed Letter #2026-14'
        );
        self::assertNotNull($transferId);

        $row = $service->findDetailed($transferId);
        self::assertNull($row['user_id']);
        self::assertSame('diocesan_office', $row['initiation_channel']);
        self::assertSame($canon1['user_id'], (int) $row['initiated_by_user_id']);
        self::assertSame('written_letter', $row['signification_method']);
        self::assertSame('nonportal.priest@example.org', $row['person_email']);

        // Diocesan Secretary stages CPG & dossier references.
        self::assertTrue($service->saveDraftPreparation($transferId, $sec1['user_id'], 'CPG-DRAFT-99', 'LD-DRAFT-99'));
        $prepared = $service->findDetailed($transferId);
        self::assertSame('CPG-DRAFT-99', $prepared['pension_statement_reference']);
        self::assertSame($sec1['user_id'], (int) $prepared['prepared_by_user_id']);

        // Segregation: Canon, Secretary, and dioceseadmin CANNOT sign/issue/refuse/accept/decline.
        self::assertFalse($service->issueLetters($transferId, $canon1['user_id'], 'LD-1', 'CPG-1', true));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());
        self::assertFalse($service->issueLetters($transferId, $sec1['user_id'], 'LD-1', 'CPG-1', true));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());
        self::assertFalse($service->issueLetters($transferId, $dioAdmin1['user_id'], 'LD-1', 'CPG-1', true));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());
        self::assertFalse($service->refuseIssuance($transferId, $canon1['user_id'], 'other', 'Ref'));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());

        // Sending Ordinary signs & issues Letters Dimissory.
        self::assertTrue($service->issueLetters($transferId, $ord1['user_id'], 'LD-FINAL-99', 'CPG-FINAL-99', true));

        // Diocesan Secretary logs formal delivery to the cleric.
        self::assertTrue($service->recordDelivery($transferId, $sec1['user_id'], 'certified_mail', 'USPS-9400-1234', date('Y-m-d')));
        $delivered = $service->findDetailed($transferId);
        self::assertSame('certified_mail', $delivered['delivery_method']);
        self::assertSame('USPS-9400-1234', $delivered['delivery_reference']);

        // Receiving Canon logs receipt, but cannot accept or decline.
        self::assertTrue($service->markReceived($transferId, $canon2['user_id'], date('Y-m-d')));
        self::assertFalse($service->acceptLetters($transferId, $canon2['user_id'], 'Acc Ref', true));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());
        self::assertFalse($service->declineLetters($transferId, $dioAdmin2['user_id'], 'other_canonical', 'Dec Ref'));
        self::assertSame('AUTHORITY_REQUIRED', $service->lastErrorCode());

        // Receiving Ordinary accepts; registry-only cascade writes transferred (d1) and resident (d2).
        self::assertTrue($service->acceptLetters($transferId, $ord2['user_id'], 'Bishop Acceptance #44', true));
        $accepted = $service->findDetailed($transferId);
        self::assertSame('accepted', $accepted['status_code']);
        $transferredRow = $this->db->table('clergy_canonical_status')
            ->where('person_id', $npPersonId)
            ->where('diocese_id', $d1)
            ->where('status_code', 'transferred')
            ->get()
            ->getRowArray();
        $residentRow = $this->db->table('clergy_canonical_status')
            ->where('person_id', $npPersonId)
            ->where('diocese_id', $d2)
            ->where('status_code', 'resident')
            ->where('effective_to IS NULL', null, false)
            ->get()
            ->getRowArray();
        self::assertIsArray($transferredRow);
        self::assertIsArray($residentRow);

        // Also verify a non-portal account (users.active=0, portal_access='none', no auth_identities)
        // cannot self-request via portal but can be transferred via diocesan intake and flips profile.diocese_id.
        $this->db->table('users')->insert([
            'username' => 'inactive.cleric.' . $this->seq++, 'active' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $inactiveUserId = (int) $this->db->insertID();
        $this->created['users'][] = $inactiveUserId;
        $this->db->table('person')->insert([
            'first_name' => 'Inactive', 'last_name' => 'Cleric', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $inactivePersonId = (int) $this->db->insertID();
        $this->created['person'][] = $inactivePersonId;
        $this->db->table('user_person')->insert([
            'user_id' => $inactiveUserId, 'person_id' => $inactivePersonId, 'is_primary' => 1, 'created_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id' => $inactiveUserId, 'person_id' => $inactivePersonId, 'diocese_id' => $d1,
            'first_name' => 'Inactive', 'last_name' => 'Cleric', 'portal_access' => 'none',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $inactivePersonId, 'order_code' => 'priest',
            'verification_status' => 'verified', 'verified_by_user_id' => $ord1['user_id'], 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->seedStanding($inactivePersonId, $d1, 'resident', date('Y-m-d', strtotime('-1 year')));

        self::assertNull($service->requestTransfer($inactiveUserId, $d2));
        self::assertSame('PORTAL_ACCOUNT_REQUIRED', $service->lastErrorCode());

        $npTransferId = $service->initiateByDiocese(
            $canon1['user_id'],
            $d1,
            $inactivePersonId,
            $d2,
            date('Y-m-d'),
            'in_person',
            'In-person request #2026-15'
        );
        self::assertNotNull($npTransferId);
        self::assertTrue($service->issueLetters($npTransferId, $ord1['user_id'], 'LD-NP-1', 'CPG-NP-1', true));
        self::assertTrue($service->acceptLetters($npTransferId, $ord2['user_id'], 'ACC-NP-1', true));
        $updatedProfile = $this->db->table('profile')->where('person_id', $inactivePersonId)->get()->getRowArray();
        self::assertSame($d2, (int) ($updatedProfile['diocese_id'] ?? 0));
    }

    public function testQueueSummaryPaginationSearchAndEligibleClergyLookup(): void
    {
        $d1 = $this->seedDiocese('Diocese Paginate 1');
        $d2 = $this->seedDiocese('Diocese Paginate 2');
        $sysAdmin = $this->seedUser($d1, 'sys.pag')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $sysAdmin);
        $ord2 = $this->seedOrdinary($d2, $sysAdmin);

        $p1 = $this->seedCleric($d1, 'priest', 'resident');
        $p2 = $this->seedCleric($d1, 'deacon', 'resident');
        $service = $this->transferService();

        $t1 = (int) $service->requestTransfer($p1['user_id'], $d2, false, null, 'Alpha-Unique-Ref');
        $t2 = (int) $service->requestTransfer($p2['user_id'], $d2, false, null, 'Beta-Unique-Ref');
        self::assertTrue($service->issueLetters($t1, $ord1['user_id'], 'LD-P1', 'CPG-P1', true));
        self::assertTrue($service->acceptLetters($t1, $ord2['user_id'], 'ACC-P1', true));

        $model = new \App\Models\ClergyTransferModel($this->db);
        $summaryD1 = $model->countSummaryForDiocese($d1);
        $summaryD2 = $model->countSummaryForDiocese($d2);
        self::assertSame(1, $summaryD1['pending_outgoing']);
        self::assertSame(1, $summaryD2['pending_incoming']);
        self::assertSame(1, $summaryD2['awaiting_certificate']);

        $page1 = $service->listForDiocesePaginated($d1, 'outgoing', null, null, 1, 10);
        self::assertSame(2, $page1['total']);
        self::assertCount(2, $page1['rows']);

        $filtered = $service->listForDiocesePaginated($d1, 'outgoing', 'awaiting_certificate', null, 1, 10);
        self::assertSame(0, $filtered['total']);
        $filteredRecv = $service->listForDiocesePaginated($d2, 'incoming', 'awaiting_certificate', null, 1, 10);
        self::assertSame(1, $filteredRecv['total']);
        self::assertSame($t1, (int) $filteredRecv['rows'][0]['id']);

        $searched = $service->listForDiocesePaginated($d1, 'outgoing', null, 'beta-unique-ref', 1, 10);
        self::assertSame(1, $searched['total']);
        self::assertSame($t2, (int) $searched['rows'][0]['id']);

        $attModel = new \App\Models\ClergyTransferAttestationModel($this->db);
        self::assertSame([], $attModel->listGroupedByTransferIds([]));

        $eligible = $service->searchEligibleClergyForDiocese($d1);
        $byPerson = [];
        foreach ($eligible as $item) {
            $byPerson[(int) $item['person_id']] = $item;
        }
        self::assertArrayHasKey($p2['person_id'], $byPerson);
        self::assertFalse($byPerson[$p2['person_id']]['eligible']);
        self::assertSame('OPEN_TRANSFER_EXISTS', $byPerson[$p2['person_id']]['ineligible_code']);
    }

    public function testConflictingOrAmbiguousAccountLinksAreRejected(): void
    {
        $d1 = $this->seedDiocese('Diocese Link Conflict 1');
        $d2 = $this->seedDiocese('Diocese Link Conflict 2');
        $sysAdmin = $this->seedUser($d1, 'sys.link')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $sysAdmin);
        $canon1 = $this->seedUser($d1, 'canon.link');
        $review = new ClergyReviewService($this->db, $this->authz());
        self::assertNotNull($review->issueDelegation($ord1['user_id'], $canon1['user_id'], $d1, 'clergy.transfer.process', date('Y-m-d', strtotime('+14 days')), 'Link Check'));

        $now = date('Y-m-d H:i:s');
        $service = $this->transferService();

        // 1. Cleric with non-primary user_person link whose user belongs to another person -> rejected.
        $otherUser = $this->seedUser($d1, 'other.primary');
        $this->db->table('person')->insert([
            'first_name' => 'Conflicted', 'last_name' => 'Cleric', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $conflictedPersonId = (int) $this->db->insertID();
        $this->created['person'][] = $conflictedPersonId;
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $conflictedPersonId, 'order_code' => 'priest',
            'verification_status' => 'verified', 'verified_by_user_id' => $ord1['user_id'], 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->seedStanding($conflictedPersonId, $d1, 'resident', date('Y-m-d', strtotime('-1 year')));
        $this->db->table('user_person')->insert([
            'user_id' => $otherUser['user_id'], 'person_id' => $conflictedPersonId, 'is_primary' => 0, 'created_at' => $now,
        ]);

        $elig1 = $service->resolveEligibilityForPerson($conflictedPersonId, $d1, true, false);
        self::assertFalse($elig1['eligible']);
        self::assertSame('PERSON_IDENTITY_MISSING', $elig1['code']);
        self::assertNull($service->initiateByDiocese($canon1['user_id'], $d1, $conflictedPersonId, $d2, date('Y-m-d'), 'email', 'Email ref'));
        self::assertSame('PERSON_IDENTITY_MISSING', $service->lastErrorCode());

        // 2. Cleric linked to two distinct user_ids -> rejected as ambiguous.
        $priest2 = $this->seedCleric($d1, 'priest', 'resident');
        $extraUser = $this->seedUser($d1, 'extra.user');
        $this->db->table('user_person')->insert([
            'user_id' => $extraUser['user_id'], 'person_id' => $priest2['person_id'], 'is_primary' => 0, 'created_at' => $now,
        ]);
        $elig2 = $service->resolveEligibilityForPerson($priest2['person_id'], $d1, true, false);
        self::assertFalse($elig2['eligible']);
        self::assertSame('PERSON_IDENTITY_MISSING', $elig2['code']);

        // 3. Stored user_id on transfer diverges from person_id before issuance -> issueLetters fails.
        $priest3 = $this->seedCleric($d1, 'priest', 'resident');
        $transferId = $service->initiateByDiocese($canon1['user_id'], $d1, $priest3['person_id'], $d2, date('Y-m-d'), 'written_letter', 'Letter ref');
        self::assertNotNull($transferId);
        $this->db->table('profile')->where('user_id', $priest3['user_id'])->update(['person_id' => $otherUser['person_id']]);
        self::assertFalse($service->issueLetters($transferId, $ord1['user_id'], 'LD-DIV', 'CPG-DIV', true));
        self::assertSame('PERSON_IDENTITY_MISSING', $service->lastErrorCode());
    }

    public function testHardenedScopeProbingDraftFreezeDeliveryValidationAndEncryptedContactLookup(): void
    {
        $d1 = $this->seedDiocese('Diocese Hardened 1');
        $d2 = $this->seedDiocese('Diocese Hardened 2');
        $d3 = $this->seedDiocese('Diocese Hardened 3');
        $sysAdmin = $this->seedUser($d1, 'sys.hard')['user_id'];
        $ord1 = $this->seedOrdinary($d1, $sysAdmin);
        $ord2 = $this->seedOrdinary($d2, $sysAdmin);

        $canon1 = $this->seedUser($d1, 'canon.hard');
        $review = new ClergyReviewService($this->db, $this->authz());
        self::assertNotNull($review->issueDelegation($ord1['user_id'], $canon1['user_id'], $d1, 'clergy.transfer.process', date('Y-m-d', strtotime('+14 days')), 'Hardened'));

        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $service = $this->transferService();

        // 1. Cross-diocese probing in initiateByDiocese() returns generic CLERIC_OUT_OF_SCOPE even if suspended in d2.
        $suspendedOtherDiocese = $this->seedCleric($d2, 'priest', 'resident');
        $this->seedStanding($suspendedOtherDiocese['person_id'], $d2, 'suspended', date('Y-m-d', strtotime('-1 week')));
        self::assertNull($service->initiateByDiocese($canon1['user_id'], $d1, $suspendedOtherDiocese['person_id'], $d3, $today, 'written_letter', 'Probe Ref'));
        self::assertSame('CLERIC_OUT_OF_SCOPE', $service->lastErrorCode());

        // 2. Elevated admin exclusion on canActDirectly(), canActAsCommitteeMember(), notifyRecipients(), notifyOfficeRecipients().
        $mixedOrd = $this->seedUser($d3, 'mixed.ord');
        $this->db->table('auth_groups_users')->insert(['user_id' => $mixedOrd['user_id'], 'group' => 'systemadmin', 'created_at' => $now]);
        $committee = new StandingCommitteeService($this->db);
        $committee->addMember($d3, $mixedOrd['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', $today, null, 'Conv', $sysAdmin);
        $authority = new EcclesiasticalAuthorityService($this->db, $this->authz(), $committee);
        self::assertFalse($authority->canActDirectly($mixedOrd['user_id'], $d3));
        self::assertNull($authority->canActAsCommitteeMember($mixedOrd['user_id'], $d3));
        self::assertNotContains($mixedOrd['user_id'], $authority->notifyRecipients($d3));
        self::assertNotContains($mixedOrd['user_id'], $authority->notifyOfficeRecipients($d3));

        // 3. Multi-diocese diocese_admin_primary grants canProcessTransfers() on ALL assigned dioceses.
        $multiAdmin = $this->seedUser($d1, 'multi.admin');
        $this->db->table('auth_groups_users')->insert(['user_id' => $multiAdmin['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now]);
        if ($this->db->tableExists('diocese_admin_primary')) {
            $this->db->table('diocese_admin_primary')->insert(['diocese_id' => $d1, 'user_id' => $multiAdmin['user_id'], 'created_at' => $now]);
            $this->db->table('diocese_admin_primary')->insert(['diocese_id' => $d2, 'user_id' => $multiAdmin['user_id'], 'created_at' => $now]);
            self::assertTrue($authority->canProcessTransfers($multiAdmin['user_id'], $d1));
            self::assertTrue($authority->canProcessTransfers($multiAdmin['user_id'], $d2));
            self::assertFalse($authority->canProcessTransfers($multiAdmin['user_id'], $d3));
        }

        // 4. approveDiocesanNoticeOffice() approves canon_to_ordinary without creating clergy_access_grant rows.
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $canon1['person_id'], 'order_code' => 'priest',
            'verification_status' => 'verified', 'verified_by_user_id' => $ord1['user_id'], 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->seedStanding($canon1['person_id'], $d1, 'resident', date('Y-m-d', strtotime('-1 year')));
        $this->db->table('leadership_position')->insert([
            'user_id' => $canon1['user_id'], 'person_id' => $canon1['person_id'],
            'scope_type' => 'diocese', 'diocese_id' => $d1,
            'title' => 'Canon to Ordinary', 'role_code' => 'canon_to_ordinary',
            'role_category' => 'clergy', 'clergy_order' => 'priest',
            'active' => 1, 'started_at' => $today, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $canonPosId = (int) $this->db->insertID();
        self::assertTrue($review->approveDiocesanNoticeOffice($canonPosId, $ord1['user_id'], 'Bishop Appointment #12'));
        self::assertSame(0, $this->db->table('clergy_access_grant')->where('source_position_id', $canonPosId)->countAllResults());

        // 5. Draft freeze once Standing Committee 'issue' attestation begins (vacant see d4).
        $d4 = $this->seedDiocese('Diocese Hardened 4');
        $sc1 = $this->seedUser($d4, 'sc.freeze.1');
        $sc2 = $this->seedUser($d4, 'sc.freeze.2');
        self::assertNotNull($committee->addMember($d4, $sc1['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', $today, null, 'Conv', $sysAdmin));
        self::assertNotNull($committee->addMember($d4, $sc2['user_id'], StandingCommitteeService::ROLE_SECRETARY, 'lay', $today, null, 'Conv', $sysAdmin));
        $vacantPriest = $this->seedCleric($d4, 'priest', 'resident');
        $tVacant = (int) $service->initiateByDiocese($sc1['user_id'], $d4, $vacantPriest['person_id'], $d2, $today, 'written_letter', 'Vacant Req');
        self::assertGreaterThan(0, $tVacant);
        self::assertTrue($service->saveDraftPreparation($tVacant, $sc1['user_id'], 'CPG-STAGE-1', 'LD-STAGE-1'));
        $att = $service->attest($tVacant, 'issue', $sc1['user_id'], $today, 'Min-1', 'Ev-1', [
            'pension_statement_reference' => 'CPG-STAGE-1',
            'good_standing_certified'     => true,
        ]);
        self::assertTrue($att['ok']);
        self::assertFalse($service->saveDraftPreparation($tVacant, $sc1['user_id'], 'CPG-TAMPER', 'LD-TAMPER'));
        self::assertSame('DRAFT_LOCKED_BY_ATTESTATION', $service->lastErrorCode());

        // 6. Encrypted person.email decryption, blind-index search, delivery validation, and post-intake portal withdrawal.
        $encEmail = 'encrypted.cleric@example.org';
        $encCipher = \App\Services\PersonContactService::encrypt($encEmail);
        $encHash = \App\Services\PersonContactService::emailIndex($encEmail);
        $this->db->table('person')->insert([
            'first_name' => 'Encrypted', 'last_name' => 'Cleric',
            'email' => $encCipher, 'email_hash' => $encHash,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $encPersonId = (int) $this->db->insertID();
        $this->created['person'][] = $encPersonId;
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $encPersonId, 'order_code' => 'priest',
            'verification_status' => 'verified', 'verified_by_user_id' => $ord1['user_id'], 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->seedStanding($encPersonId, $d1, 'resident', date('Y-m-d', strtotime('-1 year')));

        $searchRes = $service->searchEligibleClergyForDiocese($d1, $encEmail);
        self::assertCount(1, $searchRes);
        self::assertSame($encEmail, $searchRes[0]['email']);

        $tEnc = (int) $service->initiateByDiocese($canon1['user_id'], $d1, $encPersonId, $d2, $today, 'email', 'Email Ref #9');
        $detailedEnc = $service->findDetailed($tEnc);
        self::assertSame($encEmail, $detailedEnc['person_email']);

        self::assertTrue($service->issueLetters($tEnc, $ord1['user_id'], 'LD-ENC', 'CPG-ENC', true));
        // Reject delivery date earlier than issued_on.
        self::assertFalse($service->recordDelivery($tEnc, $canon1['user_id'], 'certified_mail', 'USPS-1', date('Y-m-d', strtotime('-2 days'))));
        self::assertSame('INVALID_DATE', $service->lastErrorCode());
        // Reject portal_and_email for non-portal cleric.
        self::assertFalse($service->recordDelivery($tEnc, $canon1['user_id'], 'portal_and_email', null, $today));
        self::assertSame('PORTAL_ACCOUNT_REQUIRED', $service->lastErrorCode());
        // Valid delivery + cleric-only resend when issued; reject resend when on_hold.
        $this->notifications = [];
        self::assertTrue($service->recordDelivery($tEnc, $canon1['user_id'], 'certified_mail', 'USPS-1', $today, true));
        self::assertCount(1, $this->notifications);
        self::assertTrue($service->markReceived($tEnc, $ord2['user_id'], $today));
        self::assertTrue($service->placeOnHold($tEnc, $ord2['user_id'], 'Title IV inquiry'));
        self::assertFalse($service->recordDelivery($tEnc, $canon1['user_id'], 'certified_mail', 'USPS-2', $today, true));
        self::assertSame('INVALID_STATE', $service->lastErrorCode());

        // Cleric later receives portal account and can withdraw transfer initiated with user_id = null.
        $laterUser = $this->seedUser($d1, 'later.portal');
        $this->db->table('user_person')->where('user_id', $laterUser['user_id'])->update(['person_id' => $encPersonId]);
        $this->db->table('profile')->where('user_id', $laterUser['user_id'])->update(['person_id' => $encPersonId]);
        self::assertTrue($service->withdraw($tEnc, $laterUser['user_id']));

        // Office-recorded withdrawal persists withdrawal_evidence_reference without overwriting request/letters refs.
        $priestOfficeW = $this->seedCleric($d1, 'priest', 'resident');
        $tOffW = (int) $service->initiateByDiocese($canon1['user_id'], $d1, $priestOfficeW['person_id'], $d2, $today, 'written_letter', 'Orig Req Ref');
        self::assertTrue($service->withdraw($tOffW, $canon1['user_id'], 'Signed Withdrawal #77'));
        $offWRow = $service->findDetailed($tOffW);
        self::assertSame('Orig Req Ref', $offWRow['request_evidence_reference']);
        self::assertSame('Signed Withdrawal #77', $offWRow['withdrawal_evidence_reference']);
    }

    private function authz(): ClergyAuthorizationService
    {
        return new ClergyAuthorizationService($this->db, static fn (): bool => true);
    }

    private function transferService(): ClergyTransferService
    {
        $authz = $this->authz();
        $committee = new StandingCommitteeService($this->db);
        $authority = new EcclesiasticalAuthorityService($this->db, $authz, $committee);
        $review = new ClergyReviewService($this->db, $authz);

        return new ClergyTransferService(
            $this->db,
            $authz,
            $authority,
            $committee,
            $review,
            function (string $event, array $transfer): void {
                $this->notifications[] = ['event' => $event, 'transfer_id' => (int) ($transfer['id'] ?? 0)];
            }
        );
    }

    private function seedDiocese(string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert(['name' => 'Prov ' . $this->seq++, 'province_number' => '1', 'created_at' => $now, 'updated_at' => $now]);
        $provId = (int) $this->db->insertID();
        $this->created['province'][] = $provId;
        $this->db->table('diocese')->insert(['province_id' => $provId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        $dioceseId = (int) $this->db->insertID();
        $this->created['diocese'][] = $dioceseId;

        return $dioceseId;
    }

    private function seedParish(int $dioceseId, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('parish')->insert(['diocese_id' => $dioceseId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        $parishId = (int) $this->db->insertID();
        $this->created['parish'][] = $parishId;

        return $parishId;
    }

    /** @return array{user_id: int, person_id: int} */
    private function seedUser(int $dioceseId, string $slug, ?int $parishId = null): array
    {
        $n = $this->seq++;
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert(['username' => $slug . '.' . $n, 'active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $userId = (int) $this->db->insertID();
        $this->created['users'][] = $userId;
        $this->db->table('person')->insert(['first_name' => 'First' . $n, 'last_name' => 'Last' . $n, 'created_at' => $now, 'updated_at' => $now]);
        $personId = (int) $this->db->insertID();
        $this->created['person'][] = $personId;
        $this->db->table('user_person')->insert(['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1, 'created_at' => $now]);
        $this->db->table('profile')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'diocese_id' => $dioceseId, 'parish_id' => $parishId,
            'first_name' => 'First' . $n, 'last_name' => 'Last' . $n, 'portal_access' => 'enabled',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId, 'type' => 'email_password',
            'secret' => $slug . '.' . $n . '@example.org', 'secret2' => 'hash',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return ['user_id' => $userId, 'person_id' => $personId];
    }

    /** @return array{user_id: int, person_id: int} */
    private function seedCleric(int $dioceseId, string $orderCode, string $standingCode, ?int $parishId = null): array
    {
        $u = $this->seedUser($dioceseId, 'cleric.' . $orderCode, $parishId);
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $u['person_id'], 'order_code' => $orderCode,
            'verification_status' => 'verified', 'verified_by_user_id' => 1, 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->seedStanding($u['person_id'], $dioceseId, $standingCode, date('Y-m-d', strtotime('-1 year')));

        return $u;
    }

    private function seedStanding(int $personId, int $dioceseId, string $statusCode, string $effectiveFrom): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId, 'diocese_id' => $dioceseId,
            'status_code' => $statusCode, 'effective_from' => $effectiveFrom,
            'verified_by_user_id' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    /** @return array{user_id: int, person_id: int, position_id: int} */
    private function seedOrdinary(int $dioceseId, int $approverId): array
    {
        $u = $this->seedUser($dioceseId, 'ordinary');
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $u['person_id'], 'order_code' => 'bishop',
            'verification_status' => 'verified', 'verified_by_user_id' => $approverId, 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->seedStanding($u['person_id'], $dioceseId, 'licensed', date('Y-m-d', strtotime('-1 year')));
        $this->db->table('leadership_position')->insert([
            'user_id' => $u['user_id'], 'person_id' => $u['person_id'],
            'scope_type' => 'diocese', 'diocese_id' => $dioceseId,
            'title' => 'Diocesan Bishop', 'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy', 'clergy_order' => 'bishop',
            'active' => 1, 'started_at' => date('Y-m-d', strtotime('-1 year')),
            'approved_by_user_id' => $approverId, 'approved_at' => $now,
            'approval_evidence_reference' => 'ord-reg', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $posId = (int) $this->db->insertID();
        foreach (ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop'] as $perm) {
            $this->db->table('clergy_access_grant')->insert([
                'user_id' => $u['user_id'], 'permission' => $perm,
                'scope_type' => 'diocese', 'scope_id' => $dioceseId,
                'source_position_id' => $posId, 'grant_type' => 'office',
                'granted_by_user_id' => $approverId, 'starts_at' => $now, 'created_at' => $now,
            ]);
        }

        return ['user_id' => $u['user_id'], 'person_id' => $u['person_id'], 'position_id' => $posId];
    }

    private function seedRectorOffice(int $parishId, int $userId, int $personId, int $approverId): int
    {
        $posId = $this->stageRectorOffice($parishId, $userId, $personId, $approverId);
        $review = new ClergyReviewService($this->db, $this->authz());
        self::assertTrue($review->approveOffice($posId, $approverId, 'Rector Institution'));

        return $posId;
    }

    private function stageRectorOffice(int $parishId, int $userId, int $personId, int $appointedBy): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('leadership_position')->insert([
            'user_id' => $userId, 'person_id' => $personId,
            'scope_type' => 'parish', 'parish_id' => $parishId,
            'title' => 'Rector', 'role_code' => 'rector',
            'role_category' => 'clergy', 'clergy_order' => 'priest',
            'pastoral_in_charge' => 0, 'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')),
            'appointed_by_user_id' => $appointedBy, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }
}
