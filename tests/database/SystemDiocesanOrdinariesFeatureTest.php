<?php

use App\Services\ClergyAuthorizationService;
use App\Services\ClergyReviewService;
use App\Services\DiocesanOrdinaryReviewService;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * @internal
 */
final class SystemDiocesanOrdinariesFeatureTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form', 'url']);
        Services::reset(true);
        $this->withRoutes([
            ['GET', 'system/diocesan-ordinaries', '\\App\\Controllers\\SystemDiocesanOrdinaries::index'],
            ['GET', 'system/diocesan-ordinaries/review/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::reviewPage/$1'],
            ['POST', 'system/diocesan-ordinaries/review/(:num)/store', '\\App\\Controllers\\SystemDiocesanOrdinaries::storeReview/$1'],
            ['POST', 'system/diocesan-ordinaries/review/(:num)/confirm', '\\App\\Controllers\\SystemDiocesanOrdinaries::confirmReview/$1'],
            ['POST', 'system/diocesan-ordinaries/review/(:num)/reject', '\\App\\Controllers\\SystemDiocesanOrdinaries::rejectReview/$1'],
            ['POST', 'system/diocesan-ordinaries/review/(:num)/cancel', '\\App\\Controllers\\SystemDiocesanOrdinaries::cancelReview/$1'],
            ['POST', 'system/diocesan-ordinaries/install/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::install/$1'],
            ['POST', 'system/diocesan-ordinaries/end/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::endOffice/$1'],
            ['POST', 'system/diocesan-ordinaries/retirement/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::scheduleRetirement/$1'],
            ['POST', 'system/diocesan-ordinaries/succession/(:num)', '\\App\\Controllers\\SystemDiocesanOrdinaries::succession/$1'],
        ]);
    }

    protected function tearDown(): void
    {
        Services::reset(true);

        parent::tearDown();
    }

    public function testSystemAdminCanViewDiocesanOrdinaries(): void
    {
        [, $installedDioceseId] = $this->createDiocese('Installed Feature Ordinary Diocese');
        [, $vacantDioceseId] = $this->createDiocese('Vacant Feature Ordinary Diocese');
        $adminId = $this->createAccount('systemadmin', $installedDioceseId, 'System', 'Admin');
        $bishopId = $this->createAccount('dioceseadmin', $installedDioceseId, 'Installed', 'Bishop');
        $suspendedCandidateId = $this->createAccount('dioceseadmin', $vacantDioceseId, 'Suspended', 'Candidate');
        $this->injectOrdinaryAuth($adminId, true);
        $this->seedApprovedReview($installedDioceseId, $bishopId, null, date('Y-m-d'), $adminId);
        $positionId = (new ClergyReviewService($this->db, new ClergyAuthorizationService($this->db)))
            ->installOrdinary($adminId, $installedDioceseId, $bishopId, null, date('Y-m-d'),
                'feature-test-rendered-ordinary');
        $now = date('Y-m-d H:i:s');
        $this->db->table('person')->insert([
            'first_name' => 'Suspended',
            'last_name' => 'Candidate',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $suspendedPersonId = (int) $this->db->insertID();
        $this->db->table('profile')->where('user_id', $suspendedCandidateId)
            ->update(['person_id' => $suspendedPersonId, 'updated_at' => $now]);
        $this->db->table('user_person')->insert([
            'user_id' => $suspendedCandidateId,
            'person_id' => $suspendedPersonId,
            'is_primary' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $suspendedPersonId,
            'diocese_id' => $installedDioceseId,
            'status_code' => 'suspended',
            'effective_from' => date('Y-m-d', strtotime('-1 day')),
            'effective_to' => null,
            'evidence_reference' => 'feature-test-system-wide-suspension',
            'verified_by_user_id' => $adminId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $response = $this->get('system/diocesan-ordinaries');

        self::assertNotNull($positionId);
        $response->assertOK();
        $response->assertSee('Installed Feature Ordinary Diocese');
        $response->assertSee('Vacant Feature Ordinary Diocese');
        $response->assertDontSee('Suspended Candidate');

        $body = (string) $response->getBody();
        self::assertStringContainsString(
            'data-bs-target="#endOfficeModal' . $installedDioceseId . '"',
            $body
        );
        self::assertStringNotContainsString(
            'data-bs-target="#endOfficeModal' . $vacantDioceseId . '"',
            $body
        );
        self::assertStringContainsString('id="endOfficeModal' . $installedDioceseId . '"', $body);
        self::assertStringNotContainsString('id="endOfficeModal' . $vacantDioceseId . '"', $body);
        self::assertStringContainsString(
            'data-bs-target="#retirementModal' . $installedDioceseId . '"',
            $body
        );
        self::assertStringContainsString('id="retirementModal' . $installedDioceseId . '"', $body);
    }

    public function testExpiredScheduledOrdinaryRemainsVisibleForOfficeClosure(): void
    {
        [, $dioceseId] = $this->createDiocese('Expired Retirement Ordinary Diocese');
        $adminId = $this->createAccount('systemadmin', $dioceseId, 'System', 'Admin');
        $bishopId = $this->createAccount('dioceseadmin', $dioceseId, 'Expired', 'Bishop');
        $this->injectOrdinaryAuth($adminId, true);
        $this->seedApprovedReview($dioceseId, $bishopId, null, date('Y-m-d', strtotime('-30 days')), $adminId);
        $positionId = (new ClergyReviewService($this->db, new ClergyAuthorizationService($this->db)))
            ->installOrdinary($adminId, $dioceseId, $bishopId, null, date('Y-m-d', strtotime('-30 days')),
                'feature-test-expired-retirement');
        self::assertNotNull($positionId);
        $this->db->table('leadership_position')->where('id', $positionId)
            ->update(['ended_at' => date('Y-m-d', strtotime('-1 day'))]);

        $response = $this->get('system/diocesan-ordinaries');

        $response->assertOK();
        $body = (string) $response->getBody();
        $response->assertSee('Expired Retirement Ordinary Diocese');
        $response->assertSee('Expired Bishop');
        self::assertStringContainsString(
            'data-bs-target="#endOfficeModal' . $dioceseId . '"',
            $body
        );
        self::assertStringNotContainsString(
            'data-bs-target="#retirementModal' . $dioceseId . '"',
            $body
        );
    }

    public function testExpiredRetirementOffersAndRecordsBackdatedSuccession(): void
    {
        [, $dioceseId] = $this->createDiocese('Expired Succession Ordinary Diocese');
        $adminId = $this->createAccount('systemadmin', $dioceseId, 'System', 'Admin');
        $ordinaryId = $this->createAccount('dioceseadmin', $dioceseId, 'Retired', 'Ordinary');
        $coadjutorId = $this->createAccount('dioceseadmin', $dioceseId, 'Ready', 'Coadjutor');
        $this->injectOrdinaryAuth($adminId, true);
        $startedOn = date('Y-m-d', strtotime('-2 years'));
        $this->seedApprovedReview($dioceseId, $ordinaryId, null, $startedOn, $adminId);
        $ordinaryPositionId = (new ClergyReviewService($this->db, new ClergyAuthorizationService($this->db)))
            ->installOrdinary($adminId, $dioceseId, $ordinaryId, null, $startedOn,
                'feature-test-expired-succession-ordinary');
        self::assertNotNull($ordinaryPositionId);
        $consecration = date('Y-m-d', strtotime('-37 months'));
        $retirementOn = date('Y-m-d', strtotime($consecration . ' +36 months'));
        self::assertLessThan(date('Y-m-d'), $retirementOn);
        $this->seedApprovedCoadjutor($dioceseId, $coadjutorId, $consecration, $adminId);
        $this->db->table('leadership_position')->where('id', $ordinaryPositionId)
            ->update(['ended_at' => $retirementOn]);

        $response = $this->get('system/diocesan-ordinaries');

        $response->assertOK();
        $response->assertSee('Vacant');
        $response->assertSee('Retired Ordinary');
        $response->assertSee('Ready Coadjutor');
        $response->assertDontSee('Not effective');
        $body = (string) $response->getBody();
        self::assertStringContainsString('Outgoing ordinary: Retired Ordinary', $body);
        self::assertStringContainsString('Coadjutor: Ready Coadjutor', $body);
        self::assertStringContainsString('installs Ready Coadjutor as Diocesan Bishop', $body);
        self::assertStringContainsString(
            'data-bs-target="#successionModal' . $dioceseId . '"',
            $body
        );
        self::assertStringContainsString('id="successionModal' . $dioceseId . '"', $body);
        self::assertMatchesRegularExpression(
            '/id="successionEndedOn' . $dioceseId . '"[\\s\\S]*?value="' . preg_quote($retirementOn, '/') . '"/',
            $body
        );

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/succession/' . $dioceseId, [
                'ended_on' => $retirementOn,
                'evidence_reference' => 'feature-test-backdated-succession',
            ]);

        $response->assertRedirectTo('/system/diocesan-ordinaries');
        $successorOffice = $this->db->table('leadership_position')->where('user_id', $coadjutorId)
            ->where('role_code', 'diocesan_bishop')->where('active', 1)->get()->getRowArray();
        self::assertNotNull($successorOffice);
        self::assertSame($retirementOn, $successorOffice['started_at']);
        $outgoingOffice = $this->db->table('leadership_position')->where('id', $ordinaryPositionId)
            ->get()->getRowArray();
        self::assertSame(0, (int) $outgoingOffice['active']);
        self::assertNotNull($outgoingOffice['revoked_at']);
    }

    public function testDioceseAdminCannotViewDiocesanOrdinaries(): void
    {
        [, $dioceseId] = $this->createDiocese('Restricted Ordinary Diocese');
        $adminId = $this->createAccount('dioceseadmin', $dioceseId, 'Diocese', 'Admin');
        $this->injectOrdinaryAuth($adminId, false);

        $response = $this->get('system/diocesan-ordinaries');

        self::assertNotSame(200, $response->getStatusCode());
    }

    public function testReviewFlowApprovesAndInstallConsumesReview(): void
    {
        [, $dioceseId] = $this->createDiocese('Review Flow Ordinary Diocese');
        $adminId = $this->createAccount('systemadmin', $dioceseId, 'System', 'Admin');
        $bishopId = $this->createAccount('dioceseadmin', $dioceseId, 'Flow', 'Bishop');
        $this->injectOrdinaryAuth($adminId, true);

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/review/' . $dioceseId . '/store', [
                'candidate_user_id' => $bishopId,
                'office_started_on' => date('Y-m-d'),
                'ordained_on' => '',
                'documents_reference' => 'feature-test-convention-act',
                'reviewer_one_name' => 'Reviewer One',
                'reviewer_two_name' => 'Reviewer Two',
                'review_notes' => '',
            ]);
        $response->assertRedirectTo('/system/diocesan-ordinaries/review/' . $dioceseId);

        $review = $this->db->table('diocesan_ordinary_review')->where('diocese_id', $dioceseId)
            ->get()->getRowArray();
        self::assertNotNull($review);
        self::assertSame('pending', $review['status']);
        $reviewId = (int) $review['id'];

        foreach ([1, 2] as $slot) {
            $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
                ->post('system/diocesan-ordinaries/review/' . $dioceseId . '/confirm', [
                    'review_id' => $reviewId,
                    'slot' => $slot,
                    'items' => DiocesanOrdinaryReviewService::REVIEW_ITEMS,
                ]);
            $response->assertRedirect();
        }

        $review = $this->db->table('diocesan_ordinary_review')->where('id', $reviewId)->get()->getRowArray();
        self::assertSame('approved', $review['status']);
        self::assertNotNull($review['approved_at']);

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/install/' . $dioceseId, [
                'review_id' => $reviewId,
            ]);

        $response->assertRedirectTo('/system/diocesan-ordinaries');
        self::assertSame(1, $this->db->table('leadership_position')->where('user_id', $bishopId)
            ->where('diocese_id', $dioceseId)->where('role_code', 'diocesan_bishop')->countAllResults());
        $review = $this->db->table('diocesan_ordinary_review')->where('id', $reviewId)->get()->getRowArray();
        self::assertSame('approved', $review['status']);
        self::assertNotNull($review['position_id']);
        self::assertSame(
            (int) $this->db->table('leadership_position')->where('user_id', $bishopId)
                ->where('diocese_id', $dioceseId)->get()->getRow('id'),
            (int) $review['position_id']
        );
    }

    public function testSuccessorReviewCanStartAfterOrdinaryTermEnds(): void
    {
        [, $dioceseId] = $this->createDiocese('Successor Ordinary Diocese');
        $adminId = $this->createAccount('systemadmin', $dioceseId, 'System', 'Admin');
        $firstBishopId = $this->createAccount('dioceseadmin', $dioceseId, 'First', 'Bishop');
        $successorId = $this->createAccount('dioceseadmin', $dioceseId, 'Successor', 'Bishop');
        $this->injectOrdinaryAuth($adminId, true);
        $startedOn = date('Y-m-d', strtotime('-3 days'));
        $this->seedApprovedReview($dioceseId, $firstBishopId, null, $startedOn, $adminId);
        $positionId = (new ClergyReviewService($this->db, new ClergyAuthorizationService($this->db)))
            ->installOrdinary($adminId, $dioceseId, $firstBishopId, null, $startedOn,
                'feature-test-successor-register');
        self::assertNotNull($positionId);

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/end/' . $positionId, [
                'ended_on' => date('Y-m-d', strtotime('-2 days')),
                'reason' => 'Feature test term end',
            ]);
        $response->assertRedirectTo('/system/diocesan-ordinaries');

        // The consumed review no longer gates the row; the review page offers a new form.
        $this->get('system/diocesan-ordinaries/review/' . $dioceseId)->assertOK();

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/review/' . $dioceseId . '/store', [
                'candidate_user_id' => $successorId,
                'office_started_on' => date('Y-m-d'),
                'ordained_on' => '',
                'documents_reference' => 'feature-test-successor-review',
                'reviewer_one_name' => 'Reviewer One',
                'reviewer_two_name' => 'Reviewer Two',
                'review_notes' => '',
            ]);
        $response->assertRedirectTo('/system/diocesan-ordinaries/review/' . $dioceseId);
        self::assertSame(1, $this->db->table('diocesan_ordinary_review')->where('diocese_id', $dioceseId)
            ->where('candidate_user_id', $successorId)->where('status', 'pending')->countAllResults());
    }

    public function testApprovedUnconsumedReviewCanBeSuperseded(): void
    {
        [, $dioceseId] = $this->createDiocese('Supersede Ordinary Diocese');
        $adminId = $this->createAccount('systemadmin', $dioceseId, 'System', 'Admin');
        $bishopId = $this->createAccount('dioceseadmin', $dioceseId, 'Stale', 'Bishop');
        $this->injectOrdinaryAuth($adminId, true);
        $this->seedApprovedReview($dioceseId, $bishopId, null, date('Y-m-d'), $adminId);
        $reviewId = (int) $this->db->table('diocesan_ordinary_review')
            ->where('diocese_id', $dioceseId)->get()->getRow('id');

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/review/' . $dioceseId . '/cancel', [
                'review_id' => $reviewId,
            ]);
        $response->assertRedirectTo('/system/diocesan-ordinaries/review/' . $dioceseId);
        $review = $this->db->table('diocesan_ordinary_review')->where('id', $reviewId)->get()->getRowArray();
        self::assertSame('cancelled', $review['status']);
        self::assertNull($review['position_id']);
    }

    public function testInstallRejectsPendingReviewAndMissingReviewId(): void
    {
        [, $dioceseId] = $this->createDiocese('Pending Review Ordinary Diocese');
        $adminId = $this->createAccount('systemadmin', $dioceseId, 'System', 'Admin');
        $bishopId = $this->createAccount('dioceseadmin', $dioceseId, 'Pending', 'Bishop');
        $this->injectOrdinaryAuth($adminId, true);

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/review/' . $dioceseId . '/store', [
                'candidate_user_id' => $bishopId,
                'office_started_on' => date('Y-m-d'),
                'ordained_on' => '',
                'documents_reference' => 'feature-test-pending-review',
                'reviewer_one_name' => 'Reviewer One',
                'reviewer_two_name' => 'Reviewer Two',
                'review_notes' => '',
            ]);
        $response->assertRedirect();
        $reviewId = (int) $this->db->table('diocesan_ordinary_review')
            ->where('diocese_id', $dioceseId)->get()->getRow('id');
        self::assertGreaterThan(0, $reviewId);

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/install/' . $dioceseId, [
                'review_id' => $reviewId,
            ]);
        $response->assertSessionHas('error');
        self::assertSame(0, $this->db->table('leadership_position')->where('user_id', $bishopId)
            ->countAllResults());

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/install/' . $dioceseId, []);
        $response->assertSessionHas('errors');
    }

    public function testScheduleRetirementPreservesApprovalAndWritesAudit(): void
    {
        [, $dioceseId] = $this->createDiocese('Retirement Ordinary Diocese');
        $adminId = $this->createAccount('systemadmin', $dioceseId, 'System', 'Admin');
        $bishopId = $this->createAccount('dioceseadmin', $dioceseId, 'Retiring', 'Bishop');
        $this->injectOrdinaryAuth($adminId, true);
        $startedOn = date('Y-m-d', strtotime('-1 day'));
        $this->seedApprovedReview($dioceseId, $bishopId, null, $startedOn, $adminId);
        $positionId = (new ClergyReviewService($this->db, new ClergyAuthorizationService($this->db)))
            ->installOrdinary($adminId, $dioceseId, $bishopId, null, $startedOn,
                'feature-test-retirement-register');
        self::assertNotNull($positionId);
        $approvedAt = (string) $this->db->table('leadership_position')->where('id', $positionId)
            ->get()->getRow('approved_at');
        $retirementOn = date('Y-m-d', strtotime('+12 months'));
        $officeGrantCount = $this->db->table('clergy_access_grant')->where('source_position_id', $positionId)
            ->where('grant_type', 'office')->where('revoked_at', null)->countAllResults();
        self::assertGreaterThan(0, $officeGrantCount);

        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/retirement/' . $positionId, [
                'retirement_on' => $retirementOn,
                'evidence_reference' => 'feature-test-retirement-instrument',
            ]);

        $response->assertRedirectTo('/system/diocesan-ordinaries');
        $position = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
        self::assertSame(1, (int) $position['active']);
        self::assertSame($approvedAt, (string) $position['approved_at']);
        self::assertNull($position['revoked_at']);
        self::assertSame($retirementOn, $position['ended_at']);
        self::assertSame($officeGrantCount, $this->db->table('clergy_access_grant')
            ->where('source_position_id', $positionId)->where('grant_type', 'office')
            ->where('revoked_at', null)->where('ends_at', $retirementOn . ' 23:59:59')->countAllResults());

        $audit = $this->db->table('audit_log')->where('action', 'system.diocesan_ordinary.retirement_scheduled')
            ->where('entity_id', $dioceseId)->get()->getRowArray();
        self::assertNotNull($audit);
        $newValues = json_decode((string) $audit['new_values'], true);
        self::assertSame([
            'user_id' => $bishopId,
            'position_id' => $positionId,
            'retirement_on' => $retirementOn,
            'previous_retirement_on' => null,
        ], $newValues);
        self::assertStringNotContainsString('feature-test-retirement-instrument', (string) $audit['new_values']);
    }

    public function testValidEndOfficeRedirectsAndRevokesThePosition(): void
    {
        [, $dioceseId] = $this->createDiocese('End Ordinary Diocese');
        $adminId = $this->createAccount('systemadmin', $dioceseId, 'System', 'Admin');
        $bishopId = $this->createAccount('dioceseadmin', $dioceseId, 'Former', 'Bishop');
        $this->injectOrdinaryAuth($adminId, true);
        $startedOn = date('Y-m-d', strtotime('-1 day'));
        $this->seedApprovedReview($dioceseId, $bishopId, null, $startedOn, $adminId);
        $positionId = (new ClergyReviewService($this->db, new ClergyAuthorizationService($this->db)))
            ->installOrdinary($adminId, $dioceseId, $bishopId, null, $startedOn,
                'feature-test-end-register');

        self::assertNotNull($positionId);
        $response = $this->withHeaders($this->withCsrfHeaders([]))->withBodyFormat('form')
            ->post('system/diocesan-ordinaries/end/' . $positionId, [
                'ended_on' => date('Y-m-d'),
                'reason' => 'Feature test office ending',
            ]);

        $response->assertRedirectTo('/system/diocesan-ordinaries');
        $position = $this->db->table('leadership_position')->where('id', $positionId)->get()->getRowArray();
        self::assertSame(0, (int) $position['active']);
        self::assertNotEmpty($position['revoked_at']);
        self::assertSame(date('Y-m-d'), $position['ended_at']);

        $audit = $this->db->table('audit_log')->where('action', 'system.diocesan_ordinary.ended')
            ->where('entity_id', $dioceseId)->get()->getRowArray();
        self::assertNotNull($audit);
        $newValues = json_decode((string) $audit['new_values'], true);
        self::assertSame([
            'user_id' => $bishopId,
            'position_id' => $positionId,
            'ended_on' => date('Y-m-d'),
            'delegations_revoked' => 0,
        ], $newValues);
        self::assertStringNotContainsString('Feature test office ending', (string) $audit['new_values']);
    }

    private function seedApprovedCoadjutor(int $dioceseId, int $userId, string $startedOn, int $approvedBy): int
    {
        $now = date('Y-m-d H:i:s');
        $profile = $this->db->table('profile')->where('user_id', $userId)->get()->getRowArray();
        $this->db->table('person')->insert([
            'first_name' => (string) ($profile['first_name'] ?? ''),
            'last_name' => (string) ($profile['last_name'] ?? ''),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $personId = (int) $this->db->insertID();
        $this->db->table('profile')->where('user_id', $userId)->update(['person_id' => $personId, 'updated_at' => $now]);
        $this->db->table('user_person')->insert([
            'user_id' => $userId,
            'person_id' => $personId,
            'is_primary' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $personId,
            'order_code' => 'bishop',
            'ordained_on' => $startedOn,
            'evidence_reference' => 'feature-test-coadjutor-consecration',
            'verification_status' => 'verified',
            'verified_by_user_id' => $approvedBy,
            'verified_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'status_code' => 'licensed',
            'effective_from' => $startedOn,
            'evidence_reference' => 'feature-test-coadjutor-license',
            'verified_by_user_id' => $approvedBy,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $userId,
            'person_id' => $personId,
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Coadjutor Bishop',
            'role_code' => 'coadjutor_bishop',
            'role_category' => 'clergy',
            'clergy_order' => 'bishop',
            'active' => 1,
            'started_at' => $startedOn,
            'approved_by_user_id' => $approvedBy,
            'approved_at' => $now,
            'approval_evidence_reference' => 'feature-test-coadjutor-approval',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * @return array{0:int,1:int}
     */
    private function createDiocese(string $name): array
    {
        $this->db->table('province')->insert([
            'name' => $name . ' Province',
            'province_number' => '1',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $provinceId = (int) $this->db->insertID();

        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name' => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return [$provinceId, (int) $this->db->insertID()];
    }

    private function createAccount(string $group, int $dioceseId, string $firstName, string $lastName): int
    {
        $username = strtolower($group . '.' . $firstName . '.' . $lastName . '.' . uniqid());
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'username' => $username,
            'active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId,
            'type' => 'email_password',
            'name' => $username . '@example.org',
            'secret' => 'feature-test-password-hash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $userId,
            'group' => $group,
            'created_at' => $now,
        ]);

        $profileColumns = array_map('strtolower', $this->db->getFieldNames($this->resolveTableName('profile')));
        $profile = [
            'user_id' => $userId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'diocese_id' => $dioceseId,
            'portal_access' => 'enabled',
            'locale' => 'en',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->db->table('profile')->insert(array_intersect_key($profile, array_flip($profileColumns)));

        return $userId;
    }

    private function seedApprovedReview(int $dioceseId, int $userId, ?string $ordainedOn,
        string $officeStartedOn, int $createdBy): void
    {
        $now = date('Y-m-d H:i:s');
        $items = json_encode(DiocesanOrdinaryReviewService::REVIEW_ITEMS);
        $this->db->table('diocesan_ordinary_review')->insert([
            'diocese_id' => $dioceseId,
            'candidate_user_id' => $userId,
            'office_started_on' => $officeStartedOn,
            'ordained_on' => $ordainedOn,
            'documents_reference' => 'feature-test-review-docs',
            'reviewer_one_name' => 'Reviewer One',
            'reviewer_two_name' => 'Reviewer Two',
            'reviewer_one_items' => $items,
            'reviewer_two_items' => $items,
            'reviewer_one_confirmed_at' => $now,
            'reviewer_two_confirmed_at' => $now,
            'status' => 'approved',
            'created_by_user_id' => $createdBy,
            'approved_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function withCsrfHeaders(array $headers): array
    {
        $headers[csrf_header()] = csrf_hash();

        return $headers;
    }

    private function resolveTableName(string $table): string
    {
        $prefixed = $this->db->getPrefix() . $table;

        return $this->db->tableExists($prefixed) ? $prefixed : $table;
    }

    private function injectOrdinaryAuth(int $userId, bool $systemAdmin): void
    {
        $fakeUser = new class($userId, $systemAdmin) extends User {
            public function __construct(private int $testUserId, private bool $systemAdmin)
            {
                parent::__construct([
                    'id' => $testUserId,
                    'username' => 'ordinary.feature.user.' . $testUserId,
                    'email' => 'ordinary.feature.' . $testUserId . '@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                if (! $this->systemAdmin) {
                    return false;
                }

                foreach ($permissions as $permission) {
                    if ($permission !== 'system.admin') {
                        return false;
                    }
                }

                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                return $this->systemAdmin
                    ? in_array('systemadmin', $groups, true)
                    : in_array('dioceseadmin', $groups, true);
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $testUserId)
            {
                parent::__construct($config);
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): ?int
            {
                return $this->testUserId;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
