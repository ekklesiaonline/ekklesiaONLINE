<?php

declare(strict_types=1);

namespace Tests\Database;

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\Services;

/**
 * HTTP-layer regression tests for the registration moderation routes.
 *
 * The controller-level tests in RegistrationModerationBackfillTest drive the
 * controller directly; this suite exercises the real routed stack instead:
 *
 *   session filter -> permission:registration.moderate (or member.delete)
 *   -> CSRF -> validation -> dual-path scope resolution -> service.
 *
 * Pins in particular:
 *  - a parishadmin reaches approve through the route and the audit row
 *    records actor_path=admin;
 *  - a verified clergy-in-charge with a live office grant reaches approve
 *    through the route and the audit row records actor_path=office plus the
 *    backing source_position_id;
 *  - the same cleric is rejected by the permission filter on the delete
 *    route (member.delete), which the office path must never reach;
 *  - revoking the office grant (and its synced Shield permission) makes the
 *    route filter itself reject the cleric — the wiring does not depend on
 *    controller-internal checks alone;
 *  - a provinceadmin is rejected at the route filter;
 *  - bulk ban without a reason mutates nothing.
 *
 * Auth uses REAL Shield user entities so can()/inGroup() reflect the actual
 * auth_groups_users / auth_permissions_users rows and the config matrix.
 *
 * @internal
 */
final class RegistrationModerationRouteFeatureTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    private string $previousDefaultGroup = 'default';

    /** @var array<string, list<int>> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $databaseConfig = config('Database');
        $this->previousDefaultGroup = (string) ($databaseConfig->defaultGroup ?? 'default');
        $databaseConfig->defaultGroup = 'tests';
        helper(['auth', 'form', 'security']);
        Services::reset(true);
        // Isolate throttle/cache state per test: the moderation notification
        // throttle must never leak across tests or into the dev cache.
        Services::injectMock('cache', new MockCache());
        $this->ensureRegistrationRequestsTable();
        $this->ensureParishRoleAuditLogTable();
    }

    protected function tearDown(): void
    {
        $databaseConfig = config('Database');
        $databaseConfig->defaultGroup = $this->previousDefaultGroup;

        try {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->protectIdentifiers('user_registration_requests', true, false));
            $this->db->resetDataCache();
        } catch (\Throwable $e) {
        }

        if (! empty($this->created['users'])) {
            if ($this->db->tableExists('parish_role_audit_log')) {
                $this->db->table('parish_role_audit_log')->whereIn('target_user_id', $this->created['users'])->delete();
                $this->db->table('parish_role_audit_log')->whereIn('actor_user_id', $this->created['users'])->delete();
            }
            $this->db->table('parish_affiliation')->whereIn('linked_user_id', $this->created['users'])->delete();
            $this->db->table('auth_permissions_users')->whereIn('user_id', $this->created['users'])->delete();
            $this->db->table('auth_groups_users')->whereIn('user_id', $this->created['users'])->delete();
        }
        foreach ([
            'clergy_access_grant',
            'clergy_ordination',
            'clergy_canonical_status',
            'leadership_position',
            'user_person',
            'profile',
            'auth_identities',
            'users',
            'person',
            'parish',
            'diocese',
            'province',
        ] as $table) {
            if (! empty($this->created[$table])) {
                $this->db->table($table)->whereIn('id', $this->created[$table])->delete();
            }
        }
        $this->created = [];

        \CodeIgniter\Config\Factories::reset('models');
        Services::reset(true);
        parent::tearDown();
    }

    public function testAdminPathApproveThroughRouteSucceedsAndAuditsViaAdmin(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $adminId = $this->createParishAdmin($parishId);
        $applicant = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $this->injectRealAuth($adminId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('members/registrations/approve/' . $applicant['reqId']);

        $response->assertRedirect();

        $row = $this->db->table('user_registration_requests')->where('id', $applicant['reqId'])->get()->getRowArray();
        self::assertSame('approved', (string) ($row['status'] ?? ''), 'Admin-path approve through the routed stack must approve the request.');

        $audit = $this->db->table('parish_role_audit_log')
            ->where('target_user_id', $applicant['userId'])
            ->where('action', 'registration_approved')
            ->get()->getRowArray();
        self::assertNotNull($audit);
        self::assertStringContainsString('actor_path=admin', (string) ($audit['details'] ?? ''));
    }

    public function testOfficePathApproveThroughRouteSucceedsAndAuditsOfficeProvenance(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId, $positionId] = $this->createOfficeCleric($dioceseId, $parishId);
        $applicant = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $this->injectRealAuth($clericId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('members/registrations/approve/' . $applicant['reqId']);

        $response->assertRedirect();

        $row = $this->db->table('user_registration_requests')->where('id', $applicant['reqId'])->get()->getRowArray();
        self::assertSame('approved', (string) ($row['status'] ?? ''), 'Office-path approve through the routed stack must approve the request.');

        $audit = $this->db->table('parish_role_audit_log')
            ->where('target_user_id', $applicant['userId'])
            ->where('action', 'registration_approved')
            ->get()->getRowArray();
        self::assertNotNull($audit);
        $details = (string) ($audit['details'] ?? '');
        self::assertStringContainsString('actor_path=office', $details);
        self::assertStringContainsString('source_position_id=' . $positionId, $details);
    }

    public function testOfficePathDeleteRouteRejectedByPermissionFilter(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId);
        $applicant = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $this->injectRealAuth($clericId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('members/registrations/delete/' . $applicant['reqId']);

        // The delete route is filtered by permission:member.delete, which the
        // clergy office grant never carries — the request must not even reach
        // the controller.
        $row = $this->db->table('user_registration_requests')->where('id', $applicant['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''));
        self::assertNotNull(
            $this->db->table('users')->where('id', $applicant['userId'])->get()->getRowArray(),
            'The applicant user row must survive a rejected delete attempt.'
        );
        self::assertTrue($response->isRedirect() || $response->response->getStatusCode() >= 400);
    }

    public function testRevokedOfficeGrantRejectedAtRouteFilter(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        [$clericId] = $this->createOfficeCleric($dioceseId, $parishId);
        $applicant = $this->createApplicantRequest($parishId, $dioceseId, 'member');

        // Revoke the grant and drop the synced Shield permission — the state
        // clergy:reconcile-grants enforces after a diocesan revocation.
        $this->db->table('clergy_access_grant')
            ->where('user_id', $clericId)
            ->where('permission', 'registration.moderate')
            ->update(['revoked_at' => date('Y-m-d H:i:s')]);
        $this->db->table('auth_permissions_users')
            ->where('user_id', $clericId)
            ->where('permission', 'registration.moderate')
            ->delete();

        $this->injectRealAuth($clericId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('members/registrations/approve/' . $applicant['reqId']);

        $row = $this->db->table('user_registration_requests')->where('id', $applicant['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''), 'A revoked grant must be rejected at the route filter, not just in the controller.');
        self::assertTrue($response->isRedirect() || $response->response->getStatusCode() >= 400);
    }

    public function testProvinceAdminRejectedAtRouteFilter(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $provinceAdminId = $this->createProvinceAdmin();
        $applicant = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $this->injectRealAuth($provinceAdminId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('members/registrations/approve/' . $applicant['reqId']);

        $row = $this->db->table('user_registration_requests')->where('id', $applicant['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''), 'Province admins must never moderate parish registrations.');
        self::assertTrue($response->isRedirect() || $response->response->getStatusCode() >= 400);
    }

    public function testBulkBanWithoutReasonMutatesNothingThroughRoute(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $adminId = $this->createParishAdmin($parishId);
        $applicant = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $this->injectRealAuth($adminId);

        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('members/registrations/bulk-action', [
                'bulk_action' => 'ban',
                'request_ids' => [(string) $applicant['reqId']],
                'ban_reason'  => '',
            ]);

        $response->assertRedirect();
        $row = $this->db->table('user_registration_requests')->where('id', $applicant['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''), 'Ban without a mandatory reason must not mutate the request.');
    }

    public function testBulkConsultationThroughRouteAuditsDeliveryPerRequest(): void
    {
        [$dioceseId, $parishId] = $this->seedHierarchy();
        $adminId = $this->createParishAdmin($parishId);
        $applicant = $this->createApplicantRequest($parishId, $dioceseId, 'member');
        $this->injectRealAuth($adminId);

        // No diocesan admins are seeded, so delivery is zero — but the
        // consultation itself (status + notes + per-request audit) must run.
        $response = $this->withHeaders([csrf_header() => csrf_hash()])
            ->withBodyFormat('form')
            ->post('members/registrations/bulk-action', [
                'bulk_action'    => 'escalate',
                'request_ids'    => [(string) $applicant['reqId']],
                'escalate_notes' => 'Please advise on this applicant.',
            ]);

        $response->assertRedirect();
        $row = $this->db->table('user_registration_requests')->where('id', $applicant['reqId'])->get()->getRowArray();
        self::assertSame('pending_review', (string) ($row['status'] ?? ''), 'Consultation must keep the request in the parish queue.');
        self::assertSame('Please advise on this applicant.', (string) ($row['review_notes'] ?? ''));

        $audit = $this->db->table('parish_role_audit_log')
            ->where('target_user_id', $applicant['userId'])
            ->where('action', 'registration_consultation_requested')
            ->get()->getRowArray();
        self::assertNotNull($audit);
        self::assertStringContainsString('actor_path=admin', (string) ($audit['details'] ?? ''));
    }

    // ------------------------------------------------------------------
    // Seeding helpers
    // ------------------------------------------------------------------

    /**
     * @return array{0:int,1:int} [dioceseId, parishId]
     */
    private function seedHierarchy(): array
    {
        $provinceId = $this->insertRow('province', ['name' => 'Prov Route', 'province_number' => 'PR']);
        $dioceseId  = $this->insertRow('diocese', ['province_id' => $provinceId, 'name' => 'Diocese Route']);
        $parishId   = $this->insertRow('parish', ['diocese_id' => $dioceseId, 'name' => 'Parish Route', 'congregation_type' => 'parish']);

        return [$dioceseId, $parishId];
    }

    private function createParishAdmin(int $parishId): int
    {
        $userId = $this->insertRow('users', ['username' => 'padm.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_identities', ['user_id' => $userId, 'type' => 'email_password', 'secret' => 'padm.' . uniqid() . '@example.org']);
        $this->insertRow('profile', ['user_id' => $userId, 'parish_id' => $parishId, 'first_name' => 'Parish', 'last_name' => 'Admin']);
        $this->insertRow('auth_groups_users', ['user_id' => $userId, 'group' => 'parishadmin', 'created_at' => date('Y-m-d H:i:s')]);

        return $userId;
    }

    private function createProvinceAdmin(): int
    {
        $userId = $this->insertRow('users', ['username' => 'provadm.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_identities', ['user_id' => $userId, 'type' => 'email_password', 'secret' => 'provadm.' . uniqid() . '@example.org']);
        $this->insertRow('profile', ['user_id' => $userId, 'first_name' => 'Province', 'last_name' => 'Admin']);
        $this->insertRow('auth_groups_users', ['user_id' => $userId, 'group' => 'provinceadmin', 'created_at' => date('Y-m-d H:i:s')]);

        return $userId;
    }

    /**
     * Verified priest-in-charge with an approved rector office, a live
     * registration.moderate office grant, and the synced Shield permission —
     * the state the provisioning pipeline produces.
     *
     * @return array{0:int,1:int} [userId, positionId]
     */
    private function createOfficeCleric(int $dioceseId, int $parishId): array
    {
        $personId = $this->insertRow('person', ['first_name' => 'Cleric', 'last_name' => 'Route']);
        $userId   = $this->insertRow('users', ['username' => 'cleric.' . uniqid(), 'active' => 1]);
        $this->insertRow('auth_identities', ['user_id' => $userId, 'type' => 'email_password', 'secret' => 'cleric.' . uniqid() . '@example.org']);
        $this->insertRow('user_person', ['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1]);
        $this->insertRow('profile', ['user_id' => $userId, 'person_id' => $personId, 'diocese_id' => $dioceseId, 'portal_access' => 'enabled']);
        $this->insertRow('auth_groups_users', ['user_id' => $userId, 'group' => 'clergy', 'created_at' => date('Y-m-d H:i:s')]);
        $this->insertRow('clergy_ordination', [
            'person_id'           => $personId,
            'order_code'          => 'priest',
            'verification_status' => 'verified',
            'verified_by_user_id' => 999,
            'verified_at'         => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('clergy_canonical_status', [
            'person_id'      => $personId,
            'diocese_id'     => $dioceseId,
            'status_code'    => 'resident',
            'effective_from' => date('Y-m-d', strtotime('-1 month')),
        ]);
        $positionId = $this->insertRow('leadership_position', [
            'user_id'                     => $userId,
            'person_id'                   => $personId,
            'scope_type'                  => 'parish',
            'parish_id'                   => $parishId,
            'role_code'                   => 'rector',
            'title'                       => 'Rector',
            'role_category'               => 'clergy',
            'pastoral_in_charge'          => 1,
            'active'                      => 1,
            'started_at'                  => date('Y-m-d', strtotime('-2 months')),
            'ended_at'                    => null,
            'approved_by_user_id'         => 999,
            'approved_at'                 => date('Y-m-d H:i:s'),
            'approval_evidence_reference' => 'ev-' . uniqid(),
        ]);
        // Office approval provisions pastoral.parish.view first (the gate
        // resolveAppointedParishId uses to find the cleric's operational parish).
        $this->insertRow('clergy_access_grant', [
            'user_id'            => $userId,
            'permission'         => 'pastoral.parish.view',
            'grant_type'         => 'office',
            'scope_type'         => 'parish',
            'scope_id'           => $parishId,
            'source_position_id' => $positionId,
            'granted_by_user_id' => 999,
            'starts_at'          => date('Y-m-d H:i:s', strtotime('-2 months')),
            'ends_at'            => null,
            'revoked_at'         => null,
            'created_at'         => date('Y-m-d H:i:s'),
        ]);
        $this->insertRow('clergy_access_grant', [
            'user_id'            => $userId,
            'permission'         => 'registration.moderate',
            'grant_type'         => 'office',
            'scope_type'         => 'parish',
            'scope_id'           => $parishId,
            'source_position_id' => $positionId,
            'granted_by_user_id' => 999,
            'starts_at'          => date('Y-m-d H:i:s', strtotime('-1 month')),
            'ends_at'            => null,
            'revoked_at'         => null,
            'created_at'         => date('Y-m-d H:i:s'),
        ]);
        foreach (['pastoral.parish.view', 'registration.moderate'] as $syncedPerm) {
            $this->insertRow('auth_permissions_users', [
                'user_id'    => $userId,
                'permission' => $syncedPerm,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        return [$userId, $positionId];
    }

    private function createApplicantRequest(int $parishId, int $dioceseId, string $requestedRole): array
    {
        $provinceRow = $this->db->table('diocese')->select('province_id')->where('id', $dioceseId)->get()->getRowArray();
        $provinceId = (int) ($provinceRow['province_id'] ?? 1);
        $userId = $this->insertRow('users', ['username' => 'app.' . uniqid(), 'active' => 1]);
        $this->insertRow('profile', ['user_id' => $userId, 'first_name' => 'App', 'last_name' => 'User']);
        $reqId = $this->insertRow('user_registration_requests', [
            'user_id'             => $userId,
            'province_id'         => $provinceId,
            'diocese_id'          => $dioceseId,
            'requested_parish_id' => $parishId,
            'status'              => 'pending_review',
            'requested_role'      => $requestedRole,
            'created_at'          => date('Y-m-d H:i:s'),
            'updated_at'          => date('Y-m-d H:i:s'),
        ]);

        return ['userId' => $userId, 'reqId' => $reqId];
    }

    /**
     * Inject mock auth around the REAL Shield user entity so that can() and
     * inGroup() reflect actual auth_groups_users / auth_permissions_users
     * rows and the AuthGroups matrix — the same inputs the production
     * permission filter evaluates.
     */
    private function injectRealAuth(int $userId): void
    {
        $realUser = auth()->getProvider()->findById($userId);
        self::assertNotNull($realUser, 'Seeded user must load through the Shield provider.');

        $auth = new class(config('Auth'), $realUser, $userId) extends Auth {
            public function __construct($config, private User $realUser, private int $uid)
            {
                parent::__construct($config);
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->realUser) implements AuthenticatorInterface {
                    public function __construct(private User $realUser) {}

                    public function attempt(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }

                    public function check(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }

                    public function loggedIn(): bool
                    {
                        return true;
                    }

                    public function login(User $user): void {}

                    public function loginById($userId): void {}

                    public function logout(): void {}

                    public function getUser(): ?User
                    {
                        return $this->realUser;
                    }

                    public function recordActiveDate(): void {}

                    public function isPending(): bool
                    {
                        return false;
                    }

                    public function getPendingMessage(): string
                    {
                        return '';
                    }

                    public function startUpAction(string $type, User $user): bool
                    {
                        return false;
                    }
                };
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
                return $this->uid;
            }

            public function user(): ?User
            {
                return $this->realUser;
            }
        };

        Services::injectMock('auth', $auth);
    }

    private function ensureRegistrationRequestsTable(): void
    {
        if ($this->db->tableExists('user_registration_requests')) {
            return;
        }

        $table = $this->db->protectIdentifiers('user_registration_requests', true, false);
        $this->db->query("CREATE TABLE IF NOT EXISTS {$table} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            province_id INTEGER NULL,
            diocese_id INTEGER NULL,
            parish_id INTEGER NULL,
            requested_parish_id INTEGER NULL,
            status TEXT NOT NULL DEFAULT 'pending_profile',
            requested_role TEXT NULL DEFAULT 'member',
            reviewed_by INTEGER NULL,
            review_notes TEXT NULL,
            profile_completed_at TEXT NULL,
            reviewed_at TEXT NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL
        )");
    }

    private function ensureParishRoleAuditLogTable(): void
    {
        if ($this->db->tableExists('parish_role_audit_log')) {
            return;
        }

        $table = $this->db->protectIdentifiers('parish_role_audit_log', true, false);
        $this->db->query("CREATE TABLE IF NOT EXISTS {$table} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            parish_id INTEGER NULL,
            actor_user_id INTEGER NOT NULL,
            target_user_id INTEGER NOT NULL,
            action TEXT NOT NULL,
            role TEXT NULL,
            details TEXT NULL,
            created_at TEXT NULL
        )");
    }

    private function insertRow(string $table, array $data): int
    {
        $this->db->table($table)->insert($data);
        $id = (int) $this->db->insertID();
        $this->created[$table][] = $id;

        return $id;
    }
}
