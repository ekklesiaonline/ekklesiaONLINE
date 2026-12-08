<?php

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * Regression coverage for the ordination verification modal on the clergy
 * dossier (GET diocese/clergy/{userId}).
 *
 * The dossier computes the reviewer's preferred order server-side (the
 * highest-rank pending expectation) and must pre-check that order's radio
 * when the modal renders. The partial reads `preferredOrdinationOrder` as
 * view data; because the parent template computes it as a PHP local, it
 * must be handed to the partial explicitly — `$this->include()` only
 * propagates the controller-passed data array, never template locals.
 *
 * @internal
 */
final class ClergyDossierOrdinationPrefillFeatureTest extends CIUnitTestCase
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
            ['GET', 'diocese/clergy/(:num)', '\\Diocese\\Controllers\\ClergyAccounts::show/$1'],
        ]);

        $this->dioceseId = $this->insertDiocese($this->insertProvince('Prefill Province'), 'Prefill Diocese');
    }

    protected function tearDown(): void
    {
        Services::reset(true);

        parent::tearDown();
    }

    public function testDossierPrechecksPendingExpectationOrder(): void
    {
        [$reviewerId] = $this->insertOrdinary();
        $clergyUserId = $this->insertClergyAccount('Vocational', 'Deacon');
        $personId = (int) $this->db->table('profile')->where('user_id', $clergyUserId)->get()->getRowArray()['person_id'];
        $this->insertPendingExpectation($personId, 'priest');

        $this->injectAuth($reviewerId, ['clergy.manage', 'clergy.ordination.verify']);

        $response = $this->get('diocese/clergy/' . $clergyUserId);

        $response->assertStatus(200);
        $body = $response->getBody();

        self::assertStringContainsString(
            'value="priest" checked',
            $body,
            'the pending expectation order must be pre-checked in the dossier verification modal'
        );
        self::assertStringNotContainsString('value="deacon" checked', $body);
        self::assertStringNotContainsString('value="bishop" checked', $body);
    }

    public function testDossierWithoutPendingExpectationLeavesOrdersUnchecked(): void
    {
        [$reviewerId] = $this->insertOrdinary();
        $clergyUserId = $this->insertClergyAccount('Verified', 'Priest');

        $this->injectAuth($reviewerId, ['clergy.manage', 'clergy.ordination.verify']);

        $response = $this->get('diocese/clergy/' . $clergyUserId);

        $response->assertStatus(200);
        $body = $response->getBody();

        self::assertStringNotContainsString('value="deacon" checked', $body);
        self::assertStringNotContainsString('value="priest" checked', $body);
        self::assertStringNotContainsString('value="bishop" checked', $body);
    }

    /**
     * A clergy-group account in the reviewer's diocese whose canonical person
     * carries ordination rows.
     */
    private function insertClergyAccount(string $firstName, string $lastName): int
    {
        $now = date('Y-m-d H:i:s');
        $userId = $this->insertUser('prefill.clergy.' . $firstName);
        $personId = $this->insertPerson($firstName, $lastName);

        $this->db->table('user_person')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId, 'type' => 'email_password',
            'secret' => strtolower($firstName) . '@example.invalid',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'diocese_id' => $this->dioceseId,
            'first_name' => $firstName, 'last_name' => $lastName, 'locale' => 'en',
            'portal_access' => 'enabled',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $userId, 'group' => 'clergy', 'created_at' => $now,
        ]);

        return $userId;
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
        $userId = $this->insertUser('prefill.ordinary');
        $personId = $this->insertPerson('Diocesan', 'Bishop');
        $now = date('Y-m-d H:i:s');

        $this->db->table('user_person')->insert([
            'user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId, 'type' => 'email_password',
            'secret' => 'prefill.ordinary@example.invalid',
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
                    'username' => 'prefill.feature.' . $testUserId,
                    'email'    => 'prefill.feature.' . $testUserId . '@example.org',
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
