<?php

declare(strict_types=1);

use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * CSRF-aware route integration coverage for the tightly scoped diocesan
 * vacant-parish membership bootstrap endpoint.
 *
 * @internal
 */
final class DiocesanMembershipBootstrapFeatureTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private int $seq = 1;
    /** @var array<string, list<int>> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'form', 'security']);
        Services::reset(true);
    }

    protected function tearDown(): void
    {
        $parishIds = array_values(array_unique($this->created['parish'] ?? []));
        $dioceseIds = array_values(array_unique($this->created['diocese'] ?? []));
        $userIds = array_values(array_unique($this->created['users'] ?? []));
        $personIds = array_values(array_unique($this->created['person'] ?? []));

        if ($parishIds !== []) {
            foreach (['parish_affiliation', 'person_status_history', 'leadership_position', 'parish_admin_primary'] as $table) {
                if ($this->db->tableExists($table)) {
                    $this->db->table($table)->whereIn('parish_id', $parishIds)->delete();
                }
            }
            $this->db->table('parish')->whereIn('id', $parishIds)->delete();
        }

        if ($userIds !== []) {
            foreach (['auth_permissions_users', 'auth_groups_users', 'auth_identities', 'user_person', 'profile'] as $table) {
                if ($this->db->tableExists($table)) {
                    $this->db->table($table)->whereIn('user_id', $userIds)->delete();
                }
            }
            $this->db->table('users')->whereIn('id', $userIds)->delete();
        }

        if ($personIds !== []) {
            if ($this->db->tableExists('leadership_position')) {
                $this->db->table('leadership_position')->whereIn('person_id', $personIds)->delete();
            }
            $this->db->table('person')->whereIn('id', $personIds)->delete();
        }

        if ($dioceseIds !== []) {
            if ($this->db->tableExists('diocese_admin_primary')) {
                $this->db->table('diocese_admin_primary')->whereIn('diocese_id', $dioceseIds)->delete();
            }
            $this->db->table('diocese')->whereIn('id', $dioceseIds)->delete();
        }
        if (! empty($this->created['province'])) {
            $this->db->table('province')->whereIn('id', array_values(array_unique($this->created['province'])))->delete();
        }

        $this->created = [];
        Services::reset(true);

        parent::tearDown();
    }

    public function testVacantParishBootstrapUpdatesAffiliationAndWritesHistory(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Success Diocese');
        $parishId = $this->seedParish($dioceseId, 'Vacant Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.admin');
        $target = $this->seedUser($dioceseId, 'bootstrap.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $now = date('Y-m-d H:i:s');
        $this->db->table('person')->insert([
            'first_name' => 'Nonportal',
            'last_name' => 'Bootstrap',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $personOnlyId = (int) $this->db->insertID();
        $this->created['person'][] = $personOnlyId;
        $this->db->table('parish_affiliation')->insert([
            'parish_id' => $parishId,
            'person_id' => $personOnlyId,
            'linked_user_id' => null,
            'membership_status' => 'regular_attender',
            'is_primary' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->insertGroup($admin['user_id'], 'dioceseadmin');

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);

        $page = $this->get('diocese/parishes/' . $parishId . '/membership-bootstrap');
        $page->assertStatus(200);
        $pageBody = (string) $page->response()->getBody();
        self::assertStringContainsString('js-affiliation-status', $pageBody);
        self::assertStringContainsString('Nonportal Bootstrap', $pageBody);

        $response = $this->postStatus($parishId, $affiliationId, 'member', 'Bootstrap confidential audit note');
        $response->assertStatus(200);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertTrue((bool) ($json['success'] ?? false));
        self::assertSame('visitor', $json['data']['from_status'] ?? null);
        self::assertSame('member', $json['data']['to_status'] ?? null);

        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        self::assertSame('member', $row['membership_status'] ?? null);
        self::assertSame(1, (int) ($row['is_member'] ?? 0));
        self::assertNull($row['end_date'] ?? null);

        $history = $this->db->table('person_status_history')
            ->where('person_id', $target['person_id'])
            ->where('parish_id', $parishId)
            ->where('to_status', 'member')
            ->get()
            ->getRowArray();
        self::assertIsArray($history);
        self::assertSame('visitor', $history['from_status'] ?? null);
        self::assertSame($admin['user_id'], (int) ($history['changed_by'] ?? 0));
        self::assertSame('Bootstrap confidential audit note', $history['reason'] ?? null);

        if ($this->db->tableExists('audit_log')) {
            $audit = $this->db->table('audit_log')
                ->where('action', 'diocese.membership_bootstrap.status_updated')
                ->where('entity_id', $affiliationId)
                ->get()
                ->getRowArray();
            self::assertIsArray($audit);
            self::assertStringNotContainsString('Bootstrap confidential audit note', (string) ($audit['new_values'] ?? ''));
            self::assertStringNotContainsString('Bootstrap confidential audit note', (string) ($audit['old_values'] ?? ''));
            self::assertStringNotContainsString('reason', (string) ($audit['new_values'] ?? ''));
            self::assertStringNotContainsString('reason', (string) ($audit['old_values'] ?? ''));
        }
    }

    public function testActiveParishAdminClosesBootstrapException(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Staffed Diocese');
        $parishId = $this->seedParish($dioceseId, 'Staffed Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.staffed.admin');
        $operator = $this->seedUser($dioceseId, 'bootstrap.parish.operator');
        $target = $this->seedUser($dioceseId, 'bootstrap.staffed.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->seedAffiliation($operator, $parishId, 'member');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');
        $this->insertGroup($operator['user_id'], 'parishadmin');

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);

        $page = $this->get('diocese/parishes/' . $parishId . '/membership-bootstrap');
        $page->assertStatus(200);
        self::assertStringContainsString('already has an active local operator', (string) $page->response()->getBody());
        self::assertStringNotContainsString('js-affiliation-status', (string) $page->response()->getBody());

        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(409);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('PARISH_OPERATOR_EXISTS', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testInvitedActiveParishAdminStillClosesBootstrapException(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Invited Operator Diocese');
        $parishId = $this->seedParish($dioceseId, 'Invited Operator Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.invitedop.admin');
        $operator = $this->seedUser($dioceseId, 'bootstrap.invited.operator', $parishId);
        $target = $this->seedUser($dioceseId, 'bootstrap.invitedop.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');
        $this->insertGroup($operator['user_id'], 'parishadmin');
        $this->db->table('profile')->where('user_id', $operator['user_id'])->update(['portal_access' => 'invited']);

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(409);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('PARISH_OPERATOR_EXISTS', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testInactiveParishAdminDoesNotCloseBootstrapException(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Inactive Operator Diocese');
        $parishId = $this->seedParish($dioceseId, 'Inactive Operator Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.inactive.admin');
        $operator = $this->seedUser($dioceseId, 'bootstrap.inactive.operator', $parishId);
        $target = $this->seedUser($dioceseId, 'bootstrap.inactive.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');
        $this->insertGroup($operator['user_id'], 'parishadmin');
        $this->db->table('users')->where('id', $operator['user_id'])->update(['active' => 0]);

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(200);
        $this->assertAffiliationStatus($affiliationId, 'member');
    }

    public function testActivePastoralIncumbentClosesBootstrapException(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Incumbent Diocese');
        $parishId = $this->seedParish($dioceseId, 'Incumbent Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.incumbent.admin');
        $rector = $this->seedUser($dioceseId, 'bootstrap.rector');
        $target = $this->seedUser($dioceseId, 'bootstrap.incumbent.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');

        $now = date('Y-m-d H:i:s');
        $this->db->table('leadership_position')->insert([
            'user_id' => $rector['user_id'],
            'person_id' => $rector['person_id'],
            'scope_type' => 'parish',
            'parish_id' => $parishId,
            'diocese_id' => $dioceseId,
            'title' => 'Rector',
            'role_code' => 'rector',
            'role_category' => 'clergy',
            'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')),
            'approved_by_user_id' => $admin['user_id'],
            'approved_at' => $now,
            'approval_evidence_reference' => 'bootstrap-office',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(409);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('PARISH_OPERATOR_EXISTS', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testCrossDioceseParishIsRejected(): void
    {
        $adminDioceseId = $this->seedDiocese('Bootstrap Actor Diocese');
        $otherDioceseId = $this->seedDiocese('Bootstrap Other Diocese');
        $parishId = $this->seedParish($otherDioceseId, 'Outside Parish');
        $admin = $this->seedUser($adminDioceseId, 'bootstrap.scope.admin');
        $target = $this->seedUser($otherDioceseId, 'bootstrap.scope.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(404);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('PARISH_NOT_IN_SCOPE', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testAffiliationOutsideRouteParishIsRejected(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Exact Scope Diocese');
        $routeParishId = $this->seedParish($dioceseId, 'Route Parish');
        $otherParishId = $this->seedParish($dioceseId, 'Other Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.exact.admin');
        $target = $this->seedUser($dioceseId, 'bootstrap.exact.target');
        $affiliationId = $this->seedAffiliation($target, $otherParishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($routeParishId, $affiliationId, 'member');

        $response->assertStatus(404);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('AFFILIATION_NOT_IN_SCOPE', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testTerminalTransitionRequiresReasonThenSucceedsWithReason(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Terminal Diocese');
        $parishId = $this->seedParish($dioceseId, 'Terminal Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.terminal.admin');
        $target = $this->seedUser($dioceseId, 'bootstrap.terminal.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'member');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $missing = $this->postStatus($parishId, $affiliationId, 'transferred');
        $missing->assertStatus(422);
        $missingJson = json_decode((string) $missing->response()->getBody(), true);
        self::assertSame('REASON_REQUIRED', $missingJson['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'member');

        $reason = 'Letter of transfer received';
        $response = $this->postStatus($parishId, $affiliationId, 'transferred', $reason);
        $response->assertStatus(200);
        $this->assertAffiliationStatus($affiliationId, 'transferred');

        $history = $this->db->table('person_status_history')
            ->where('person_id', $target['person_id'])
            ->where('parish_id', $parishId)
            ->where('to_status', 'transferred')
            ->get()
            ->getRowArray();
        self::assertSame($reason, $history['reason'] ?? null);
    }

    public function testInvalidStatusIsRejected(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Validation Diocese');
        $parishId = $this->seedParish($dioceseId, 'Validation Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.validation.admin');
        $target = $this->seedUser($dioceseId, 'bootstrap.validation.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'bogus_status');

        $response->assertStatus(422);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('VALIDATION_FAILED', $json['error']['code'] ?? null);
        self::assertArrayHasKey('membership_status', $json['errors'] ?? []);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testProvinceAdminCannotUseDiocesanBootstrapEvenWithCapabilities(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Province Boundary Diocese');
        $parishId = $this->seedParish($dioceseId, 'Province Boundary Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.province.admin');
        $target = $this->seedUser($dioceseId, 'bootstrap.province.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'provinceadmin');

        $this->injectAuth($admin['user_id'], ['provinceadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(403);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('DIOCESAN_OPERATOR_REQUIRED', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testSystemAdminCannotUseDiocesanBootstrapEvenWithCapabilities(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap System Boundary Diocese');
        $parishId = $this->seedParish($dioceseId, 'System Boundary Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.system.admin');
        $target = $this->seedUser($dioceseId, 'bootstrap.system.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'systemadmin');

        $this->injectAuth($admin['user_id'], ['systemadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(403);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('DIOCESAN_OPERATOR_REQUIRED', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testDirectPermissionsWithoutDiocesanAdminGroupAreRejected(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Direct Grant Diocese');
        $parishId = $this->seedParish($dioceseId, 'Direct Grant Parish');
        $operator = $this->seedUser($dioceseId, 'bootstrap.direct.operator');
        $target = $this->seedUser($dioceseId, 'bootstrap.direct.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');

        // Coarse direct Shield permissions may be stale or manually inherited.
        // This mutation path requires the scoped diocesan application role itself.
        $this->injectAuth($operator['user_id'], [], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'regular_attender');

        $response->assertStatus(403);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('DIOCESAN_OPERATOR_REQUIRED', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testInvitedButNotEnabledAccountCannotUseBootstrap(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Portal State Diocese');
        $parishId = $this->seedParish($dioceseId, 'Portal State Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.invited.admin');
        $target = $this->seedUser($dioceseId, 'bootstrap.invited.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');
        $this->db->table('profile')->where('user_id', $admin['user_id'])->update(['portal_access' => 'invited']);

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(403);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('DIOCESAN_OPERATOR_REQUIRED', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testHigherTierTargetIsRejected(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Hierarchy Diocese');
        $parishId = $this->seedParish($dioceseId, 'Hierarchy Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.hierarchy.admin');
        $target = $this->seedUser($dioceseId, 'bootstrap.hierarchy.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');
        $this->insertGroup($target['user_id'], 'systemadmin');
        // Even when the denormalized affiliation link is missing, the canonical
        // user_person link must still make the higher-tier target visible.
        $this->db->table('parish_affiliation')->where('id', $affiliationId)->update(['linked_user_id' => null]);

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin', 'member.edit']);
        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(403);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('HIERARCHY_FORBIDDEN', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    public function testMissingMemberEditCapabilityIsRejectedWithJsonContract(): void
    {
        $dioceseId = $this->seedDiocese('Bootstrap Permission Diocese');
        $parishId = $this->seedParish($dioceseId, 'Permission Parish');
        $admin = $this->seedUser($dioceseId, 'bootstrap.permission.admin');
        $target = $this->seedUser($dioceseId, 'bootstrap.permission.target');
        $affiliationId = $this->seedAffiliation($target, $parishId, 'visitor');
        $this->insertGroup($admin['user_id'], 'dioceseadmin');

        $this->injectAuth($admin['user_id'], ['dioceseadmin'], ['diocese.admin']);
        $response = $this->postStatus($parishId, $affiliationId, 'member');

        $response->assertStatus(403);
        $json = json_decode((string) $response->response()->getBody(), true);
        self::assertSame('DIOCESAN_OPERATOR_REQUIRED', $json['error']['code'] ?? null);
        $this->assertAffiliationStatus($affiliationId, 'visitor');
    }

    private function assertAffiliationStatus(int $affiliationId, string $expected): void
    {
        $row = $this->db->table('parish_affiliation')->where('id', $affiliationId)->get()->getRowArray();
        self::assertSame($expected, $row['membership_status'] ?? null);
    }

    /**
     * @return array{user_id: int, person_id: int}
     */
    private function seedUser(int $dioceseId, string $slug, int $parishId = 0): array
    {
        $n = $this->seq++;
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'username' => $slug . '.' . $n,
            'active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $userId = (int) $this->db->insertID();
        $this->created['users'][] = $userId;

        $this->db->table('person')->insert([
            'first_name' => 'Bootstrap' . $n,
            'last_name' => 'User' . $n,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $personId = (int) $this->db->insertID();
        $this->created['person'][] = $personId;

        $this->db->table('user_person')->insert([
            'user_id' => $userId,
            'person_id' => $personId,
            'is_primary' => 1,
            'created_at' => $now,
        ]);
        $this->db->table('profile')->insert([
            'user_id' => $userId,
            'person_id' => $personId,
            'diocese_id' => $dioceseId,
            'parish_id' => $parishId > 0 ? $parishId : null,
            'first_name' => 'Bootstrap' . $n,
            'last_name' => 'User' . $n,
            'portal_access' => 'enabled',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->table('auth_identities')->insert([
            'user_id' => $userId,
            'type' => 'email_password',
            'secret' => $slug . '.' . $n . '@example.org',
            'secret2' => 'hash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ['user_id' => $userId, 'person_id' => $personId];
    }

    private function seedDiocese(string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert([
            'name' => 'Bootstrap Province ' . $this->seq++,
            'province_number' => '1',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $provinceId = (int) $this->db->insertID();
        $this->created['province'][] = $provinceId;

        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name' => $name . ' ' . $this->seq++,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $dioceseId = (int) $this->db->insertID();
        $this->created['diocese'][] = $dioceseId;

        return $dioceseId;
    }

    private function seedParish(int $dioceseId, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('parish')->insert([
            'diocese_id' => $dioceseId,
            'name' => $name . ' ' . $this->seq++,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $parishId = (int) $this->db->insertID();
        $this->created['parish'][] = $parishId;

        return $parishId;
    }

    /** @param array{user_id: int, person_id: int} $target */
    private function seedAffiliation(array $target, int $parishId, string $status): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('parish_affiliation')->insert([
            'parish_id' => $parishId,
            'person_id' => $target['person_id'],
            'linked_user_id' => $target['user_id'],
            'membership_status' => $status,
            'is_primary' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function insertGroup(int $userId, string $group): void
    {
        $this->db->table('auth_groups_users')->insert([
            'user_id' => $userId,
            'group' => $group,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function postStatus(int $parishId, int $affiliationId, string $status, ?string $reason = null)
    {
        $body = ['membership_status' => $status];
        if ($reason !== null) {
            $body['reason'] = $reason;
        }

        return $this->withHeaders([
            csrf_header() => csrf_hash(),
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->withBodyFormat('form')->post(
            'diocese/parishes/' . $parishId . '/affiliations/' . $affiliationId . '/status',
            $body
        );
    }

    /**
     * @param list<string> $groups
     * @param list<string> $permissions
     */
    private function injectAuth(int $userId, array $groups, array $permissions): void
    {
        $fakeUser = new class($userId, $groups, $permissions) extends User {
            /**
             * @param list<string> $groupsForTest
             * @param list<string> $permsForTest
             */
            public function __construct(
                private int $idForTest,
                private array $groupsForTest,
                private array $permsForTest
            ) {
                parent::__construct([
                    'id' => $idForTest,
                    'username' => 'bootstrap.user.' . $idForTest,
                    'email' => 'bootstrap.user.' . $idForTest . '@example.org',
                ]);
            }

            public function can(string ...$permissions): bool
            {
                foreach ($permissions as $permission) {
                    if (! in_array($permission, $this->permsForTest, true)) {
                        return false;
                    }
                }

                return true;
            }

            public function inGroup(string ...$groups): bool
            {
                foreach ($groups as $group) {
                    if (in_array($group, $this->groupsForTest, true)) {
                        return true;
                    }
                }

                return false;
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $testUserId)
            {
                parent::__construct($config);
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->fakeUser) implements AuthenticatorInterface {
                    public function __construct(private User $fakeUser) {}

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
                        return $this->fakeUser;
                    }

                    public function forget(?User $user = null): void {}

                    public function getUserId(): ?int
                    {
                        return (int) $this->fakeUser->id;
                    }

                    public function checkAction(User $user, string $type): bool
                    {
                        return false;
                    }

                    public function startLogin(User $user): void {}

                    public function completeLogin(User $user): void {}

                    public function pending(): bool
                    {
                        return false;
                    }

                    public function getPendingMessage(): string
                    {
                        return '';
                    }

                    public function setProvider($provider): void {}

                    public function recordActiveDate(): void {}
                };
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }

            public function id(): ?int
            {
                return $this->testUserId;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
