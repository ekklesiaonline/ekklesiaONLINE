<?php

declare(strict_types=1);

namespace Tests;

use App\Services\ClergyAuthorizationService;
use App\Services\ClergyGrantReconciliationService;
use App\Services\ClergyReviewService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

final class ClergyReviewTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    /** @var array<string, list<int>> */
    private array $created = [];

    protected function tearDown(): void
    {
        $userIds = $this->created['users'] ?? [];
        if ($userIds !== []) {
            foreach (['clergy_access_grant', 'permission_role_sync_managed', 'auth_permissions_users'] as $table) {
                $this->db->table($table)->whereIn('user_id', $userIds)->delete();
            }
            $this->db->table('clergy_transition_candidate')->whereIn('user_id', $userIds)->delete();
        }
        $personIds = $this->created['person'] ?? [];
        if ($personIds !== []) {
            foreach (['clergy_ordination', 'clergy_canonical_status', 'leadership_position'] as $table) {
                $this->db->table($table)->whereIn('person_id', $personIds)->delete();
            }
        }
        if (! empty($this->created['diocese'])) {
            $this->db->table('diocese_setting')->whereIn('diocese_id', $this->created['diocese'])
                ->whereIn('key', ['governance.report.signatures_enabled', 'governance.report.signatures_policy_reference'])
                ->delete();
        }
        foreach (['user_person', 'profile', 'auth_identities', 'users', 'person', 'parish', 'diocese', 'province'] as $table) {
            if (! empty($this->created[$table])) {
                $this->db->table($table)->whereIn('id', $this->created[$table])->delete();
            }
        }
        parent::tearDown();
    }

    public function testApprovalGrantsOnlyExactParishAndRevocationCleansManagedDirectPermissions(): void
    {
        [$diocese, $parish, $other] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [$priestUser, $priestPerson] = $this->account();
        $this->verified($priestPerson, $diocese, 'priest');
        $officeId = $this->office($priestUser, $priestPerson, 'parish', $parish, 'rector', null);
        $auth = $this->authorization();
        $review = new ClergyReviewService($this->db, $auth);
        self::assertTrue($review->approveOffice($officeId, $reviewer, 'appointment-letter-1'));
        self::assertFalse($review->approveOffice($officeId, $reviewer, 'appointment-letter-1'));
        self::assertSame(count(ClergyReviewService::OFFICE_PERMISSIONS['rector']), $this->db->table('clergy_access_grant')->where('source_position_id', $officeId)->countAllResults());
        self::assertTrue($auth->allows($priestUser, 'registration.moderate', 'parish', $parish));
        self::assertTrue($auth->allows($priestUser, 'governance.report.finalize_clergy', 'parish', $parish));
        self::assertFalse($auth->allows($priestUser, 'governance.report.finalize_clergy', 'parish', $other));
        self::assertFalse($auth->allows($priestUser, 'governance.diocese.approve', 'diocese', $diocese));
        self::assertTrue($review->revokeOffice($officeId, $reviewer));
        self::assertFalse($auth->allows($priestUser, 'registration.moderate', 'parish', $parish));
        self::assertFalse($auth->allows($priestUser, 'governance.report.finalize_clergy', 'parish', $parish));
        self::assertSame(0, $this->db->table('auth_permissions_users')->where('user_id', $priestUser)
            ->where('permission', 'governance.report.finalize_clergy')->countAllResults());
    }

    public function testRevokeOfficeRefusesLayOffices(): void
    {
        [$diocese, $parish] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [$layUser, $layPerson] = $this->account();
        $review = new ClergyReviewService($this->db, $this->authorization());
        foreach (['warden', 'rector'] as $roleCode) {
            $layOffice = $this->row('leadership_position', [
                'user_id' => $layUser, 'person_id' => $layPerson, 'scope_type' => 'parish',
                'parish_id' => $parish, 'title' => $roleCode, 'role_code' => $roleCode,
                'role_category' => 'lay_staff', 'active' => 1,
                'started_at' => date('Y-m-d', strtotime('-1 month')),
            ]);
            self::assertFalse($review->revokeOffice($layOffice, $reviewer));
            self::assertSame(1, $this->db->table('leadership_position')->where('id', $layOffice)->countAllResults());
        }
    }

    public function testRevokeOfficeWithdrawsStagedTitleOnlyClergyOffice(): void
    {
        [$diocese] = $this->places();
        [$ordinary] = $this->ordinary($diocese);
        [$canonUser, $canonPerson] = $this->account();
        $this->verified($canonPerson, $diocese, 'priest');
        $canonOfficeId = $this->office($canonUser, $canonPerson, 'diocese', $diocese, 'canon_to_ordinary', null);
        self::assertNull($this->db->table('leadership_position')->where('id', $canonOfficeId)->get()->getRow('approved_at'));

        $review = new ClergyReviewService($this->db, $this->authorization());
        self::assertTrue($review->revokeOffice($canonOfficeId, $ordinary));

        $office = $this->db->table('leadership_position')->where('id', $canonOfficeId)->get()->getRowArray();
        self::assertSame(0, (int) $office['active']);
        self::assertNotNull($office['revoked_at']);
        self::assertSame(1, $this->db->table('leadership_position')->where('id', $canonOfficeId)->countAllResults());
        self::assertSame(0, $this->db->table('clergy_access_grant')
            ->where('source_position_id', $canonOfficeId)->countAllResults());
    }

    public function testOrdinaryCannotVerifySelfOrApproveAnotherConcurrentOrdinary(): void
    {
        [$diocese] = $this->places();
        [$reviewer, $reviewerPerson] = $this->ordinary($diocese);
        $review = new ClergyReviewService($this->db, $this->authorization());
        self::assertNull($review->verifyOrdination($reviewerPerson, $diocese, 'priest', null,
            date('Y-m-d'), 'diocesan register', $reviewer));
        [$bishopUser, $bishopPerson] = $this->account();
        $this->verified($bishopPerson, $diocese, 'bishop');
        $anotherOrdinary = $this->office($bishopUser, $bishopPerson, 'diocese', $diocese, 'diocesan_bishop', null);
        self::assertFalse($review->approveOffice($anotherOrdinary, $reviewer, 'appointment-letter-2'));
        self::assertSame(0, $this->db->table('clergy_access_grant')
            ->where('source_position_id', $anotherOrdinary)->countAllResults());
    }

    public function testPersonWithoutPortalAccountCanHaveDocumentedOrdinationButNoAppGrant(): void
    {
        [$diocese, $parish] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        $personId = $this->row('person', ['first_name' => 'No', 'last_name' => 'Portal']);
        // Non-portal people enter through parish people flows, so the
        // realistic registry presence is a parish affiliation.
        $this->row('parish_affiliation', [
            'person_id' => $personId, 'parish_id' => $parish, 'membership_status' => 'member',
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());
        // The shared test schema may already hold other grants; the invariant
        // is that documenting ordination + standing alone adds none.
        $grantsBefore = $this->db->table('clergy_access_grant')->countAllResults();
        $id = $review->verifyOrdination($personId, $diocese, 'deacon', 'vocational',
            date('Y-m-d', strtotime('-1 year')), 'register-1', $reviewer);
        self::assertNotNull($id);
        self::assertNotNull($review->recordStanding($personId, $diocese, 'licensed',
            date('Y-m-d'), null, 'license-1', $reviewer));
        self::assertSame($grantsBefore, $this->db->table('clergy_access_grant')->countAllResults());
        self::assertSame(0, $this->db->table('leadership_position')->where('person_id', $personId)->countAllResults());
    }

    public function testVacancyDelegationExpiresWhenRectorArrivesAndCanBeRevoked(): void
    {
        [$diocese, $parish, $other] = $this->places();
        [$ordinary] = $this->ordinary($diocese);
        [$priest, $person] = $this->account();
        $this->verified($person, $diocese, 'priest');
        $auth = $this->authorization();
        $review = new ClergyReviewService($this->db, $auth);
        $id = $review->issueParishVacancyDelegation($ordinary, $priest, $parish,
            date('Y-m-d', strtotime('+7 days')), 'vacancy-appointment-1');
        self::assertNotNull($id);
        self::assertTrue($auth->allows($priest, 'governance.report.finalize_clergy', 'parish', $parish));
        self::assertFalse($auth->allows($priest, 'governance.report.finalize_clergy', 'parish', $other));
        [$rectorUser, $rectorPerson] = $this->account();
        $this->verified($rectorPerson, $diocese, 'priest');
        $this->office($rectorUser, $rectorPerson, 'parish', $parish, 'rector', 999);
        self::assertFalse($auth->allows($priest, 'governance.report.finalize_clergy', 'parish', $parish));
        self::assertTrue($review->revokeDelegation($id, $ordinary));
        self::assertSame(0, $this->db->table('auth_permissions_users')->where('user_id', $priest)
            ->where('permission', 'governance.report.finalize_clergy')->countAllResults());
    }

    public function testAcceptingLegacyClergyCandidateDoesNotProvisionAnyAccess(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [$candidateUser, $candidatePerson] = $this->account();
        $this->db->table('profile')->where('user_id', $candidateUser)
            ->update(['diocese_id' => $diocese]);
        $this->verified($candidatePerson, $diocese, 'priest');
        $candidateId = $this->row('clergy_transition_candidate', [
            'source_type' => 'legacy_group', 'source_id' => 301,
            'user_id' => $candidateUser, 'person_id' => $candidatePerson,
            'review_status' => 'pending',
        ]);
        self::assertTrue((new ClergyReviewService($this->db, $this->authorization()))
            ->reviewCandidate($candidateId, $diocese, 'approved', 'priest', null, $reviewer));
        self::assertSame('approved', $this->db->table('clergy_transition_candidate')
            ->where('id', $candidateId)->get()->getRow('review_status'));
        self::assertSame(0, $this->db->table('clergy_access_grant')
            ->where('user_id', $candidateUser)->countAllResults());
        self::assertSame(0, $this->db->table('auth_permissions_users')
            ->where('user_id', $candidateUser)->countAllResults());
    }

    public function testExpiryReconciliationDoesNotTouchManualPermissions(): void
    {
        [$diocese, $parish] = $this->places();
        [$ordinary] = $this->ordinary($diocese);
        [$priest, $person] = $this->account();
        $this->verified($person, $diocese, 'priest');
        $id = (new ClergyReviewService($this->db, $this->authorization()))
            ->issueParishVacancyDelegation($ordinary, $priest, $parish,
                date('Y-m-d', strtotime('+7 days')), 'vacancy-document');
        self::assertNotNull($id);
        $this->db->table('clergy_access_grant')->where('id', $id)
            ->update(['ends_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
        $this->row('auth_permissions_users', [
            'user_id' => $priest, 'permission' => 'member.edit',
        ]);
        $reconcile = new ClergyGrantReconciliationService($this->db);
        self::assertSame(1, $reconcile->reconcile()['stale_sources']);
        self::assertSame(1, $this->db->table('permission_role_sync_managed')
            ->where('source_type', 'delegation')->where('source_key', (string) $id)->countAllResults());
        self::assertSame(1, $reconcile->reconcile(true)['removed_permissions']);
        self::assertSame(1, $this->db->table('auth_permissions_users')
            ->where('user_id', $priest)->where('permission', 'member.edit')->countAllResults());
        self::assertSame(0, $this->db->table('auth_permissions_users')
            ->where('user_id', $priest)
            ->where('permission', 'governance.report.finalize_clergy')->countAllResults());
    }

    public function testOnlyVerifiedOrdinaryCanEnableLocalReportSignaturePolicy(): void
    {
        [$diocese] = $this->places();
        [$ordinary] = $this->ordinary($diocese);
        [$admin] = $this->account();
        $review = new ClergyReviewService($this->db, $this->authorization());
        self::assertFalse($review->setReportSignaturePolicy($admin, $diocese, true, 'diocesan-decision-1'));
        self::assertTrue($review->setReportSignaturePolicy($ordinary, $diocese, true, 'diocesan-decision-1'));
        self::assertSame('1', $this->db->table('diocese_setting')->where('diocese_id', $diocese)
            ->where('key', 'governance.report.signatures_enabled')->get()->getRow('value'));
        self::assertTrue($review->setReportSignaturePolicy($ordinary, $diocese, false, 'diocesan-decision-2'));
        self::assertSame('0', $this->db->table('diocese_setting')->where('diocese_id', $diocese)
            ->where('key', 'governance.report.signatures_enabled')->get()->getRow('value'));
    }

    public function testLiftSuspensionClosesWindowAndIsGuardedAgainstDoubleLift(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        $person = $this->row('person', ['first_name' => 'Suspended', 'last_name' => 'Cleric']);
        $statusId = $this->row('clergy_canonical_status', [
            'person_id' => $person, 'diocese_id' => $diocese, 'status_code' => 'suspended',
            'effective_from' => date('Y-m-d', strtotime('-1 month')),
            'evidence_reference' => 'penal-decree-1', 'verified_by_user_id' => 999,
        ]);
        $auth = $this->authorization();
        $review = new ClergyReviewService($this->db, $auth);
        self::assertTrue($auth->hasSystemWideSuspension($person));
        self::assertTrue($auth->hasDisqualifyingStanding($person, $diocese));

        $liftedOn = date('Y-m-d', strtotime('-1 day'));
        self::assertTrue($review->liftStanding($statusId, $liftedOn, 'lifting-decree-1', $reviewer));
        $row = $this->db->table('clergy_canonical_status')->where('id', $statusId)->get()->getRowArray();
        self::assertSame($liftedOn, $row['effective_to']);
        self::assertSame('lifting-decree-1', $row['lift_evidence_reference']);
        self::assertSame($reviewer, (int) $row['lifted_by_user_id']);
        self::assertNotNull($row['lifted_at']);
        self::assertSame('penal-decree-1', $row['evidence_reference']);
        self::assertSame(999, (int) $row['verified_by_user_id']);
        self::assertFalse($auth->hasSystemWideSuspension($person));
        self::assertFalse($auth->hasDisqualifyingStanding($person, $diocese));
        self::assertSame(0, $review->activePositiveStandingCount($person, $diocese));

        // An already-lifted row cannot be lifted twice.
        self::assertNull($review->liftStanding($statusId, date('Y-m-d'), 'lifting-decree-2', $reviewer));
    }

    public function testLiftSuspensionShortensAScheduledEndDate(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        $person = $this->row('person', ['first_name' => 'Scheduled', 'last_name' => 'Cleric']);
        $statusId = $this->row('clergy_canonical_status', [
            'person_id' => $person, 'diocese_id' => $diocese, 'status_code' => 'suspended',
            'effective_from' => date('Y-m-d', strtotime('-1 month')),
            'effective_to' => date('Y-m-d', strtotime('+6 months')),
            'evidence_reference' => 'penal-decree-9', 'verified_by_user_id' => 999,
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        // Early lift of a scheduled suspension shortens the window.
        self::assertTrue($review->liftStanding($statusId, date('Y-m-d'), 'early-lift-1', $reviewer));
        $row = $this->db->table('clergy_canonical_status')->where('id', $statusId)->get()->getRowArray();
        self::assertSame(date('Y-m-d'), $row['effective_to']);
        self::assertSame('early-lift-1', $row['lift_evidence_reference']);

        // A same-day lifted row still counts as active (effective_to >= today);
        // a second lift must not overwrite the first lift's evidence.
        self::assertNull($review->liftStanding($statusId, date('Y-m-d'), 'early-lift-2', $reviewer));
        $row = $this->db->table('clergy_canonical_status')->where('id', $statusId)->get()->getRowArray();
        self::assertSame('early-lift-1', $row['lift_evidence_reference']);

        // A row whose window has already ended cannot be lifted.
        $endedId = $this->row('clergy_canonical_status', [
            'person_id' => $person, 'diocese_id' => $diocese, 'status_code' => 'suspended',
            'effective_from' => date('Y-m-d', strtotime('-2 months')),
            'effective_to' => date('Y-m-d', strtotime('-1 month')),
        ]);
        self::assertNull($review->liftStanding($endedId, date('Y-m-d'), 'too-late', $reviewer));
    }

    public function testLiftSuspensionRejectsInvalidDatesEvidenceStatusAndReviewers(): void
    {
        [$diocese] = $this->places();
        [$reviewer, $reviewerPerson] = $this->ordinary($diocese);
        $person = $this->row('person', ['first_name' => 'Suspended', 'last_name' => 'Cleric']);
        $review = new ClergyReviewService($this->db, $this->authorization());
        $make = function (string $status, string $from) use ($person, $diocese): int {
            return $this->row('clergy_canonical_status', [
                'person_id' => $person, 'diocese_id' => $diocese, 'status_code' => $status,
                'effective_from' => $from, 'evidence_reference' => 'decree', 'verified_by_user_id' => 999,
            ]);
        };

        $today = date('Y-m-d');
        $id = $make('inhibited', date('Y-m-d', strtotime('-1 month')));
        self::assertNull($review->liftStanding($id, date('Y-m-d', strtotime('+1 day')), 'decree-lift', $reviewer)); // future
        self::assertNull($review->liftStanding($id, 'not-a-date', 'decree-lift', $reviewer));
        self::assertNull($review->liftStanding($id, date('Y-m-d', strtotime('-2 months')), 'decree-lift', $reviewer)); // before effective_from
        self::assertNull($review->liftStanding($id, $today, '   ', $reviewer));
        self::assertNull($review->liftStanding($id, $today, str_repeat('x', 256), $reviewer));

        // Non-suspension codes are not liftable.
        self::assertNull($review->liftStanding($make('licensed', date('Y-m-d', strtotime('-1 month'))), $today, 'd', $reviewer));
        self::assertNull($review->liftStanding($make('retired', date('Y-m-d', strtotime('-1 month'))), $today, 'd', $reviewer));

        // A reviewer from another diocese lacks clergy.ordination.verify here.
        $otherDiocese = $this->row('diocese', ['province_id' => $this->created['province'][0], 'name' => 'Other']);
        [$otherReviewer] = $this->ordinary($otherDiocese);
        self::assertNull($review->liftStanding($id, $today, 'decree-lift', $otherReviewer));

        self::assertTrue($review->liftStanding($id, $today, 'decree-lift', $reviewer));

        // Self-review is rejected. (Checked last: a live suspension on the
        // reviewer would also strip their own standing for other assertions.)
        $ownRow = $this->row('clergy_canonical_status', [
            'person_id' => $reviewerPerson, 'diocese_id' => $diocese, 'status_code' => 'suspended',
            'effective_from' => $today, 'verified_by_user_id' => 999,
        ]);
        self::assertNull($review->liftStanding($ownRow, $today, 'decree-lift', $reviewer));
    }

    public function testCanonToOrdinaryStagesButCannotApproveOrHoldEcclesialKeys(): void
    {
        [$diocese, $parish] = $this->places();
        [$ordinary] = $this->ordinary($diocese);
        [$canonUser, $canonPerson] = $this->account();
        $this->verified($canonPerson, $diocese, 'priest');

        $positions = new \App\Services\LeadershipPositionService();
        self::assertSame('priest', $positions->requiredOrderForOffice('canon_to_ordinary'));

        // The canon office stages unapproved and validates as a diocese-scoped priest office.
        $canonOfficeId = $this->office($canonUser, $canonPerson, 'diocese', $diocese, 'canon_to_ordinary', null);
        $canonOffice = $this->db->table('leadership_position')->where('id', $canonOfficeId)->get()->getRowArray();
        self::assertNull($canonOffice['approved_at']);
        self::assertTrue($positions->validPositionPayload($canonOffice));

        $auth = $this->authorization();
        // Title-only: the canon holds no ecclesial approval authority in any diocese.
        foreach (['clergy.appointment.manage', 'clergy.ordination.verify', 'governance.diocese.approve'] as $permission) {
            self::assertFalse($auth->allows($canonUser, $permission, 'diocese', $diocese));
        }

        $review = new ClergyReviewService($this->db, $auth);
        // approveOffice() rejects a canon position outright: it is not in OFFICE_PERMISSIONS.
        self::assertFalse($review->approveOffice($canonOfficeId, $ordinary, 'canon-appointment-1'));
        self::assertSame(0, $this->db->table('clergy_access_grant')
            ->where('source_position_id', $canonOfficeId)->countAllResults());

        // The canon stages a subordinate office; only the ordinary can approve it.
        [$rectorUser, $rectorPerson] = $this->account();
        $this->verified($rectorPerson, $diocese, 'priest');
        $rectorOfficeId = $this->office($rectorUser, $rectorPerson, 'parish', $parish, 'rector', null);
        self::assertFalse($review->approveOffice($rectorOfficeId, $canonUser, 'canon-staged-1'));
        self::assertTrue($review->approveOffice($rectorOfficeId, $ordinary, 'canon-staged-1'));
        self::assertSame(count(ClergyReviewService::OFFICE_PERMISSIONS['rector']), $this->db->table('clergy_access_grant')
            ->where('source_position_id', $rectorOfficeId)->countAllResults());

        // Approval confers nothing back on the canon: still zero grants and no keys.
        self::assertSame(0, $this->db->table('clergy_access_grant')
            ->where('user_id', $canonUser)->countAllResults());
        self::assertFalse($auth->allows($canonUser, 'clergy.appointment.manage', 'diocese', $diocese));
    }

    public function testVerifyOrdinationRequiresDateAndOrderSpecificFields(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->verifyOrdination($person, $diocese, 'priest', null,
            null, 'priestly-ordination-register', $reviewer));
        self::assertNull($review->verifyOrdination($person, $diocese, 'deacon', null,
            date('Y-m-d', strtotime('-2 years')), 'diaconal-ordination-register', $reviewer));
        self::assertNull($review->verifyOrdination($person, $diocese, 'priest', 'transitional',
            date('Y-m-d', strtotime('-1 year')), 'priestly-ordination-register', $reviewer));
        self::assertNull($review->verifyOrdination($person, $diocese, 'priest', null,
            'not-a-date', 'priestly-ordination-register', $reviewer));

        $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'ordained_on' => date('Y-m-d', strtotime('-2 years')),
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        self::assertNotNull($review->verifyOrdination($person, $diocese, 'priest', null,
            date('Y-m-d', strtotime('-1 year')), 'priestly-ordination-register', $reviewer));
    }

    public function testPriestVerificationRequiresVerifiedDeaconOrdination(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertSame('deacon', $review->missingOrdinationPrerequisite($person, 'priest'));
        self::assertNull($review->verifyOrdination($person, $diocese, 'priest', null,
            date('Y-m-d', strtotime('-1 year')), 'priestly-ordination-register', $reviewer));

        $deaconOrdainedOn = date('Y-m-d', strtotime('-2 years'));
        self::assertNotNull($review->verifyOrdination($person, $diocese, 'deacon', 'transitional',
            $deaconOrdainedOn, 'diaconal-ordination-register', $reviewer));
        self::assertNull($review->missingOrdinationPrerequisite($person, 'priest'));
        self::assertFalse($review->ordinationDateIsAfterRequiredPriorOrder($person, 'priest', $deaconOrdainedOn));
        self::assertNull($review->verifyOrdination($person, $diocese, 'priest', null,
            $deaconOrdainedOn, 'priestly-ordination-register', $reviewer));
        self::assertNull($review->verifyOrdination($person, $diocese, 'priest', null,
            date('Y-m-d', strtotime($deaconOrdainedOn . ' -1 day')), 'priestly-ordination-register', $reviewer));
        self::assertNotNull($review->verifyOrdination($person, $diocese, 'priest', null,
            date('Y-m-d', strtotime('-1 year')), 'priestly-ordination-register', $reviewer));
    }

    public function testBishopVerificationRequiresVerifiedPriestOrdination(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertSame('priest', $review->missingOrdinationPrerequisite($person, 'bishop'));
        self::assertNull($review->verifyOrdination($person, $diocese, 'bishop', null,
            date('Y-m-d'), 'episcopal-ordination-register', $reviewer));

        self::assertNotNull($review->verifyOrdination($person, $diocese, 'deacon', 'transitional',
            date('Y-m-d', strtotime('-3 years')), 'diaconal-ordination-register', $reviewer));
        $priestOrdainedOn = date('Y-m-d', strtotime('-2 years'));
        self::assertNotNull($review->verifyOrdination($person, $diocese, 'priest', null,
            $priestOrdainedOn, 'priestly-ordination-register', $reviewer));
        self::assertNull($review->missingOrdinationPrerequisite($person, 'bishop'));
        self::assertFalse($review->ordinationDateIsAfterRequiredPriorOrder($person, 'bishop', $priestOrdainedOn));
        self::assertNull($review->verifyOrdination($person, $diocese, 'bishop', null,
            $priestOrdainedOn, 'episcopal-ordination-register', $reviewer));
        self::assertNull($review->verifyOrdination($person, $diocese, 'bishop', null,
            date('Y-m-d', strtotime($priestOrdainedOn . ' -1 day')), 'episcopal-ordination-register', $reviewer));
        self::assertNotNull($review->verifyOrdination($person, $diocese, 'bishop', null,
            date('Y-m-d', strtotime('-1 year')), 'episcopal-ordination-register', $reviewer));
    }

    public function testVerifyOrdinationDoesNotOverwriteExistingVerifiedEvidence(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $originalDate = date('Y-m-d', strtotime('-3 years'));
        $ordinationId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'deacon_track' => 'transitional',
            'ordained_on' => $originalDate,
            'evidence_reference' => 'original-register-citation',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->verifyOrdination($person, $diocese, 'deacon', 'transitional',
            date('Y-m-d', strtotime('-2 years')), 'conflicting-citation', $reviewer));

        self::assertSame(1, $this->db->table('clergy_ordination')
            ->where('person_id', $person)->where('order_code', 'deacon')->countAllResults());
        $row = $this->db->table('clergy_ordination')->where('id', $ordinationId)->get()->getRowArray();
        self::assertSame('original-register-citation', $row['evidence_reference']);
        self::assertSame($originalDate, $row['ordained_on']);
        self::assertSame(999, (int) $row['verified_by_user_id']);
    }

    public function testVerifyOrdinationUpdatesPendingExpectationInsteadOfDuplicatingIt(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'ordained_on' => date('Y-m-d', strtotime('-5 years')),
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $pendingId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'priest',
            'verification_status' => 'pending',
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());
        $ordainedOn = date('Y-m-d', strtotime('-4 years'));

        $verifiedId = $review->verifyOrdination($person, $diocese, 'priest', null,
            $ordainedOn, 'diocesan-register-vol-2-p-41', $reviewer);

        self::assertSame($pendingId, $verifiedId);
        self::assertSame(1, $this->db->table('clergy_ordination')
            ->where('person_id', $person)->where('order_code', 'priest')->countAllResults());
        $row = $this->db->table('clergy_ordination')->where('id', $pendingId)->get()->getRowArray();
        self::assertSame('verified', $row['verification_status']);
        self::assertSame($ordainedOn, $row['ordained_on']);
        self::assertSame('diocesan-register-vol-2-p-41', $row['evidence_reference']);
        self::assertSame($reviewer, (int) $row['verified_by_user_id']);
        self::assertNotNull($row['verified_at']);
    }

    public function testDismissOrdinationExpectationRemovesPendingRowAndAllowsFreshVerification(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $pendingId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'priest',
            'verification_status' => 'pending',
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertSame($pendingId, $review->dismissOrdinationExpectation(
            $person, $diocese, 'priest', 'wrong_order', $reviewer
        ));
        self::assertSame(0, $this->db->table('clergy_ordination')
            ->where('person_id', $person)->where('order_code', 'priest')->countAllResults());
        // A second dismissal finds nothing to remove.
        self::assertNull($review->dismissOrdinationExpectation(
            $person, $diocese, 'priest', 'duplicate', $reviewer
        ));

        // The order itself is not blocked: a genuine later verification
        // inserts a fresh canonical row once prerequisites are satisfied.
        self::assertNotNull($review->verifyOrdination($person, $diocese, 'deacon', 'transitional',
            date('Y-m-d', strtotime('-3 years')), 'diaconal-ordination-register', $reviewer));
        $freshId = $review->verifyOrdination($person, $diocese, 'priest', null,
            date('Y-m-d', strtotime('-1 year')), 'priestly-ordination-register', $reviewer);
        self::assertNotNull($freshId);
        self::assertNotSame($pendingId, $freshId);
        self::assertSame(1, $this->db->table('clergy_ordination')
            ->where('person_id', $person)->where('order_code', 'priest')
            ->where('verification_status', 'verified')->countAllResults());
    }

    public function testDismissOrdinationExpectationRefusesVerifiedRowsAndInvalidInput(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $verifiedId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'ordained_on' => date('Y-m-d', strtotime('-3 years')),
            'evidence_reference' => 'original-register-citation',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        // Verified ordinations are never dismissible.
        self::assertNull($review->dismissOrdinationExpectation(
            $person, $diocese, 'deacon', 'wrong_order', $reviewer
        ));
        self::assertSame(1, $this->db->table('clergy_ordination')->where('id', $verifiedId)->countAllResults());

        // Reason, order validity, and reviewer authority are all mandatory.
        $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'priest',
            'verification_status' => 'pending',
        ]);
        self::assertNull($review->dismissOrdinationExpectation($person, $diocese, 'priest', '', $reviewer));
        self::assertNull($review->dismissOrdinationExpectation($person, $diocese, 'priest', 'not-an-allowlisted-code', $reviewer));
        self::assertNull($review->dismissOrdinationExpectation($person, $diocese, 'cardinal', 'wrong_order', $reviewer));
        [$outsiderUser] = $this->account();
        self::assertNull($review->dismissOrdinationExpectation(
            $person, $diocese, 'priest', 'wrong_order', $outsiderUser
        ));
        self::assertSame(1, $this->db->table('clergy_ordination')
            ->where('person_id', $person)->where('order_code', 'priest')
            ->where('verification_status', 'pending')->countAllResults());
    }

    public function testDismissOrdinationExpectationRefusesPendingRowCarryingEvidence(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $anomalousId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'priest',
            'verification_status' => 'pending',
            'evidence_reference' => 'anomalous-imported-citation',
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->dismissOrdinationExpectation(
            $person, $diocese, 'priest', 'wrong_order', $reviewer
        ));
        $row = $this->db->table('clergy_ordination')->where('id', $anomalousId)->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame('anomalous-imported-citation', $row['evidence_reference']);
    }

    public function testDismissOrdinationExpectationRejectsPersonOutsideReviewerDiocese(): void
    {
        [$diocese] = $this->places();
        $otherDiocese = $this->row('diocese', [
            'province_id' => $this->created['province'][0],
            'name' => 'Other Diocese',
        ]);
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $otherDiocese);
        $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'priest',
            'verification_status' => 'pending',
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->dismissOrdinationExpectation(
            $person, $diocese, 'priest', 'not_in_diocese', $reviewer
        ));
        self::assertSame(1, $this->db->table('clergy_ordination')
            ->where('person_id', $person)->where('order_code', 'priest')
            ->where('verification_status', 'pending')->countAllResults());
    }

    public function testDismissOrdinationExpectationCannotBeSelfReviewed(): void
    {
        [$diocese] = $this->places();
        [$reviewer, $reviewerPerson] = $this->ordinary($diocese);
        $this->row('clergy_ordination', [
            'person_id' => $reviewerPerson,
            'order_code' => 'priest',
            'verification_status' => 'pending',
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->dismissOrdinationExpectation(
            $reviewerPerson, $diocese, 'priest', 'wrong_order', $reviewer
        ));
        self::assertSame(1, $this->db->table('clergy_ordination')
            ->where('person_id', $reviewerPerson)->where('order_code', 'priest')
            ->where('verification_status', 'pending')->countAllResults());
    }

    public function testCompleteOrdinationDateFillsMissingDateWithoutReplacingEvidence(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $ordinationId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'deacon_track' => 'transitional',
            'verification_status' => 'verified',
            'evidence_reference' => 'original-diaconal-evidence',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());
        $ordainedOn = date('Y-m-d', strtotime('-3 years'));

        self::assertSame($ordinationId, $review->completeOrdinationDate(
            $person, $diocese, 'deacon', $ordainedOn, 'date-completion-evidence', $reviewer
        ));

        $row = $this->db->table('clergy_ordination')->where('id', $ordinationId)->get()->getRowArray();
        self::assertSame($ordainedOn, $row['ordained_on']);
        self::assertSame('original-diaconal-evidence', $row['evidence_reference']);
        self::assertSame(999, (int) $row['verified_by_user_id']);
        self::assertSame('date-completion-evidence', $row['date_completion_evidence_reference']);
        self::assertSame($reviewer, (int) $row['date_completed_by_user_id']);
        self::assertNotNull($row['date_completed_at']);
        self::assertNull($review->completeOrdinationDate(
            $person, $diocese, 'deacon', $ordainedOn, 'second-completion-attempt', $reviewer
        ));
    }

    public function testCompletePriestOrdinationDatePreservesChronology(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $deaconOrdainedOn = date('Y-m-d', strtotime('-4 years'));
        $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'ordained_on' => $deaconOrdainedOn,
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $priestId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->completeOrdinationDate(
            $person, $diocese, 'priest', $deaconOrdainedOn, 'same-day-is-invalid', $reviewer
        ));
        self::assertNull($review->completeOrdinationDate(
            $person, $diocese, 'priest', date('Y-m-d', strtotime($deaconOrdainedOn . ' -1 day')), 'too-early', $reviewer
        ));
        self::assertSame($priestId, $review->completeOrdinationDate(
            $person, $diocese, 'priest', date('Y-m-d', strtotime('-2 years')), 'date-completion-evidence', $reviewer
        ));
    }

    public function testCompleteDeaconOrdinationDateCannotOvertakeDatedBishop(): void
    {
        [$diocese] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $diocese);
        $deaconId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'bishop',
            'ordained_on' => '2020-06-01',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->completeOrdinationDate(
            $person, $diocese, 'deacon', '2021-06-01', 'too-late', $reviewer
        ));
        self::assertNull($review->completeOrdinationDate(
            $person, $diocese, 'deacon', '2020-06-01', 'same-day-is-invalid', $reviewer
        ));
        self::assertSame($deaconId, $review->completeOrdinationDate(
            $person, $diocese, 'deacon', '2019-05-31', 'date-completion-evidence', $reviewer
        ));
    }

    public function testCompleteOrdinationDateRejectsPersonOutsideReviewerDiocese(): void
    {
        [$diocese] = $this->places();
        $otherDiocese = $this->row('diocese', [
            'province_id' => $this->created['province'][0],
            'name' => 'Other Diocese',
        ]);
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $otherDiocese);
        $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->completeOrdinationDate(
            $person, $diocese, 'deacon', '2019-05-31', 'cross-diocese-attempt', $reviewer
        ));
        self::assertNull($this->db->table('clergy_ordination')
            ->where('person_id', $person)->where('order_code', 'deacon')
            ->get()->getRow('ordained_on'));
    }

    public function testVerifyOrdinationRejectsPersonOutsideReviewerDiocese(): void
    {
        [$diocese] = $this->places();
        $otherDiocese = $this->row('diocese', [
            'province_id' => $this->created['province'][0],
            'name' => 'Other Diocese',
        ]);
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $otherDiocese);
        // Every other requirement is satisfied, so only jurisdiction can
        // stop the verification: the deacon prerequisite already holds.
        $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'ordained_on' => date('Y-m-d', strtotime('-3 years')),
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        // The exact attack from the security review: the victim's pending
        // expectation is a system-wide canonical row with no diocese column,
        // so jurisdiction must come from the person's own linkage.
        $pendingId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'priest',
            'verification_status' => 'pending',
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->verifyOrdination($person, $diocese, 'priest', null,
            date('Y-m-d', strtotime('-1 year')), 'cross-diocese-attempt', $reviewer));
        $row = $this->db->table('clergy_ordination')->where('id', $pendingId)->get()->getRowArray();
        self::assertSame('pending', $row['verification_status']);
        self::assertNull($row['verified_by_user_id']);
    }

    public function testVerifyOrdinationRejectsSoftDeletedAffiliationLinkage(): void
    {
        [$diocese, $parish] = $this->places();
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        // The person's only tie to the diocese is an affiliation that was
        // soft-deleted (replaceSecondaryAffiliationsForUser sets deleted_at
        // without closing the date window), so jurisdiction ended with it.
        $this->row('parish_affiliation', [
            'person_id' => $person, 'parish_id' => $parish, 'membership_status' => 'member',
            'deleted_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);
        $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'deacon',
            'ordained_on' => date('Y-m-d', strtotime('-3 years')),
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $pendingId = $this->row('clergy_ordination', [
            'person_id' => $person,
            'order_code' => 'priest',
            'verification_status' => 'pending',
        ]);
        $review = new ClergyReviewService($this->db, $this->authorization());

        self::assertNull($review->verifyOrdination($person, $diocese, 'priest', null,
            date('Y-m-d', strtotime('-1 year')), 'stale-linkage-attempt', $reviewer));
        self::assertSame('pending', $this->db->table('clergy_ordination')
            ->where('id', $pendingId)->get()->getRow('verification_status'));

        // A live affiliation in the same parish is genuine linkage and passes.
        $this->db->table('parish_affiliation')
            ->where('person_id', $person)->where('parish_id', $parish)
            ->update(['deleted_at' => null]);
        self::assertNotNull($review->verifyOrdination($person, $diocese, 'priest', null,
            date('Y-m-d', strtotime('-1 year')), 'restored-linkage', $reviewer));
    }

    public function testRecordStandingRejectsPersonOutsideReviewerDiocese(): void
    {
        [$diocese] = $this->places();
        $otherDiocese = $this->row('diocese', [
            'province_id' => $this->created['province'][0],
            'name' => 'Other Diocese',
        ]);
        [$reviewer] = $this->ordinary($diocese);
        [, $person] = $this->account();
        $this->licensed($person, $otherDiocese);
        $review = new ClergyReviewService($this->db, $this->authorization());

        // Without this guard the verification scope check is trivially
        // bypassable: the attacker would manufacture the linkage themselves.
        self::assertNull($review->recordStanding($person, $diocese, 'licensed',
            date('Y-m-d'), null, 'cross-diocese-attempt', $reviewer));
        self::assertSame(0, $this->db->table('clergy_canonical_status')
            ->where('person_id', $person)->where('diocese_id', $diocese)->countAllResults());
    }

    private function authorization(): ClergyAuthorizationService
    {
        return new ClergyAuthorizationService($this->db, static fn (): bool => true);
    }

    private function places(): array
    {
        $province = $this->row('province', ['name' => 'Province', 'province_number' => 'I']);
        $diocese = $this->row('diocese', ['province_id' => $province, 'name' => 'A Diocese']);
        $parish = $this->row('parish', ['diocese_id' => $diocese, 'name' => 'A Parish']);
        $other = $this->row('parish', ['diocese_id' => $diocese, 'name' => 'Another Parish']);
        return [$diocese, $parish, $other];
    }

    private function account(): array
    {
        $person = $this->row('person', ['first_name' => 'Test', 'last_name' => 'Cleric']);
        $user = $this->row('users', ['username' => 'review.' . uniqid(), 'active' => 1]);
        $this->row('auth_identities', ['user_id' => $user, 'type' => 'email_password', 'secret' => 'review@example.invalid']);
        $this->row('user_person', ['user_id' => $user, 'person_id' => $person, 'is_primary' => 1]);
        $this->row('profile', ['user_id' => $user, 'person_id' => $person, 'portal_access' => 'enabled']);
        return [$user, $person];
    }

    private function ordinary(int $diocese): array
    {
        [$user, $person] = $this->account();
        $this->verified($person, $diocese, 'bishop');
        $officeId = $this->office($user, $person, 'diocese', $diocese, 'diocesan_bishop', 999);
        foreach (['clergy.appointment.manage', 'clergy.ordination.verify', 'governance.diocese.approve'] as $permission) {
            $this->row('clergy_access_grant', [
                'user_id' => $user, 'permission' => $permission, 'scope_type' => 'diocese',
                'scope_id' => $diocese, 'source_position_id' => $officeId,
                'grant_type' => 'office', 'granted_by_user_id' => 999,
                'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            ]);
        }
        return [$user, $person];
    }

    private function licensed(int $person, int $diocese): void
    {
        $this->row('clergy_canonical_status', [
            'person_id' => $person, 'diocese_id' => $diocese, 'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
    }

    private function verified(int $person, int $diocese, string $order): void
    {
        $this->row('clergy_ordination', [
            'person_id' => $person, 'order_code' => $order, 'verification_status' => 'verified',
            'verified_by_user_id' => 999, 'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->row('clergy_canonical_status', [
            'person_id' => $person, 'diocese_id' => $diocese, 'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
    }

    private function office(int $user, int $person, string $scope, int $id, string $role, ?int $approver): int
    {
        return $this->row('leadership_position', [
            'user_id' => $user, 'person_id' => $person, 'scope_type' => $scope,
            $scope . '_id' => $id, 'title' => $role, 'role_code' => $role,
            'role_category' => 'clergy', 'clergy_order' => $role === 'diocesan_bishop' ? 'bishop' : 'priest',
            'active' => 1, 'started_at' => date('Y-m-d', strtotime('-3 months')),
            'approved_by_user_id' => $approver,
            'approved_at' => $approver !== null ? date('Y-m-d H:i:s') : null,
            'approval_evidence_reference' => $approver !== null ? 'diocesan-register-1' : null,
        ]);
    }

    private function row(string $table, array $fields): int
    {
        $this->db->table($table)->insert($fields);
        $id = (int) $this->db->insertID();
        $this->created[$table][] = $id;
        return $id;
    }
}
