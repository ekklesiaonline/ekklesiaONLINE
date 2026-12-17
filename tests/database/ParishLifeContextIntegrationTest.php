<?php

namespace Tests\Database;

use App\Controllers\BaseController;
use App\Services\CanonicalIdentityResolver;
use App\Services\PersonMergeService;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Canonical personal parish-life context used by /me and navigation.
 *
 * @internal
 */
final class ParishLifeContextIntegrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        helper(['auth', 'url']);
        Services::reset(true);
        CanonicalTestSchema::ensure($this->db);

        foreach (['person', 'profile', 'parish_affiliation', 'user_person'] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }
    }

    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testPrimaryAffiliationSuppliesHomeParishWhenProfileParishIsEmpty(): void
    {
        $userId = 501;
        $personId = $this->insertPerson('Ada', 'Member');
        $this->insertProfile($userId, null, null);
        $this->insertAffiliation($personId, 701, $userId, 'member', 1);
        $this->injectAuthUser($userId, ['member']);

        $controller = $this->makeController();
        $context = $controller->exposeParishLifeContext();
        $common = $controller->exposeCommonViewData();

        $this->assertTrue($context['can_access']);
        $this->assertTrue($context['has_live_affiliation']);
        $this->assertSame($personId, $context['person_id']);
        $this->assertSame(701, $context['parish_id']);
        $this->assertTrue($context['is_ready']);
        $this->assertTrue($common['can_access_my_dashboard']);
        $this->assertTrue($common['show_parish_life_nav']);
        $this->assertSame('/me', $common['dashboard_landing_path']);
    }

    public function testProfileParishRemainsFallbackWhenNoAffiliationExists(): void
    {
        $userId = 502;
        $personId = $this->insertPerson('Fallback', 'Member');
        $this->insertProfile($userId, $personId, 702);
        $this->injectAuthUser($userId, ['member']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertTrue($context['can_access']);
        $this->assertFalse($context['has_live_affiliation']);
        $this->assertSame($personId, $context['person_id']);
        $this->assertSame(702, $context['parish_id']);
        $this->assertTrue($context['is_ready']);
    }

    public function testPrimaryAffiliationOutranksProfileParishMirror(): void
    {
        $userId = 505;
        $personId = $this->insertPerson('Primary', 'Member');
        $this->insertProfile($userId, $personId, 800);
        $this->insertAffiliation($personId, 801, $userId, 'member', 1);
        $this->injectAuthUser($userId, ['member']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertSame(801, $context['parish_id']);
        $this->assertTrue($context['is_ready']);
    }

    public function testDanglingProfilePersonFallsBackToCanonicalUserBridge(): void
    {
        $userId = 507;
        $personId = $this->insertPerson('Bridge', 'Member');
        $this->insertUserPerson($userId, $personId);
        $this->insertProfile($userId, 999999, 706);
        $this->insertAffiliation($personId, 706, $userId, 'member', 1);
        $this->injectAuthUser($userId, ['member']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertSame($personId, $context['person_id']);
        $this->assertSame(706, $context['parish_id']);
        $this->assertTrue($context['is_ready']);
    }

    public function testConflictingUserBridgeAndProfilePersonFailClosed(): void
    {
        $userId = 508;
        $bridgePersonId = $this->insertPerson('Bridge', 'Canonical');
        $profilePersonId = $this->insertPerson('Profile', 'Mirror');
        $this->insertUserPerson($userId, $bridgePersonId);
        $this->insertProfile($userId, $profilePersonId, 707);
        $this->insertAffiliation($bridgePersonId, 707, $userId, 'member', 1);
        $this->injectAuthUser($userId, ['member']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertSame(0, $context['person_id']);
        $this->assertFalse($context['is_ready']);
    }

    public function testMultipleValidPrimaryBridgesFailClosed(): void
    {
        $userId = 510;
        $firstPersonId = $this->insertPerson('First', 'Bridge');
        $secondPersonId = $this->insertPerson('Second', 'Bridge');
        $this->insertUserPerson($userId, $firstPersonId, 1);
        $this->insertUserPerson($userId, $secondPersonId, 1);
        $this->insertProfile($userId, null, 709);
        $this->injectAuthUser($userId, ['member']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertSame(0, $context['person_id']);
        $this->assertFalse($context['is_ready']);
    }

    public function testRepairDoesNotOverwriteValidConflictingProfilePerson(): void
    {
        $userId = 511;
        $bridgePersonId = $this->insertPerson('Bridge', 'Canonical');
        $profilePersonId = $this->insertPerson('Profile', 'Mirror');
        $this->insertUserPerson($userId, $bridgePersonId, 1);
        $profileId = $this->insertProfile($userId, $profilePersonId, 710);

        $resolved = (new CanonicalIdentityResolver())->repairPortalPersonLinks($profileId, $userId);
        $profilePersonAfter = (int) ($this->db->table('profile')
            ->select('person_id')
            ->where('id', $profileId)
            ->get()
            ->getRowArray()['person_id'] ?? 0);

        $this->assertSame(0, $resolved);
        $this->assertSame($profilePersonId, $profilePersonAfter);
    }

    public function testRepairCreatesMissingUserBridgeForProfilePerson(): void
    {
        $userId = 512;
        $personId = $this->insertPerson('Repair', 'Bridge');
        $profileId = $this->insertProfile($userId, $personId, 711);

        $resolved = (new CanonicalIdentityResolver())->repairPortalPersonLinks($profileId, $userId);
        $link = $this->db->table('user_person')
            ->where('user_id', $userId)
            ->where('person_id', $personId)
            ->get()
            ->getRowArray();

        $this->assertSame($personId, $resolved);
        $this->assertIsArray($link);
        $this->assertSame(1, (int) $link['is_primary']);
    }

    public function testRepairAfterPersonMergeUsesTargetAndNeverWritesSourceBridge(): void
    {
        $userId = 514;
        $parishId = 713;
        $sourcePersonId = $this->insertPerson('Merged', 'Source');
        $targetPersonId = $this->insertPerson('Merged', 'Target');
        $profileId = $this->insertProfile($userId, $sourcePersonId, $parishId);

        $merge = (new PersonMergeService($this->db))->merge($sourcePersonId, $targetPersonId, $parishId, $userId);
        $this->assertTrue($merge['ok'], $merge['message'] ?? 'merge failed');

        $resolved = (new CanonicalIdentityResolver())->repairPortalPersonLinks($profileId, $userId);

        $this->assertSame($targetPersonId, $resolved);
        $this->assertSame(0, $this->db->table('user_person')
            ->where('user_id', $userId)
            ->where('person_id', $sourcePersonId)
            ->countAllResults());
        $this->assertSame(1, $this->db->table('user_person')
            ->where('user_id', $userId)
            ->where('person_id', $targetPersonId)
            ->countAllResults());
    }

    public function testDanglingPrimaryBridgeDoesNotHideLaterValidBridge(): void
    {
        $userId = 509;
        $personId = $this->insertPerson('Secondary', 'Bridge');
        $this->insertUserPerson($userId, 999999, 1);
        $this->insertUserPerson($userId, $personId, 0);
        $this->insertProfile($userId, null, 708);
        $this->injectAuthUser($userId, ['member']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertSame($personId, $context['person_id']);
        $this->assertTrue($context['is_ready']);
    }

    public function testAffiliationPersonConflictFailsClosed(): void
    {
        $userId = 513;
        $profilePersonId = $this->insertPerson('Profile', 'Person');
        $affiliationPersonId = $this->insertPerson('Affiliation', 'Person');
        $this->insertUserPerson($userId, $profilePersonId, 1);
        $this->insertProfile($userId, $profilePersonId, null);
        $this->insertAffiliation($affiliationPersonId, 712, $userId, 'member', 1);
        $this->injectAuthUser($userId, ['member']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertSame(0, $context['person_id']);
        $this->assertSame(712, $context['parish_id']);
        $this->assertFalse($context['is_ready']);
    }

    public function testMissingProfileIsNotReadyEvenWhenAffiliationExists(): void
    {
        $userId = 506;
        $personId = $this->insertPerson('Profileless', 'Member');
        $this->insertAffiliation($personId, 705, $userId, 'member', 1);
        $this->injectAuthUser($userId, ['member']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertTrue($context['can_access']);
        $this->assertFalse($context['has_profile']);
        $this->assertSame($personId, $context['person_id']);
        $this->assertSame(705, $context['parish_id']);
        $this->assertFalse($context['is_ready']);
    }

    public function testElevatedAdminWithoutAffiliationCannotUseParishLife(): void
    {
        $userId = 503;
        $personId = $this->insertPerson('Unaffiliated', 'Admin');
        $this->insertProfile($userId, $personId, 703);
        $this->injectAuthUser($userId, ['dioceseadmin']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertFalse($context['can_access']);
        $this->assertSame($personId, $context['person_id']);
        $this->assertSame(703, $context['parish_id']);
        $this->assertFalse($context['is_ready']);
    }

    public function testAffiliatedElevatedAdminUsesAffiliationPersonAndParish(): void
    {
        $userId = 504;
        $personId = $this->insertPerson('Affiliated', 'Admin');
        $this->insertProfile($userId, null, null);
        $this->insertAffiliation($personId, 704, $userId, 'member', 1);
        $this->injectAuthUser($userId, ['dioceseadmin']);

        $context = $this->makeController()->exposeParishLifeContext();

        $this->assertTrue($context['can_access']);
        $this->assertSame($personId, $context['person_id']);
        $this->assertSame(704, $context['parish_id']);
        $this->assertTrue($context['is_ready']);
    }

    private function makeController(): object
    {
        $controller = new class extends BaseController {
            public function exposeParishLifeContext(?array $profile = null): array
            {
                return $this->resolveParishLifeContext($profile);
            }

            public function exposeCommonViewData(): array
            {
                return $this->getCommonViewData('Test');
            }
        };
        $controller->initController(service('request'), service('response'), service('logger'));

        return $controller;
    }

    private function insertPerson(string $firstName, string $lastName): int
    {
        $this->db->table('person')->insert([
            'first_name' => $firstName,
            'last_name'  => $lastName,
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertUserPerson(int $userId, int $personId, int $isPrimary = 1): void
    {
        $this->db->table('user_person')->insert([
            'user_id'    => $userId,
            'person_id'  => $personId,
            'is_primary' => $isPrimary,
            'linked_at'  => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function insertProfile(int $userId, ?int $personId, ?int $parishId): int
    {
        $this->db->table('profile')->insert([
            'user_id'    => $userId,
            'person_id'  => $personId,
            'parish_id'  => $parishId,
            'first_name' => 'Test',
            'last_name'  => 'User',
            'locale'     => 'en',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertAffiliation(int $personId, int $parishId, int $userId, string $status, int $isPrimary): int
    {
        $this->db->table('parish_affiliation')->insert([
            'person_id'         => $personId,
            'parish_id'         => $parishId,
            'linked_user_id'    => $userId,
            'membership_status' => $status,
            'is_primary'        => $isPrimary,
            'start_date'        => date('Y-m-d'),
            'created_at'        => date('Y-m-d H:i:s'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function injectAuthUser(int $userId, array $groups): void
    {
        $fakeUser = new class ($userId, $groups) extends User {
            public function __construct(private int $userIdForTest, private array $groupsForTest)
            {
                $this->attributes['id']       = $userIdForTest;
                $this->attributes['username'] = 'user.' . $userIdForTest;
                $this->attributes['email']    = 'user.' . $userIdForTest . '@example.com';
            }

            public function can(string ...$permissions): bool
            {
                return false;
            }

            public function inGroup(string ...$groups): bool
            {
                return array_intersect($groups, $this->groupsForTest) !== [];
            }
        };

        $auth = new class ($fakeUser, $userId) extends Auth {
            public function __construct(private User $fakeUser, private int $userIdForTest)
            {
            }

            public function setAuthenticator(?string $alias = null): self
            {
                return $this;
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): int
            {
                return $this->userIdForTest;
            }

            public function user(): User
            {
                return $this->fakeUser;
            }
        };

        Services::injectMock('auth', $auth);
    }
}
