<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * RegistrationNotificationThrottle
 *
 * Atomic slot acquisition for registration-notification flood caps. Each
 * (key, window bucket) pair hands out strictly increasing positions starting
 * at 1; the caller compares its position against the cap. A position of 1
 * is the first acquisition in the window.
 *
 * Concurrency correctness comes from a single atomic upsert statement on
 * MySQL — InnoDB row-locking inside INSERT ... ON DUPLICATE KEY UPDATE
 * serializes concurrent acquirers, and LAST_INSERT_ID(expr) returns each
 * caller its exact post-increment position in one round trip. A cache-layer
 * read-modify-write (or CI4's increment(), which is unlocked) cannot
 * serialize overlapping requests, so scripted signup waves would multiply
 * the very emails the throttle exists to cap.
 *
 * Rows are stable per key and rewritten in place when the window rolls
 * over, so no expired state accumulates.
 *
 * Buckets advance monotonically: a delayed acquisition carrying an older
 * bucket (a straggler frozen across a window boundary) never rewrites the
 * row, so it cannot erase slots the new window has already claimed. The
 * straggler is reported the current count rather than position 1; in the
 * microscopic boundary-straddle case that can yield at most one extra
 * batch — a legitimate notification — while the counter and the window
 * stay intact.
 *
 * Failure posture is fail-open (position 1 = deliver): flood protection
 * must never break legitimate notification delivery, and a missing table
 * simply means the rollout migration has not run yet.
 */
final class RegistrationNotificationThrottle
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? db_connect();
    }

    /**
     * Acquire the next slot for $key in time bucket $bucket.
     *
     * @return int the caller's position within the window (1 = first); a
     *             position above the caller's cap means the window is
     *             exhausted. Returns 1 (fail-open) when acquisition fails.
     */
    public function acquire(string $key, int $bucket): int
    {
        try {
            if ($this->db->DBDriver === 'MySQLi') {
                return $this->acquireMySql($key, $bucket);
            }

            return $this->acquirePortable($key, $bucket);
        } catch (\Throwable $e) {
            log_message('error', 'Registration notification throttle acquisition failed for {key}: {message}', [
                'key'     => $key,
                'message' => $e->getMessage(),
            ]);

            return 1;
        }
    }

    private function acquireMySql(string $key, int $bucket): int
    {
        $table = $this->db->prefixTable('registration_notification_throttle');
        $this->db->query(
            "INSERT INTO {$table} (throttle_key, bucket, slot_count, updated_at)
             VALUES (?, ?, LAST_INSERT_ID(1), ?)
             ON DUPLICATE KEY UPDATE
                 slot_count = LAST_INSERT_ID(IF(bucket <= VALUES(bucket),
                     IF(bucket = VALUES(bucket), slot_count + 1, 1),
                     slot_count)),
                 bucket     = IF(VALUES(bucket) > bucket, VALUES(bucket), bucket),
                 updated_at = VALUES(updated_at)",
            [$key, $bucket, date('Y-m-d H:i:s')]
        );

        return max(1, (int) $this->db->insertID());
    }

    /**
     * Portable path for the SQLite test suite: a single atomic upsert — no
     * transaction wrapper, because CI4's transStatus flag is sticky on
     * shared connections and any earlier failure in the process would roll
     * the acquisition back. Tests are single-threaded, so the follow-up
     * read is exact; production concurrency correctness is provided by the
     * MySQL path above and pinned by
     * RegistrationNotificationThrottleConcurrencyMySqlTest.
     */
    private function acquirePortable(string $key, int $bucket): int
    {
        $now = date('Y-m-d H:i:s');
        $table = $this->db->prefixTable('registration_notification_throttle');

        $this->db->query(
            "INSERT INTO {$table} (throttle_key, bucket, slot_count, updated_at)
             VALUES (?, ?, 1, ?)
             ON CONFLICT(throttle_key) DO UPDATE SET
                 slot_count = CASE
                     WHEN bucket < excluded.bucket THEN 1
                     WHEN bucket = excluded.bucket THEN slot_count + 1
                     ELSE slot_count END,
                 bucket     = MAX(bucket, excluded.bucket),
                 updated_at = excluded.updated_at",
            [$key, $bucket, $now]
        );

        $row = $this->db->table('registration_notification_throttle')
            ->where('throttle_key', $key)
            ->get()
            ->getRowArray();

        return max(1, (int) ($row['slot_count'] ?? 1));
    }
}
