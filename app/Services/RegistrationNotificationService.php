<?php

namespace App\Services;

use App\Libraries\EmailFailureClassifier;
use App\Models\ParishRoleAuditModel;
use CodeIgniter\Database\BaseConnection;
use Config\AuthGroups;

/**
 * RegistrationNotificationService
 *
 * Notifies parish moderators (active parishadmins + verified clergy-in-charge
 * holding `registration.moderate`) when a registration request awaits review,
 * dispatches count-only diocesan oversight alerts when a parish has no local
 * moderators, sends explicit advisory consultation emails to diocesan admins,
 * and writes the accompanying parish role audit rows. Province admins never
 * receive registration notifications or PII. HTTP concerns stay in the controller.
 */
class RegistrationNotificationService
{
    private const PLAIN_TEXT_MAX_LINE_BYTES = 900;
    private const SMTP_MAX_LINE_BYTES = 998;

    /**
     * Count-only oversight alerts are signup-triggered (untrusted input):
     * cap them at one email batch per parish per 6-hour window so a scripted
     * registration wave cannot flood diocesan inboxes.
     */
    public const OVERSIGHT_THROTTLE_SECONDS = 21600;

    /**
     * Consultation emails are moderator-initiated, but a per-parish hourly
     * cap guards against scripted abuse or accidental resend loops.
     */
    public const CONSULTATION_CAP_PER_HOUR = 10;

    private BaseConnection $db;
    private ParishRoleAuditModel $roleAudit;
    private HierarchyService $hierarchy;
    private EmailScopeService $emailScope;
    private int $oversightThrottleSeconds;
    private int $consultationCapPerHour;

    public function __construct(
        ?BaseConnection $db = null,
        ?ParishRoleAuditModel $roleAudit = null,
        ?HierarchyService $hierarchy = null,
        ?EmailScopeService $emailScope = null,
        ?int $oversightThrottleSeconds = null,
        ?int $consultationCapPerHour = null
    ) {
        $this->db = $db ?? db_connect();
        $this->roleAudit = $roleAudit ?? model(ParishRoleAuditModel::class);
        $this->hierarchy = $hierarchy ?? new HierarchyService($this->db);
        $this->emailScope = $emailScope ?? new EmailScopeService(null, $this->hierarchy);
        $this->oversightThrottleSeconds = $oversightThrottleSeconds ?? self::OVERSIGHT_THROTTLE_SECONDS;
        $this->consultationCapPerHour = $consultationCapPerHour ?? self::CONSULTATION_CAP_PER_HOUR;
    }

    /**
     * Email all admins in scope for the parish's pending-review queue.
     */
    public function notifyParishAdminsOfPendingReview(
        int $parishId,
        int $requestId,
        int $requestUserId,
        string $firstName,
        string $lastName,
        string $emailAddress,
        ?string $profileTable = null,
        array $profileColumns = [],
        ?int $actorUserId = null
    ): void {
        if ($parishId <= 0) {
            return;
        }

        $recipients = $this->parishAdminRecipients($parishId, $profileTable, $profileColumns);
        if ($recipients === []) {
            $this->logAudit(
                $parishId,
                $actorUserId,
                $requestUserId,
                'registration_review_notification_missing_recipients',
                'No parish moderator recipients found for selected parish.'
            );

            $pendingCount = 1;
            try {
                if ($this->db->tableExists('user_registration_requests') || $this->db->tableExists('user_registration_request')) {
                    $pendingCount = max(1, model('UserRegistrationRequestModel')->countPendingByParish($parishId));
                }
            } catch (\Throwable $e) {
                $pendingCount = 1;
            }

            $this->notifyDiocesanOversight(
                $parishId,
                $pendingCount,
                true,
                $profileTable ?? 'profile',
                $actorUserId,
                $requestUserId
            );
            return;
        }

        $parishName = $this->sanitizePlainLine($this->hierarchy->nameFor('parish', $parishId));

        $requesterName = $this->sanitizePlainLine($firstName . ' ' . $lastName);
        $cleanEmail = $this->sanitizePlainLine($emailAddress);
        $dashboardUrl = base_url('people#pendingRegistrationsCard');
        $subject = lang('Auth.registrationPendingSubject');
        $message = lang('Auth.registrationPendingBody', [
            $parishName !== '' ? $parishName : lang('Auth.registrationPendingUnknown'),
            $requesterName !== '' ? $requesterName : lang('Auth.registrationPendingNoName'),
            $cleanEmail,
            $requestId,
            $dashboardUrl,
        ]);

        $wrappedMessage = $this->wrapUtf8PlainText($message);

        $delivered = 0;

        foreach ($recipients as $recipient) {
            try {
                $email = $this->emailScope->mailer(['parish_id' => $parishId]);
                $this->configurePlainTextEmail($email);
                $email->setTo($recipient);
                $email->setSubject($subject);
                $email->setMessage($wrappedMessage);
                if ($email->send(false) === false) {
                    log_message('warning', 'Pending review notification send failed; code={code}; parish_id={parishId}', [
                        'code'     => EmailFailureClassifier::classify((string) $email->printDebugger(['headers'])),
                        'parishId' => $parishId,
                    ]);
                    continue;
                }
                $delivered++;
            } catch (\Throwable $e) {
                log_message('warning', 'Pending review notification raised {class}; parish_id={parishId}', [
                    'class'    => $e::class,
                    'parishId' => $parishId,
                ]);
            }
        }

        $this->logAudit(
            $parishId,
            $actorUserId,
            $requestUserId,
            'registration_review_notification_sent',
            'Pending registration notification dispatched to ' . $delivered . ' admin recipient(s).'
        );
    }

