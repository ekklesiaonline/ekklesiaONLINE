<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * Endpoint regression coverage for
 * POST diocese/clergy-review/ordination/{dioceseId}/dismiss-expectation.
 *
 * Verifies the response contract and, critically, that the database audit
 * entry itself carries what was dismissed (person, order, scope in
 * old_values; the allowlisted reason code in new_values) because the
 * dismissed ordination row no longer exists afterwards.
 *
 * @internal
 */
final class OrdinationExpectationDismissalFeatureTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private int $dioceseId;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form']);
        Services::reset(true);
        $this->withRoutes([
            ['POST', 'diocese/clergy-review/ordination/(:num)/dismiss-expectation', '\\App\\Controllers\\Diocese\\ClergyReview::dismissOrdinationExpectation/$1'],
        ]);

        $this->dioceseId = $this->insertDiocese($this->insertProvince('Dismissal Province'), 'Dismissal Diocese');
    }

    protected function tearDown(): void
    {
        Services::reset(true);

        parent::tearDown();
    }

    public function testDismissalPersistsStructuredAuditValues(): void
    {
        [$reviewerId] = $this->insertOrdinary();
        $personId = $this->insertPerson('Vocational', 'Deacon');
        $this->insertLicensedStanding($personId, $this->dioceseId);
        $pendingId = $this->insertPendingExpectation($personId, 'priest');
        $this->injectAuth($reviewerId, ['clergy.ordination.verify']);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->post('diocese/clergy-review/ordination/' . $this->dioceseId . '/dismiss-expectation', [
                'person_id'   => $personId,
                'order_code'  => 'priest',
                'reason_code' => 'wrong_order',
            ]);

        $response->assertStatus(200);
        $payload = json_decode($response->getJSON(), true);
        self::assertIsArray($payload);
        self::assertTrue($payload['success']);
        self::assertSame($pendingId, (int) ($payload['data']['id'] ?? 0));

        self::assertSame(0, $this->db->table('clergy_ordination')
            ->where('id', $pendingId)->countAllResults());

        $audit = $this->db->table('audit_log')
            ->where('action', 'clergy.ordination.dismiss_expectation')
            ->where('entity_id', $pendingId)
            ->get()->getRowArray();
        self::assertNotNull($audit, 'dismissal must write a database audit entry');
        self::assertSame('clergy_ordination', $audit['entity_type']);
        self::assertSame($reviewerId, (int) $audit['user_id']);

        $oldValues = json_decode((string) $audit['old_values'], true);
        self::assertIsArray($oldValues);
        self::assertSame($personId, (int) ($oldValues['person_id'] ?? 0));
        self::assertSame('priest', $oldValues['order_code'] ?? null);
        self::assertSame('pending', $oldValues['verification_status'] ?? null);
        self::assertSame($this->dioceseId, (int) ($oldValues['diocese_id'] ?? 0));

        $newValues = json_decode((string) $audit['new_values'], true);
        self::assertIsArray($newValues);
        self::assertTrue((bool) ($newValues['dismissed'] ?? false));
        self::assertSame('wrong_order', $newValues['reason_code'] ?? null);
    }

    public function testDismissalRejectsNonAllowlistedReasonCode(): void
    {
        [$reviewerId] = $this->insertOrdinary();
        $personId = $this->insertPerson('Vocational', 'Deacon');
        $this->insertLicensedStanding($personId, $this->dioceseId);
        $pendingId = $this->insertPendingExpectation($personId, 'priest');
        $this->injectAuth($reviewerId, ['clergy.ordination.verify']);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->post('diocese/clergy-review/ordination/' . $this->dioceseId . '/dismiss-expectation', [
                'person_id'   => $personId,
                'order_code'  => 'priest',
                'reason_code' => 'free text is not an allowlisted code',
            ]);

        $response->assertStatus(422);
        self::assertSame(1, $this->db->table('clergy_ordination')
            ->where('id', $pendingId)->countAllResults());
    }

    public function testDismissalForbiddenWithoutLiveDioceseGrant(): void
    {
        $personId = $this->insertPerson('Vocational', 'Deacon');
        $this->insertLicensedStanding($personId, $this->dioceseId);
        $pendingId = $this->insertPendingExpectation($personId, 'priest');

        // The account holds the coarse Shield permission but has no live
        // office/delegation grant for this diocese, so the same authorization
        // gate every clergy-review endpoint uses must refuse the mutation.
        $outsiderId = $this->insertUser('dismissal.outsider');
        $this->insertCompleteAccount($outsiderId);
        $this->injectAuth($outsiderId, ['clergy.ordination.verify']);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->post('diocese/clergy-review/ordination/' . $this->dioceseId . '/dismiss-expectation', [
                'person_id'   => $personId,
                'order_code'  => 'priest',
                'reason_code' => 'wrong_order',
            ]);

        $response->assertStatus(403);
        $payload = json_decode($response->getJSON(), true);
        self::assertIsArray($payload);
        self::assertSame('SCOPE_FORBIDDEN', $payload['error']['code'] ?? null);
        self::assertSame(1, $this->db->table('clergy_ordination')
            ->where('id', $pendingId)->countAllResults());
        self::assertSame(0, $this->db->table('audit_log')
            ->where('action', 'clergy.ordination.dismiss_expectation')
            ->where('entity_id', $pendingId)->countAllResults());
    }

    /**
     * A complete, active portal account (identity + enabled profile) so no
     * account-state gate interferes: the only thing this user lacks is the
     * diocese-scoped ordination grant itself.
     */
    private function insertCompleteAccount(int $userId): void
    {
        $now = date('Y-m-d H:i:s');
        $personId = $this->insertPerson('Outside', 'Reviewer');
        $this->db->table('user_person')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId, 'type' => 'email_password',
            'secret' => 'dismissal.outsider@example.invalid',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'diocese_id' => $this->dioceseId,
            'first_name' => 'Outside', 'last_name' => 'Reviewer', 'locale' => 'en',
            'portal_access' => 'enabled',
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * Reviewer holding the full ordinary apparatus: verified bishop order,
     * current standing, approved diocesan_bishop office, and the managed
     * office grant ClergyAuthorizationService::allows() requires.
     *
     * @return array{0: int, 1: int} user id, person id
     */
    private function insertOrdinary(): array
    {
        $userId = $this->insertUser('dismissal.ordinary');
        $personId = $this->insertPerson('Diocesan', 'Bishop');
        $now = date('Y-m-d H:i:s');

        $this->db->table('user_person')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId, 'type' => 'email_password',
            'secret' => 'dismissal.ordinary@example.invalid',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'diocese_id' => $this->dioceseId,
            'first_name' => 'Diocesan', 'last_name' => 'Bishop', 'locale' => 'en',
            'portal_access' => 'enabled',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $personId, 'order_code' => 'bishop',
            'verification_status' => 'verified', 'verified_by_user_id' => 999,
            'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->insertLicensedStanding($personId, $this->dioceseId);

        $this->db->table('leadership_position')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'scope_type' => 'diocese',
            'diocese_id' => $this->dioceseId, 'title' => 'diocesan_bishop', 'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy', 'clergy_order' => 'bishop', 'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-3 months')),
            'approved_by_user_id' => 999, 'approved_at' => $now,
            'approval_evidence_reference' => 'diocesan-register-1',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $positionId = (int) $this->db->insertID();

        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $userId, 'permission' => 'clergy.ordination.verify',
            'scope_type' => 'diocese', 'scope_id' => $this->dioceseId,
            'source_position_id' => $positionId, 'grant_type' => 'office',
            'granted_by_user_id' => 999,
            'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return [$userId, $personId];
    }

    private function insertPendingExpectation(int $personId, string $order): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $personId, 'order_code' => $order,
            'verification_status' => 'pending',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function insertLicensedStanding(int $personId, int $dioceseId): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId, 'diocese_id' => $dioceseId, 'status_code' => 'licensed',
            'effective_from' => date('Y-m-d', strtotime('-1 year')),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function insertProvince(string $name): int
    {
        $this->db->table('province')->insert([
            'name' => $name, 'province_number' => 'X',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertDiocese(int $provinceId, string $name): int
    {
        $this->db->table('diocese')->insert([
            'province_id' => $provinceId, 'name' => $name,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertUser(string $username): int
    {
        $this->db->table('users')->insert([
            'username' => $username, 'active' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertPerson(string $firstName, string $lastName): int
    {
        $this->db->table('person')->insert([
            'first_name' => $firstName, 'last_name' => $lastName,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * @param array<int, string> $permissions
     */
    private function injectAuth(int $userId, array $permissions): void
    {
        $fakeUser = new class($userId, $permissions) extends User {
            /**
             * @param array<int, string> $permissions
             */
            public function __construct(private int $testUserId, private array $permissions)
            {
                parent::__construct([
                    'id'       => $testUserId,
                    'username' => 'dismissal.feature.' . $testUserId,
                    'email'    => 'dismissal.feature.' . $testUserId . '@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (!in_array($permission, $this->permissions, true)) {
                        return false;
                    }
                }

                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array('dioceseadmin', $groups, true);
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
