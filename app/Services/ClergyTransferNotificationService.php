<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Canonical prompt-notice emails for Inter-Diocese Clergy Transfers
 * (Canons III.9.4.b / III.9.4.d / III.7.6.b.2).
 *
 * Strictly routes all mail through EmailScopeService::mailer() (which sets
 * sanitized From/Reply-To and diocesan/system transport). Failures are logged
 * and swallowed so mail outages never interrupt committed canonical state.
 */
final class ClergyTransferNotificationService
{
    private BaseConnection $db;
    private EcclesiasticalAuthorityService $authority;
    private EmailScopeService $emailScope;

    public function __construct(
        ?BaseConnection $db = null,
        ?EcclesiasticalAuthorityService $authority = null,
        ?EmailScopeService $emailScope = null
    ) {
        $this->db = $db ?? db_connect();
        $this->authority = $authority ?? new EcclesiasticalAuthorityService($this->db);
        $this->emailScope = $emailScope ?? new EmailScopeService();
    }

    /**
     * Dispatch canonical prompt notices for a transfer lifecycle event.
     *
     * @param string               $event   requested|issued|accepted|certificate_issued|on_hold|resumed|declined|refused|withdrawn|void
     * @param array<string, mixed> $transfer Enriched transfer row
     * @param array<string, mixed> $context  Optional context (e.g. affected_parish_ids)
     * @return int Number of emails successfully queued/sent
     */
    public function dispatch(string $event, array $transfer, array $context = []): int
    {
        $fromDioceseId = (int) ($transfer['from_diocese_id'] ?? 0);
        $toDioceseId = (int) ($transfer['to_diocese_id'] ?? 0);
        $clericUserId = (int) ($transfer['user_id'] ?? 0);

        $recipientUserIds = match ($event) {
            'requested' => $this->authority->notifyRecipients($fromDioceseId),
            'issued' => array_merge(
                [$clericUserId],
                $this->authority->notifyRecipients($toDioceseId)
            ),
            'accepted' => array_merge(
                [$clericUserId],
                $this->authority->notifyRecipients($fromDioceseId),
                $this->authority->notifyRecipients($toDioceseId),
                $this->parishPrimaryAdminUserIds((array) ($context['affected_parish_ids'] ?? []))
            ),
            'certificate_issued' => array_merge(
                [$clericUserId],
                $this->authority->notifyRecipients($toDioceseId)
            ),
            'on_hold', 'resumed', 'declined' => array_merge(
                [$clericUserId],
                $this->authority->notifyRecipients($fromDioceseId)
            ),
            'refused' => array_merge(
                [$clericUserId],
                $this->authority->notifyRecipients($toDioceseId)
            ),
            'withdrawn', 'void' => array_merge(
                [$clericUserId],
                $this->authority->notifyRecipients($fromDioceseId),
                $this->authority->notifyRecipients($toDioceseId)
            ),
            default => [],
        };

        $emails = $this->resolveEmails($recipientUserIds);
        if ($emails === []) {
            return 0;
        }

        $scopeDioceseId = in_array($event, ['accepted', 'certificate_issued', 'declined', 'on_hold', 'resumed'], true)
            ? $toDioceseId
            : $fromDioceseId;
        $scope = $this->emailScope->resolveScope(['diocese_id' => $scopeDioceseId]);

        [$subject, $body] = $this->composeMessage($event, $transfer);
        $sent = 0;

        foreach ($emails as $toEmail) {
            try {
                $mailer = $this->emailScope->mailer($scope, [
                    'overrides' => ['mailType' => 'text'],
                ]);
                $mailer->setTo($toEmail);
                $mailer->setSubject($subject);
                $mailer->setMessage($body);
                if ($mailer->send(false)) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                log_message('warning', sprintf('Clergy transfer email (%s) failed: %s', $event, $e->getMessage()));
            }
        }

        return $sent;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function composeMessage(string $event, array $transfer): array
    {
        $clericName = trim((string) ($transfer['cleric_name'] ?? 'Cleric'));
        $fromName = trim((string) ($transfer['from_diocese_name'] ?? ('Diocese #' . (int) ($transfer['from_diocese_id'] ?? 0))));
        $toName = trim((string) ($transfer['to_diocese_name'] ?? ('Diocese #' . (int) ($transfer['to_diocese_id'] ?? 0))));
        $transferId = (int) ($transfer['id'] ?? 0);
        $cpgReminder = "\n\nReminder: Notify The Church Pension Group (CPG) out-of-band regarding this canonical transfer.";

        return match ($event) {
            'requested' => [
                sprintf('[ekklesiaONLINE] Letters Dimissory Requested — %s', $clericName),
                sprintf(
                    "Canonical Transfer Request (Canons III.9.4.a / III.7.6.b.1):\n\n"
                    . "%s has requested Letters Dimissory (#%d) for transfer from %s to %s.\n"
                    . 'Please review this request in the diocesan Letters Dimissory queue.',
                    $clericName,
                    $transferId,
                    $fromName,
                    $toName
                ),
            ],
            'issued' => [
                sprintf('[ekklesiaONLINE] Letters Dimissory Issued — %s', $clericName),
                sprintf(
                    "Letters Dimissory (#%d) have been issued for %s from %s to %s.\n"
                    . "Issued on: %s\nValid for presentation through: %s\n\n"
                    . 'Per Canons III.9.4 / III.7.6.b, canonical residence transfers upon formal acceptance by the receiving Ecclesiastical Authority.'
                    . '%s',
                    $transferId,
                    $clericName,
                    $fromName,
                    $toName,
                    (string) ($transfer['issued_on'] ?? ''),
                    (string) ($transfer['valid_until'] ?? ''),
                    $cpgReminder
                ),
            ],
            'accepted' => [
                sprintf('[ekklesiaONLINE] Canonical Transfer Accepted — %s', $clericName),
                sprintf(
                    "Prompt Canonical Notice (Canons III.9.4.b / III.7.6.b.2):\n\n"
                    . "Letters Dimissory (#%d) for %s have been accepted by the Ecclesiastical Authority of %s effective %s.\n"
                    . "Canonical residence has transferred from %s to %s, and any active clergy offices in %s have been ended effective on the acceptance date.\n"
                    . "Per Canon III.9.4.e, the Certificate of Canonical Transfer must be issued separately by %s before taking charge of a congregation."
                    . '%s',
                    $transferId,
                    $clericName,
                    $toName,
                    (string) ($transfer['accepted_on'] ?? ''),
                    $fromName,
                    $toName,
                    $fromName,
                    $toName,
                    $cpgReminder
                ),
            ],
            'certificate_issued' => [
                sprintf('[ekklesiaONLINE] Certificate of Canonical Transfer Issued — %s', $clericName),
                sprintf(
                    "Canon III.9.4.e Certificate Issued:\n\n"
                    . "A Certificate of Canonical Transfer (#%d) for %s has been issued by the Ecclesiastical Authority of %s on %s.\n"
                    . 'The cleric is now eligible to take charge of a congregation in %s.',
                    $transferId,
                    $clericName,
                    $toName,
                    (string) ($transfer['certificate_issued_on'] ?? ''),
                    $toName
                ),
            ],
            'on_hold' => [
                sprintf('[ekklesiaONLINE] Canonical Transfer Placed on Hold — %s', $clericName),
                sprintf(
                    "Canonical Notice (Canon III.9.4.d):\n\n"
                    . "Transfer #%d for %s (%s -> %s) has been placed on canonical hold by the receiving Ecclesiastical Authority pending inquiry.\n"
                    . 'Please consult the diocesan offices directly for canonical follow-up.',
                    $transferId,
                    $clericName,
                    $fromName,
                    $toName
                ),
            ],
            'resumed' => [
                sprintf('[ekklesiaONLINE] Canonical Transfer Hold Released — %s', $clericName),
                sprintf(
                    "Canonical Notice (Canon III.9.4.d):\n\n"
                    . "The canonical hold on transfer #%d for %s (%s -> %s) has been released after exculpation; Letters Dimissory are restored to issued status.",
                    $transferId,
                    $clericName,
                    $fromName,
                    $toName
                ),
            ],
            'declined' => [
                sprintf('[ekklesiaONLINE] Letters Dimissory Declined — %s', $clericName),
                sprintf(
                    "Transfer #%d for %s (%s -> %s) was declined by the receiving Ecclesiastical Authority (reason code: %s).\n"
                    . 'Canonical residence remains unchanged in %s.',
                    $transferId,
                    $clericName,
                    $fromName,
                    $toName,
                    (string) ($transfer['decision_reason_code'] ?? 'unspecified'),
                    $fromName
                ),
            ],
            'refused' => [
                sprintf('[ekklesiaONLINE] Letters Dimissory Request Refused — %s', $clericName),
                sprintf(
                    "Transfer request #%d for %s (%s -> %s) was refused by the sending Ecclesiastical Authority (reason code: %s).",
                    $transferId,
                    $clericName,
                    $fromName,
                    $toName,
                    (string) ($transfer['decision_reason_code'] ?? 'unspecified')
                ),
            ],
            'withdrawn' => [
                sprintf('[ekklesiaONLINE] Transfer Request Withdrawn — %s', $clericName),
                sprintf(
                    'Transfer #%d for %s (%s -> %s) has been withdrawn by the applicant.',
                    $transferId,
                    $clericName,
                    $fromName,
                    $toName
                ),
            ],
            'void' => [
                sprintf('[ekklesiaONLINE] Letters Dimissory Expired (Void) — %s', $clericName),
                sprintf(
                    "Letters Dimissory (#%d) for %s (%s -> %s) have become void under Canons III.9.4.c / III.7.6.b.3 because they were not presented within six months (deadline: %s).",
                    $transferId,
                    $clericName,
                    $fromName,
                    $toName,
                    (string) ($transfer['valid_until'] ?? '')
                ),
            ],
            default => [
                sprintf('[ekklesiaONLINE] Clergy Transfer Update #%d', $transferId),
                sprintf('Transfer #%d (%s -> %s) status updated.', $transferId, $fromName, $toName),
            ],
        };
    }

    /**
     * @param list<int> $parishIds
     * @return list<int>
     */
    private function parishPrimaryAdminUserIds(array $parishIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $parishIds), static fn (int $id): bool => $id > 0)));
        if ($clean === []) {
            return [];
        }

        if ($this->db->tableExists('parish_admin_primary')) {
            $rows = $this->db->table('parish_admin_primary')
                ->select('user_id')
                ->whereIn('parish_id', $clean)
                ->get()
                ->getResultArray();
            $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) ($r['user_id'] ?? 0), $rows)));
            if ($ids !== []) {
                return array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
            }
        }

        $rows = $this->db->table('auth_groups_users agu')
            ->select('agu.user_id')
            ->join('profile p', 'p.user_id = agu.user_id', 'inner')
            ->where('agu.group', 'parishadmin')
            ->whereIn('p.parish_id', $clean)
            ->get()
            ->getResultArray();

        return array_values(array_unique(array_filter(
            array_map(static fn (array $r): int => (int) ($r['user_id'] ?? 0), $rows),
            static fn (int $id): bool => $id > 0
        )));
    }

    /**
     * @param list<int> $userIds
     * @return list<string>
     */
    private function resolveEmails(array $userIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($clean === []) {
            return [];
        }

        $rows = $this->db->table('auth_identities ai')
            ->select('ai.secret')
            ->join('users u', 'u.id = ai.user_id', 'inner')
            ->where('u.active', 1)
            ->where('ai.type', 'email_password')
            ->whereIn('ai.user_id', $clean)
            ->get()
            ->getResultArray();

        $emails = [];
        foreach ($rows as $row) {
            $addr = trim((string) ($row['secret'] ?? ''));
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $emails[] = strtolower($addr);
            }
        }

        return array_values(array_unique($emails));
    }
}
