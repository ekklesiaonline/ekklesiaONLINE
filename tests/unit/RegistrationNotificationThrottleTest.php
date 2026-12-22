<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RegistrationNotificationThrottle;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\Database\CanonicalTestSchema;

/**
 * Functional coverage for the atomic notification throttle on the SQLite
 * portable path. Cross-connection atomicity on InnoDB is pinned separately
 * by RegistrationNotificationThrottleConcurrencyMySqlTest.
 *
 * @internal
 */
final class RegistrationNotificationThrottleTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        CanonicalTestSchema::ensure($this->db);
        CanonicalTestSchema::reset($this->db, 'registration_notification_throttle');
    }

    public function testPositionsIncreaseStrictlyWithinOneWindow(): void
    {
        $throttle = new RegistrationNotificationThrottle($this->db);

        $this->assertSame(1, $throttle->acquire('oversight:42', 1000));
        $this->assertSame(2, $throttle->acquire('oversight:42', 1000));
        $this->assertSame(3, $throttle->acquire('oversight:42', 1000));
    }

    public function testWindowRolloverRestartsAtOneWithoutAccumulatingRows(): void
    {
        $throttle = new RegistrationNotificationThrottle($this->db);

        $this->assertSame(1, $throttle->acquire('oversight:42', 1000));
        $this->assertSame(2, $throttle->acquire('oversight:42', 1000));

        // A new window resets the position — and rewrites the same stable
        // row instead of accumulating one row per window.
        $this->assertSame(1, $throttle->acquire('oversight:42', 1001));

        $rows = $this->db->table('registration_notification_throttle')
            ->where('throttle_key', 'oversight:42')
            ->get()
            ->getResultArray();
        $this->assertCount(1, $rows, 'Window rollover must overwrite the stable row in place.');
        $this->assertSame('1001', (string) $rows[0]['bucket']);
        $this->assertSame('1', (string) $rows[0]['slot_count']);
    }

    public function testKeysAreIsolatedFromEachOther(): void
    {
        $throttle = new RegistrationNotificationThrottle($this->db);

        $this->assertSame(1, $throttle->acquire('oversight:42', 1000));
        $this->assertSame(1, $throttle->acquire('oversight:43', 1000));
        $this->assertSame(1, $throttle->acquire('consult:42', 1000));
        $this->assertSame(2, $throttle->acquire('oversight:42', 1000));
    }

    public function testStaleBucketNeverErasesActiveWindow(): void
    {
        $throttle = new RegistrationNotificationThrottle($this->db);

        // Interleave N, N+1, N, N+1 — the delayed write from the old window
        // must not reset the counter the new window has already claimed.
        $this->assertSame(1, $throttle->acquire('oversight:42', 1000));
        $this->assertSame(1, $throttle->acquire('oversight:42', 1001));

        // Straggler from the old window: the row stays in bucket 1001.
        $throttle->acquire('oversight:42', 1000);
        $row = $this->db->table('registration_notification_throttle')
            ->where('throttle_key', 'oversight:42')
            ->get()
            ->getRowArray();
        $this->assertSame('1001', (string) $row['bucket'], 'A stale bucket must never move the row backwards.');

        // The next legitimate acquisition in the active window continues the
        // count instead of restarting at slot one.
        $this->assertSame(2, $throttle->acquire('oversight:42', 1001));
    }
}
