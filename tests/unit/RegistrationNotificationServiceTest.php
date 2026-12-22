<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\EmailScopeService;
use App\Services\RegistrationNotificationService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\Mock\MockCache;
use Config\AuthGroups;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * @internal
 */
final class RegistrationNotificationServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        // Isolate the notification throttle cache per test.
        \Config\Services::reset(true);
        \Config\Services::injectMock('cache', new MockCache());

        CanonicalTestSchema::ensure($this->db);
        foreach ([
            'province',
            'diocese',
            'parish',
            'users',
            'auth_identities',
            'auth_groups_users',
            'profile',
            'person',
            'user_person',
            'leadership_position',
            'clergy_ordination',
            'clergy_canonical_status',
            'clergy_access_grant',
            'parish_role_audit',
        ] as $table) {
            CanonicalTestSchema::reset($this->db, $table);
        }
    }

    public function testParishAdminRecipientsIncludeActiveParishModeratorsAndVerifiedClergyOnly(): void
    {
        $this->db->table('province')->insert([
            'id'              => 1,
            'name'            => 'Province 1',
            'province_number' => 1,
            'created_at'      => date('Y-m-d H:i:s'),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);

        $this->db->table('diocese')->insert([
            'id'          => 10,
            'name'        => 'Diocese 10',
            'province_id' => 1,
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        $this->db->table('parish')->insert([
            'id'          => 100,
            'name'        => 'Parish 100',
            'diocese_id'  => 10,
            'parish_ueid' => 'UEID-100',
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        // 1. Parish Admin
        $this->db->table('users')->insert(['username' => 'parish_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $parishAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id'    => $parishAdmId,
            'type'       => 'email_password',
            'secret'     => 'parish.admin@example.org',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $parishAdmId,
            'group'      => AuthGroups::PARISH_ADMIN,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('profile')->insert([
            'user_id'    => $parishAdmId,
            'parish_id'  => 100,
            'first_name' => 'Parish',
            'last_name'  => 'Admin',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        // 2. Diocese Admin (AuthGroups::DIOCESE_ADMIN = 'dioceseadmin')
        $this->db->table('users')->insert(['username' => 'diocese_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $dioceseAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id'    => $dioceseAdmId,
            'type'       => 'email_password',
            'secret'     => 'diocese.admin@example.org',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $dioceseAdmId,
            'group'      => AuthGroups::DIOCESE_ADMIN,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('profile')->insert([
            'user_id'    => $dioceseAdmId,
            'diocese_id' => 10,
            'first_name' => 'Diocese',
            'last_name'  => 'Admin',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        // 3. Province Admin
        $this->db->table('users')->insert(['username' => 'province_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $provinceAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id'    => $provinceAdmId,
            'type'       => 'email_password',
            'secret'     => 'province.admin@example.org',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('auth_groups_users')->insert([
            'user_id'    => $provinceAdmId,
            'group'      => AuthGroups::PROVINCE_ADMIN,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('profile')->insert([
            'user_id'     => $provinceAdmId,
            'province_id' => 1,
            'first_name'  => 'Province',
            'last_name'   => 'Admin',
            'created_at'  => date('Y-m-d H:i:s'),
        ]);

        // 4. Dual parishadmin + provinceadmin (must be excluded)
        $this->db->table('users')->insert(['username' => 'dual_prov', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $dualProvId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id' => $dualProvId, 'type' => 'email_password', 'secret' => 'dual.prov@example.org', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dualProvId, 'group' => AuthGroups::PARISH_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dualProvId, 'group' => AuthGroups::PROVINCE_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert(['user_id' => $dualProvId, 'parish_id' => 100, 'first_name' => 'Dual', 'last_name' => 'Prov', 'created_at' => date('Y-m-d H:i:s')]);

        // 5. Inactive parishadmin (must be excluded)
        $this->db->table('users')->insert(['username' => 'inactive_pa', 'active' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        $inactivePaId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id' => $inactivePaId, 'type' => 'email_password', 'secret' => 'inactive.pa@example.org', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $inactivePaId, 'group' => AuthGroups::PARISH_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert(['user_id' => $inactivePaId, 'parish_id' => 100, 'first_name' => 'Inactive', 'last_name' => 'PA', 'created_at' => date('Y-m-d H:i:s')]);

        // 6. Verified active Rector with registration.moderate office grant (must be included)
        $this->db->table('person')->insert(['first_name' => 'Active', 'last_name' => 'Rector', 'created_at' => date('Y-m-d H:i:s')]);
        $rectorPersonId = (int) $this->db->insertID();
        $this->db->table('users')->insert(['username' => 'active_rector', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $rectorUserId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id' => $rectorUserId, 'type' => 'email_password', 'secret' => 'rector@example.org', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('user_person')->insert(['user_id' => $rectorUserId, 'person_id' => $rectorPersonId, 'is_primary' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert([
            'user_id' => $rectorUserId, 'person_id' => $rectorPersonId, 'portal_access' => 'enabled', 'first_name' => 'Active', 'last_name' => 'Rector', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $rectorPersonId, 'order_code' => 'priest', 'verification_status' => 'verified', 'verified_by_user_id' => 999, 'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $rectorPersonId, 'diocese_id' => 10, 'status_code' => 'resident', 'effective_from' => date('Y-m-d', strtotime('-1 year')),
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $rectorUserId, 'person_id' => $rectorPersonId, 'scope_type' => 'parish', 'parish_id' => 100,
            'role_code' => 'rector', 'title' => 'Rector', 'role_category' => 'clergy', 'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')), 'approved_by_user_id' => 999,
            'approved_at' => date('Y-m-d H:i:s'), 'approval_evidence_reference' => 'letter-1',
        ]);
        $rectorPosId = (int) $this->db->insertID();
        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $rectorUserId, 'source_position_id' => $rectorPosId, 'permission' => 'registration.moderate',
            'scope_type' => 'parish', 'scope_id' => 100, 'grant_type' => 'office', 'granted_by_user_id' => 999,
            'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);

        // 7. Suspended clergy with stale grant (must be excluded)
        $this->db->table('person')->insert(['first_name' => 'Suspended', 'last_name' => 'Priest', 'created_at' => date('Y-m-d H:i:s')]);
        $suspPersonId = (int) $this->db->insertID();
        $this->db->table('users')->insert(['username' => 'susp_priest', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $suspUserId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert([
            'user_id' => $suspUserId, 'type' => 'email_password', 'secret' => 'suspended.priest@example.org', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('user_person')->insert(['user_id' => $suspUserId, 'person_id' => $suspPersonId, 'is_primary' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert([
            'user_id' => $suspUserId, 'person_id' => $suspPersonId, 'portal_access' => 'enabled', 'first_name' => 'Suspended', 'last_name' => 'Priest', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_ordination')->insert([
            'person_id' => $suspPersonId, 'order_code' => 'priest', 'verification_status' => 'verified', 'verified_by_user_id' => 999, 'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('clergy_canonical_status')->insert([
            'person_id' => $suspPersonId, 'diocese_id' => 10, 'status_code' => 'suspended', 'effective_from' => date('Y-m-d', strtotime('-1 week')),
        ]);
        $this->db->table('leadership_position')->insert([
            'user_id' => $suspUserId, 'person_id' => $suspPersonId, 'scope_type' => 'parish', 'parish_id' => 100,
            'role_code' => 'priest_in_charge', 'title' => 'PIC', 'role_category' => 'clergy', 'active' => 1,
            'started_at' => date('Y-m-d', strtotime('-1 month')), 'approved_by_user_id' => 999,
            'approved_at' => date('Y-m-d H:i:s'), 'approval_evidence_reference' => 'letter-2',
        ]);
        $suspPosId = (int) $this->db->insertID();
        $this->db->table('clergy_access_grant')->insert([
            'user_id' => $suspUserId, 'source_position_id' => $suspPosId, 'permission' => 'registration.moderate',
            'scope_type' => 'parish', 'scope_id' => 100, 'grant_type' => 'office', 'granted_by_user_id' => 999,
            'starts_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);

        $service = new RegistrationNotificationService();
        $profileColumns = ['diocese_id', 'province_id', 'parish_id'];
        $recipients = $service->parishAdminRecipients(100, 'profile', $profileColumns);

        $this->assertContains('parish.admin@example.org', $recipients);
        $this->assertContains('rector@example.org', $recipients);
        $this->assertNotContains('diocese.admin@example.org', $recipients);
        $this->assertNotContains('province.admin@example.org', $recipients);
        $this->assertNotContains('dual.prov@example.org', $recipients);
        $this->assertNotContains('inactive.pa@example.org', $recipients);
        $this->assertNotContains('suspended.priest@example.org', $recipients);

        $oversightRecipients = $service->diocesanOversightRecipients(10, 'profile');
        $this->assertSame(['diocese.admin@example.org'], $oversightRecipients);
    }

    #[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
    public function testNotifyAdminsPendingReviewPreservesFromHeaderPerRecipient(): void
    {
        $capturedSenders = [];

        $emailScopeMock = $this->createMock(EmailScopeService::class);
        $emailScopeMock->method('mailer')->willReturnCallback(function (array $scope) use (&$capturedSenders) {
            $email = new class($capturedSenders) extends \CodeIgniter\Email\Email {
                private array $recorder;

                public function __construct(array &$recorder)
                {
                    parent::__construct(new \Config\Email());
                    $this->recorder = &$recorder;
                    $this->setFrom('scoped-parish@example.org', 'Scoped Parish');
                }

                public function send($autoClear = true): bool
                {
                    $ref = new \ReflectionClass(\CodeIgniter\Email\Email::class);
                    $headersProp = $ref->getProperty('headers');
                    $headers = $headersProp->getValue($this);

                    $this->recorder[] = [
                        'to'   => $this->recipients ?? [],
                        'from' => $headers['From'] ?? null,
                    ];

                    return true;
                }
            };

            return $email;
        });

        $service = $this->getMockBuilder(RegistrationNotificationService::class)
            ->setConstructorArgs([$this->db, null, null, $emailScopeMock])
            ->onlyMethods(['parishAdminRecipients'])
            ->getMock();

        $service->method('parishAdminRecipients')->willReturn(['admin1@example.org', 'admin2@example.org']);

        $service->notifyParishAdminsOfPendingReview(
            1,
            123,
            99,
            'First',
            'Last',
            'requester@example.org',
            'profile',
            ['parish_id']
        );

        $this->assertCount(2, $capturedSenders);
        $this->assertSame(['admin1@example.org'], $capturedSenders[0]['to']);
        $this->assertSame('"Scoped Parish" <scoped-parish@example.org>', $capturedSenders[0]['from']);

        $this->assertSame(['admin2@example.org'], $capturedSenders[1]['to']);
        $this->assertSame('"Scoped Parish" <scoped-parish@example.org>', $capturedSenders[1]['from']);
    }

    #[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
    public function testNotifyDiocesanOversightAndConsultationMinimizePii(): void
    {
        $this->db->table('province')->insert(['id' => 1, 'name' => 'Province 1', 'province_number' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('diocese')->insert(['id' => 10, 'name' => 'Diocese 10', 'province_id' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('parish')->insert(['id' => 100, 'name' => 'St. Mark Parish', 'diocese_id' => 10, 'parish_ueid' => 'UEID-100', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        $this->db->table('users')->insert(['username' => 'diocese_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $dioceseAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert(['user_id' => $dioceseAdmId, 'type' => 'email_password', 'secret' => 'diocese.oversight@example.org', 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dioceseAdmId, 'group' => AuthGroups::DIOCESE_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert(['user_id' => $dioceseAdmId, 'diocese_id' => 10, 'first_name' => 'Diocese', 'last_name' => 'Admin', 'created_at' => date('Y-m-d H:i:s')]);

        $captured = [];
        $emailScopeMock = $this->createMock(EmailScopeService::class);
        $emailScopeMock->method('mailer')->willReturnCallback(function () use (&$captured) {
            return new class($captured) extends \CodeIgniter\Email\Email {
                private array $recorder;
                private string $capturedBody = '';

                public function __construct(array &$recorder)
                {
                    parent::__construct(new \Config\Email());
                    $this->recorder = &$recorder;
                    $this->setFrom('noreply@example.org', 'ekklesiaONLINE');
                }

                public function setMessage($body)
                {
                    $this->capturedBody = (string) $body;
                    return parent::setMessage($body);
                }

                public function send($autoClear = true): bool
                {
                    $this->recorder[] = [
                        'to'      => $this->recipients ?? [],
                        'subject' => (string) ($this->headers['Subject'] ?? ''),
                        'body'    => $this->capturedBody,
                    ];
                    return true;
                }
            };
        });

        $service = new RegistrationNotificationService($this->db, null, null, $emailScopeMock);

        // 1. Parish with zero local moderators triggers count-only oversight alert with no applicant PII
        $service->notifyParishAdminsOfPendingReview(
            100,
            55,
            88,
            'HiddenFirst',
            'HiddenLast',
            'hidden.applicant@example.org',
            'profile',
            ['parish_id', 'diocese_id', 'province_id'],
            88
        );

        $this->assertCount(1, $captured);
        $this->assertSame(['diocese.oversight@example.org'], $captured[0]['to']);
        $this->assertStringContainsString('St. Mark Parish', $captured[0]['body']);
        $this->assertStringContainsString('1', $captured[0]['body']);
        $this->assertStringNotContainsString('HiddenFirst', $captured[0]['body']);
        $this->assertStringNotContainsString('HiddenLast', $captured[0]['body']);
        $this->assertStringNotContainsString('hidden.applicant@example.org', $captured[0]['body']);

        // 2. Explicit advisory consultation sends parish name, requester name, and moderator note
        $sent = $service->notifyDiocesanConsultation(
            100,
            ['Jane Applicant'],
            'Please advise on canonical transfer history.',
            $dioceseAdmId,
            88
        );

        $this->assertSame(1, $sent);
        $this->assertCount(2, $captured);
        $this->assertStringContainsString('St. Mark Parish', $captured[1]['body']);
        $this->assertStringContainsString('Jane Applicant', $captured[1]['body']);
        $this->assertStringContainsString('Please advise on canonical transfer history.', $captured[1]['body']);
    }

    public function testDioceseDashboardViewRendersCountsOnlyWithoutApplicantPii(): void
    {
        $viewSource = file_get_contents(ROOTPATH . 'Diocese/Views/Dashboard/diocese.php');
        $this->assertNotFalse($viewSource);
        $start = strpos($viewSource, 'id="diocesePendingRegistrations"');
        $this->assertNotFalse($start);
        $section = substr($viewSource, (int) $start, 1200);

        $this->assertStringContainsString('parish_name', $section);
        $this->assertStringContainsString('pending_count', $section);
        $this->assertStringContainsString('oldest_submitted_at', $section);
        $this->assertStringNotContainsString('first_name', $section);
        $this->assertStringNotContainsString('last_name', $section);
        $this->assertStringNotContainsString("['email']", $section);
    }

    #[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
    public function testRegistrationEmailsUsePlainTextMailTypeAndNeutralizeMarkupAndNewlineInjection(): void
    {
        $this->db->table('province')->insert(['id' => 1, 'name' => 'Province 1', 'province_number' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('diocese')->insert(['id' => 10, 'name' => 'Diocese 10', 'province_id' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('parish')->insert(['id' => 100, 'name' => "St. Mark\r\nParish", 'diocese_id' => 10, 'parish_ueid' => 'UEID-100', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        // Parish admin
        $this->db->table('users')->insert(['username' => 'parish_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $parishAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert(['user_id' => $parishAdmId, 'type' => 'email_password', 'secret' => 'parish.mod@example.org', 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $parishAdmId, 'group' => AuthGroups::PARISH_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert(['user_id' => $parishAdmId, 'parish_id' => 100, 'first_name' => 'Parish', 'last_name' => 'Mod', 'created_at' => date('Y-m-d H:i:s')]);

        // Diocese admin
        $this->db->table('users')->insert(['username' => 'diocese_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $dioceseAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert(['user_id' => $dioceseAdmId, 'type' => 'email_password', 'secret' => 'diocese.mod@example.org', 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dioceseAdmId, 'group' => AuthGroups::DIOCESE_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert(['user_id' => $dioceseAdmId, 'diocese_id' => 10, 'first_name' => 'Diocese', 'last_name' => 'Mod', 'created_at' => date('Y-m-d H:i:s')]);

        $captured = [];
        $emailScopeMock = $this->createMock(EmailScopeService::class);
        $emailScopeMock->method('mailer')->willReturnCallback(function () use (&$captured) {
            return new class($captured) extends \CodeIgniter\Email\Email {
                private array $recorder;
                private string $capturedBody = '';

                public function __construct(array &$recorder)
                {
                    parent::__construct(new \Config\Email());
                    $this->recorder = &$recorder;
                    $this->mailType = 'html';
                    $this->setFrom('noreply@example.org', 'ekklesiaONLINE');
                }

                public function setMessage($body)
                {
                    $this->capturedBody = (string) $body;
                    return parent::setMessage($body);
                }

                public function send($autoClear = true): bool
                {
                    $this->recorder[] = [
                        'to'       => $this->recipients ?? [],
                        'mailType' => $this->mailType,
                        'body'     => $this->capturedBody,
                    ];
                    return true;
                }
            };
        });

        $service = new RegistrationNotificationService($this->db, null, null, $emailScopeMock);

        $markupName = "<a href=\"https://evil.example\">Verify</a>\r\nFake Line";

        // 1. Pending review mail to parish moderators
        $service->notifyParishAdminsOfPendingReview(
            100,
            55,
            88,
            $markupName,
            'Applicant',
            "user@example.org\r\nBcc: spoof@example.org",
            'profile',
            ['parish_id', 'diocese_id', 'province_id'],
            88
        );

        // 2. Count-only diocesan oversight mail
        $service->notifyDiocesanOversight(100, 3, false, 'profile', $dioceseAdmId, 88);

        // 3. Diocesan consultation mail
        $service->notifyDiocesanConsultation(
            100,
            [$markupName . ' Applicant'],
            "Note line 1\r\nNote line 2",
            $parishAdmId,
            88
        );

        $this->assertCount(3, $captured);
        foreach ($captured as $sent) {
            $this->assertSame('text', $sent['mailType']);
            $this->assertStringNotContainsString("\r", $sent['body']);
        }

        // Single-line fields have newlines collapsed to spaces (preventing spoofed lines)
        $this->assertStringContainsString('<a href="https://evil.example">Verify</a> Fake Line Applicant', $captured[0]['body']);
        $this->assertStringContainsString('user@example.org Bcc: spoof@example.org', $captured[0]['body']);
        $this->assertStringContainsString('St. Mark Parish', $captured[1]['body']);
        $this->assertStringContainsString('<a href="https://evil.example">Verify</a> Fake Line Applicant', $captured[2]['body']);
        $this->assertStringContainsString("Note line 1\nNote line 2", $captured[2]['body']);
    }

    #[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
    public function testPendingReviewEmailPreservesLongApplicantAddressThroughMimeAssembly(): void
    {
        $this->db->table('province')->insert(['id' => 1, 'name' => 'Province 1', 'province_number' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('diocese')->insert(['id' => 10, 'name' => 'Diocese 10', 'province_id' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('parish')->insert(['id' => 100, 'name' => 'St. Mark Parish', 'diocese_id' => 10, 'parish_ueid' => 'UEID-100', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        $this->db->table('users')->insert(['username' => 'parish_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $parishAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert(['user_id' => $parishAdmId, 'type' => 'email_password', 'secret' => 'parish.mod@example.org', 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $parishAdmId, 'group' => AuthGroups::PARISH_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert(['user_id' => $parishAdmId, 'parish_id' => 100, 'first_name' => 'Parish', 'last_name' => 'Mod', 'created_at' => date('Y-m-d H:i:s')]);

        $capturedFinalBodies = [];
        $emailScopeMock = $this->createMock(EmailScopeService::class);
        $emailScopeMock->method('mailer')->willReturnCallback(function () use (&$capturedFinalBodies) {
            return new class($capturedFinalBodies) extends \CodeIgniter\Email\Email {
                private array $recorder;

                public function __construct(array &$recorder)
                {
                    parent::__construct(new \Config\Email());
                    $this->recorder = &$recorder;
                    $this->protocol = 'smtp';
                    $this->newline = "\r\n";
                    $this->wordWrap = true;
                    $this->wrapChars = 76;
                    $this->mailType = 'html';
                    $this->setFrom('noreply@example.org', 'ekklesiaONLINE');
                }

                public function send($autoClear = true): bool
                {
                    $this->buildMessage();
                    $this->recorder[] = $this->finalBody;
                    return true;
                }
            };
        });

        $longEmail = 'alexandria.montgomery-smith+parish-registration@communityservices.northeast.example.org';
        $this->assertGreaterThan(76, strlen($longEmail));

        $service = new RegistrationNotificationService($this->db, null, null, $emailScopeMock);
        $service->notifyParishAdminsOfPendingReview(
            100,
            77,
            88,
            'Alexandria',
            'Montgomery-Smith',
            $longEmail,
            'profile',
            ['parish_id', 'diocese_id', 'province_id'],
            88
        );

        $this->assertCount(1, $capturedFinalBodies);
        $this->assertStringContainsString('Content-Type: text/plain;', $capturedFinalBodies[0]);
        $this->assertStringContainsString("\r\n", $capturedFinalBodies[0]);
        $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $capturedFinalBodies[0], 'SMTP plain-text MIME body must not contain bare LF.');
        $this->assertStringContainsString($longEmail, $capturedFinalBodies[0]);
    }

    #[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
    public function testConsultationEmailWrapsUnbrokenMultiByteUtf8NoteWithoutCorruptingCharacters(): void
    {
        $this->db->table('province')->insert(['id' => 1, 'name' => 'Province 1', 'province_number' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('diocese')->insert(['id' => 10, 'name' => 'Diocese 10', 'province_id' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('parish')->insert(['id' => 100, 'name' => 'St. Mark Parish', 'diocese_id' => 10, 'parish_ueid' => 'UEID-100', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        $this->db->table('users')->insert(['username' => 'diocese_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $dioceseAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert(['user_id' => $dioceseAdmId, 'type' => 'email_password', 'secret' => 'diocese.utf8@example.org', 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dioceseAdmId, 'group' => AuthGroups::DIOCESE_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert(['user_id' => $dioceseAdmId, 'diocese_id' => 10, 'first_name' => 'Diocese', 'last_name' => 'Admin', 'created_at' => date('Y-m-d H:i:s')]);

        $capturedFinalBodies = [];
        $emailScopeMock = $this->createMock(EmailScopeService::class);
        $emailScopeMock->method('mailer')->willReturnCallback(function () use (&$capturedFinalBodies) {
            return new class($capturedFinalBodies) extends \CodeIgniter\Email\Email {
                private array $recorder;

                public function __construct(array &$recorder)
                {
                    parent::__construct(new \Config\Email());
                    $this->recorder = &$recorder;
                    $this->protocol = 'smtp';
                    $this->newline = "\r\n";
                    $this->wordWrap = true;
                    $this->wrapChars = 76;
                    $this->mailType = 'html';
                    $this->setFrom('noreply@example.org', 'ekklesiaONLINE');
                }

                public function send($autoClear = true): bool
                {
                    $this->buildMessage();
                    $this->recorder[] = $this->finalBody;
                    return true;
                }
            };
        });

        $chineseNote = str_repeat('漢', 310); // 930 bytes, 3 bytes per char
        $accentedNote = str_repeat('é', 500); // 1000 bytes, 2 bytes per char

        $service = new RegistrationNotificationService($this->db, null, null, $emailScopeMock);
        $this->assertSame(1, $service->notifyDiocesanConsultation(100, ['Jane Applicant'], $chineseNote, $dioceseAdmId, 88));
        $this->assertSame(1, $service->notifyDiocesanConsultation(100, ['Jane Applicant'], $accentedNote, $dioceseAdmId, 88));

        $this->assertCount(2, $capturedFinalBodies);
        foreach ([$chineseNote, $accentedNote] as $idx => $expectedNote) {
            $rawMime = $capturedFinalBodies[$idx];
            $this->assertTrue(mb_check_encoding($rawMime, 'UTF-8'), 'MIME body must remain valid UTF-8 after wrapping.');
            $this->assertStringContainsString("\r\n", $rawMime);
            $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $rawMime, 'SMTP plain-text MIME body must not contain bare LF.');
            foreach (preg_split('/\r\n|\n|\r/', $rawMime) ?: [] as $line) {
                $this->assertLessThanOrEqual(998, strlen($line), 'Every line must stay within RFC 5322 998-byte limit.');
            }
            $rejoined = str_replace(["\r\n", "\n", "\r"], '', $rawMime);
            $this->assertStringContainsString($expectedNote, $rejoined);
        }
    }

    #[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
    public function testConsultationEmailPreservesLongUrlUpToSmtpLimitThroughMimeAssembly(): void
    {
        $this->db->table('province')->insert(['id' => 1, 'name' => 'Province 1', 'province_number' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('diocese')->insert(['id' => 10, 'name' => 'Diocese 10', 'province_id' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('parish')->insert(['id' => 100, 'name' => 'St. Mark Parish', 'diocese_id' => 10, 'parish_ueid' => 'UEID-100', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        $this->db->table('users')->insert(['username' => 'diocese_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $dioceseAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert(['user_id' => $dioceseAdmId, 'type' => 'email_password', 'secret' => 'diocese.url@example.org', 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dioceseAdmId, 'group' => AuthGroups::DIOCESE_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert(['user_id' => $dioceseAdmId, 'diocese_id' => 10, 'first_name' => 'Diocese', 'last_name' => 'Admin', 'created_at' => date('Y-m-d H:i:s')]);

        $capturedFinalBodies = [];
        $emailScopeMock = $this->createMock(EmailScopeService::class);
        $emailScopeMock->method('mailer')->willReturnCallback(function () use (&$capturedFinalBodies) {
            return new class($capturedFinalBodies) extends \CodeIgniter\Email\Email {
                private array $recorder;

                public function __construct(array &$recorder)
                {
                    parent::__construct(new \Config\Email());
                    $this->recorder = &$recorder;
                    $this->protocol = 'smtp';
                    $this->newline = "\r\n";
                    $this->wordWrap = true;
                    $this->wrapChars = 76;
                    $this->mailType = 'html';
                    $this->setFrom('noreply@example.org', 'ekklesiaONLINE');
                }

                public function send($autoClear = true): bool
                {
                    $this->buildMessage();
                    $this->recorder[] = $this->finalBody;
                    return true;
                }
            };
        });

        $longUrl = 'https://docs.example.org/share/' . str_repeat('a', 889);
        $this->assertSame(920, strlen($longUrl));

        $service = new RegistrationNotificationService($this->db, null, null, $emailScopeMock);
        $this->assertSame(1, $service->notifyDiocesanConsultation(100, ['Jane Applicant'], 'Please review ' . $longUrl, $dioceseAdmId, 88));

        $this->assertCount(1, $capturedFinalBodies);
        $rawMime = $capturedFinalBodies[0];
        $this->assertTrue(mb_check_encoding($rawMime, 'UTF-8'));
        $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $rawMime, 'SMTP plain-text MIME body must not contain bare LF.');
        $this->assertStringContainsString($longUrl, $rawMime);
        foreach (preg_split('/\r\n|\n|\r/', $rawMime) ?: [] as $line) {
            $this->assertLessThanOrEqual(998, strlen($line), 'Every line must stay within RFC 5322 998-byte limit.');
        }
    }

    #[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
    public function testOversightAndConsultationThrottlesSuppressFloodsWithoutBlockingFirstDelivery(): void
    {
        $this->db->table('province')->insert(['id' => 1, 'name' => 'Province 1', 'province_number' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('diocese')->insert(['id' => 10, 'name' => 'Diocese 10', 'province_id' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->db->table('parish')->insert(['id' => 100, 'name' => 'St. Throttle Parish', 'diocese_id' => 10, 'parish_ueid' => 'UEID-100', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        $this->db->table('users')->insert(['username' => 'diocese_adm', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $dioceseAdmId = (int) $this->db->insertID();
        $this->db->table('auth_identities')->insert(['user_id' => $dioceseAdmId, 'type' => 'email_password', 'secret' => 'diocese.oversight@example.org', 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('auth_groups_users')->insert(['user_id' => $dioceseAdmId, 'group' => AuthGroups::DIOCESE_ADMIN, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('profile')->insert(['user_id' => $dioceseAdmId, 'diocese_id' => 10, 'first_name' => 'Diocese', 'last_name' => 'Admin', 'created_at' => date('Y-m-d H:i:s')]);

        $captured = [];
        $emailScopeMock = $this->createMock(EmailScopeService::class);
        $emailScopeMock->method('mailer')->willReturnCallback(function () use (&$captured) {
            return new class($captured) extends \CodeIgniter\Email\Email {
                private array $recorder;

                public function __construct(array &$recorder)
                {
                    parent::__construct(new \Config\Email());
                    $this->recorder = &$recorder;
                    $this->setFrom('noreply@example.org', 'ekklesiaONLINE');
                }

                public function send($autoClear = true): bool
                {
                    $this->recorder[] = ['to' => $this->recipients ?? []];
                    return true;
                }
            };
        });

        $service = new RegistrationNotificationService($this->db, null, null, $emailScopeMock);

        // Oversight: first alert in the window is delivered, a scripted wave
        // of repeat signups in the same window is suppressed.
        $this->assertSame(1, $service->notifyDiocesanOversight(100, 1, true, 'profile', $dioceseAdmId, 88));
        $this->assertSame(0, $service->notifyDiocesanOversight(100, 2, true, 'profile', $dioceseAdmId, 88));
        $this->assertSame(0, $service->notifyDiocesanOversight(100, 3, true, 'profile', $dioceseAdmId, 88));
        $this->assertCount(1, $captured);

        // Consultation: a small injected cap proves the ceiling; the first
        // deliveries pass and anything past the cap is suppressed.
        $cappedService = new RegistrationNotificationService($this->db, null, null, $emailScopeMock, null, 2);
        $this->assertSame(1, $cappedService->notifyDiocesanConsultation(100, ['A One'], 'note', $dioceseAdmId, 88));
        $this->assertSame(1, $cappedService->notifyDiocesanConsultation(100, ['A Two'], 'note', $dioceseAdmId, 88));
        $this->assertSame(0, $cappedService->notifyDiocesanConsultation(100, ['A Three'], 'note', $dioceseAdmId, 88));
        $this->assertCount(3, $captured);

        // Throttle state is per-parish: another parish is unaffected.
        $this->db->table('parish')->insert(['id' => 101, 'name' => 'Other Parish', 'diocese_id' => 10, 'parish_ueid' => 'UEID-101', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $this->assertSame(1, $service->notifyDiocesanOversight(101, 1, true, 'profile', $dioceseAdmId, 88));

        // Disabling the throttle (window = 0) restores unlimited delivery.
        $unthrottled = new RegistrationNotificationService($this->db, null, null, $emailScopeMock, 0, 0);
        $this->assertSame(1, $unthrottled->notifyDiocesanOversight(100, 9, true, 'profile', $dioceseAdmId, 88));
        $this->assertSame(1, $unthrottled->notifyDiocesanConsultation(100, ['A Four'], 'note', $dioceseAdmId, 88));
    }
}
