<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Services\RegistrationNotificationThrottle;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * MySQL-only atomicity coverage for the registration-notification throttle.
 * The flood caps guard against scripted concurrent signup waves, so the
 * acquisition must serialize across connections: interleaved acquirers on
 * the same key and window must receive distinct, gapless positions and no
 * update may be lost. SQLite cannot exercise cross-connection InnoDB row
 * locking, so this invariant is pinned here.
 *
 * @internal
 */
final class RegistrationNotificationThrottleConcurrencyMySqlTest extends CIUnitTestCase
{
    private ?BaseConnection $connA = null;
    private ?BaseConnection $connB = null;

    protected function tearDown(): void
    {
        foreach (['connA', 'connB'] as $property) {
            if ($this->{$property} instanceof BaseConnection) {
                try {
                    $this->{$property}->table('registration_notification_throttle')
                        ->whereIn('throttle_key', ['oversight:concurrency', 'consult:concurrency'])
                        ->delete();
                } catch (\Throwable) {
                    // Cleanup is best-effort; assertions already reported any failure.
                }
                $this->{$property}->close();
                $this->{$property} = null;
            }
        }

        parent::tearDown();
    }

    public function testInterleavedAcquirersReceiveDistinctGaplessPositions(): void
    {
        [$connA, $connB] = $this->connections();

        $throttleA = new RegistrationNotificationThrottle($connA);
        $throttleB = new RegistrationNotificationThrottle($connB);
        $bucket = (int) floor(time() / 21600);

        $positions = [];
        for ($i = 0; $i < 12; $i++) {
            $positions[] = ($i % 2 === 0 ? $throttleA : $throttleB)->acquire('oversight:concurrency', $bucket);
        }

        sort($positions);
        $this->assertSame(range(1, 12), $positions, 'Every interleaved acquisition must yield a distinct, gapless position — no lost updates.');

        $row = $connA->table('registration_notification_throttle')
            ->where('throttle_key', 'oversight:concurrency')
            ->get()
            ->getRowArray();
        $this->assertNotNull($row);
        $this->assertSame(12, (int) $row['slot_count'], 'The persisted counter must reflect every acquisition exactly once.');
    }

    public function testWindowRolloverAcrossConnectionsResetsAtomically(): void
    {
        [$connA, $connB] = $this->connections();

        $throttleA = new RegistrationNotificationThrottle($connA);
        $throttleB = new RegistrationNotificationThrottle($connB);
        $bucket = (int) floor(time() / 21600);

        $this->assertSame(1, $throttleA->acquire('consult:concurrency', $bucket));
        $this->assertSame(2, $throttleB->acquire('consult:concurrency', $bucket));

        // The next window resets the position even when the first acquirer
        // in that window is a different connection.
        $this->assertSame(1, $throttleB->acquire('consult:concurrency', $bucket + 1));
        $this->assertSame(2, $throttleA->acquire('consult:concurrency', $bucket + 1));

        $rows = $connA->table('registration_notification_throttle')
            ->where('throttle_key', 'consult:concurrency')
            ->get()
            ->getResultArray();
        $this->assertCount(1, $rows, 'Window rollover must overwrite the stable row, never accumulate rows per window.');
    }

    /**
     * @return array{0: BaseConnection, 1: BaseConnection}
     */
    private function connections(): array
    {
        if (! $this->connA instanceof BaseConnection) {
            $this->connA = Database::connect('tests', false);
            $this->connB = Database::connect('tests', false);
        }

        if ($this->connA->DBDriver !== 'MySQLi'
            || ! $this->connA->tableExists('registration_notification_throttle')) {
            $this->markTestSkipped('Notification throttle concurrency test requires the migrated MySQL fixture.');
        }

        return [$this->connA, $this->connB];
    }
}
