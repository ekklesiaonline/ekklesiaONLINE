<?php

declare(strict_types=1);

namespace Tests;

use App\Services\ClergyAuthorizationService;
use App\Services\ClergyReviewService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

final class SuccessionZeroAffectedRowsSQLiteBuilder extends \CodeIgniter\Database\SQLite3\Builder
{
}

final class SuccessionZeroAffectedRowsSQLiteResult extends \CodeIgniter\Database\SQLite3\Result
{
}

final class SuccessionZeroAffectedRowsSQLiteConnection extends \CodeIgniter\Database\SQLite3\Connection
{
    private bool $forceZeroAffectedRows = false;

    public function forceZeroAffectedRows(): void
    {
        $this->forceZeroAffectedRows = true;
    }

    public function affectedRows(): int
    {
        if ($this->forceZeroAffectedRows) {
            $this->forceZeroAffectedRows = false;
            return 0;
        }
        return parent::affectedRows();
    }
}

final class ClergySuccessionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    /** @var array<string, list<int>> */
    private array $created = [];

    protected function tearDown(): void
    {
        $userIds = array_values(array_unique($this->created['users'] ?? []));
        if ($userIds !== []) {
            foreach (['clergy_access_grant', 'permission_role_sync_managed', 'auth_permissions_users',
                'auth_groups_users', 'user_person', 'profile', 'auth_identities'] as $table) {
                $this->db->table($table)->whereIn('user_id', $userIds)->delete();
            }
            $this->db->table('leadership_position')->whereIn('user_id', $userIds)->delete();
        }

        $personIds = array_values(array_unique($this->created['person'] ?? []));
        if ($personIds !== []) {
            foreach (['clergy_ordination', 'clergy_canonical_status', 'leadership_position'] as $table) {
                $this->db->table($table)->whereIn('person_id', $personIds)->delete();
            }
        }

        foreach (['users', 'person', 'parish', 'diocese', 'province'] as $table) {
            if (! empty($this->created[$table])) {
                $this->db->table($table)->whereIn('id', array_values(array_unique($this->created[$table])))->delete();
            }
        }
        parent::tearDown();
    }

    public function testSuccessionInstallsCoadjutorAsOrdinary(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $coadjutorId = $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson,
            'coadjutor_bishop', ['started_at' => date('Y-m-d', strtotime('-6 months'))]);
        // An active delegation issued by the outgoing ordinary must be revoked.
        $delegationId = $this->row('clergy_access_grant', [
            'user_id' => $ordinaryUser, 'permission' => 'clergy.ordination.verify',
            'scope_type' => 'diocese', 'scope_id' => $diocese,
            'grant_type' => 'delegation',
            'granted_by_user_id' => $ordinaryUser,
            'starts_at' => date('Y-m-d H:i:s', strtotime('-1 month')),
        ]);

        $endedOn = date('Y-m-d');
        $positionId = $this->reviewService()->executeSuccession($actor, $diocese, $endedOn, 'succession-decree-1');

        self::assertNotNull($positionId);
        self::assertGreaterThan(0, $positionId);

        $newOffice = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
        self::assertSame('diocesan_bishop', $newOffice['role_code']);
        self::assertSame($coadjutorUser, (int) $newOffice['user_id']);
        self::assertSame($coadjutorPerson, (int) $newOffice['person_id']);
        self::assertSame(1, (int) $newOffice['active']);
        self::assertNotEmpty($newOffice['approved_at']);
        self::assertSame('succession-decree-1', $newOffice['approval_evidence_reference']);
        self::assertSame($endedOn, substr((string) $newOffice['started_at'], 0, 10));

        foreach (['ordinary' => $ordinaryId, 'coadjutor' => $coadjutorId] as $label => $endedPositionId) {
            $ended = $this->db->table('leadership_position')->where('id', $endedPositionId)->get()->getRowArray();
            self::assertSame(0, (int) $ended['active'], $label . ' position still active');
            self::assertSame($endedOn, substr((string) $ended['ended_at'], 0, 10), $label . ' end date');
            self::assertNotEmpty($ended['revoked_at'], $label . ' revoked_at missing');
        }

        $ordinaryPermCount = count(ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop']);
        self::assertSame($ordinaryPermCount, $this->db->table('clergy_access_grant')
            ->where('source_position_id', $positionId)->countAllResults());
        self::assertSame($ordinaryPermCount, $this->db->table('clergy_access_grant')
            ->where('source_position_id', $ordinaryId)->where('revoked_at IS NOT NULL', null, false)
            ->countAllResults());
        self::assertNotNull($this->db->table('clergy_access_grant')->where('id', $delegationId)
            ->get()->getRowArray()['revoked_at'] ?? null);

        $authorization = $this->authorization();
        self::assertTrue($authorization->isCurrentOrdinary($coadjutorUser, $diocese));
        self::assertFalse($authorization->isCurrentOrdinary($ordinaryUser, $diocese));
    }

    public function testSuccessionRequiresExactlyOneCoadjutor(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);

        self::assertNull($this->reviewService()->executeSuccession($actor, $diocese, date('Y-m-d'), 'evidence'));

        [$coadjutorUserA, $coadjutorPersonA] = $this->personUser($diocese);
        $this->seedOffice($diocese, $coadjutorUserA, $coadjutorPersonA, 'coadjutor_bishop',
            ['started_at' => date('Y-m-d', strtotime('-6 months'))]);
        [$coadjutorUserB, $coadjutorPersonB] = $this->personUser($diocese);
        $this->seedOffice($diocese, $coadjutorUserB, $coadjutorPersonB, 'coadjutor_bishop',
            ['started_at' => date('Y-m-d', strtotime('-3 months'))]);

        self::assertNull($this->reviewService()->executeSuccession($actor, $diocese, date('Y-m-d'), 'evidence'));
    }

    public function testSuccessionRejectsSuspendedCoadjutor(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson, 'coadjutor_bishop',
            ['started_at' => date('Y-m-d', strtotime('-6 months'))]);
        $this->row('clergy_canonical_status', [
            'person_id' => $coadjutorPerson, 'diocese_id' => $diocese,
            'status_code' => 'suspended',
            'effective_from' => date('Y-m-d', strtotime('-1 month')),
            'effective_to' => null,
            'evidence_reference' => 'suspension-decree',
            'verified_by_user_id' => $actor,
        ]);

        self::assertNull($this->reviewService()->executeSuccession($actor, $diocese, date('Y-m-d'), 'evidence'));
    }

    public function testSuccessionRejectsCoadjutorConsecratedAfterOrdinaryEnd(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        // Coadjutor consecrated tomorrow cannot succeed an office that ends today.
        $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson, 'coadjutor_bishop',
            ['started_at' => date('Y-m-d', strtotime('+1 day'))]);

        self::assertNull($this->reviewService()->executeSuccession($actor, $diocese, date('Y-m-d'), 'evidence'));
    }

    public function testSuccessionRejectsNonAdminAndBadInput(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson, 'coadjutor_bishop',
            ['started_at' => date('Y-m-d', strtotime('-6 months'))]);
        $service = $this->reviewService();

        $nonAdmin = $this->personUser($diocese)[0];
        self::assertNull($service->executeSuccession($nonAdmin, $diocese, date('Y-m-d'), 'evidence'));
        self::assertNull($service->executeSuccession($actor, $diocese, date('Y-m-d', strtotime('+1 day')), 'evidence'));
        self::assertNull($service->executeSuccession($actor, $diocese, 'not-a-date', 'evidence'));
        self::assertNull($service->executeSuccession($actor, $diocese, date('Y-m-d'), ''));
        self::assertNull($service->executeSuccession($actor, $diocese, date('Y-m-d'), str_repeat('x', 256)));
    }

    public function testSuccessionIsNotRepeatable(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson, 'coadjutor_bishop',
            ['started_at' => date('Y-m-d', strtotime('-6 months'))]);
        $service = $this->reviewService();
        $endedOn = date('Y-m-d');

        self::assertNotNull($service->executeSuccession($actor, $diocese, $endedOn, 'evidence'));
        self::assertNull($service->executeSuccession($actor, $diocese, $endedOn, 'evidence-again'));
    }

    public function testSuccessionEligibilityFindsUnreconciledRetirement(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $retirementOn = date('Y-m-d', strtotime('-1 day'));
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor,
            ['ended_at' => $retirementOn]);
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $coadjutorId = $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson,
            'coadjutor_bishop', ['started_at' => date('Y-m-d', strtotime('-6 months'))]);

        $state = $this->reviewService()->successionEligibility($diocese);

        self::assertTrue($state['eligible']);
        self::assertSame($ordinaryId, (int) $state['ordinary']['id']);
        self::assertSame($coadjutorId, (int) $state['coadjutor']['id']);
        self::assertSame($retirementOn, $state['default_ended_on']);
        self::assertNotNull($this->reviewService()->executeSuccession(
            $actor, $diocese, $retirementOn, 'backdated-succession'));
    }

    public function testSuccessionAfterCapAcceptsOnlyCappedEffectiveDate(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $consecration = date('Y-m-d', strtotime('-37 months'));
        $cap = date('Y-m-d', strtotime($consecration . ' +36 months'));
        self::assertLessThan(date('Y-m-d'), $cap);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor,
            ['ended_at' => $cap]);
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $coadjutorId = $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson,
            'coadjutor_bishop', ['started_at' => $consecration]);
        $service = $this->reviewService();
        $today = date('Y-m-d');

        $defaultState = $service->successionEligibility($diocese);
        self::assertTrue($defaultState['eligible']);
        self::assertSame($cap, $defaultState['default_ended_on']);
        self::assertFalse($service->successionEligibility($diocese, $today)['eligible']);
        self::assertNull($service->executeSuccession($actor, $diocese, $today, 'post-cap-recording-date'));
        $ordinaryAfterReject = $this->db->table('leadership_position')->where('id', $ordinaryId)
            ->get()->getRowArray();
        self::assertSame(1, (int) $ordinaryAfterReject['active']);
        self::assertSame($cap, $ordinaryAfterReject['ended_at']);
        self::assertSame(0, $this->db->table('leadership_position')->where('user_id', $coadjutorUser)
            ->where('role_code', 'diocesan_bishop')->countAllResults());

        $positionId = $service->executeSuccession($actor, $diocese, $cap, 'capped-effective-date');

        self::assertNotNull($positionId);
        $successorOffice = $this->db->table('leadership_position')->where('id', $positionId)
            ->get()->getRowArray();
        self::assertSame($cap, $successorOffice['started_at']);
        self::assertGreaterThan($cap, substr((string) $successorOffice['created_at'], 0, 10));
        foreach ([$ordinaryId, $coadjutorId] as $endedPositionId) {
            $endedOffice = $this->db->table('leadership_position')->where('id', $endedPositionId)
                ->get()->getRowArray();
            self::assertSame($cap, $endedOffice['ended_at']);
            self::assertNotNull($endedOffice['revoked_at']);
            self::assertGreaterThan($cap, substr((string) $endedOffice['revoked_at'], 0, 10));
        }
    }

    public function testExecuteSuccessionRollsBackWhenGuardedUpdateMatchesNoRows(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $coadjutorId = $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson,
            'coadjutor_bishop', ['started_at' => date('Y-m-d', strtotime('-6 months'))]);

        $guardedDb = new SuccessionZeroAffectedRowsSQLiteConnection(config('Database')->tests);
        $guardedDb->connID = $this->db->connID;
        $guardedDb->forceZeroAffectedRows();
        $service = new ClergyReviewService($guardedDb, new ClergyAuthorizationService($guardedDb));

        self::assertNull($service->executeSuccession($actor, $diocese, date('Y-m-d'), 'raced-succession'));

        $ordinary = $this->db->table('leadership_position')->where('id', $ordinaryId)->get()->getRowArray();
        self::assertSame(1, (int) $ordinary['active']);
        self::assertNull($ordinary['revoked_at']);
        $coadjutor = $this->db->table('leadership_position')->where('id', $coadjutorId)->get()->getRowArray();
        self::assertSame(1, (int) $coadjutor['active']);
        self::assertNull($coadjutor['revoked_at']);
        self::assertSame(0, $this->db->table('leadership_position')->where('user_id', $coadjutorUser)
            ->where('role_code', 'diocesan_bishop')->countAllResults());
    }

    public function testScheduleRetirementPreservesAuthorityThroughCoadjutorApproval(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        $consecration = date('Y-m-d', strtotime('-6 months'));
        $retirementOn = date('Y-m-d', strtotime($consecration . ' +12 months'));
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $coadjutorId = $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson,
            'coadjutor_bishop', ['started_at' => $consecration, 'approved' => false]);
        [$delegateUser] = $this->personUser($diocese);
        $authorization = $this->authorization();
        $delegationId = $this->reviewService()->issueDelegation($ordinaryUser, $delegateUser, $diocese,
            'clergy.appointment.manage', date('Y-m-d', strtotime('+18 months')), 'ordinary-delegation');
        self::assertNotNull($delegationId);
        self::assertTrue($authorization->allows($delegateUser, 'clergy.appointment.manage', 'diocese', $diocese));
        $approvedAt = (string) $this->db->table('leadership_position')->where('id', $ordinaryId)
            ->get()->getRow('approved_at');

        self::assertFalse($this->reviewService()->approveOffice($coadjutorId, $ordinaryUser, 'coadjutor-evidence'));
        self::assertTrue($this->reviewService()->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, $retirementOn, 'retirement-instrument-1'));

        $ordinary = $this->db->table('leadership_position')->where('id', $ordinaryId)->get()->getRowArray();
        self::assertSame(1, (int) $ordinary['active']);
        self::assertSame($approvedAt, (string) $ordinary['approved_at']);
        self::assertNull($ordinary['revoked_at']);
        self::assertSame($retirementOn, substr((string) $ordinary['ended_at'], 0, 10));

        $grants = $this->db->table('clergy_access_grant')->where('source_position_id', $ordinaryId)
            ->where('revoked_at', null)->get()->getResultArray();
        self::assertCount(count(ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop']), $grants);
        foreach ($grants as $grant) {
            self::assertSame($retirementOn, substr((string) $grant['ends_at'], 0, 10));
        }

        self::assertTrue($authorization->isCurrentOrdinary($ordinaryUser, $diocese));
        self::assertTrue($authorization->allows($ordinaryUser, 'clergy.appointment.manage', 'diocese', $diocese));
        self::assertTrue($authorization->allows($delegateUser, 'clergy.appointment.manage', 'diocese', $diocese));
        self::assertTrue($this->reviewService()->approveOffice($coadjutorId, $ordinaryUser, 'coadjutor-evidence'));

        $elapsedEnd = date('Y-m-d', strtotime('-1 day'));
        $this->db->table('leadership_position')->where('id', $ordinaryId)->update(['ended_at' => $elapsedEnd]);
        $this->db->table('clergy_access_grant')->where('source_position_id', $ordinaryId)
            ->update(['ends_at' => $elapsedEnd . ' 23:59:59']);
        self::assertFalse($authorization->isCurrentOrdinary($ordinaryUser, $diocese));
        self::assertFalse($authorization->allows($ordinaryUser, 'clergy.appointment.manage', 'diocese', $diocese));
        self::assertFalse($authorization->allows($delegateUser, 'clergy.appointment.manage', 'diocese', $diocese));

        $successorPositionId = $this->reviewService()->executeSuccession(
            $actor, $diocese, date('Y-m-d'), 'succession-after-retirement');
        self::assertNotNull($successorPositionId);
        self::assertTrue($authorization->isCurrentOrdinary($coadjutorUser, $diocese));
    }

    public function testScheduleRetirementValidatesActorDateAndCoadjutorWindow(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        $consecration = date('Y-m-d', strtotime('+2 months'));
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson, 'coadjutor_bishop',
            ['started_at' => $consecration, 'approved' => false]);
        $service = $this->reviewService();
        $nonAdmin = $this->personUser($diocese)[0];
        $validRetirement = date('Y-m-d', strtotime($consecration . ' +12 months'));

        self::assertFalse($service->scheduleOrdinaryRetirement(
            $nonAdmin, $ordinaryId, $validRetirement, 'retirement-instrument'));
        self::assertFalse($service->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, date('Y-m-d', strtotime('-1 day')), 'retirement-instrument'));
        self::assertFalse($service->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, $validRetirement, ''));
        self::assertFalse($service->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, date('Y-m-d', strtotime('+1 month')), 'retirement-instrument'));
        self::assertFalse($service->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, date('Y-m-d', strtotime($consecration . ' +37 months')), 'retirement-instrument'));
        self::assertNull($this->db->table('leadership_position')->where('id', $ordinaryId)
            ->get()->getRow('ended_at'));

        self::assertTrue($service->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, $validRetirement, 'retirement-instrument'));

        $rescheduledRetirement = date('Y-m-d', strtotime($consecration . ' +18 months'));
        self::assertTrue($service->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, $rescheduledRetirement, 'amended-retirement-instrument'));
        self::assertSame($rescheduledRetirement, $this->db->table('leadership_position')
            ->where('id', $ordinaryId)->get()->getRow('ended_at'));
        self::assertSame(count(ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop']), $this->db->table('clergy_access_grant')->where('source_position_id', $ordinaryId)
            ->where('revoked_at', null)->where('ends_at', $rescheduledRetirement . ' 23:59:59')->countAllResults());
    }

    public function testApprovedCoadjutorCapControlsWhenStagedCandidateExists(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        $approvedConsecration = date('Y-m-d', strtotime('+2 months'));
        $stagedConsecration = date('Y-m-d', strtotime('+8 months'));
        [$approvedUser, $approvedPerson] = $this->personUser($diocese);
        $this->seedOffice($diocese, $approvedUser, $approvedPerson, 'coadjutor_bishop',
            ['started_at' => $approvedConsecration, 'approved' => true]);
        [$stagedUser, $stagedPerson] = $this->personUser($diocese);
        $this->seedOffice($diocese, $stagedUser, $stagedPerson, 'coadjutor_bishop',
            ['started_at' => $stagedConsecration, 'approved' => false]);
        $initialRetirement = date('Y-m-d', strtotime($approvedConsecration . ' +12 months'));
        $beyondApprovedCap = date('Y-m-d', strtotime($approvedConsecration . ' +37 months'));
        $service = $this->reviewService();

        self::assertTrue($service->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, $initialRetirement, 'initial-retirement-instrument'));
        $officeGrantCount = $this->db->table('clergy_access_grant')->where('source_position_id', $ordinaryId)
            ->where('grant_type', 'office')->where('revoked_at', null)->countAllResults();
        self::assertGreaterThan(0, $officeGrantCount);
        self::assertFalse($service->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, $beyondApprovedCap, 'staged-override-instrument'));
        self::assertSame($initialRetirement, $this->db->table('leadership_position')
            ->where('id', $ordinaryId)->get()->getRow('ended_at'));
        self::assertSame($officeGrantCount, $this->db->table('clergy_access_grant')
            ->where('source_position_id', $ordinaryId)->where('grant_type', 'office')
            ->where('revoked_at', null)->where('ends_at', $initialRetirement . ' 23:59:59')->countAllResults());

        $validReschedule = date('Y-m-d', strtotime($approvedConsecration . ' +18 months'));
        self::assertTrue($service->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, $validReschedule, 'valid-amended-retirement'));
    }

    public function testScheduleRetirementAllowsDioceseWithoutCoadjutor(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        $retirementOn = date('Y-m-d', strtotime('+9 months'));

        self::assertTrue($this->reviewService()->scheduleOrdinaryRetirement(
            $actor, $ordinaryId, $retirementOn, 'retirement-without-coadjutor'));
        self::assertSame($retirementOn, $this->db->table('leadership_position')
            ->where('id', $ordinaryId)->get()->getRow('ended_at'));
        self::assertTrue($this->authorization()->isCurrentOrdinary($ordinaryUser, $diocese));
    }

    public function testGeneralEndDateEditStillRevokesApprovalAndGrants(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);

        self::assertTrue((new \App\Services\LeadershipPositionService())->update($ordinaryId, [
            'ended_at' => date('Y-m-d', strtotime('+12 months')),
        ]));

        $ordinary = $this->db->table('leadership_position')->where('id', $ordinaryId)->get()->getRowArray();
        self::assertNull($ordinary['approved_at']);
        self::assertNotNull($ordinary['revoked_at']);
        self::assertSame(count(ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop']), $this->db->table('clergy_access_grant')->where('source_position_id', $ordinaryId)
            ->where('revoked_at IS NOT NULL', null, false)->countAllResults());
    }

    public function testClearingEndDateStillRevokesApprovalAndGrants(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor, [
            'ended_at' => date('Y-m-d', strtotime('+12 months')),
        ]);

        self::assertTrue((new \App\Services\LeadershipPositionService())->update($ordinaryId, [
            'ended_at' => null,
        ]));

        $ordinary = $this->db->table('leadership_position')->where('id', $ordinaryId)->get()->getRowArray();
        self::assertNull($ordinary['approved_at']);
        self::assertNotNull($ordinary['revoked_at']);
        self::assertSame(count(ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop']), $this->db->table('clergy_access_grant')->where('source_position_id', $ordinaryId)
            ->where('revoked_at IS NOT NULL', null, false)->countAllResults());
    }

    public function testEmploymentTypeEditPreservesOrdinaryApprovalAndGrants(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $ordinaryId = $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);
        $before = $this->db->table('leadership_position')->where('id', $ordinaryId)->get()->getRowArray();
        $liveGrantCount = $this->db->table('clergy_access_grant')
            ->where('source_position_id', $ordinaryId)->where('revoked_at', null)->countAllResults();

        $positions = new \App\Services\LeadershipPositionService();
        $submitEmploymentType = function (string $employmentType) use ($positions, $ordinaryId, $before): array {
            self::assertTrue($positions->update($ordinaryId, [
                'title' => (string) $before['title'],
                'role_code' => (string) $before['role_code'],
                'role_category' => (string) $before['role_category'],
                'clergy_order' => (string) $before['clergy_order'],
                'pastoral_in_charge' => 0,
                'employment_type' => $employmentType,
                'active' => 1,
                'started_at' => substr((string) $before['started_at'], 0, 10),
                'ended_at' => null,
                'notes' => (string) ($before['notes'] ?? ''),
            ]));

            return $this->db->table('leadership_position')->where('id', $ordinaryId)->get()->getRowArray();
        };

        foreach (['full_time', 'part_time'] as $employmentType) {
            $ordinary = $submitEmploymentType($employmentType);
            self::assertSame($employmentType, $ordinary['employment_type']);
            self::assertSame($before['approved_at'], $ordinary['approved_at']);
            self::assertNull($ordinary['revoked_at']);
            self::assertSame($liveGrantCount, $this->db->table('clergy_access_grant')
                ->where('source_position_id', $ordinaryId)->where('revoked_at', null)->countAllResults());
        }

        $ordinary = $submitEmploymentType('');
        self::assertNull($ordinary['employment_type']);
        self::assertSame($before['approved_at'], $ordinary['approved_at']);
        self::assertNull($ordinary['revoked_at']);
    }

    public function testApproveCoadjutorRequiresBoundedOrdinaryRetirement(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $consecration = date('Y-m-d', strtotime('-6 months'));
        $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor,
            ['ended_at' => date('Y-m-d', strtotime($consecration . ' +12 months'))]);
        $reviewer = $ordinaryUser;

        // Open-ended ordinary incumbency cannot coexist with a consecrated coadjutor.
        $openDiocese = $this->places()[1];
        [$openOrdinaryUser, $openOrdinaryPerson] = $this->personUser($openDiocese);
        $this->seedOrdinary($openDiocese, $openOrdinaryUser, $openOrdinaryPerson, $actor);
        [$openCoadjutorUser, $openCoadjutorPerson] = $this->personUser($openDiocese);
        $openPosition = $this->seedOffice($openDiocese, $openCoadjutorUser, $openCoadjutorPerson,
            'coadjutor_bishop', ['started_at' => $consecration, 'approved' => false]);
        self::assertFalse($this->reviewService()->approveOffice($openPosition, $openOrdinaryUser, 'coadjutor-evidence'));

        // Retirement beyond the 36-month constitutional cap is rejected.
        $lateDiocese = $this->places()[1];
        [$lateOrdinaryUser, $lateOrdinaryPerson] = $this->personUser($lateDiocese);
        $this->seedOrdinary($lateDiocese, $lateOrdinaryUser, $lateOrdinaryPerson, $actor,
            ['ended_at' => date('Y-m-d', strtotime($consecration . ' +37 months'))]);
        [$lateCoadjutorUser, $lateCoadjutorPerson] = $this->personUser($lateDiocese);
        $latePosition = $this->seedOffice($lateDiocese, $lateCoadjutorUser, $lateCoadjutorPerson,
            'coadjutor_bishop', ['started_at' => $consecration, 'approved' => false]);
        self::assertFalse($this->reviewService()->approveOffice($latePosition, $lateOrdinaryUser, 'coadjutor-evidence'));

        // Retirement before the consecration date is rejected.
        $earlyDiocese = $this->places()[1];
        [$earlyOrdinaryUser, $earlyOrdinaryPerson] = $this->personUser($earlyDiocese);
        $this->seedOrdinary($earlyDiocese, $earlyOrdinaryUser, $earlyOrdinaryPerson, $actor,
            ['ended_at' => date('Y-m-d', strtotime($consecration . ' -1 month'))]);
        [$earlyCoadjutorUser, $earlyCoadjutorPerson] = $this->personUser($earlyDiocese);
        $earlyPosition = $this->seedOffice($earlyDiocese, $earlyCoadjutorUser, $earlyCoadjutorPerson,
            'coadjutor_bishop', ['started_at' => $consecration, 'approved' => false]);
        self::assertFalse($this->reviewService()->approveOffice($earlyPosition, $earlyOrdinaryUser, 'coadjutor-evidence'));

        // A bounded retirement inside the window approves with zero grants.
        [$coadjutorUser, $coadjutorPerson] = $this->personUser($diocese);
        $positionId = $this->seedOffice($diocese, $coadjutorUser, $coadjutorPerson,
            'coadjutor_bishop', ['started_at' => $consecration, 'approved' => false]);
        self::assertTrue($this->reviewService()->approveOffice($positionId, $reviewer, 'coadjutor-evidence'));
        self::assertSame(0, $this->db->table('clergy_access_grant')
            ->where('source_position_id', $positionId)->countAllResults());
    }

    public function testApproveSecondCoadjutorConflicts(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $consecration = date('Y-m-d', strtotime('-6 months'));
        $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor,
            ['ended_at' => date('Y-m-d', strtotime($consecration . ' +12 months'))]);

        [$firstUser, $firstPerson] = $this->personUser($diocese);
        $firstId = $this->seedOffice($diocese, $firstUser, $firstPerson, 'coadjutor_bishop',
            ['started_at' => $consecration, 'approved' => false]);
        self::assertTrue($this->reviewService()->approveOffice($firstId, $ordinaryUser, 'coadjutor-evidence'));

        [$secondUser, $secondPerson] = $this->personUser($diocese);
        $secondId = $this->seedOffice($diocese, $secondUser, $secondPerson, 'coadjutor_bishop',
            ['started_at' => $consecration, 'approved' => false]);
        self::assertFalse($this->reviewService()->approveOffice($secondId, $ordinaryUser, 'coadjutor-evidence'));
    }

    public function testApproveSuffraganAndAssistantGrantNothing(): void
    {
        [, $diocese] = $this->places();
        $actor = $this->systemAdmin();
        [$ordinaryUser, $ordinaryPerson] = $this->personUser($diocese);
        $this->seedOrdinary($diocese, $ordinaryUser, $ordinaryPerson, $actor);

        foreach (['suffragan_bishop', 'assisting_bishop'] as $role) {
            [$user, $person] = $this->personUser($diocese);
            $positionId = $this->seedOffice($diocese, $user, $person, $role,
                ['started_at' => date('Y-m-d', strtotime('-1 month')), 'approved' => false]);
            self::assertTrue($this->reviewService()->approveOffice($positionId, $ordinaryUser, $role . '-evidence'), $role);
            self::assertSame(0, $this->db->table('clergy_access_grant')
                ->where('source_position_id', $positionId)->countAllResults(), $role);
            // Title-only offices never hold the right of succession.
            $row = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
            self::assertSame($role, $row['role_code']);
        }
    }

    private function reviewService(): ClergyReviewService
    {
        return new ClergyReviewService($this->db, $this->authorization());
    }

    private function authorization(): ClergyAuthorizationService
    {
        return new ClergyAuthorizationService($this->db, static fn (): bool => true);
    }

    private function places(): array
    {
        $province = $this->row('province', ['name' => 'Province IX', 'province_number' => 'IX']);
        $dioceseA = $this->row('diocese', ['province_id' => $province, 'name' => 'Diocese A']);
        $dioceseB = $this->row('diocese', ['province_id' => $province, 'name' => 'Diocese B']);
        $parish = $this->row('parish', ['diocese_id' => $dioceseA, 'name' => 'Test Parish']);
        return [$province, $dioceseA, $dioceseB, $parish];
    }

    private function systemAdmin(): int
    {
        $user = $this->row('users', ['username' => 'system.' . uniqid(), 'active' => 1]);
        $this->addGroup($user, 'systemadmin');
        return $user;
    }

    private function personUser(?int $diocese): array
    {
        $person = $this->row('person', ['first_name' => 'Bishop', 'last_name' => 'Succession']);
        $user = $this->row('users', ['username' => 'ordinary.' . uniqid(), 'active' => 1]);
        $this->row('auth_identities', [
            'user_id' => $user, 'type' => 'email_password', 'secret' => uniqid() . '@example.invalid',
        ]);
        $this->row('profile', [
            'user_id' => $user,
            'person_id' => $person,
            'diocese_id' => $diocese,
            'first_name' => 'Bishop',
            'last_name' => 'Succession',
            'portal_access' => 'enabled',
        ]);
        $this->row('user_person', ['user_id' => $user, 'person_id' => $person, 'is_primary' => 1]);
        return [$user, $person];
    }

    /**
     * Verified bishop + licensed standing + approved ordinary office with the
     * ordinary's managed grants, so the user can act as an office reviewer.
     *
     * @param array<string, mixed> $overrides
     */
    private function seedOrdinary(int $dioceseId, int $userId, int $personId, int $approverId,
        array $overrides = []): int
    {
        $now = date('Y-m-d H:i:s');
        $this->row('clergy_ordination', [
            'person_id' => $personId,
            'order_code' => 'bishop',
            'verification_status' => 'verified',
            'verified_by_user_id' => $approverId,
            'verified_at' => $now,
        ]);
        $this->row('clergy_canonical_status', [
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
            'verified_by_user_id' => $approverId,
        ]);
        $positionId = $this->row('leadership_position', array_merge([
            'user_id' => $userId,
            'person_id' => $personId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Diocesan Bishop',
            'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy',
            'clergy_order' => 'bishop',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 year')),
            'approved_by_user_id' => $approverId,
            'approved_at' => $now,
            'approval_evidence_reference' => 'ordinary-register',
        ], $overrides));
        foreach (ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop'] as $permission) {
            $this->row('clergy_access_grant', [
                'user_id' => $userId,
                'permission' => $permission,
                'scope_type' => 'diocese',
                'scope_id' => $dioceseId,
                'source_position_id' => $positionId,
                'grant_type' => 'office',
                'granted_by_user_id' => $approverId,
                'starts_at' => $now,
            ]);
        }
        return $positionId;
    }

    /**
     * Verified bishop + licensed standing + a leadership_position row. Pass
     * 'approved' => true to mark it approved, otherwise it stays staged.
     *
     * @param array<string, mixed> $overrides
     */
    private function seedOffice(int $dioceseId, int $userId, int $personId, string $roleCode,
        array $overrides = []): int
    {
        $now = date('Y-m-d H:i:s');
        $this->row('clergy_ordination', [
            'person_id' => $personId,
            'order_code' => 'bishop',
            'verification_status' => 'verified',
            'verified_by_user_id' => 1,
            'verified_at' => $now,
        ]);
        $this->row('clergy_canonical_status', [
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
            'verified_by_user_id' => 1,
        ]);
        $approved = (bool) ($overrides['approved'] ?? true);
        unset($overrides['approved']);
        return $this->row('leadership_position', array_merge([
            'user_id' => $userId,
            'person_id' => $personId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => $roleCode,
            'role_code' => $roleCode,
            'role_category' => 'clergy',
            'clergy_order' => 'bishop',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 year')),
            'approved_by_user_id' => $approved ? 1 : null,
            'approved_at' => $approved ? $now : null,
            'approval_evidence_reference' => $approved ? 'office-register' : null,
        ], $overrides));
    }

    private function addGroup(int $user, string $group): void
    {
        $this->row('auth_groups_users', ['user_id' => $user, 'group' => $group]);
    }

    private function row(string $table, array $fields): int
    {
        $this->db->table($table)->insert($fields);
        $id = (int) $this->db->insertID();
        $this->created[$table][] = $id;
        return $id;
    }
}
