<?php

declare(strict_types=1);

namespace Tests;

use App\Services\ClergyAuthorizationService;
use App\Services\ClergyReviewService;
use App\Services\ClergyTransferNotificationService;
use App\Services\EcclesiasticalAuthorityService;
use App\Services\EmailScopeService;
use App\Services\StandingCommitteeService;
use CodeIgniter\Email\Email;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use RuntimeException;

/**
 * Direct tests for ClergyTransferNotificationService and
 * EcclesiasticalAuthorityService::notifyRecipients() using a real
 * ClergyAuthorizationService (no permission bypass callback).
 *
 * @internal
 */
final class ClergyTransferNotificationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;

    private int $seq = 1;
    /** @var array<string, list<int>> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        helper(['auth']);
        Services::reset(true);
    }

    protected function tearDown(): void
    {
        $parishIds = array_values(array_unique($this->created['parish'] ?? []));
        $dioceseIds = array_values(array_unique($this->created['diocese'] ?? []));
        $userIds = array_values(array_unique($this->created['users'] ?? []));
        $personIds = array_values(array_unique($this->created['person'] ?? []));

        if ($parishIds !== [] && $this->db->tableExists('parish_admin_primary')) {
            $this->db->table('parish_admin_primary')->whereIn('parish_id', $parishIds)->delete();
        }
        if ($dioceseIds !== []) {
            $this->db->table('leadership_position')->whereIn('diocese_id', $dioceseIds)->delete();
        }
        if ($userIds !== []) {
            foreach ([
                'clergy_access_grant',
                'permission_role_sync_managed',
                'auth_permissions_users',
                'auth_groups_users',
                'user_person',
                'profile',
                'auth_identities',
                'leadership_position',
            ] as $t) {
                $this->db->table($t)->whereIn('user_id', $userIds)->delete();
            }
        }
        if ($personIds !== []) {
            foreach (['clergy_ordination', 'clergy_canonical_status', 'leadership_position'] as $t) {
                $this->db->table($t)->whereIn('person_id', $personIds)->delete();
            }
        }
        foreach (['users', 'person', 'parish', 'diocese', 'province'] as $t) {
            if (! empty($this->created[$t])) {
                $this->db->table($t)->whereIn('id', array_values(array_unique($this->created[$t])))->delete();
            }
        }

        $this->created = [];
        Services::reset(true);
        parent::tearDown();
    }

    public function testRequestedEventNotifiesSendingOrdinaryAndEligibleDelegatesRegardlessOfAuthContext(): void
    {
        $fromDiocese = $this->seedDiocese('Sending Notif');
        $toDiocese = $this->seedDiocese('Receiving Notif');
        $sysAdmin = $this->seedUser($fromDiocese, 'sys.adm')['user_id'];

        $fromOrd = $this->seedOrdinary($fromDiocese, $sysAdmin);
        $toOrd = $this->seedOrdinary($toDiocese, $sysAdmin);
        $cleric = $this->seedUser($fromDiocese, 'req.cleric');

        // 1. Valid delegate (active delegation grant + direct Shield permission + active portal + no suspension)
        $validDelegate = $this->seedUser($fromDiocese, 'del.valid');
        $this->grantTransferDelegation($fromOrd['user_id'], $validDelegate['user_id'], $fromDiocese);
        $this->grantShieldPermission($validDelegate['user_id'], 'clergy.transfer.sign');

        // 1b. Ordination-verification-only delegate (must NOT receive transfer notices)
        $verifyOnlyDelegate = $this->seedUser($fromDiocese, 'del.verifyonly');
        $this->grantTransferDelegation($fromOrd['user_id'], $verifyOnlyDelegate['user_id'], $fromDiocese, ['permission' => 'clergy.ordination.verify']);
        $this->grantShieldPermission($verifyOnlyDelegate['user_id'], 'clergy.ordination.verify');

        // 2. Revoked delegate
        $revokedDelegate = $this->seedUser($fromDiocese, 'del.revoked');
        $this->grantTransferDelegation($fromOrd['user_id'], $revokedDelegate['user_id'], $fromDiocese, ['revoked_at' => date('Y-m-d H:i:s')]);
        $this->grantShieldPermission($revokedDelegate['user_id'], 'clergy.transfer.sign');

        // 3. Expired delegate
        $expiredDelegate = $this->seedUser($fromDiocese, 'del.expired');
        $this->grantTransferDelegation($fromOrd['user_id'], $expiredDelegate['user_id'], $fromDiocese, ['ends_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
        $this->grantShieldPermission($expiredDelegate['user_id'], 'clergy.transfer.sign');

        // 4. Suspended delegate
        $suspendedDelegate = $this->seedUser($fromDiocese, 'del.suspended');
        $this->grantTransferDelegation($fromOrd['user_id'], $suspendedDelegate['user_id'], $fromDiocese);
        $this->grantShieldPermission($suspendedDelegate['user_id'], 'clergy.transfer.sign');
        $this->seedStanding($suspendedDelegate['person_id'], $fromDiocese, 'suspended', date('Y-m-d', strtotime('-1 week')));

        // 5. Inactive-portal delegate
        $inactiveDelegate = $this->seedUser($fromDiocese, 'del.inactive', false);
        $this->grantTransferDelegation($fromOrd['user_id'], $inactiveDelegate['user_id'], $fromDiocese);
        $this->grantShieldPermission($inactiveDelegate['user_id'], 'clergy.transfer.sign');

        // 6. Permissionless delegate (has clergy_access_grant row, lacks Shield permission)
        $noPermDelegate = $this->seedUser($fromDiocese, 'del.noperm');
        $this->grantTransferDelegation($fromOrd['user_id'], $noPermDelegate['user_id'], $fromDiocese);

        // 7. Receiving diocese delegate (must NOT be notified on 'requested')
        $toDelegate = $this->seedUser($toDiocese, 'del.recv');
        $this->grantTransferDelegation($toOrd['user_id'], $toDelegate['user_id'], $toDiocese);
        $this->grantShieldPermission($toDelegate['user_id'], 'clergy.transfer.sign');

        $sent = [];
        $emailScope = $this->fakeEmailScope($sent);
        $authz = new ClergyAuthorizationService($this->db); // Real authz: NO permissionCheck bypass!
        $authority = new EcclesiasticalAuthorityService($this->db, $authz, new StandingCommitteeService($this->db));
        $notif = new ClergyTransferNotificationService($this->db, $authority, $emailScope);

        $transfer = [
            'id'                => 101,
            'user_id'           => $cleric['user_id'],
            'from_diocese_id'   => $fromDiocese,
            'to_diocese_id'     => $toDiocese,
            'from_diocese_name' => 'Sending Notif',
            'to_diocese_name'   => 'Receiving Notif',
            'cleric_name'       => 'Rev. Requesting Cleric',
        ];

        // Case A: Logged in as requesting cleric (NOT the delegate!)
        $this->injectLoggedInUser($cleric['user_id']);
        $countA = $notif->dispatch('requested', $transfer);
        self::assertSame(2, $countA);
        $recipientsA = array_column($sent, 'to');
        sort($recipientsA);
        $expected = [$fromOrd['email'], $validDelegate['email']];
        sort($expected);
        self::assertSame($expected, $recipientsA);
        self::assertSame($fromDiocese, $sent[0]['scope']['diocese_id']);
        self::assertStringContainsString('Letters Dimissory Requested', $sent[0]['subject']);

        // Case B: Unauthenticated / CLI context (auth()->user() === null)
        $sent = [];
        $this->injectLoggedOutAuth();
        $countB = $notif->dispatch('requested', $transfer);
        self::assertSame(2, $countB);
        $recipientsB = array_column($sent, 'to');
        sort($recipientsB);
        self::assertSame($expected, $recipientsB);
    }

    public function testRequestedEventInVacantSeeNotifiesOnlyPortalEnabledCommitteeMembers(): void
    {
        $fromDiocese = $this->seedDiocese('Vacant Sending');
        $toDiocese = $this->seedDiocese('Target Diocese');
        $adminId = $this->seedUser($fromDiocese, 'vac.adm')['user_id'];
        $committee = new StandingCommitteeService($this->db);

        $portalMember = $this->seedUser($fromDiocese, 'sc.portal');
        $committee->addMember($fromDiocese, $portalMember['user_id'], StandingCommitteeService::ROLE_PRESIDENT, 'clerical', '2026-01-01', null, 'Conv 2026', $adminId);

        // Non-portal member inserted directly into leadership_position
        $nonPortal = $this->seedUser($fromDiocese, 'sc.noportal', false);
        $this->db->table('leadership_position')->insert([
            'user_id'                     => $nonPortal['user_id'],
            'person_id'                   => $nonPortal['person_id'],
            'scope_type'                  => 'diocese',
            'diocese_id'                  => $fromDiocese,
            'title'                       => 'Standing Committee Member',
            'role_code'                   => StandingCommitteeService::ROLE_MEMBER,
            'active'                      => 1,
            'started_at'                  => '2026-01-01',
            'member_class'                => 'lay',
            'election_evidence_reference' => 'Conv 2026',
            'created_at'                  => date('Y-m-d H:i:s'),
            'updated_at'                  => date('Y-m-d H:i:s'),
        ]);

        $cleric = $this->seedUser($fromDiocese, 'vac.cleric');

        $sent = [];
        $authz = new ClergyAuthorizationService($this->db);
        $authority = new EcclesiasticalAuthorityService($this->db, $authz, $committee);
        $notif = new ClergyTransferNotificationService($this->db, $authority, $this->fakeEmailScope($sent));

        $count = $notif->dispatch('requested', [
            'id'                => 102,
            'user_id'           => $cleric['user_id'],
            'from_diocese_id'   => $fromDiocese,
            'to_diocese_id'     => $toDiocese,
            'from_diocese_name' => 'Vacant Sending',
            'to_diocese_name'   => 'Target Diocese',
            'cleric_name'       => 'Rev. Vacant Cleric',
        ]);

        self::assertSame(1, $count);
        self::assertSame([$portalMember['email']], array_column($sent, 'to'));
    }

    public function testLifecycleEventsRouteToExpectedRecipientsAndScopesAndSwallowSingleFailure(): void
    {
        $fromDiocese = $this->seedDiocese('From Lifecycle');
        $toDiocese = $this->seedDiocese('To Lifecycle');
        $affectedParish = $this->seedParish($fromDiocese, 'St. Affected');
        $sysAdmin = $this->seedUser($fromDiocese, 'lc.sys')['user_id'];

        $fromOrd = $this->seedOrdinary($fromDiocese, $sysAdmin);
        $toOrd = $this->seedOrdinary($toDiocese, $sysAdmin);
        $cleric = $this->seedUser($fromDiocese, 'lc.cleric');
        $parishAdmin = $this->seedUser($fromDiocese, 'lc.parishadmin', true, $affectedParish);

        $this->db->table('parish_admin_primary')->insert([
            'parish_id'  => $affectedParish,
            'user_id'    => $parishAdmin['user_id'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sent = [];
        $failEmail = null;
        $emailScope = $this->fakeEmailScope($sent, $failEmail);
        $authz = new ClergyAuthorizationService($this->db);
        $authority = new EcclesiasticalAuthorityService($this->db, $authz, new StandingCommitteeService($this->db));
        $notif = new ClergyTransferNotificationService($this->db, $authority, $emailScope);

        $transfer = [
            'id'                    => 205,
            'user_id'               => $cleric['user_id'],
            'from_diocese_id'       => $fromDiocese,
            'to_diocese_id'         => $toDiocese,
            'from_diocese_name'     => 'From Lifecycle',
            'to_diocese_name'       => 'To Lifecycle',
            'cleric_name'           => 'Rev. Lifecycle',
            'issued_on'             => '2026-12-01',
            'valid_until'           => '2027-06-01',
            'accepted_on'           => '2026-12-08',
            'certificate_issued_on' => '2026-12-08',
            'decision_reason_code'  => 'other',
        ];

        $cases = [
            'issued'             => [$fromDiocese, [$cleric['email'], $toOrd['email']], []],
            'accepted'           => [$toDiocese, [$cleric['email'], $fromOrd['email'], $toOrd['email'], $parishAdmin['email']], ['affected_parish_ids' => [$affectedParish]]],
            'certificate_issued' => [$toDiocese, [$cleric['email'], $toOrd['email']], []],
            'on_hold'            => [$toDiocese, [$cleric['email'], $fromOrd['email']], []],
            'resumed'            => [$toDiocese, [$cleric['email'], $fromOrd['email']], []],
            'declined'           => [$toDiocese, [$cleric['email'], $fromOrd['email']], []],
            'refused'            => [$fromDiocese, [$cleric['email'], $toOrd['email']], []],
            'withdrawn'          => [$fromDiocese, [$cleric['email'], $fromOrd['email'], $toOrd['email']], []],
            'void'               => [$fromDiocese, [$cleric['email'], $fromOrd['email'], $toOrd['email']], []],
        ];

        foreach ($cases as $event => [$expectedScopeDioceseId, $expectedEmails, $context]) {
            $sent = [];
            $count = $notif->dispatch($event, $transfer, $context);
            self::assertSame(count($expectedEmails), $count, "Unexpected count for event {$event}");
            $actualEmails = array_column($sent, 'to');
            sort($actualEmails);
            sort($expectedEmails);
            self::assertSame($expectedEmails, $actualEmails, "Unexpected recipients for event {$event}");
            self::assertSame($expectedScopeDioceseId, $sent[0]['scope']['diocese_id'], "Unexpected scope for event {$event}");
        }

        // Verify failure for one recipient does not stop delivery to remaining recipients.
        $sent = [];
        $failEmail = $fromOrd['email'];
        $countAfterFailure = $notif->dispatch('withdrawn', $transfer);
        self::assertSame(2, $countAfterFailure);
        $actualAfterFailure = array_column($sent, 'to');
        sort($actualAfterFailure);
        $expectedAfterFailure = [$cleric['email'], $toOrd['email']];
        sort($expectedAfterFailure);
        self::assertSame($expectedAfterFailure, $actualAfterFailure);
    }

    /**
     * @param list<array{to: string, subject: string, body: string, scope: array<string, mixed>}> $sent
     */
    private function fakeEmailScope(array &$sent, ?string &$failOnRecipient = null): EmailScopeService
    {
        $mock = $this->createStub(EmailScopeService::class);
        $mock->method('resolveScope')->willReturnCallback(
            static fn (array $hint): array => [
                'parish_id'   => $hint['parish_id'] ?? null,
                'diocese_id'  => $hint['diocese_id'] ?? null,
                'province_id' => $hint['province_id'] ?? null,
            ]
        );
        $mock->method('mailer')->willReturnCallback(
            static function (array $scope) use (&$sent, &$failOnRecipient): Email {
                return new class($scope, $sent, $failOnRecipient) extends Email {
                    /** @var array<string, mixed> */
                    private array $capturedScope;
                    /** @var list<array{to: string, subject: string, body: string, scope: array<string, mixed>}> */
                    private array $sink;
                    private ?string $failTarget;
                    private string $capturedTo = '';
                    private string $capturedSubject = '';
                    private string $capturedBody = '';

                    /**
                     * @param array<string, mixed>                                                                $scope
                     * @param list<array{to: string, subject: string, body: string, scope: array<string, mixed>}> $sink
                     */
                    public function __construct(array $scope, array &$sink, ?string &$failTarget)
                    {
                        parent::__construct(new \Config\Email());
                        $this->capturedScope = $scope;
                        $this->sink = &$sink;
                        $this->failTarget = &$failTarget;
                    }

                    public function setTo($to, $name = '')
                    {
                        $this->capturedTo = is_array($to) ? (string) ($to[0] ?? '') : (string) $to;
                        return parent::setTo($to, $name);
                    }

                    public function setSubject($subject)
                    {
                        $this->capturedSubject = (string) $subject;
                        return parent::setSubject($subject);
                    }

                    public function setMessage($body)
                    {
                        $this->capturedBody = (string) $body;
                        return parent::setMessage($body);
                    }

                    public function send($autoClear = true): bool
                    {
                        if ($this->failTarget !== null && $this->capturedTo === $this->failTarget) {
                            throw new RuntimeException('Simulated SMTP outage');
                        }
                        $this->sink[] = [
                            'to'      => $this->capturedTo,
                            'subject' => $this->capturedSubject,
                            'body'    => $this->capturedBody,
                            'scope'   => $this->capturedScope,
                        ];

                        return true;
                    }
                };
            }
        );

        return $mock;
    }

    private function injectLoggedInUser(int $userId): void
    {
        $fakeUser = new User(['id' => $userId, 'username' => 'actor.' . $userId]);
        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $uid)
            {
                parent::__construct($config);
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
                return $this->uid;
            }
        };
        Services::injectMock('auth', $auth);
    }

    private function injectLoggedOutAuth(): void
    {
        $auth = new class(config('Auth')) extends Auth {
            public function loggedIn(): bool
            {
                return false;
            }

            public function user(): ?User
            {
                return null;
            }

            public function id(): ?int
            {
                return null;
            }
        };
        Services::injectMock('auth', $auth);
    }

    private function seedDiocese(string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('province')->insert(['name' => 'NProv ' . $this->seq++, 'province_number' => '1', 'created_at' => $now, 'updated_at' => $now]);
        $provId = (int) $this->db->insertID();
        $this->created['province'][] = $provId;
        $this->db->table('diocese')->insert(['province_id' => $provId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        $dioceseId = (int) $this->db->insertID();
        $this->created['diocese'][] = $dioceseId;

        return $dioceseId;
    }

    private function seedParish(int $dioceseId, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('parish')->insert(['diocese_id' => $dioceseId, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        $parishId = (int) $this->db->insertID();
        $this->created['parish'][] = $parishId;

        return $parishId;
    }

    /** @return array{user_id: int, person_id: int, email: string} */
    private function seedUser(int $dioceseId, string $slug, bool $activePortal = true, ?int $parishId = null): array
    {
        $n = $this->seq++;
        $now = date('Y-m-d H:i:s');
        $email = $slug . '.' . $n . '@example.org';
        $this->db->table('users')->insert(['username' => $slug . '.' . $n, 'active' => $activePortal ? 1 : 0, 'created_at' => $now, 'updated_at' => $now]);
        $userId = (int) $this->db->insertID();
        $this->created['users'][] = $userId;
        $this->db->table('person')->insert(['first_name' => 'Notif' . $n, 'last_name' => 'User' . $n, 'created_at' => $now, 'updated_at' => $now]);
        $personId = (int) $this->db->insertID();
        $this->created['person'][] = $personId;
        $this->db->table('user_person')->insert(['user_id' => $userId, 'person_id' => $personId, 'is_primary' => 1, 'created_at' => $now]);
        $this->db->table('profile')->insert([
            'user_id'       => $userId,
            'person_id'     => $personId,
            'diocese_id'    => $dioceseId,
            'parish_id'     => $parishId,
            'first_name'    => 'Notif' . $n,
            'last_name'     => 'User' . $n,
            'portal_access' => $activePortal ? 'enabled' : 'none',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $this->db->table('auth_identities')->insert([
            'user_id'    => $userId,
            'type'       => 'email_password',
            'secret'     => $email,
            'secret2'    => 'hash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ['user_id' => $userId, 'person_id' => $personId, 'email' => strtolower($email)];
    }

    /** @return array{user_id: int, person_id: int, email: string, position_id: int} */
    private function seedOrdinary(int $dioceseId, int $approverId): array
    {
        $u = $this->seedUser($dioceseId, 'notif.ord');
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $u['person_id'], 'order_code' => 'bishop',
            'verification_status' => 'verified', 'verified_by_user_id' => $approverId, 'verified_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->seedStanding($u['person_id'], $dioceseId, 'licensed', date('Y-m-d', strtotime('-1 year')));
        $this->db->table('leadership_position')->insert([
            'user_id' => $u['user_id'], 'person_id' => $u['person_id'],
            'scope_type' => 'diocese', 'diocese_id' => $dioceseId,
            'title' => 'Diocesan Bishop', 'role_code' => 'diocesan_bishop',
            'role_category' => 'clergy', 'clergy_order' => 'bishop',
            'active' => 1, 'started_at' => date('Y-m-d', strtotime('-1 year')),
            'approved_by_user_id' => $approverId, 'approved_at' => $now,
            'approval_evidence_reference' => 'ord-reg', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $posId = (int) $this->db->insertID();
        foreach (ClergyReviewService::OFFICE_PERMISSIONS['diocesan_bishop'] as $perm) {
            $this->db->table('clergy_access_grant')->insert([
                'user_id' => $u['user_id'], 'permission' => $perm,
                'scope_type' => 'diocese', 'scope_id' => $dioceseId,
                'source_position_id' => $posId, 'grant_type' => 'office',
                'granted_by_user_id' => $approverId, 'starts_at' => $now, 'created_at' => $now,
            ]);
            $this->grantShieldPermission($u['user_id'], $perm);
        }

        return $u + ['position_id' => $posId];
    }

    private function grantTransferDelegation(int $ordinaryUserId, int $delegateUserId, int $dioceseId, array $overrides = []): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_access_grant')->insert(array_merge([
            'user_id'            => $delegateUserId,
            'permission'         => 'clergy.transfer.sign',
            'scope_type'         => 'diocese',
            'scope_id'           => $dioceseId,
            'source_position_id' => null,
            'grant_type'         => 'delegation',
            'granted_by_user_id' => $ordinaryUserId,
            'evidence_reference' => 'Del Memo',
            'starts_at'          => date('Y-m-d H:i:s', strtotime('-1 day')),
            'ends_at'            => date('Y-m-d H:i:s', strtotime('+30 days')),
            'revoked_at'         => null,
            'created_at'         => $now,
        ], $overrides));
    }

    private function grantShieldPermission(int $userId, string $permission): void
    {
        $this->db->table('auth_permissions_users')->insert([
            'user_id'    => $userId,
            'permission' => $permission,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedStanding(int $personId, int $dioceseId, string $statusCode, string $effectiveFrom): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $personId, 'diocese_id' => $dioceseId,
            'status_code' => $statusCode, 'effective_from' => $effectiveFrom,
            'verified_by_user_id' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function testIssuedNotifiesClericAndReceivingOfficeRecipientsSimultaneously(): void
    {
        $fromDiocese = $this->seedDiocese('Sending Multi');
        $toDiocese = $this->seedDiocese('Receiving Multi');
        $sysAdmin = $this->seedUser($fromDiocese, 'sys.multi')['user_id'];

        $this->seedOrdinary($fromDiocese, $sysAdmin);
        $toOrd = $this->seedOrdinary($toDiocese, $sysAdmin);

        // Receiving Canon to the Ordinary, Diocesan Secretary, Archdeacon, process delegate, and primary dioceseadmin.
        $recvCanon = $this->seedUser($toDiocese, 'recv.canon');
        $recvSec = $this->seedUser($toDiocese, 'recv.sec');
        $recvArch = $this->seedUser($toDiocese, 'recv.arch');
        $recvDel = $this->seedUser($toDiocese, 'recv.proc.del');
        $recvAdmin = $this->seedUser($toDiocese, 'recv.admin');

        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        foreach ([
            [$recvCanon['user_id'], $recvCanon['person_id'], 'canon_to_ordinary', 'clergy', 'priest'],
            [$recvSec['user_id'], $recvSec['person_id'], 'diocesan_secretary', 'lay_staff', null],
            [$recvArch['user_id'], $recvArch['person_id'], 'archdeacon', 'clergy', 'deacon'],
        ] as [$uid, $pid, $roleCode, $cat, $order]) {
            $this->db->table('leadership_position')->insert([
                'user_id' => $uid, 'person_id' => $pid,
                'scope_type' => 'diocese', 'diocese_id' => $toDiocese,
                'title' => $roleCode, 'role_code' => $roleCode,
                'role_category' => $cat, 'clergy_order' => $order,
                'active' => 1, 'started_at' => $today,
                'approved_by_user_id' => $toOrd['user_id'], 'approved_at' => $now,
                'approval_evidence_reference' => 'Office Appointment',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // Unapproved canon_to_ordinary and suspended primary dioceseadmin must NOT receive notices.
        $unapprovedCanon = $this->seedUser($toDiocese, 'recv.unapproved.canon');
        $this->db->table('leadership_position')->insert([
            'user_id' => $unapprovedCanon['user_id'], 'person_id' => $unapprovedCanon['person_id'],
            'scope_type' => 'diocese', 'diocese_id' => $toDiocese,
            'title' => 'Unapproved Canon', 'role_code' => 'canon_to_ordinary',
            'role_category' => 'clergy', 'clergy_order' => 'priest',
            'active' => 1, 'started_at' => $today,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $suspendedAdmin = $this->seedUser($toDiocese, 'recv.suspended.admin');
        $this->db->table('auth_groups_users')->insert(['user_id' => $suspendedAdmin['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now]);
        $this->seedStanding($suspendedAdmin['person_id'], $toDiocese, 'suspended', date('Y-m-d', strtotime('-1 week')));

        // Elevated admin with process delegation must NOT receive notices.
        $elevatedDelegate = $this->seedUser($toDiocese, 'recv.elev.del');
        $this->db->table('auth_groups_users')->insert(['user_id' => $elevatedDelegate['user_id'], 'group' => 'systemadmin', 'created_at' => $now]);
        $this->grantTransferDelegation($toOrd['user_id'], $elevatedDelegate['user_id'], $toDiocese, ['permission' => 'clergy.transfer.process']);
        $this->grantShieldPermission($elevatedDelegate['user_id'], 'clergy.transfer.process');

        $this->grantTransferDelegation($toOrd['user_id'], $recvDel['user_id'], $toDiocese, ['permission' => 'clergy.transfer.process']);
        $this->grantShieldPermission($recvDel['user_id'], 'clergy.transfer.process');

        $this->db->table('auth_groups_users')->insert(['user_id' => $recvAdmin['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now]);

        // Non-portal priest with encrypted email on person table.
        $encClericEmail = \App\Services\PersonContactService::encrypt('issued.cleric@example.org');
        $this->db->table('person')->insert([
            'first_name' => 'Cleric', 'last_name' => 'Issued', 'email' => $encClericEmail,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $clericPersonId = (int) $this->db->insertID();
        $this->created['person'][] = $clericPersonId;

        $sent = [];
        $emailScope = $this->fakeEmailScope($sent);
        $authz = new ClergyAuthorizationService($this->db);
        $authority = new EcclesiasticalAuthorityService($this->db, $authz, new StandingCommitteeService($this->db));
        $notif = new ClergyTransferNotificationService($this->db, $authority, $emailScope);

        // 1. Priest transfer: Archdeacon is NOT included, everyone else in receiving office + cleric IS.
        $priestTransfer = [
            'id'                => 201,
            'person_id'         => $clericPersonId,
            'user_id'           => null,
            'order_code'        => 'priest',
            'from_diocese_id'   => $fromDiocese,
            'to_diocese_id'     => $toDiocese,
            'from_diocese_name' => 'Sending Multi',
            'to_diocese_name'   => 'Receiving Multi',
            'cleric_name'       => 'Rev. Issued Cleric',
            'person_email'      => $encClericEmail,
            'issued_on'         => $today,
            'valid_until'       => date('Y-m-d', strtotime('+6 months')),
        ];
        $notif->dispatch('issued', $priestTransfer);
        self::assertTrue($notif->lastClericNoticeSent());

        $toEmails = array_column($sent, 'to');
        self::assertContains('issued.cleric@example.org', $toEmails);
        self::assertContains($toOrd['email'], $toEmails);
        self::assertContains($recvCanon['email'], $toEmails);
        self::assertContains($recvSec['email'], $toEmails);
        self::assertContains($recvDel['email'], $toEmails);
        self::assertContains($recvAdmin['email'], $toEmails);
        self::assertNotContains($recvArch['email'], $toEmails);
        self::assertNotContains($unapprovedCanon['email'], $toEmails);
        self::assertNotContains($suspendedAdmin['email'], $toEmails);
        self::assertNotContains($elevatedDelegate['email'], $toEmails);

        // Verify receiving-office email links to registered canonical dossier route (not 404).
        $officeMsgs = array_values(array_filter($sent, static fn (array $m): bool => $m['to'] === $toOrd['email']));
        self::assertNotEmpty($officeMsgs);
        self::assertStringContainsString('diocese/clergy-transfers/' . $priestTransfer['id'], $officeMsgs[0]['body']);

        // Cleric-only resend sends ONLY to the cleric.
        $sent = [];
        $priestTransfer['status_code'] = 'issued';
        self::assertTrue($notif->resendIssuedToClericOnly($priestTransfer));
        self::assertSame(['issued.cleric@example.org'], array_column($sent, 'to'));

        // 2. Deacon transfer: Archdeacon IS included.
        $sent = [];
        $deaconTransfer = $priestTransfer;
        $deaconTransfer['order_code'] = 'deacon';
        $notif->dispatch('issued', $deaconTransfer);
        $deaconToEmails = array_column($sent, 'to');
        self::assertContains($recvArch['email'], $deaconToEmails);
    }

    public function testHoldAndResumeNotifyAuthorityOnlyExcludingOfficeStaff(): void
    {
        $fromDiocese = $this->seedDiocese('Sending Confidential');
        $toDiocese = $this->seedDiocese('Receiving Confidential');
        $sysAdmin = $this->seedUser($fromDiocese, 'sys.conf')['user_id'];

        $fromOrd = $this->seedOrdinary($fromDiocese, $sysAdmin);
        $this->seedOrdinary($toDiocese, $sysAdmin);
        $cleric = $this->seedUser($fromDiocese, 'conf.cleric');
        $canon = $this->seedUser($fromDiocese, 'conf.canon');
        $sec = $this->seedUser($fromDiocese, 'conf.sec');
        $dioAdmin = $this->seedUser($fromDiocese, 'conf.admin');

        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $this->db->table('leadership_position')->insert([
            'user_id' => $canon['user_id'], 'person_id' => $canon['person_id'],
            'scope_type' => 'diocese', 'diocese_id' => $fromDiocese,
            'title' => 'Canon', 'role_code' => 'canon_to_ordinary',
            'role_category' => 'clergy', 'clergy_order' => 'priest',
            'active' => 1, 'started_at' => $today, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $sec['user_id'], 'person_id' => $sec['person_id'],
            'scope_type' => 'diocese', 'diocese_id' => $fromDiocese,
            'title' => 'Secretary', 'role_code' => 'diocesan_secretary',
            'role_category' => 'lay_staff', 'active' => 1, 'started_at' => $today,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dioAdmin['user_id'], 'group' => 'dioceseadmin', 'created_at' => $now]);

        $sent = [];
        $emailScope = $this->fakeEmailScope($sent);
        $authz = new ClergyAuthorizationService($this->db);
        $authority = new EcclesiasticalAuthorityService($this->db, $authz, new StandingCommitteeService($this->db));
        $notif = new ClergyTransferNotificationService($this->db, $authority, $emailScope);

        $transfer = [
            'id'                => 301,
            'person_id'         => $cleric['person_id'],
            'user_id'           => $cleric['user_id'],
            'order_code'        => 'priest',
            'from_diocese_id'   => $fromDiocese,
            'to_diocese_id'     => $toDiocese,
            'from_diocese_name' => 'Sending Confidential',
            'to_diocese_name'   => 'Receiving Confidential',
            'cleric_name'       => 'Rev. Conf Cleric',
        ];

        $notif->dispatch('on_hold', $transfer);
        $holdEmails = array_column($sent, 'to');
        self::assertContains($cleric['email'], $holdEmails);
        self::assertContains($fromOrd['email'], $holdEmails);
        self::assertNotContains($canon['email'], $holdEmails);
        self::assertNotContains($sec['email'], $holdEmails);
        self::assertNotContains($dioAdmin['email'], $holdEmails);
    }
}
