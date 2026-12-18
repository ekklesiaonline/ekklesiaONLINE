<?php

use App\Controllers\BaseController;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

class EcclesiasticalRoleLabelTestController extends BaseController
{
    public function labelForTest($user): string
    {
        return $this->resolveLoggedInRoleLabel($user);
    }
}

/**
 * The header badge presents the user's current ecclesiastical office ahead of
 * their technical Shield application group without conflating the two axes.
 *
 * @internal
 */
final class EcclesiasticalRoleLabelIntegrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    public function testOrdinaryOfficePrecedesDiocesanAdminLabel(): void
    {
        $userId = $this->insertUser('role.label.ordinary');
        $this->insertOffice($userId, [
            'scope_type' => 'diocese',
            'parish_id' => null,
            'diocese_id' => 1,
            'title' => 'Diocesan Bishop',
            'role_code' => 'diocesan_bishop',
            'clergy_order' => 'bishop',
        ]);

        $label = (new EcclesiasticalRoleLabelTestController())
            ->labelForTest($this->fakeUser($userId, ['dioceseadmin']));

        $this->assertSame('Ordinary · Diocesan Administrator', $label);
    }

    public function testRectorOfficePrecedesParishAdminLabel(): void
    {
        $userId = $this->insertUser('role.label.rector');
        $this->insertOffice($userId);

        $label = (new EcclesiasticalRoleLabelTestController())
            ->labelForTest($this->fakeUser($userId, ['parishadmin']));

        $this->assertSame('Rector · Parish Administrator', $label);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ecclesiasticalOfficeProvider')]
    public function testRecognizedEcclesiasticalOfficeLabelsDisplay(
        string $roleCode,
        string $expectedLabel,
        string $clergyOrder,
        string $scopeType
    ): void {
        $userId = $this->insertUser('role.label.' . $roleCode);
        $scope = [
            'scope_type' => 'parish',
            'parish_id' => 1,
        ];
        if ($scopeType === 'diocese') {
            $scope = [
                'scope_type' => 'diocese',
                'parish_id' => null,
                'diocese_id' => 1,
            ];
        } elseif ($scopeType === 'deanery') {
            $scope = [
                'scope_type' => 'deanery',
                'parish_id' => null,
                'deanery_id' => 1,
            ];
        }

        $this->insertOffice($userId, $scope + [
            'title' => $expectedLabel,
            'role_code' => $roleCode,
            'clergy_order' => $clergyOrder,
        ]);

        $label = (new EcclesiasticalRoleLabelTestController())
            ->labelForTest($this->fakeUser($userId, []));

        $this->assertSame($expectedLabel, $label);
    }

    public static function ecclesiasticalOfficeProvider(): iterable
    {
        yield 'ordinary' => ['diocesan_bishop', 'Ordinary', 'bishop', 'diocese'];
        yield 'bishop coadjutor' => ['coadjutor_bishop', 'Bishop Coadjutor', 'bishop', 'diocese'];
        yield 'suffragan bishop' => ['suffragan_bishop', 'Suffragan Bishop', 'bishop', 'diocese'];
        yield 'assisting bishop' => ['assisting_bishop', 'Assisting Bishop', 'bishop', 'diocese'];
        yield 'canon to the ordinary' => ['canon_to_ordinary', 'Canon to the Ordinary', 'priest', 'diocese'];
        yield 'archdeacon' => ['archdeacon', 'Archdeacon', 'deacon', 'diocese'];
        yield 'regional dean' => ['regional_dean', 'Regional Dean', 'priest', 'deanery'];
        yield 'deanery dean' => ['deanery_dean', 'Deanery Dean', 'priest', 'deanery'];
        yield 'rector' => ['rector', 'Rector', 'priest', 'parish'];
        yield 'priest-in-charge' => ['priest_in_charge', 'Priest-in-Charge', 'priest', 'parish'];
        yield 'interim rector' => ['interim_rector', 'Interim Rector', 'priest', 'parish'];
        yield 'cathedral dean' => ['cathedral_dean', 'Cathedral Dean', 'priest', 'parish'];
        yield 'vicar' => ['vicar', 'Vicar', 'priest', 'parish'];
        yield 'associate priest' => ['associate_priest', 'Associate Priest', 'priest', 'parish'];
        yield 'curate' => ['curate', 'Curate', 'priest', 'parish'];
        yield 'parish deacon' => ['parish_deacon', 'Parish Deacon', 'deacon', 'parish'];
    }

    public function testPriestInChargeOfficePrecedesMemberLabel(): void
    {
        $userId = $this->insertUser('role.label.pic');
        $this->insertOffice($userId, [
            'title' => 'Priest-in-Charge',
            'role_code' => 'priest_in_charge',
        ]);

        $label = (new EcclesiasticalRoleLabelTestController())
            ->labelForTest($this->fakeUser($userId, ['member']));

        $this->assertSame('Priest-in-Charge · Member', $label);
    }

    public function testOfficeDisplaysWithoutApplicationGroup(): void
    {
        $userId = $this->insertUser('role.label.no.group');
        $this->insertOffice($userId);

        $label = (new EcclesiasticalRoleLabelTestController())
            ->labelForTest($this->fakeUser($userId, []));

        $this->assertSame('Rector', $label);
    }

    public function testCustomClergyOfficeUsesItsOfficeTitle(): void
    {
        $userId = $this->insertUser('role.label.custom');
        $this->insertOffice($userId, [
            'title' => 'Missioner',
            'role_code' => 'missioner',
            'approved_at' => null,
        ]);

        $label = (new EcclesiasticalRoleLabelTestController())
            ->labelForTest($this->fakeUser($userId, []));

        $this->assertSame('Missioner', $label);
    }

    public function testPermissionBearingOfficeMustBeApprovedBeforeDisplay(): void
    {
        $userId = $this->insertUser('role.label.pending');
        $this->insertOffice($userId, [
            'approved_at' => null,
        ]);

        $label = (new EcclesiasticalRoleLabelTestController())
            ->labelForTest($this->fakeUser($userId, ['parishadmin']));

        $this->assertSame('Parish Administrator', $label);
    }

    public function testTitleOnlyOfficeMayDisplayWithoutApproval(): void
    {
        $userId = $this->insertUser('role.label.curate');
        $this->insertOffice($userId, [
            'title' => 'Curate',
            'role_code' => 'curate',
            'approved_at' => null,
        ]);

        $label = (new EcclesiasticalRoleLabelTestController())
            ->labelForTest($this->fakeUser($userId, ['member']));

        $this->assertSame('Curate · Member', $label);
    }

    public function testEndedOfficeDoesNotDisplay(): void
    {
        $userId = $this->insertUser('role.label.ended');
        $this->insertOffice($userId, [
            'started_at' => date('Y-m-d', strtotime('-2 years')),
            'ended_at' => date('Y-m-d', strtotime('-1 day')),
        ]);

        $label = (new EcclesiasticalRoleLabelTestController())
            ->labelForTest($this->fakeUser($userId, ['parishadmin']));

        $this->assertSame('Parish Administrator', $label);
    }

    private function insertUser(string $username): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('users')->insert([
            'username' => $username,
            'active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function insertOffice(int $userId, array $overrides = []): void
    {
        $now = date('Y-m-d H:i:s');
        $payload = [
            'user_id' => $userId,
            'person_id' => null,
            'scope_type' => 'parish',
            'parish_id' => 1,
            'deanery_id' => null,
            'diocese_id' => null,
            'province_id' => null,
            'title' => 'Rector',
            'role_code' => 'rector',
            'employment_type' => null,
            'role_category' => 'clergy',
            'clergy_order' => 'priest',
            'pastoral_in_charge' => 0,
            'active' => 1,
            'started_at' => null,
            'ended_at' => null,
            'notes' => null,
            'appointed_by_user_id' => null,
            'approved_by_user_id' => null,
            'approved_at' => $now,
            'approval_evidence_reference' => null,
            'revoked_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $payload = array_merge($payload, $overrides);

        $this->db->table('leadership_position')->insert($payload);
    }

    private function fakeUser(int $userId, array $groups): User
    {
        return new class($userId, $groups) extends User {
            public function __construct(private int $userIdForTest, private array $groupsForTest)
            {
                parent::__construct([
                    'id' => $userIdForTest,
                    'username' => 'role.label.user.' . $userIdForTest,
                    'email' => 'role.label.user.' . $userIdForTest . '@example.org',
                ]);
            }

            public function inGroup(string ...$groups): bool
            {
                return count(array_intersect($groups, $this->groupsForTest)) > 0;
            }
        };
    }
}
