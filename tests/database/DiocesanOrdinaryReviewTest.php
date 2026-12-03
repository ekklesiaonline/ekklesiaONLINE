<?php

declare(strict_types=1);

namespace Tests;

use App\Services\ClergyAuthorizationService;
use App\Services\DiocesanOrdinaryReviewService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

final class DiocesanOrdinaryReviewTest extends CIUnitTestCase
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
            $this->db->table('diocesan_ordinary_review')
                ->groupStart()->whereIn('candidate_user_id', $userIds)
                ->orWhereIn('created_by_user_id', $userIds)->groupEnd()->delete();
        }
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

    public function testCreateReviewStoresPendingRecordWithPinnedDates(): void
    {
        [, $dioceseA] = $this->places();
        $actor = $this->systemAdmin();
        [$bishop] = $this->dioceseAdmin($dioceseA);
        $service = $this->reviewService();

        $reviewId = $service->createReview($actor, $dioceseA, $bishop, '2026-01-15', '2010-06-01',
            'convention-act-2025', 'Reviewer One', 'Reviewer Two', 'Notes here');

        self::assertNotNull($reviewId);
        $review = $service->find($reviewId);
        self::assertSame('pending', $review['status']);
        self::assertSame($dioceseA, (int) $review['diocese_id']);
        self::assertSame($bishop, (int) $review['candidate_user_id']);
        self::assertSame('2026-01-15', $review['office_started_on']);
        self::assertSame('2010-06-01', $review['ordained_on']);
        self::assertSame('convention-act-2025', $review['documents_reference']);
        self::assertSame('Reviewer One', $review['reviewer_one_name']);
        self::assertSame('Reviewer Two', $review['reviewer_two_name']);
        self::assertNull($review['reviewer_one_confirmed_at']);
        self::assertNull($review['reviewer_two_confirmed_at']);
        self::assertSame($actor, (int) $review['created_by_user_id']);
        self::assertNull($review['position_id']);
    }

    public function testBothConfirmationsApproveTheReview(): void
    {
        [, $dioceseA] = $this->places();
        $actor = $this->systemAdmin();
        [$bishop] = $this->dioceseAdmin($dioceseA);
        $service = $this->reviewService();
        $reviewId = $this->createPendingReview($service, $actor, $dioceseA, $bishop);
        self::assertNotNull($reviewId);

        self::assertTrue($service->recordConfirmation($reviewId, 1, $actor,
            DiocesanOrdinaryReviewService::REVIEW_ITEMS));
        $review = $service->find($reviewId);
        self::assertSame('pending', $review['status']);
        self::assertNotNull($review['reviewer_one_confirmed_at']);
        self::assertNull($review['reviewer_two_confirmed_at']);
        $expectedItems = DiocesanOrdinaryReviewService::REVIEW_ITEMS;
        sort($expectedItems);
        self::assertSame($expectedItems, $this->decodeItems($review['reviewer_one_items']));

        // A confirmed slot cannot be confirmed twice.
        self::assertFalse($service->recordConfirmation($reviewId, 1, $actor,
            DiocesanOrdinaryReviewService::REVIEW_ITEMS));

        self::assertTrue($service->recordConfirmation($reviewId, 2, $actor,
            DiocesanOrdinaryReviewService::REVIEW_ITEMS));
        $review = $service->find($reviewId);
        self::assertSame('approved', $review['status']);
        self::assertNotNull($review['approved_at']);
        self::assertNotNull($approved = $service->approvedReviewFor($dioceseA, $bishop));
        self::assertSame($reviewId, (int) $approved['id']);
    }

    public function testConfirmationRequiresAllFiveItemsAndValidSlot(): void
    {
        [, $dioceseA] = $this->places();
        $actor = $this->systemAdmin();
        [$bishop] = $this->dioceseAdmin($dioceseA);
        $service = $this->reviewService();
        $reviewId = $this->createPendingReview($service, $actor, $dioceseA, $bishop);
        self::assertNotNull($reviewId);

        self::assertFalse($service->recordConfirmation($reviewId, 1, $actor,
            ['identity', 'ordination_documents']));
        self::assertFalse($service->recordConfirmation($reviewId, 1, $actor,
            array_merge(DiocesanOrdinaryReviewService::REVIEW_ITEMS, ['extra_item'])));
        self::assertFalse($service->recordConfirmation($reviewId, 3, $actor,
            DiocesanOrdinaryReviewService::REVIEW_ITEMS));
        self::assertFalse($service->recordConfirmation($reviewId, 1, $this->personUser($dioceseA)[0],
            DiocesanOrdinaryReviewService::REVIEW_ITEMS));

        $review = $service->find($reviewId);
        self::assertSame('pending', $review['status']);
        self::assertNull($review['reviewer_one_confirmed_at']);
    }

    public function testCreateReviewRejectsInvalidCandidatesAndReviewers(): void
    {
        [, $dioceseA, $dioceseB] = $this->places();
        $actor = $this->systemAdmin();
        [$bishop] = $this->dioceseAdmin($dioceseA);
        $service = $this->reviewService();
        $today = date('Y-m-d');

        // Non-admin actor.
        [$nonAdmin] = $this->personUser($dioceseA);
        self::assertNull($service->createReview($nonAdmin, $dioceseA, $bishop, $today, null,
            'docs', 'One', 'Two', null));

        // Self review.
        self::assertNull($service->createReview($actor, $dioceseA, $actor, $today, null,
            'docs', 'One', 'Two', null));

        // Candidate in another diocese.
        [$otherDioceseBishop] = $this->dioceseAdmin($dioceseB);
        self::assertNull($service->createReview($actor, $dioceseA, $otherDioceseBishop, $today, null,
            'docs', 'One', 'Two', null));

        // Non-dioceseadmin candidate.
        [$layUser] = $this->personUser($dioceseA);
        self::assertNull($service->createReview($actor, $dioceseA, $layUser, $today, null,
            'docs', 'One', 'Two', null));

        // Invited (no portal access) candidate.
        [$invited] = $this->dioceseAdmin($dioceseA, 'invited');
        self::assertNull($service->createReview($actor, $dioceseA, $invited, $today, null,
            'docs', 'One', 'Two', null));

        // Identical reviewer names (case-insensitive).
        self::assertNull($service->createReview($actor, $dioceseA, $bishop, $today, null,
            'docs', 'Same Name', 'same name', null));

        // Empty documents reference / future office start.
        self::assertNull($service->createReview($actor, $dioceseA, $bishop, $today, null,
            '   ', 'One', 'Two', null));
        self::assertNull($service->createReview($actor, $dioceseA, $bishop,
            date('Y-m-d', strtotime('+1 day')), null, 'docs', 'One', 'Two', null));

        self::assertSame(0, $this->db->table('diocesan_ordinary_review')->countAllResults());
    }

    public function testPendingReviewBlocksDuplicateForSamePairOnly(): void
    {
        [, $dioceseA] = $this->places();
        $actor = $this->systemAdmin();
        [$bishop] = $this->dioceseAdmin($dioceseA);
        [$otherBishop] = $this->dioceseAdmin($dioceseA);
        $service = $this->reviewService();
        $today = date('Y-m-d');

        self::assertNotNull($service->createReview($actor, $dioceseA, $bishop, $today, null,
            'docs', 'One', 'Two', null));

        // Same candidate+diocese while pending → refused.
        self::assertNull($service->createReview($actor, $dioceseA, $bishop, $today, null,
            'docs', 'Three', 'Four', null));
        // Different candidate, same diocese → allowed.
        self::assertNotNull($service->createReview($actor, $dioceseA, $otherBishop, $today, null,
            'docs', 'Three', 'Four', null));
    }

    public function testIncumbentConflictBlocksCreateReview(): void
    {
        [, $dioceseA] = $this->places();
        $actor = $this->systemAdmin();
        [$bishop] = $this->dioceseAdmin($dioceseA);
        [$successor] = $this->dioceseAdmin($dioceseA);
        $service = $this->reviewService();
        $today = date('Y-m-d');

        $this->addCurrentOrdinaryOffice($bishop, (int) $this->db->table('profile')
            ->where('user_id', $bishop)->get()->getRow('person_id'), $dioceseA, $actor);

        // Open-ended incumbent conflicts with any candidate start.
        self::assertNull($service->createReview($actor, $dioceseA, $successor, $today, null,
            'docs', 'One', 'Two', null));
    }

    public function testRejectAndCancelClosePendingReviews(): void
    {
        [, $dioceseA] = $this->places();
        $actor = $this->systemAdmin();
        [$bishop] = $this->dioceseAdmin($dioceseA);
        [$otherBishop] = $this->dioceseAdmin($dioceseA);
        $service = $this->reviewService();

        $rejectedId = $this->createPendingReview($service, $actor, $dioceseA, $bishop);
        self::assertNotNull($rejectedId);
        self::assertTrue($service->rejectReview($rejectedId, $actor, 'Documents incomplete'));
        $review = $service->find($rejectedId);
        self::assertSame('rejected', $review['status']);
        self::assertStringContainsString('Documents incomplete', (string) $review['review_notes']);
        // Terminal states cannot transition again.
        self::assertFalse($service->rejectReview($rejectedId, $actor, 'Again'));
        self::assertFalse($service->cancelReview($rejectedId, $actor));
        self::assertFalse($service->recordConfirmation($rejectedId, 1, $actor,
            DiocesanOrdinaryReviewService::REVIEW_ITEMS));

        $cancelledId = $this->createPendingReview($service, $actor, $dioceseA, $otherBishop);
        self::assertNotNull($cancelledId);
        self::assertTrue($service->cancelReview($cancelledId, $actor));
        self::assertSame('cancelled', $service->find($cancelledId)['status']);
        self::assertFalse($service->rejectReview($cancelledId, $actor, 'Too late'));

        // Non-admin cannot transition.
        $pendingId = $this->createPendingReview($service, $actor, $dioceseA, $this->dioceseAdmin($dioceseA)[0]);
        self::assertNotNull($pendingId);
        [$nonAdmin] = $this->personUser($dioceseA);
        self::assertFalse($service->cancelReview($pendingId, $nonAdmin));
        self::assertFalse($service->rejectReview($pendingId, $nonAdmin, 'No'));
    }

    public function testApprovedReviewIsConsumedByLinkPosition(): void
    {
        [, $dioceseA] = $this->places();
        $actor = $this->systemAdmin();
        [$bishop] = $this->dioceseAdmin($dioceseA);
        $service = $this->reviewService();
        $reviewId = $this->createPendingReview($service, $actor, $dioceseA, $bishop);
        self::assertNotNull($reviewId);
        $service->recordConfirmation($reviewId, 1, $actor, DiocesanOrdinaryReviewService::REVIEW_ITEMS);
        $service->recordConfirmation($reviewId, 2, $actor, DiocesanOrdinaryReviewService::REVIEW_ITEMS);

        // Pending reviews created before the incumbent position exists.
        $pendingId = $this->createPendingReview($service, $actor, $dioceseA, $this->dioceseAdmin($dioceseA)[0]);
        self::assertNotNull($pendingId);
        $secondPendingId = $this->createPendingReview($service, $actor, $dioceseA, $bishop);
        self::assertNotNull($secondPendingId);

        $positionId = $this->addPositionRow($bishop, $dioceseA, $actor);
        self::assertFalse($service->linkPosition($pendingId, $positionId));

        self::assertTrue($service->linkPosition($reviewId, $positionId));
        self::assertSame($positionId, (int) $service->find($reviewId)['position_id']);
        // Consumed review no longer satisfies the install gate.
        self::assertNull($service->approvedReviewFor($dioceseA, $bishop));
        self::assertNull($service->approvedInstallReview($dioceseA, $reviewId));
        // A fresh approved review for the same pair is allowed again.
        $service->recordConfirmation($secondPendingId, 1, $actor, DiocesanOrdinaryReviewService::REVIEW_ITEMS);
        $service->recordConfirmation($secondPendingId, 2, $actor, DiocesanOrdinaryReviewService::REVIEW_ITEMS);
        self::assertNotNull($service->approvedReviewFor($dioceseA, $bishop));
    }

    public function testSuspendedCandidateCannotStartReview(): void
    {
        [, $dioceseA] = $this->places();
        $actor = $this->systemAdmin();
        [$bishop, $personId] = $this->dioceseAdmin($dioceseA);
        $this->row('clergy_canonical_status', [
            'person_id' => $personId,
            'diocese_id' => $dioceseA,
            'status_code' => 'suspended',
            'effective_from' => date('Y-m-d', strtotime('-1 day')),
            'effective_to' => null,
            'evidence_reference' => 'review-test-suspension',
            'verified_by_user_id' => $actor,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $service = $this->reviewService();

        self::assertNull($service->createReview($actor, $dioceseA, $bishop, date('Y-m-d'), null,
            'docs', 'One', 'Two', null));
        self::assertSame(0, $this->db->table('diocesan_ordinary_review')->countAllResults());
    }

    private function reviewService(): DiocesanOrdinaryReviewService
    {
        return new DiocesanOrdinaryReviewService($this->db,
            new ClergyAuthorizationService($this->db, static fn (): bool => true));
    }

    private function createPendingReview(DiocesanOrdinaryReviewService $service, int $actor,
        int $dioceseId, int $candidateId): ?int
    {
        return $service->createReview($actor, $dioceseId, $candidateId, date('Y-m-d'), null,
            'review-docs', 'Reviewer One', 'Reviewer Two', null);
    }

    /** @return list<string> */
    private function decodeItems(?string $json): array
    {
        $decoded = json_decode((string) $json, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function addPositionRow(int $userId, int $dioceseId, int $approverId): int
    {
        $now = date('Y-m-d H:i:s');
        return $this->row('leadership_position', [
            'user_id' => $userId,
            'person_id' => (int) $this->db->table('profile')->where('user_id', $userId)
                ->get()->getRow('person_id'),
            'scope_type' => 'diocese',
            'diocese_id' => $dioceseId,
            'title' => 'Diocesan Bishop',
            'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy',
            'clergy_order' => 'bishop',
            'active' => 1,
            'started_at' => date('Y-m-d'),
            'approved_by_user_id' => $approverId,
            'approved_at' => $now,
            'approval_evidence_reference' => 'review-test-position',
        ]);
    }

    private function addCurrentOrdinaryOffice(int $userId, int $personId, int $dioceseId, int $approverId): int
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
            'effective_from' => date('Y-m-d', strtotime('-1 day')),
            'verified_by_user_id' => $approverId,
        ]);

        return $this->addPositionRow($userId, $dioceseId, $approverId);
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

    private function dioceseAdmin(int $diocese, string $portalAccess = 'enabled', bool $withPerson = true): array
    {
        return $this->personUser($diocese, $portalAccess, $withPerson, 'dioceseadmin');
    }

    private function personUser(?int $diocese, string $portalAccess = 'enabled',
        bool $withPerson = true, ?string $group = null): array
    {
        $person = $withPerson
            ? $this->row('person', ['first_name' => 'Bishop', 'last_name' => 'Bootstrap'])
            : 0;
        $user = $this->row('users', ['username' => 'ordinary.' . uniqid(), 'active' => 1]);
        $this->row('auth_identities', [
            'user_id' => $user, 'type' => 'email_password', 'secret' => uniqid() . '@example.invalid',
        ]);
        $this->row('profile', [
            'user_id' => $user,
            'person_id' => $person > 0 ? $person : null,
            'diocese_id' => $diocese,
            'first_name' => 'Bishop',
            'last_name' => 'Bootstrap',
            'portal_access' => $portalAccess,
        ]);
        if ($person > 0) {
            $this->row('user_person', ['user_id' => $user, 'person_id' => $person, 'is_primary' => 1]);
        }
        if ($group !== null) {
            $this->addGroup($user, $group);
        }
        return [$user, $person > 0 ? $person : null];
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