    /**
     * Distinct moderator emails for the parish only: active parishadmin users
     * (excluding dual provinceadmin accounts) plus active clergy-in-charge
     * holding a live, verified `registration.moderate` office grant.
     *
     * @param list<string> $profileColumns Lowercased profile column names.
     * @return list<string>
     */
    public function parishAdminRecipients(int $parishId, ?string $profileTable, array $profileColumns): array
    {
        $emails = [];
        if ($profileTable !== null) {
            $emails = $this->adminEmailsForScope($profileTable, 'parish_id', AuthGroups::PARISH_ADMIN, $parishId, true);
        }

        $emails = array_merge($emails, $this->parishClergyModerationRecipients($parishId));

        return array_values(array_unique($emails));
    }

    /**
     * Active clergy-in-charge holding a verified, unrevoked, in-date
     * `registration.moderate` office grant for $parishId (excluding provinceadmin).
     *
     * @return list<string>
     */
    public function parishClergyModerationRecipients(int $parishId): array
    {
        if ($parishId <= 0 || ! $this->db->tableExists('clergy_access_grant')) {
            return [];
        }

        $now = date('Y-m-d H:i:s');
        $authGroupsTable = $this->db->protectIdentifiers('auth_groups_users', true, false);
        $groupCol = $this->db->protectIdentifiers('group', false, true);

        $rows = $this->db->table('clergy_access_grant cag')
            ->select('cag.user_id, cag.source_position_id, ai.secret as email')
            ->join('users u', 'u.id = cag.user_id', 'inner')
            ->join('auth_identities ai', 'ai.user_id = u.id AND ai.type = "email_password"', 'inner')
            ->where('cag.permission', 'registration.moderate')
            ->where('cag.grant_type', 'office')
            ->where('cag.scope_type', 'parish')
            ->where('cag.scope_id', $parishId)
            ->where('cag.revoked_at', null)
            ->where('cag.starts_at <=', $now)
            ->groupStart()->where('cag.ends_at', null)->orWhere('cag.ends_at >=', $now)->groupEnd()
            ->where('u.active', 1)
            ->where(
                "NOT EXISTS (SELECT 1 FROM {$authGroupsTable} agu_prov WHERE agu_prov.user_id = u.id AND agu_prov.{$groupCol} = "
                . $this->db->escape(AuthGroups::PROVINCE_ADMIN) . ')',
                null,
                false
            )
            ->get()
            ->getResultArray();

        if ($rows === []) {
            return [];
        }

        $auth = new ClergyAuthorizationService($this->db, static fn (): bool => true);
        $emails = [];
        foreach ($rows as $row) {
            $userId = (int) ($row['user_id'] ?? 0);
            $positionId = (int) ($row['source_position_id'] ?? 0);
            $email = trim((string) ($row['email'] ?? ''));
            if ($userId <= 0 || $positionId <= 0 || $email === '') {
                continue;
            }
            if ($auth->officeEligible($userId, $positionId, 'registration.moderate')) {
                $emails[] = $email;
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * Distinct active diocesan admin emails for oversight / consultation.
     * Province admins are never included.
     *
     * @return list<string>
     */
    public function diocesanOversightRecipients(int $dioceseId, ?string $profileTable = 'profile'): array
    {
        if ($dioceseId <= 0 || $profileTable === null || ! $this->db->tableExists($profileTable)) {
            return [];
        }

        return array_values(array_unique(
            $this->adminEmailsForScope($profileTable, 'diocese_id', AuthGroups::DIOCESE_ADMIN, $dioceseId, true)
        ));
    }

    /**
     * Send a count-only diocesan oversight summary (no applicant PII).
     */
    public function notifyDiocesanOversight(
        int $parishId,
        int $pendingCount,
        bool $noLocalModerators = false,
        ?string $profileTable = 'profile',
        ?int $actorUserId = null,
        ?int $requestUserId = null
    ): int {
        if ($parishId <= 0) {
            return 0;
        }

        if ($this->oversightThrottleSeconds > 0 && $this->oversightThrottled($parishId)) {
            log_message('debug', 'Diocesan oversight alert suppressed by per-parish throttle; parish_id={parishId}', [
                'parishId' => $parishId,
            ]);

            return 0;
        }

        $parish = $this->hierarchy->parishRow($parishId);
        $dioceseId = (int) ($parish['diocese_id'] ?? 0);
        if ($dioceseId <= 0) {
            return 0;
        }

        $recipients = $this->diocesanOversightRecipients($dioceseId, $profileTable);
        if ($recipients === []) {
            return 0;
        }

        // Claim the throttle slot only once a deliverable batch exists, so a
        // parish with zero diocesan recipients never burns its window.
        if ($this->oversightThrottleSeconds > 0) {
            $this->markOversightSent($parishId);
        }

        $parishName = $this->sanitizePlainLine($this->hierarchy->nameFor('parish', $parishId));
        $displayParish = $parishName !== '' ? $parishName : lang('Auth.registrationPendingUnknown');
        $dashboardUrl = base_url('diocese/dashboard');
        $subject = lang('Auth.registrationOversightSubject');
        $bodyKey = $noLocalModerators
            ? 'Auth.registrationOversightNoModeratorsBody'
            : 'Auth.registrationOversightBody';
        $message = lang($bodyKey, [$displayParish, max(0, $pendingCount), $dashboardUrl]);

        $wrappedMessage = $this->wrapUtf8PlainText($message);

        $delivered = 0;
        foreach ($recipients as $recipient) {
            try {
                $email = $this->emailScope->mailer(['diocese_id' => $dioceseId]);
                $this->configurePlainTextEmail($email);
                $email->setTo($recipient);
                $email->setSubject($subject);
                $email->setMessage($wrappedMessage);
                if ($email->send(false) === false) {
                    log_message('warning', 'Diocesan oversight notification send failed; code={code}; diocese_id={dioceseId}', [
                        'code'      => EmailFailureClassifier::classify((string) $email->printDebugger(['headers'])),
                        'dioceseId' => $dioceseId,
                    ]);
                    continue;
                }
                $delivered++;
            } catch (\Throwable $e) {
                log_message('warning', 'Diocesan oversight notification raised {class}; diocese_id={dioceseId}', [
                    'class'     => $e::class,
                    'dioceseId' => $dioceseId,
                ]);
            }
        }

        if ($actorUserId !== null && $requestUserId !== null) {
            $this->logAudit(
                $parishId,
                $actorUserId,
                $requestUserId,
                'registration_oversight_notification_sent',
                'Count-only diocesan oversight alert dispatched to ' . $delivered . ' recipient(s).'
            );
        }

        return $delivered;
    }

    /**
     * Send an explicit advisory consultation email to diocesan admins.
     * The registration remains in the parish queue.
     *
     * @param list<string> $requesterNames
     */
    public function notifyDiocesanConsultation(
        int $parishId,
        array $requesterNames,
        string $moderatorNote,
        int $actorUserId,
        ?int $targetUserId = null,
        ?string $profileTable = 'profile'
    ): int {
        if ($parishId <= 0) {
            return 0;
        }

        if ($this->consultationCapPerHour > 0 && $this->consultationCapped($parishId)) {
            log_message('warning', 'Diocesan consultation email suppressed by per-parish hourly cap; parish_id={parishId}', [
                'parishId' => $parishId,
            ]);

            return 0;
        }

        $parish = $this->hierarchy->parishRow($parishId);
        $dioceseId = (int) ($parish['diocese_id'] ?? 0);
        if ($dioceseId <= 0) {
            return 0;
        }

        $recipients = $this->diocesanOversightRecipients($dioceseId, $profileTable);
        if ($recipients === []) {
            return 0;
        }

        if ($this->consultationCapPerHour > 0) {
            $this->markConsultationSent($parishId);
        }

        $parishName = $this->sanitizePlainLine($this->hierarchy->nameFor('parish', $parishId));
        $displayParish = $parishName !== '' ? $parishName : lang('Auth.registrationPendingUnknown');
        $cleanNames = array_values(array_filter(
            array_map(fn ($name): string => $this->sanitizePlainLine((string) $name), $requesterNames),
            static fn (string $n): bool => $n !== ''
        ));
        if ($cleanNames === []) {
            $cleanNames = [lang('Auth.registrationPendingNoName')];
        }
        $cleanNote = $this->sanitizePlainBlock($moderatorNote);
        if ($cleanNote === '') {
            $cleanNote = lang('Diocesan.escalatedToHigherAdmin');
        }

        $subject = lang('Auth.registrationConsultationSubject');
        $message = lang('Auth.registrationConsultationBody', [
            $displayParish,
            implode(', ', $cleanNames),
            $cleanNote,
            base_url('diocese/dashboard'),
        ]);

        $wrappedMessage = $this->wrapUtf8PlainText($message);

        $delivered = 0;
        foreach ($recipients as $recipient) {
            try {
                $email = $this->emailScope->mailer(['parish_id' => $parishId]);
                $this->configurePlainTextEmail($email);
                $email->setTo($recipient);
                $email->setSubject($subject);
                $email->setMessage($wrappedMessage);
                if ($email->send(false) === false) {
                    log_message('warning', 'Diocesan consultation notification send failed; code={code}; parish_id={parishId}', [
                        'code'     => EmailFailureClassifier::classify((string) $email->printDebugger(['headers'])),
                        'parishId' => $parishId,
                    ]);
                    continue;
                }
                $delivered++;
            } catch (\Throwable $e) {
                log_message('warning', 'Diocesan consultation notification raised {class}; parish_id={parishId}', [
                    'class'    => $e::class,
                    'parishId' => $parishId,
                ]);
            }
        }

        if ($actorUserId > 0 && $targetUserId !== null && $targetUserId > 0) {
            $this->logAudit(
                $parishId,
                $actorUserId,
                $targetUserId,
                'registration_consultation_notification_sent',
                'Diocesan consultation email dispatched to ' . $delivered . ' recipient(s).'
            );
        }

        return $delivered;
    }

    /**
     * @return list<string>
     */
    public function adminEmailsForScope(
        string $profileTable,
        string $profileColumn,
        string $group,
        int $scopeId,
        bool $excludeProvinceAdmin = false
    ): array {
        $builder = $this->db->table('auth_groups_users agu')
            ->select('ai.secret as email')
            ->distinct()
            ->join('users u', 'u.id = agu.user_id', 'inner')
            ->join($profileTable . ' p', 'p.user_id = u.id', 'left')
            ->join('auth_identities ai', 'ai.user_id = u.id AND ai.type = "email_password"', 'inner')
            ->where('agu.group', $group)
            ->where('u.active', 1)
            ->where('p.' . $profileColumn, $scopeId);

        if ($excludeProvinceAdmin) {
            $authGroupsTable = $this->db->protectIdentifiers('auth_groups_users', true, false);
            $groupCol = $this->db->protectIdentifiers('group', false, true);
            $builder->where(
                "NOT EXISTS (SELECT 1 FROM {$authGroupsTable} agu_prov WHERE agu_prov.user_id = u.id AND agu_prov.{$groupCol} = "
                . $this->db->escape(AuthGroups::PROVINCE_ADMIN) . ')',
                null,
                false
            );
        }

        $rows = $builder->get()->getResultArray();

        $emails = [];
        foreach ($rows as $row) {
            $email = trim((string) ($row['email'] ?? ''));
            if ($email !== '') {
                $emails[] = $email;
            }
        }

        return $emails;
    }

    /**
     * Write a registration-related row to the parish role audit log.
     */
    public function logAudit(int $parishId, ?int $actorUserId, int $targetUserId, string $action, string $details): void
    {
        $actorUserId = (int) ($actorUserId ?? 0);
        if ($actorUserId <= 0 || $targetUserId <= 0) {
            return;
        }

        try {
            $this->roleAudit->insert([
                'parish_id' => $parishId > 0 ? $parishId : null,
                'actor_user_id' => $actorUserId,
                'target_user_id' => $targetUserId,
                'action' => $action,
                'role' => null,
                'details' => $details,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            log_message('warning', 'Failed writing registration audit log: {message}', ['message' => $e->getMessage()]);
        }
    }

    private function configurePlainTextEmail(\CodeIgniter\Email\Email $email): void
    {
        $email->setMailType('text');
        // Keep CI4's wordWrap enabled at the same 900-byte ceiling as wrapUtf8PlainText():
        // pre-wrapped lines never exceed 900 bytes (so CI4 never byte-slices UTF-8 or
        // splits long addresses), while Email::wordWrap() restores configured CRLF
        // newlines after setMessage() strips carriage returns.
        $email->setWordWrap(true);
        $email->wrapChars = self::PLAIN_TEXT_MAX_LINE_BYTES;
    }

    /**
     * Wrap plain-text lines to at most $maxBytes on UTF-8 character boundaries
     * while keeping lines <= $maxBytes (including long email addresses) intact.
     */
    private function wrapUtf8PlainText(string $text, int $maxBytes = self::PLAIN_TEXT_MAX_LINE_BYTES): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $wrappedLines = [];

        foreach (explode("\n", $normalized) as $line) {
            if (strlen($line) <= $maxBytes) {
                $wrappedLines[] = $line;
                continue;
            }

            $current = '';
            foreach (explode(' ', $line) as $token) {
                if (strlen($token) > $maxBytes) {
                    if ($current !== '') {
                        $wrappedLines[] = $current;
                        $current = '';
                    }
                    if (strlen($token) <= self::SMTP_MAX_LINE_BYTES && preg_match('/:\/\/|www\./', $token) === 1) {
                        $wrappedLines[] = $token;
                        continue;
                    }
                    $remaining = $token;
                    while (strlen($remaining) > $maxBytes) {
                        $chunk = mb_strcut($remaining, 0, $maxBytes, 'UTF-8');
                        if ($chunk === '') {
                            break;
                        }
                        $wrappedLines[] = $chunk;
                        $remaining = substr($remaining, strlen($chunk));
                    }
                    if ($remaining !== '') {
                        $current = $remaining;
                    }
                    continue;
                }

                $candidate = $current === '' ? $token : $current . ' ' . $token;
                if (strlen($candidate) <= $maxBytes) {
                    $current = $candidate;
                } else {
                    $wrappedLines[] = $current;
                    $current = $token;
                }
            }

            if ($current !== '') {
                $wrappedLines[] = $current;
            }
        }

        return implode("\n", $wrappedLines);
    }

    private function sanitizePlainLine(string $value): string
    {
        $cleaned = preg_replace('/[\r\n\x00-\x1F\x7F]+/', ' ', $value);

        return trim($cleaned ?? $value);
    }

    private function sanitizePlainBlock(string $value): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $value);
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $normalized);

        return trim($cleaned ?? $normalized);
    }

    /**
     * Time-bucketed throttle keys: the bucket is embedded in the key itself,
     * so windows roll over deterministically without TTL bookkeeping. Cache
     * failures degrade to "unthrottled" — flood protection must never break
     * legitimate notification delivery.
     */
    private function oversightThrottled(int $parishId): bool
    {
        try {
            return cache()->get($this->oversightKey($parishId)) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function markOversightSent(int $parishId): void
    {
        try {
            cache()->save($this->oversightKey($parishId), 1, $this->oversightThrottleSeconds * 2);
        } catch (\Throwable $e) {
            // Best-effort throttle; never block delivery on cache failure.
        }
    }

    private function oversightKey(int $parishId): string
    {
        $bucket = (int) floor(time() / max(1, $this->oversightThrottleSeconds));

        return "regmod_oversight_{$parishId}_{$bucket}";
    }

    private function consultationCapped(int $parishId): bool
    {
        try {
            return (int) (cache()->get($this->consultationKey($parishId)) ?? 0) >= $this->consultationCapPerHour;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function markConsultationSent(int $parishId): void
    {
        try {
            $key = $this->consultationKey($parishId);
            $count = (int) (cache()->get($key) ?? 0);
            cache()->save($key, $count + 1, 7200);
        } catch (\Throwable $e) {
            // Best-effort throttle; never block delivery on cache failure.
        }
    }

    private function consultationKey(int $parishId): string
    {
        $bucket = (int) floor(time() / 3600);

        return "regmod_consult_{$parishId}_{$bucket}";
    }
}
