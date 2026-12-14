<?php

namespace Tests\Database;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Services;
use Tests\Support\Database\CanonicalTestSchema;
use Tests\Support\Database\SystemSettingsTestHelper;

/**
 * Regression coverage for `php spark system:maintenance`, the canonical CLI
 * for application-level maintenance mode during deployment windows.
 *
 * @internal
 */
final class SystemMaintenanceCommandTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use StreamFilterTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetStreamFilterBuffer();
        Services::reset(true);
        CanonicalTestSchema::ensure($this->db);
        CanonicalTestSchema::reset($this->db, 'system_settings');
        CanonicalTestSchema::reset($this->db, 'audit_log');
        SystemSettingsTestHelper::createSystemSettingsTableAndSeed($this->db);
    }

    protected function tearDown(): void
    {
        Services::reset(true);
        parent::tearDown();
    }

    public function testStatusReportsDisabledModeAndMessage(): void
    {
        command('system:maintenance status');
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('Maintenance mode: disabled', $output);
        $this->assertStringContainsString('Message: The system is under maintenance. Please check back later.', $output);
    }

    public function testOnEnablesMaintenanceAndWritesRedactedAuditRecord(): void
    {
        command('system:maintenance on');
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('Application maintenance mode enabled.', $output);
        $this->assertStringContainsString('Maintenance mode: enabled', $output);
        $this->assertTrue(service('systemSettings')->isMaintenanceMode());

        $setting = $this->db->table('system_settings')
            ->where('setting_key', 'maintenance.enabled')
            ->get()
            ->getRowArray();
        $this->assertSame('1', (string) $setting['setting_value']);
        $this->assertSame('boolean', $setting['data_type']);
        $this->assertSame('system', $setting['category']);

        $audit = $this->db->table('audit_log')
            ->where('action', 'system.maintenance.updated')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();
        $this->assertNotNull($audit);
        $this->assertSame('system_settings', $audit['entity_type']);
        $this->assertStringContainsString('maintenance.enabled', (string) $audit['new_values']);
        $this->assertStringNotContainsString('The system is under maintenance', (string) $audit['new_values']);
    }

    public function testOnWithEqualsMessageStoresTextMessageWithoutAuditingIt(): void
    {
        command('system:maintenance on --message=Scheduled_database_maintenance');

        $message = $this->db->table('system_settings')
            ->where('setting_key', 'maintenance.message')
            ->get()
            ->getRowArray();

        $this->assertSame('Scheduled_database_maintenance', $message['setting_value']);
        $this->assertSame('text', $message['data_type']);
        $this->assertSame('system', $message['category']);
        $this->assertTrue(service('systemSettings')->isMaintenanceMode());

        $audit = $this->db->table('audit_log')
            ->where('action', 'system.maintenance.updated')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('Scheduled_database_maintenance', (string) $audit['old_values']);
        $this->assertStringNotContainsString('Scheduled_database_maintenance', (string) $audit['new_values']);
    }

    public function testOnWithSeparatedMessageStoresTextMessage(): void
    {
        command('system:maintenance on --message "Scheduled maintenance window"');

        $this->assertSame(
            'Scheduled maintenance window',
            service('systemSettings')->getMaintenanceMessage()
        );
    }

    public function testOffDisablesMaintenanceWithoutChangingMessage(): void
    {
        $this->db->table('system_settings')
            ->where('setting_key', 'maintenance.enabled')
            ->update(['setting_value' => '1']);
        $this->db->table('system_settings')
            ->where('setting_key', 'maintenance.message')
            ->update(['setting_value' => 'Custom operator message']);
        Services::reset(true);

        command('system:maintenance off');
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('Application maintenance mode disabled.', $output);
        $this->assertFalse(service('systemSettings')->isMaintenanceMode());
        $this->assertSame('Custom operator message', service('systemSettings')->getMaintenanceMessage());
    }

    public function testBareMessageOptionIsRejectedWithoutMutatingSettings(): void
    {
        command('system:maintenance on --message');
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('--message requires a value.', $output);
        $this->assertFalse(service('systemSettings')->isMaintenanceMode());
    }

    public function testOverlongMessageIsRejectedWithoutMutatingSettings(): void
    {
        command('system:maintenance on --message=' . str_repeat('x', 1001));
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('Maintenance message must not exceed 1000 characters.', $output);
        $this->assertFalse(service('systemSettings')->isMaintenanceMode());
        $this->assertSame(
            'The system is under maintenance. Please check back later.',
            service('systemSettings')->getMaintenanceMessage()
        );
    }

    public function testMessageOptionIsRejectedWhenDisabling(): void
    {
        command('system:maintenance off --message Not_allowed');
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('--message may only be used with: system:maintenance on', $output);
        $this->assertFalse(service('systemSettings')->isMaintenanceMode());
        $this->assertSame(
            'The system is under maintenance. Please check back later.',
            service('systemSettings')->getMaintenanceMessage()
        );
    }

    public function testInvalidModeDoesNotMutateSettings(): void
    {
        command('system:maintenance sideways');
        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('Invalid mode. Use: system:maintenance [status|on|off]', $output);
        $this->assertFalse(service('systemSettings')->isMaintenanceMode());
    }
}
