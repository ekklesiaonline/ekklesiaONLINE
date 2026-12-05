<?php

namespace App\Services;

use App\Models\AuditLogModel;
use CodeIgniter\HTTP\IncomingRequest;

class AuditService
{
    private const AUTHORIZATION_DENIAL_LIMIT = 10;
    private const AUTHORIZATION_DENIAL_TTL = 3600;

    /**
     * Request-scoped server-side logout context set immediately before
     * programmatic enforcement logouts (e.g. RegistrationGateFilter).
     * Shield clears session keys before firing the 'logout' event, so this
     * lives in memory for the current request and is consumed once.
     *
     * @var array{type: string, detail: ?string}|null
     */
    private static ?array $pendingLogoutContext = null;

    private AuditLogModel $auditLogModel;
    private MonitoringService $monitoring;

    public static function setLogoutContext(string $type, ?string $detail = null): void
    {
        self::$pendingLogoutContext = [
            'type' => $type,
            'detail' => $detail,
        ];
    }

    /**
     * Execute a logout callback with request-scoped context and guarantee
     * cleanup even if logout() returns early, throws, or is mocked in tests.
     */
    public static function withLogoutContext(string $type, ?string $detail, callable $callback): void
    {
        self::setLogoutContext($type, $detail);

        try {
            $callback();
        } finally {
            self::$pendingLogoutContext = null;
        }
    }

    /**
     * @return array{type: string, detail: ?string}|null
     */
    public static function consumeLogoutContext(): ?array
    {
        $context = self::$pendingLogoutContext;
        self::$pendingLogoutContext = null;

        return $context;
    }

    public function __construct(?AuditLogModel $auditLogModel = null, ?MonitoringService $monitoring = null)
    {
        $this->auditLogModel = $auditLogModel ?? model(AuditLogModel::class);
        $this->monitoring = $monitoring ?? service('monitoring');
    }

    public function log(string $action, array $payload = []): void
    {
        $request = service('request');
        $isHttpRequest = $request instanceof IncomingRequest;

        $userId = $this->resolveInt($payload, 'user_id');
        $parishId = $this->resolveInt($payload, 'parish_id');
        $entityType = $this->resolveString($payload, 'entity_type', 80);
        $entityId = $this->resolveInt($payload, 'entity_id');

        $oldValues = $this->sanitizeAuditValues($payload['old_values'] ?? null);
        $newValues = $this->sanitizeAuditValues($payload['new_values'] ?? null);
        $meta = is_array($payload['meta'] ?? null) ? $this->monitoring->sanitizeContext($payload['meta']) : [];

        if ($isHttpRequest) {
            if ($userId === null && function_exists('auth') && auth()->loggedIn()) {
                $userId = (int) auth()->id();
            }
        }

        $record = [
            'user_id' => $userId,
            'parish_id' => $parishId,
            'action' => substr($action, 0, 120),
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => $this->toJson($oldValues),
            'new_values' => $this->toJson($newValues),
            'ip_address' => $isHttpRequest ? (string) $request->getIPAddress() : null,
            'user_agent' => $isHttpRequest ? substr((string) $request->getUserAgent(), 0, 255) : null,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $writeDb = filter_var((string) (env('monitoring.auditDbEnabled') ?? 'true'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($writeDb !== false && $this->hasAuditTable()) {
            try {
                $this->auditLogModel->builder()->insert($record);
            } catch (\Throwable $e) {
                $this->monitoring->exception('audit.db_write_failed', $e, [
                    'action' => $record['action'],
                    'entity_type' => $record['entity_type'],
                    'entity_id' => $record['entity_id'],
                ]);
            }
        }

        $writeFileLog = filter_var((string) (env('monitoring.auditLogEnabled') ?? 'true'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        $monitorPayload = [
            'action' => $record['action'],
            'entity_type' => $record['entity_type'],
            'entity_id' => $record['entity_id'],
            'user_id' => $record['user_id'],
            'parish_id' => $record['parish_id'],
            'ip' => $record['ip_address'],
            'meta' => $meta,
        ];

        if ($writeFileLog !== false) {
            $this->monitoring->log('audit.log', $monitorPayload, 'info');
        }
    }

    /**
     * Log a route or scope authorization denial with one consistent contract.
     *
     * Denials are rate-limited per authenticated actor across authorization
     * actions to avoid turning repeated probes into an audit-log flood.
     *
     * @param array<string, mixed> $context
     */
    public function logAuthorizationDenial(
        string $action,
        string $code,
        array $context = []
    ): void {
        $userId = function_exists('auth') && auth()->loggedIn()
            ? (int) (auth()->id() ?? 0)
            : 0;
        $rateLimitKey = 'authorization_denied_' . $userId;
        $cache = cache();
        $deniedCount = (int) $cache->get($rateLimitKey);

        if ($deniedCount >= self::AUTHORIZATION_DENIAL_LIMIT) {
            return;
        }

        $request = service('request');
        $meta = [
            'code' => $code,
            'path' => '/' . trim((string) $request->getUri()->getPath(), '/'),
            'method' => strtoupper((string) $request->getMethod()),
        ];
        foreach ($context as $key => $value) {
            if ($key !== 'parish_id') {
                $meta[$key] = $value;
            }
        }

        $parishId = isset($context['parish_id'])
            ? (int) $context['parish_id']
            : null;

        $this->log($action, [
            'user_id' => $userId > 0 ? $userId : null,
            'parish_id' => $parishId > 0 ? $parishId : null,
            'entity_type' => 'route',
            'meta' => $meta,
        ]);

        $cache->save(
            $rateLimitKey,
            $deniedCount + 1,
            self::AUTHORIZATION_DENIAL_TTL
        );
    }

    private function sanitizeAuditValues(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $sanitized = $this->monitoring->sanitizeKeyBasedContext(['payload' => $value]);

        return $sanitized['payload'] ?? null;
    }

    private function hasAuditTable(): bool
    {
        try {
            return db_connect()->tableExists('audit_log');
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function toJson($value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_scalar($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? null : $json;
    }

    private function resolveInt(array $payload, string $key): ?int
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
            return null;
        }

        return (int) $payload[$key];
    }

    private function resolveString(array $payload, string $key, int $maxLength): ?string
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return null;
        }

        return substr((string) $payload[$key], 0, $maxLength);
    }
}
