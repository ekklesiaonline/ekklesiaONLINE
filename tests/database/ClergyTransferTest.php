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

        // Verify transfer record + Canon III.9.4.e certificate.
        $accepted = $service->findDetailed($transferId);
        self::assertSame('accepted', $accepted['status_code']);
        self::assertSame($today, $accepted['accepted_on']);
        self::assertSame($today, $accepted['certificate_issued_on']);
        self::assertStringContainsString('canonically transferred', $service->renderTransferCertificateText($accepted));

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

        // Notifications fired for issued and accepted.
        $events = array_column($this->notifications, 'event');
        self::assertSame(['issued', 'accepted'], $events);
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
        // If certificate_issued_on is NULL on an accepted transfer into d2, approving Rector in d2 fails; when set, succeeds!
        $stagedPosId = $this->stageRectorOffice($toParish, $p2['user_id'], $p2['person_id'], $ord2['user_id']);
        $this->db->table('clergy_transfer')->where('id', $t2)->update(['certificate_issued_on' => null]);
        $review = new ClergyReviewService($this->db, $this->authz());
        self::assertFalse($review->approveOffice($stagedPosId, $ord2['user_id'], 'Rector Call Approval'));

        $this->db->table('clergy_transfer')->where('id', $t2)->update(['certificate_issued_on' => date('Y-m-d')]);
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
