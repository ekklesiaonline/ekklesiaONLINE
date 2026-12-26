<?php

declare(strict_types=1);

use App\Services\ClergyAccountConversionService;
use App\Services\ClergyReviewService;
use App\Services\ClergyTransferService;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Coverage for lay-to-clergy account conversion, zero Parish A permission
 * bleed, Parish B appointed-office operational precedence, and sending-diocese
 * parish_affiliation closure on inter-diocese canonical transfer.
 *
 * @internal
 */
final class ClergyAccountConversionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        if (isset($_SESSION)) {
            $_SESSION = [];
        }
        CanonicalTestSchema::ensure($this->db);
        helper(['auth', 'form', 'security']);
        Services::reset(true);
    }

    protected function tearDown(): void
    {
        if (isset($_SESSION)) {
            $_SESSION = [];
        }
        Services::reset(true);
        parent::tearDown();
    }

    public function testAccountSearchAndConvertCloseTransferredAndRejectAdminOrOutOfScope(): void
    {
        $dioceseA = $this->seedDiocese('Diocese Alpha');
        $dioceseB = $this->seedDiocese('Diocese Beta');
        $parishA = $this->seedParish($dioceseA, 'Parish Alpha');
        $parishOther = $this->seedParish($dioceseB, 'Parish Beta');

        $adminId = $this->seedDioceseAdmin($dioceseA, 'alpha.admin');
        $layUser = $this->seedLayMember($dioceseA, $parishA, 'Samuel', 'Convert', 'samuel.convert@example.test');
        $parishAdmin = $this->seedLayMember($dioceseA, $parishA, 'Paula', 'Admin', 'paula.admin@example.test');
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $parishAdmin['user_id'],
            'group'      => 'parishadmin',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $outsideUser = $this->seedLayMember($dioceseB, $parishOther, 'Other', 'Diocese', 'other.diocese@example.test');
        $incompleteUser = $this->seedLayMember($dioceseA, $parishA, 'Samuel', 'Incomplete', 'samuel.incomplete@example.test');
        $this->db->table('profile')->where('user_id', $incompleteUser['user_id'])->update(['last_name' => '']);

        $this->injectAuth($adminId, ['dioceseadmin'], ['diocese.admin', 'clergy.manage']);

        $searchResp = $this->get('diocese/clergy/account-search?q=samuel');
        self::assertSame(200, $searchResp->response()->getStatusCode(), 'Redirected to: ' . (string) $searchResp->getRedirectUrl() . ' | error: ' . (string) session('error'));
        $payload = json_decode((string) $searchResp->response()->getBody(), true);
        self::assertCount(1, $payload['data'], 'Profile-incomplete accounts must not appear in a picker for a conversion they cannot complete.');
        self::assertSame($layUser['user_id'], (int) $payload['data'][0]['id']);
        self::assertSame($parishA, (int) $payload['data'][0]['affiliations'][0]['parish_id']);

        $convService = new ClergyAccountConversionService($this->db);
        $adminFail = $convService->convertToClergy($adminId, $dioceseA, $parishAdmin['user_id'], 'priest', 'close_transferred', 'Ordained');
        self::assertFalse($adminFail['ok']);
        self::assertSame('TARGET_IS_ADMIN', $adminFail['code']);

        $scopeFail = $convService->convertToClergy($adminId, $dioceseA, $outsideUser['user_id'], 'priest', 'close_transferred', 'Ordained');
        self::assertFalse($scopeFail['ok']);
        self::assertSame('OUT_OF_DIOCESE_SCOPE', $scopeFail['code']);

        $postResp = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('diocese/clergy/convert', [
                'user_id'                 => (string) $layUser['user_id'],
                'expected_order'          => 'priest',
                'affiliation_disposition' => 'close_transferred',
                'disposition_reason'      => 'Ordained and enrolled on diocesan clergy roster.',
            ]);
        $postResp->assertRedirect();
        self::assertNull(session('error'), 'Convert error: ' . (string) session('error') . ' | errors: ' . json_encode(session('errors')) . ' | redirect: ' . (string) $postResp->getRedirectUrl());

        $profileAfter = $this->db->table('profile')->where('user_id', $layUser['user_id'])->get()->getRowArray();
        self::assertNull($profileAfter['parish_id']);
        self::assertSame($dioceseA, (int) $profileAfter['diocese_id']);

        $affAfter = $this->db->table('parish_affiliation')->where('linked_user_id', $layUser['user_id'])->where('parish_id', $parishA)->get()->getRowArray();
        self::assertSame('transferred', $affAfter['membership_status']);
        self::assertNotNull($affAfter['end_date']);
        self::assertSame(0, (int) $affAfter['is_primary']);

        $pendingOrd = $this->db->table('clergy_ordination')->where('person_id', $layUser['person_id'])->where('order_code', 'priest')->get()->getRowArray();
        self::assertSame('pending', $pendingOrd['verification_status']);
        self::assertGreaterThan(0, $this->db->table('auth_groups_users')->where('user_id', $layUser['user_id'])->where('group', 'clergy')->countAllResults());
    }

    public function testRetainedAffiliationConfersZeroOperationalBleedAndParishBWinsAfterAppointment(): void
    {
        $dioceseId = $this->seedDiocese('Scope Precedence Diocese');
        $parishA = $this->seedParish($dioceseId, 'Parish A Registration');
        $parishB = $this->seedParish($dioceseId, 'Parish B Cure');

        $adminId = $this->seedDioceseAdmin($dioceseId, 'scope.admin');
        $ordinaryId = $this->installOrdinary($dioceseId, $adminId);
        $lay = $this->seedLayMember($dioceseId, $parishA, 'Retained', 'Cleric', 'retained.cleric@example.test');

        $conv = (new ClergyAccountConversionService($this->db))->convertToClergy(
            $adminId,
            $dioceseId,
            $lay['user_id'],
            'priest',
            ClergyAccountConversionService::DISPOSITION_RETAIN_PERSONAL,
            null
        );
        self::assertTrue($conv['ok'], $conv['code'] . ': ' . $conv['message']);

        // 1. Before office approval: personal /me home parish A remains, but operational scope is NULL (403 on parishScope).
        $this->injectAuth($lay['user_id'], ['clergy', 'member'], ['member.view', 'service.view']);
        $clergyDash = $this->get('clergy/dashboard');
        $clergyDash->assertStatus(200);

        $blockedParishRoute = $this->get('services');
        $blockedParishRoute->assertRedirect();

        $probe = new class () extends \App\Controllers\BaseController {
            public function operationalId(): ?int
            {
                return $this->getOperationalParishId();
            }
            public function authorizedList(): array
            {
                return $this->authorizedOperationalParishes();
            }
            public function landingPath(): string
            {
                return $this->resolveDashboardScope(auth()->user())['route'];
            }
        };
        $probe->initController(Services::request(), Services::response(), Services::logger());
        self::assertNull($probe->operationalId());
        self::assertSame([], $probe->authorizedList());
        self::assertSame('/clergy/dashboard', $probe->landingPath());

        // 2. Verify ordination, standing, and approve Rector office in Parish B (as Ordinary).
        $this->injectAuth($ordinaryId, ['clergy'], ['clergy.ordination.verify', 'clergy.appointment.manage']);
        $review = new ClergyReviewService($this->db);
        self::assertNotNull($review->verifyOrdination($lay['person_id'], $dioceseId, 'deacon', 'transitional', '2020-06-01', 'Ord-D-1', $ordinaryId));
        self::assertNotNull($review->verifyOrdination($lay['person_id'], $dioceseId, 'priest', null, '2021-06-01', 'Ord-P-1', $ordinaryId));
        self::assertNotNull($review->recordStanding($lay['person_id'], $dioceseId, 'resident', '2021-06-01', null, 'Stand-1', $ordinaryId));

        $now = date('Y-m-d H:i:s');
        $this->db->table('leadership_position')->insert([
            'user_id'              => $lay['user_id'],
            'person_id'            => $lay['person_id'],
            'scope_type'           => 'parish',
            'parish_id'            => $parishB,
            'title'                => 'Rector',
            'role_code'            => 'rector',
            'role_category'        => 'clergy',
            'clergy_order'         => 'priest',
            'active'               => 1,
            'started_at'           => date('Y-m-d'),
            'appointed_by_user_id' => $ordinaryId,
            'created_at'           => $now,
            'updated_at'           => $now,
        ]);
        $posId = (int) $this->db->insertID();
        self::assertTrue($review->approveOffice($posId, $ordinaryId, 'Institution-B'));

        // Re-load permissions from DB (approveOffice granted registration.moderate, pastoral.parish.manage, etc.)
        $dbPerms = array_column(
            $this->db->table('auth_permissions_users')->select('permission')->where('user_id', $lay['user_id'])->get()->getResultArray(),
            'permission'
        );
        $this->injectAuth($lay['user_id'], ['clergy', 'member'], array_merge(['member.view', 'service.view'], $dbPerms));

        $probeAfter = new class () extends \App\Controllers\BaseController {
            public function operationalId(): ?int
            {
                return $this->getOperationalParishId();
            }
            public function authorizedList(): array
            {
                return $this->authorizedOperationalParishes();
            }
        };
        $probeAfter->initController(Services::request(), Services::response(), Services::logger());

        self::assertSame($parishB, $probeAfter->operationalId());
        self::assertArrayHasKey($parishB, $probeAfter->authorizedList());
        self::assertArrayNotHasKey($parishA, $probeAfter->authorizedList());
    }

    public function testInterDioceseTransferAcceptanceClosesSendingParishAffiliations(): void
    {
        $dioceseFrom = $this->seedDiocese('Sending Diocese');
        $dioceseTo = $this->seedDiocese('Receiving Diocese');
        $parishFrom = $this->seedParish($dioceseFrom, 'Old Parish');

        $adminFrom = $this->seedDioceseAdmin($dioceseFrom, 'from.admin');
        $adminTo = $this->seedDioceseAdmin($dioceseTo, 'to.admin');
        $ordFrom = $this->installOrdinary($dioceseFrom, $adminFrom);
        $ordTo = $this->installOrdinary($dioceseTo, $adminTo);

        $cleric = $this->seedLayMember($dioceseFrom, $parishFrom, 'Transfer', 'Cleric', 'transfer.cleric@example.test');
        (new ClergyAccountConversionService($this->db))->convertToClergy(
            $adminFrom,
            $dioceseFrom,
            $cleric['user_id'],
            'priest',
            ClergyAccountConversionService::DISPOSITION_RETAIN_PERSONAL,
            null
        );

        $this->injectAuth($ordFrom, ['clergy'], ['clergy.ordination.verify', 'clergy.transfer.sign']);
        $review = new ClergyReviewService($this->db);
        self::assertNotNull($review->verifyOrdination($cleric['person_id'], $dioceseFrom, 'deacon', 'transitional', '2019-06-01', 'Ord-D-T', $ordFrom));
        self::assertNotNull($review->verifyOrdination($cleric['person_id'], $dioceseFrom, 'priest', null, '2020-06-01', 'Ord-P-T', $ordFrom));
        self::assertNotNull($review->recordStanding($cleric['person_id'], $dioceseFrom, 'resident', '2020-06-01', null, 'Stand-T', $ordFrom));

        $this->injectAuth($cleric['user_id'], ['clergy'], ['profile.edit']);
        $transferService = new ClergyTransferService($this->db);
        $transferId = $transferService->requestTransfer($cleric['user_id'], $dioceseTo, false, null, 'Transferring cure');
        self::assertIsInt($transferId);
        self::assertGreaterThan(0, $transferId);

        $this->injectAuth($ordFrom, ['clergy'], ['clergy.transfer.sign']);
        self::assertTrue($transferService->issueLetters($transferId, $ordFrom, 'LD-1', 'CPG-1', true, date('Y-m-d')), (string) $transferService->lastErrorMessage());

        $this->injectAuth($ordTo, ['clergy'], ['clergy.transfer.sign']);
        self::assertTrue($transferService->acceptLetters($transferId, $ordTo, 'ACC-1', true, date('Y-m-d'), date('Y-m-d')), (string) $transferService->lastErrorMessage());

        $affAfter = $this->db->table('parish_affiliation')
            ->where('person_id', $cleric['person_id'])
            ->where('parish_id', $parishFrom)
            ->get()
            ->getRowArray();
        self::assertSame('transferred', $affAfter['membership_status']);
        self::assertSame(0, (int) $affAfter['is_primary']);
        self::assertSame(date('Y-m-d'), $affAfter['end_date']);
    }

    private function seedDiocese(string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert([
            'province_number' => $this->seq++,
            'name'            => $name . ' Province',
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $provinceId = (int) $this->db->insertID();

        $this->db->table('diocese')->insert([
            'name'        => $name,
            'province_id' => $provinceId,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function seedParish(int $dioceseId, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('parish')->insert([
            'name'       => $name,
            'diocese_id' => $dioceseId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function seedDioceseAdmin(int $dioceseId, string $prefix): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'username'   => $prefix . '.' . $this->seq++,
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id'     => $userId,
            'type'        => 'email_password',
            'secret'      => $prefix . '.' . $userId . '@example.test',
            'secret2'     => 'hashed',
            'force_reset' => 0,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $userId,
            'group'      => 'dioceseadmin',
            'created_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'diocese_id'    => $dioceseId,
            'first_name'    => $prefix,
            'last_name'     => 'Admin',
            'portal_access' => 'enabled',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        return $userId;
    }

    private function installOrdinary(int $dioceseId, int $actorId): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'username'   => 'bishop.' . $this->seq++,
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id'     => $userId,
            'type'        => 'email_password',
            'secret'      => 'bishop.' . $userId . '@example.test',
            'secret2'     => 'hashed',
            'force_reset' => 0,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $this->db->table('person')->insert([
            'first_name' => 'Bishop',
            'last_name'  => 'Ordinary',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert([
            'user_id'    => $userId,
            'person_id'  => $personId,
            'is_primary' => 1,
            'linked_at'  => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'person_id'     => $personId,
            'diocese_id'    => $dioceseId,
            'first_name'    => 'Bishop',
            'last_name'     => 'Ordinary',
            'portal_access' => 'enabled',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id'           => $personId,
            'order_code'          => 'bishop',
            'ordained_on'         => '2015-01-01',
            'verification_status' => 'verified',
            'verified_by_user_id' => $actorId,
            'verified_at'         => $now,
            'evidence_reference'  => 'Consecration-1',
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id'           => $personId,
            'diocese_id'          => $dioceseId,
            'status_code'         => 'resident',
            'effective_from'      => '2015-01-01',
            'evidence_reference'  => 'Install-1',
            'verified_by_user_id' => $actorId,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id'             => $userId,
            'person_id'           => $personId,
            'scope_type'          => 'diocese',
            'diocese_id'          => $dioceseId,
            'title'               => 'Diocesan Bishop',
            'role_code'           => 'diocesan_bishop',
            'role_category'       => 'clergy',
            'clergy_order'        => 'bishop',
            'active'              => 1,
            'started_at'          => '2015-01-01',
            'approved_by_user_id' => $actorId,
            'approved_at'         => $now,
            'approval_evidence_reference' => 'Install-Bishop-1',
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
        $posId = (int) $this->db->insertID();
        foreach (['clergy.ordination.verify', 'clergy.appointment.manage', 'governance.diocese.approve', 'clergy.transfer.sign'] as $perm) {
            $this->db->table('auth_permissions_users')->insert([
                'user_id'    => $userId,
                'permission' => $perm,
                'created_at' => $now,
            ]);
            $this->db->table('clergy_access_grant')->insert([
                'user_id'            => $userId,
                'permission'         => $perm,
                'scope_type'         => 'diocese',
                'scope_id'           => $dioceseId,
                'source_position_id' => $posId,
                'grant_type'         => 'office',
                'granted_by_user_id' => $actorId,
                'starts_at'          => '2015-01-01 00:00:00',
                'created_at'         => $now,
            ]);
        }

        return $userId;
    }

    /**
     * @return array{user_id: int, person_id: int}
     */
    private function seedLayMember(int $dioceseId, int $parishId, string $first, string $last, string $email): array
    {
        $now = date('Y-m-d H:i:s');
        $provinceId = (int) $this->db->table('diocese')->where('id', $dioceseId)->get()->getRowArray()['province_id'];

        $this->db->table('users')->insert([
            'username'   => $email,
            'active'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $this->db->insertID();

        $this->db->table('auth_identities')->insert([
            'user_id'     => $userId,
            'type'        => 'email_password',
            'secret'      => $email,
            'secret2'     => 'hashed',
            'force_reset' => 0,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $userId,
            'group'      => 'member',
            'created_at' => $now,
        ]);
        $this->db->table('person')->insert([
            'first_name' => $first,
            'last_name'  => $last,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $personId = (int) $this->db->insertID();
        $this->db->table('user_person')->insert([
            'user_id'    => $userId,
            'person_id'  => $personId,
            'is_primary' => 1,
            'linked_at'  => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'person_id'     => $personId,
            'province_id'   => $provinceId,
            'diocese_id'    => $dioceseId,
            'parish_id'     => $parishId,
            'first_name'    => $first,
            'last_name'     => $last,
            'portal_access' => 'enabled',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => $parishId,
            'person_id'         => $personId,
            'linked_user_id'    => $userId,
            'membership_status' => 'member',
            'is_primary'        => 1,
            'start_date'        => date('Y-m-d'),
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        return ['user_id' => $userId, 'person_id' => $personId];
    }

    /**
     * @param list<string> $groups
     * @param list<string> $permissions
     */
    private function injectAuth(int $userId, array $groups, array $permissions): void
    {
        $now = date('Y-m-d H:i:s');
        foreach ($permissions as $perm) {
            if ($this->db->table('auth_permissions_users')->where('user_id', $userId)->where('permission', $perm)->countAllResults() === 0) {
                $this->db->table('auth_permissions_users')->insert([
                    'user_id'    => $userId,
                    'permission' => $perm,
                    'created_at' => $now,
                ]);
            }
        }

        $user = new class ($userId, $groups, $permissions) extends User {
            /** @param list<string> $grp @param list<string> $perms */
            public function __construct(int $id, private array $grp, private array $perms)
            {
                parent::__construct([
                    'id'       => $id,
                    'username' => 'actor.' . $id,
                    'email'    => 'actor.' . $id . '@example.test',
                    'active'   => 1,
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (in_array($permission, $this->perms, true)) {
                        return true;
                    }
                }

                return false;
            }

            public function inGroup(string ...$groups): bool
            {
                foreach ($groups as $group) {
                    if (in_array($group, $this->grp, true)) {
                        return true;
                    }
                }

                return false;
            }
        };

        $auth = new class ($user) extends Auth {
            private User $injectedUser;

            public function __construct(User $user)
            {
                parent::__construct(config('Auth'));
                $this->injectedUser = $user;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function user(): ?User
            {
                return $this->injectedUser;
            }

            public function id(): int|string|null
            {
                return $this->injectedUser->id;
            }

            public function setAuthenticator(?string $alias = null): static
            {
                return $this;
            }

            public function getAuthenticator(): \CodeIgniter\Shield\Authentication\AuthenticatorInterface
            {
                return new class ($this->injectedUser) implements \CodeIgniter\Shield\Authentication\AuthenticatorInterface {
                    public function __construct(private User $u)
                    {
                    }
                    public function attempt(array $credentials): Result { return new Result(['success' => true, 'extraInfo' => $this->u]); }
                    public function check(array $credentials): Result { return new Result(['success' => true, 'extraInfo' => $this->u]); }
                    public function checkAction(\CodeIgniter\Shield\Entities\UserIdentity $identity, string $token): bool { return true; }
                    public function loggedIn(): bool { return true; }
                    public function login(User $user): void {}
                    public function loginById($userId): void {}
                    public function logout(): void {}
                    public function getUser(): ?User { return $this->u; }
                    public function forget(?User $user = null): void {}
                    public function remember(bool $remember = true): static { return $this; }
                    public function hasAction(?int $userId = null): bool { return false; }
                    public function startLogin(User $user): void {}
                    public function completeLogin(User $user): void {}
                    public function getLoggable(): bool { return false; }
                    public function recordActiveDate(): void {}
                };
            }
        };

        Services::injectMock('auth', $auth);
    }
}
