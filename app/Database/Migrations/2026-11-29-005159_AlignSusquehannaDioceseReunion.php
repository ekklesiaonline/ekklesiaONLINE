<?php

namespace App\Database\Migrations;

use App\Libraries\DiocesanSundayMetricsAggregator;
use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Aligns legacy Bethlehem + Central Pennsylvania diocesan records into
 * the reunited Diocese of the Susquehanna (Canon I.10.6, eff. Jan 1, 2026)
 * under Province III while preserving every parish.id and parish.parish_ueid.
 */
class AlignSusquehannaDioceseReunion extends Migration
{
    private const TARGET_ALIASES = [
        'susquehanna',
        'diocese of the susquehanna',
        'episcopal diocese of the susquehanna',
    ];

    private const PREDECESSOR_ALIASES = [
        'bethlehem',
        'diocese of bethlehem',
        'episcopal diocese of bethlehem',
        'central pennsylvania',
        'diocese of central pennsylvania',
        'episcopal diocese of central pennsylvania',
    ];

    private const PRIMARY_DIOCESE_PERMISSIONS = [
        'diocese.primary',
        'diocese.admin.create',
        'diocese.admin.update',
        'diocese.admin.delete',
        'diocese.admin.reset_password',
    ];

    public function up()
    {
        if (! $this->db->tableExists('diocese') || ! $this->db->tableExists('province')) {
            return;
        }

        $hasAliasNorm = $this->db->fieldExists('alias_norm', 'diocese');
        $select = $hasAliasNorm ? 'id, province_id, name, alias_norm' : 'id, province_id, name';
        $dioceses = $this->db->table('diocese')->select($select)->orderBy('id', 'ASC')->get()->getResultArray();

        $targets = [];
        foreach ($dioceses as $row) {
            $normName = $this->normalizeName((string) ($row['name'] ?? ''));
            $normAlias = $hasAliasNorm ? $this->normalizeName((string) ($row['alias_norm'] ?? '')) : '';
            if (in_array($normName, self::TARGET_ALIASES, true) || in_array($normAlias, self::TARGET_ALIASES, true)) {
                $targets[] = $row;
            }
        }

        $targetIdsFound = array_values(array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $targets));
        $predecessors   = [];
        foreach ($dioceses as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || in_array($id, $targetIdsFound, true)) {
                continue;
            }
            $normName = $this->normalizeName((string) ($row['name'] ?? ''));
            $normAlias = $hasAliasNorm ? $this->normalizeName((string) ($row['alias_norm'] ?? '')) : '';
            if (in_array($normName, self::PREDECESSOR_ALIASES, true) || in_array($normAlias, self::PREDECESSOR_ALIASES, true)) {
                $predecessors[] = $row;
            }
        }

        if ($targets === [] && $predecessors === []) {
            return;
        }

        $provinceId = $this->resolveProvinceThreeId();

        $target = null;
        if ($targets !== []) {
            foreach ($targets as $row) {
                if ((int) ($row['province_id'] ?? 0) === $provinceId && $this->normalizeName((string) ($row['name'] ?? '')) === 'susquehanna') {
                    $target = $row;
                    break;
                }
            }
            if ($target === null) {
                foreach ($targets as $row) {
                    if ((int) ($row['province_id'] ?? 0) === $provinceId) {
                        $target = $row;
                        break;
                    }
                }
            }
            $target ??= $targets[0];

            $selectedTargetId = (int) ($target['id'] ?? 0);
            foreach ($targets as $row) {
                if ((int) ($row['id'] ?? 0) !== $selectedTargetId) {
                    $predecessors[] = $row;
                }
            }
        }

        $predecessorIds = array_values(array_map(static fn(array $row): int => (int) $row['id'], $predecessors));
        sort($predecessorIds);

        $mergingDioceseIds = $target !== null
            ? array_values(array_unique(array_merge([(int) $target['id']], $predecessorIds)))
            : $predecessorIds;

        $now = date('Y-m-d H:i:s');
        $hasCreatedAt = $this->db->fieldExists('created_at', 'diocese');
        $hasUpdatedAt = $this->db->fieldExists('updated_at', 'diocese');

        $this->db->transBegin();

        try {
            $this->assertNoConflictingDiocesanBishops($mergingDioceseIds);

            if ($target === null) {
                $insert = [
                    'province_id' => $provinceId,
                    'name'        => 'Susquehanna',
                ];
                if ($hasAliasNorm) {
                    $insert['alias_norm'] = 'susquehanna';
                }
                if ($hasCreatedAt) {
                    $insert['created_at'] = $now;
                }
                if ($hasUpdatedAt) {
                    $insert['updated_at'] = $now;
                }

                $this->db->table('diocese')->insert($insert);
                $targetId = (int) $this->db->insertID();
            } else {
                $targetId = (int) $target['id'];
                $update   = [];
                if ((int) ($target['province_id'] ?? 0) !== $provinceId) {
                    $update['province_id'] = $provinceId;
                }
                if ($hasAliasNorm) {
                    $normName = $this->normalizeName((string) ($target['name'] ?? ''));
                    $normAlias = $this->normalizeName((string) ($target['alias_norm'] ?? ''));
                    if ($normAlias === '' || ($normName !== 'susquehanna' && $normAlias !== 'susquehanna')) {
                        $update['alias_norm'] = 'susquehanna';
                    }
                }
                if ($update !== []) {
                    if ($hasUpdatedAt) {
                        $update['updated_at'] = $now;
                    }
                    $this->db->table('diocese')->where('id', $targetId)->update($update);
                }
            }

            if ($targetId <= 0) {
                throw new RuntimeException('Unable to resolve target Susquehanna diocese ID.');
            }

            $this->ensureDioceseAlias($targetId, $now);

            if ($predecessorIds !== []) {
                $this->reparentSimpleReferences($predecessorIds, $targetId);
                $this->reparentPolymorphicReferences($predecessorIds, $targetId);
                $this->reparentDioceseSettings($predecessorIds, $targetId);
                $this->reparentDioceseAdminPrimary($predecessorIds, $targetId);
                $this->reparentDeaneries($predecessorIds, $targetId);
                $this->reparentDerivedMetrics($predecessorIds, $targetId, $now);
                $this->dissolveEmptyPredecessors($predecessorIds);
            }

            $this->reconcileDioceseProvinceReferences($targetId, $provinceId, $now);

            if ($this->db->transStatus() === false) {
                throw new RuntimeException('Susquehanna diocese reunion transaction failed.');
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    public function down()
    {
        // Intentional no-op: dissolved predecessor dioceses cannot be safely split back automatically.
    }

    private function resolveProvinceThreeId(): int
    {
        $hasNumber = $this->db->fieldExists('province_number', 'province');
        $select    = $hasNumber ? 'id, province_number, name' : 'id, name';
        $rows      = $this->db->table('province')->select($select)->orderBy('id', 'ASC')->get()->getResultArray();

        $matches = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $number   = $hasNumber ? strtoupper(trim((string) ($row['province_number'] ?? ''))) : '';
            $normName = $this->normalizeName((string) ($row['name'] ?? ''));

            if (in_array($number, ['III', '3'], true) || in_array($normName, ['province iii', 'province 3'], true)) {
                $matches[] = $id;
            }
        }

        if ($matches === []) {
            throw new RuntimeException('Cannot align Susquehanna diocese reunion: verified Province III row is missing from province table.');
        }

        if (count($matches) > 1) {
            throw new RuntimeException(
                'Cannot align Susquehanna diocese reunion: ambiguous Province III rows found in province table (IDs: ' . implode(', ', $matches) . ').'
            );
        }

        return $matches[0];
    }

    /**
     * Prevent merging multiple concurrent active approved ordinary offices into one diocese.
     *
     * @param list<int> $dioceseIds
     */
    private function assertNoConflictingDiocesanBishops(array $dioceseIds): void
    {
        if (count($dioceseIds) < 2 || ! $this->db->tableExists('leadership_position')) {
            return;
        }

        foreach (['diocese_id', 'scope_type', 'role_code', 'active', 'approved_at', 'revoked_at'] as $requiredColumn) {
            if (! $this->db->fieldExists($requiredColumn, 'leadership_position')) {
                return;
            }
        }

        $hasStartedAt = $this->db->fieldExists('started_at', 'leadership_position');
        $hasEndedAt   = $this->db->fieldExists('ended_at', 'leadership_position');
        $select       = ['id', 'diocese_id'];
        if ($hasStartedAt) {
            $select[] = 'started_at';
        }
        if ($hasEndedAt) {
            $select[] = 'ended_at';
        }

        if ($this->db->DBDriver === 'MySQLi') {
            $cleanIds = array_values(array_filter(array_map('intval', $dioceseIds), static fn(int $id): bool => $id > 0));
            if ($cleanIds !== []) {
                $this->db->table('diocese')
                    ->whereIn('id', $cleanIds)
                    ->set('name', $this->db->protectIdentifiers('name'), false)
                    ->update();
            }
        }

        $rows = $this->db->table('leadership_position')
            ->select(implode(', ', $select))
            ->where('scope_type', 'diocese')
            ->whereIn('diocese_id', $dioceseIds)
            ->where('role_code', 'diocesan_bishop')
            ->where('active', 1)
            ->where('approved_at IS NOT NULL', null, false)
            ->where('revoked_at', null)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        if (count($rows) < 2) {
            return;
        }

        $today   = date('Y-m-d');
        $current = [];
        foreach ($rows as $row) {
            $endedRaw = $hasEndedAt ? trim((string) ($row['ended_at'] ?? '')) : '';
            $endedAt  = $endedRaw !== '' ? substr($endedRaw, 0, 10) : null;
            if ($endedAt !== null && $endedAt < $today) {
                continue;
            }

            $startedRaw = $hasStartedAt ? trim((string) ($row['started_at'] ?? '')) : '';
            $startedAt  = $startedRaw !== '' ? substr($startedRaw, 0, 10) : null;

            $current[] = [
                'id'         => (int) ($row['id'] ?? 0),
                'started_at' => $startedAt,
                'ended_at'   => $endedAt,
            ];
        }

        $conflictIds = [];
        $total       = count($current);
        for ($i = 0; $i < $total; $i++) {
            for ($j = $i + 1; $j < $total; $j++) {
                $a = $current[$i];
                $b = $current[$j];
                $overlaps = ($a['ended_at'] === null || $b['started_at'] === null || $b['started_at'] <= $a['ended_at'])
                    && ($b['ended_at'] === null || $a['started_at'] === null || $a['started_at'] <= $b['ended_at']);
                if ($overlaps) {
                    $conflictIds[$a['id']] = true;
                    $conflictIds[$b['id']] = true;
                }
            }
        }

        if ($conflictIds === []) {
            return;
        }

        $ids = array_keys($conflictIds);
        sort($ids);

        throw new RuntimeException(
            'Cannot align Susquehanna diocese reunion: conflicting overlapping approved diocesan_bishop offices exist across merging dioceses (position IDs: '
            . implode(', ', $ids)
            . '). End or revoke the outgoing ordinary office(s) before running this migration.'
        );
    }

    private function ensureDioceseAlias(int $targetId, string $now): void
    {
        if (! $this->db->tableExists('diocese_alias')) {
            return;
        }

        $existing = $this->db->table('diocese_alias')
            ->select('id')
            ->where('diocese_id', $targetId)
            ->groupStart()
            ->where('alias_norm', 'susquehanna')
            ->orWhere('LOWER(TRIM(alias))', 'susquehanna')
            ->groupEnd()
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return;
        }

        $payload = [
            'diocese_id' => $targetId,
            'alias'      => 'Susquehanna',
            'alias_norm' => 'susquehanna',
        ];
        if ($this->db->fieldExists('created_at', 'diocese_alias')) {
            $payload['created_at'] = $now;
        }
        if ($this->db->fieldExists('updated_at', 'diocese_alias')) {
            $payload['updated_at'] = $now;
        }

        $this->db->table('diocese_alias')->insert($payload);
    }

    /**
     * @param list<int> $predecessorIds
     */
    private function reparentSimpleReferences(array $predecessorIds, int $targetId): void
    {
        $targets = [
            ['parish', 'diocese_id'],
            ['profile', 'diocese_id'],
            ['user_registration_requests', 'diocese_id'],
            ['leadership_position', 'diocese_id'],
            ['event', 'scope_diocese_id'],
            ['event', 'organizer_diocese_id'],
            ['event_calendar', 'diocese_id'],
            ['followup_sequence', 'diocese_id'],
            ['followup_template', 'diocese_id'],
            ['liturgical_calendar_entries', 'owner_diocese_id'],
            ['clergy_canonical_status', 'diocese_id'],
            ['clergy_appointment_request', 'diocese_id'],
            ['parish_report_signature', 'diocese_id'],
            ['diocesan_sunday_service_metrics', 'diocese_id'],
        ];

        foreach ($targets as [$table, $column]) {
            if ($this->db->tableExists($table) && $this->db->fieldExists($column, $table)) {
                $this->db->table($table)
                    ->whereIn($column, $predecessorIds)
                    ->update([$column => $targetId]);
            }
        }
    }

    private function reconcileDioceseProvinceReferences(int $targetId, int $provinceId, string $now): void
    {
        $provinceAdminUserIds = $this->getProvinceAdminUserIds();
        $pendingApplicantUserIds = [];

        if ($this->db->tableExists('user_registration_requests')
            && $this->db->fieldExists('diocese_id', 'user_registration_requests')
            && $this->db->fieldExists('province_id', 'user_registration_requests')
        ) {
            $hasId     = $this->db->fieldExists('id', 'user_registration_requests');
            $hasUserId = $this->db->fieldExists('user_id', 'user_registration_requests');
            $hasStatus = $this->db->fieldExists('status', 'user_registration_requests');

            $select = ['province_id'];
            if ($hasId) {
                $select[] = 'id';
            }
            if ($hasUserId) {
                $select[] = 'user_id';
            }

            $pendingQuery = $this->db->table('user_registration_requests')
                ->select(implode(', ', $select))
                ->where('diocese_id', $targetId);

            if ($hasStatus) {
                $pendingQuery->whereIn('status', ['pending_profile', 'pending_review']);
            }
            if ($hasUserId && $provinceAdminUserIds !== []) {
                $pendingQuery->whereNotIn('user_id', $provinceAdminUserIds);
            }

            $pendingRows        = $pendingQuery->get()->getResultArray();
            $requestIdsToUpdate = [];

            foreach ($pendingRows as $row) {
                $applicantUserId = $hasUserId ? (int) ($row['user_id'] ?? 0) : 0;
                if ($applicantUserId > 0) {
                    $pendingApplicantUserIds[] = $applicantUserId;
                }

                $rowProvinceRaw = $row['province_id'] ?? null;
                if ($rowProvinceRaw === null || (int) $rowProvinceRaw !== $provinceId) {
                    if ($hasId && (int) ($row['id'] ?? 0) > 0) {
                        $requestIdsToUpdate[] = (int) $row['id'];
                    }
                }
            }

            $pendingApplicantUserIds = array_values(array_unique($pendingApplicantUserIds));

            if ($requestIdsToUpdate !== []) {
                $payload = ['province_id' => $provinceId];
                if ($this->db->fieldExists('updated_at', 'user_registration_requests')) {
                    $payload['updated_at'] = $now;
                }

                $this->db->table('user_registration_requests')
                    ->whereIn('id', $requestIdsToUpdate)
                    ->update($payload);
            } elseif (! $hasId && $pendingRows !== []) {
                $payload = ['province_id' => $provinceId];
                if ($this->db->fieldExists('updated_at', 'user_registration_requests')) {
                    $payload['updated_at'] = $now;
                }

                $fallbackUpdate = $this->db->table('user_registration_requests')
                    ->where('diocese_id', $targetId)
                    ->groupStart()
                    ->where('province_id !=', $provinceId)
                    ->orWhere('province_id', null)
                    ->groupEnd();
                if ($hasStatus) {
                    $fallbackUpdate->whereIn('status', ['pending_profile', 'pending_review']);
                }
                if ($hasUserId && $provinceAdminUserIds !== []) {
                    $fallbackUpdate->whereNotIn('user_id', $provinceAdminUserIds);
                }
                $fallbackUpdate->update($payload);
            }
        }

        if ($pendingApplicantUserIds !== []
            && $this->db->tableExists('profile')
            && $this->db->fieldExists('user_id', 'profile')
            && $this->db->fieldExists('diocese_id', 'profile')
            && $this->db->fieldExists('province_id', 'profile')
        ) {
            $payload = ['province_id' => $provinceId];
            if ($this->db->fieldExists('updated_at', 'profile')) {
                $payload['updated_at'] = $now;
            }

            $profileUpdate = $this->db->table('profile')
                ->whereIn('user_id', $pendingApplicantUserIds)
                ->where('diocese_id', $targetId)
                ->groupStart()
                ->where('province_id !=', $provinceId)
                ->orWhere('province_id', null)
                ->groupEnd();

            if ($provinceAdminUserIds !== []) {
                $profileUpdate->whereNotIn('user_id', $provinceAdminUserIds);
            }

            $profileUpdate->update($payload);
        }

        if ($this->db->tableExists('leadership_position')
            && $this->db->fieldExists('scope_type', 'leadership_position')
            && $this->db->fieldExists('diocese_id', 'leadership_position')
            && $this->db->fieldExists('province_id', 'leadership_position')
        ) {
            $payload = ['province_id' => $provinceId];
            if ($this->db->fieldExists('updated_at', 'leadership_position')) {
                $payload['updated_at'] = $now;
            }

            $this->db->table('leadership_position')
                ->whereIn('scope_type', ['diocese', 'parish'])
                ->where('diocese_id', $targetId)
                ->where('province_id IS NOT NULL', null, false)
                ->where('province_id !=', $provinceId)
                ->update($payload);
        }
    }

    /**
     * @return list<int>
     */
    private function getProvinceAdminUserIds(): array
    {
        $userIds = [];

        if ($this->db->tableExists('auth_groups_users')
            && $this->db->fieldExists('user_id', 'auth_groups_users')
            && $this->db->fieldExists('group', 'auth_groups_users')
        ) {
            $rows = $this->db->table('auth_groups_users')
                ->select('user_id')
                ->where('group', 'provinceadmin')
                ->get()
                ->getResultArray();
            foreach ($rows as $row) {
                $uid = (int) ($row['user_id'] ?? 0);
                if ($uid > 0) {
                    $userIds[] = $uid;
                }
            }
        }

        if ($this->db->tableExists('province_admin_primary')
            && $this->db->fieldExists('user_id', 'province_admin_primary')
        ) {
            $rows = $this->db->table('province_admin_primary')
                ->select('user_id')
                ->get()
                ->getResultArray();
            foreach ($rows as $row) {
                $uid = (int) ($row['user_id'] ?? 0);
                if ($uid > 0) {
                    $userIds[] = $uid;
                }
            }
        }

        if ($this->db->tableExists('auth_permissions_users')
            && $this->db->fieldExists('user_id', 'auth_permissions_users')
            && $this->db->fieldExists('permission', 'auth_permissions_users')
        ) {
            $rows = $this->db->table('auth_permissions_users')
                ->select('user_id')
                ->like('permission', 'province.', 'after')
                ->get()
                ->getResultArray();
            foreach ($rows as $row) {
                $uid = (int) ($row['user_id'] ?? 0);
                if ($uid > 0) {
                    $userIds[] = $uid;
                }
            }
        }

        return array_values(array_unique($userIds));
    }

    /**
     * @param list<int> $predecessorIds
     */
    private function reparentPolymorphicReferences(array $predecessorIds, int $targetId): void
    {
        foreach (['clergy_access_grant', 'clergy_transition_candidate'] as $table) {
            if ($this->db->tableExists($table)
                && $this->db->fieldExists('scope_type', $table)
                && $this->db->fieldExists('scope_id', $table)
            ) {
                $this->db->table($table)
                    ->where('scope_type', 'diocese')
                    ->whereIn('scope_id', $predecessorIds)
                    ->update(['scope_id' => $targetId]);
            }
        }
    }

    /**
     * @param list<int> $predecessorIds
     */
    private function reparentDioceseSettings(array $predecessorIds, int $targetId): void
    {
        if (! $this->db->tableExists('diocese_setting')
            || ! $this->db->fieldExists('diocese_id', 'diocese_setting')
            || ! $this->db->fieldExists('key', 'diocese_setting')
        ) {
            return;
        }

        $knownKeys = [];
        $existingRows = $this->db->table('diocese_setting')
            ->select('key')
            ->where('diocese_id', $targetId)
            ->get()
            ->getResultArray();
        foreach ($existingRows as $row) {
            $knownKeys[(string) ($row['key'] ?? '')] = true;
        }

        $candidateRows = $this->db->table('diocese_setting')
            ->select('id, diocese_id, key')
            ->whereIn('diocese_id', $predecessorIds)
            ->orderBy('diocese_id', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        foreach ($candidateRows as $row) {
            $key = (string) ($row['key'] ?? '');
            if ($key === '' || isset($knownKeys[$key])) {
                continue;
            }

            $this->db->table('diocese_setting')
                ->where('id', (int) $row['id'])
                ->update(['diocese_id' => $targetId]);
            $knownKeys[$key] = true;
        }
    }

    /**
     * @param list<int> $predecessorIds
     */
    private function reparentDioceseAdminPrimary(array $predecessorIds, int $targetId): void
    {
        if (! $this->db->tableExists('diocese_admin_primary')
            || ! $this->db->fieldExists('diocese_id', 'diocese_admin_primary')
        ) {
            return;
        }

        $hasUserId = $this->db->fieldExists('user_id', 'diocese_admin_primary');
        $select    = $hasUserId ? 'id, diocese_id, user_id' : 'id, diocese_id';

        $targetRow = $this->db->table('diocese_admin_primary')
            ->select($select)
            ->where('diocese_id', $targetId)
            ->orderBy('id', 'ASC')
            ->limit(1)
            ->get()
            ->getRowArray();

        $predecessorRows = $this->db->table('diocese_admin_primary')
            ->select($select)
            ->whereIn('diocese_id', $predecessorIds)
            ->orderBy('diocese_id', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        if ($targetRow === null && $predecessorRows === []) {
            return;
        }

        $kept = null;
        if ($hasUserId) {
            if ($targetRow !== null && $this->isEligiblePrimaryAdmin((int) ($targetRow['user_id'] ?? 0))) {
                $kept = $targetRow;
            } else {
                foreach ($predecessorRows as $candidate) {
                    if ($this->isEligiblePrimaryAdmin((int) ($candidate['user_id'] ?? 0))) {
                        $kept = $candidate;
                        break;
                    }
                }
            }
        }
        $kept ??= ($targetRow ?? $predecessorRows[0]);

        $allRows    = $targetRow !== null ? array_merge([$targetRow], $predecessorRows) : $predecessorRows;
        $keptRowId  = (int) ($kept['id'] ?? 0);
        $keptUserId = $hasUserId ? (int) ($kept['user_id'] ?? 0) : 0;

        $displacedRows = array_values(array_filter(
            $allRows,
            static fn(array $row): bool => (int) ($row['id'] ?? 0) !== $keptRowId
        ));

        // Delete displaced rows first so an eligible predecessor can cleanly replace an ineligible
        // existing target primary without violating UNIQUE(diocese_id).
        if ($displacedRows !== []) {
            $displacedRowIds = array_values(array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $displacedRows));
            $displacedRowIds = array_values(array_filter($displacedRowIds, static fn(int $id): bool => $id > 0));
            if ($displacedRowIds !== []) {
                $this->db->table('diocese_admin_primary')->whereIn('id', $displacedRowIds)->delete();
            }
        }

        if ((int) ($kept['diocese_id'] ?? 0) !== $targetId && $keptRowId > 0) {
            $this->db->table('diocese_admin_primary')
                ->where('id', $keptRowId)
                ->update(['diocese_id' => $targetId]);
        }

        if (! $hasUserId || $displacedRows === []) {
            return;
        }

        $displacedUserIds = [];
        foreach ($displacedRows as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            if ($uid > 0 && $uid !== $keptUserId) {
                $displacedUserIds[$uid] = true;
            }
        }

        foreach (array_keys($displacedUserIds) as $uid) {
            // Preserve permissions only if the user remains primary for another unrelated diocese.
            $stillPrimaryElsewhere = $this->db->table('diocese_admin_primary')
                ->where('user_id', $uid)
                ->countAllResults() > 0;
            if ($stillPrimaryElsewhere) {
                continue;
            }

            if ($this->db->tableExists('auth_permissions_users')
                && $this->db->fieldExists('user_id', 'auth_permissions_users')
                && $this->db->fieldExists('permission', 'auth_permissions_users')
            ) {
                $this->db->table('auth_permissions_users')
                    ->where('user_id', $uid)
                    ->whereIn('permission', self::PRIMARY_DIOCESE_PERMISSIONS)
                    ->delete();
            }

            if ($this->db->tableExists('permission_role_sync_managed')
                && $this->db->fieldExists('user_id', 'permission_role_sync_managed')
                && $this->db->fieldExists('permission', 'permission_role_sync_managed')
            ) {
                $this->db->table('permission_role_sync_managed')
                    ->where('user_id', $uid)
                    ->whereIn('permission', self::PRIMARY_DIOCESE_PERMISSIONS)
                    ->delete();
            }
        }
    }

    private function isEligiblePrimaryAdmin(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        if ($this->db->tableExists('users') && $this->db->fieldExists('active', 'users')) {
            $hasDeletedAt = $this->db->fieldExists('deleted_at', 'users');
            $hasStatus    = $this->db->fieldExists('status', 'users');
            $select       = ['id', 'active'];
            if ($hasDeletedAt) {
                $select[] = 'deleted_at';
            }
            if ($hasStatus) {
                $select[] = 'status';
            }

            $userRow = $this->db->table('users')
                ->select(implode(', ', $select))
                ->where('id', $userId)
                ->get()
                ->getRowArray();
            if ($userRow === null || (int) ($userRow['active'] ?? 0) !== 1) {
                return false;
            }
            if ($hasDeletedAt && $userRow['deleted_at'] !== null) {
                return false;
            }
            if ($hasStatus && strtolower(trim((string) ($userRow['status'] ?? ''))) === 'banned') {
                return false;
            }
        }

        if ($this->db->tableExists('auth_groups_users')
            && $this->db->fieldExists('user_id', 'auth_groups_users')
            && $this->db->fieldExists('group', 'auth_groups_users')
        ) {
            $hasDioceseAdminGroup = $this->db->table('auth_groups_users')
                ->where('user_id', $userId)
                ->where('group', 'dioceseadmin')
                ->countAllResults() > 0;
            if (! $hasDioceseAdminGroup) {
                return false;
            }
        }

        if ($this->db->tableExists('user_registration_requests')
            && $this->db->fieldExists('user_id', 'user_registration_requests')
            && $this->db->fieldExists('status', 'user_registration_requests')
        ) {
            $regRow = $this->db->table('user_registration_requests')
                ->select('status')
                ->where('user_id', $userId)
                ->orderBy('id', 'DESC')
                ->limit(1)
                ->get()
                ->getRowArray();
            if ($regRow !== null) {
                $status = strtolower(trim((string) ($regRow['status'] ?? '')));
                if (in_array($status, ['dismissed', 'banned', 'pending_profile'], true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param list<int> $predecessorIds
     */
    private function reparentDeaneries(array $predecessorIds, int $targetId): void
    {
        if (! $this->db->tableExists('deanery') || ! $this->db->fieldExists('diocese_id', 'deanery')) {
            return;
        }

        $hasCode = $this->db->fieldExists('code', 'deanery');
        if (! $hasCode) {
            $this->db->table('deanery')->whereIn('diocese_id', $predecessorIds)->update(['diocese_id' => $targetId]);
            return;
        }

        $knownCodes = [];
        $existingRows = $this->db->table('deanery')
            ->select('code')
            ->where('diocese_id', $targetId)
            ->get()
            ->getResultArray();
        foreach ($existingRows as $row) {
            $knownCodes[strtolower((string) ($row['code'] ?? ''))] = true;
        }

        $rows = $this->db->table('deanery')
            ->select('id, diocese_id, code')
            ->whereIn('diocese_id', $predecessorIds)
            ->orderBy('diocese_id', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $oldDioceseId = (int) $row['diocese_id'];
            $code = (string) ($row['code'] ?? '');
            $finalCode = $code;

            if (isset($knownCodes[strtolower($finalCode)])) {
                $suffix = '-d' . $oldDioceseId;
                $finalCode = substr($code, 0, max(1, 64 - strlen($suffix))) . $suffix;
                if (isset($knownCodes[strtolower($finalCode)])) {
                    $idSuffix = '-' . $id;
                    $finalCode = substr($finalCode, 0, max(1, 64 - strlen($idSuffix))) . $idSuffix;
                }
            }

            $this->db->table('deanery')
                ->where('id', $id)
                ->update([
                    'diocese_id' => $targetId,
                    'code'       => $finalCode,
                ]);
            $knownCodes[strtolower($finalCode)] = true;
        }
    }

    /**
     * @param list<int> $predecessorIds
     */
    private function reparentDerivedMetrics(array $predecessorIds, int $targetId, string $now): void
    {
        $table   = 'diocesan_attendance_monthly';
        $keyCols = ['parish_id', 'period_month'];

        if ($this->db->tableExists($table) && $this->db->fieldExists('diocese_id', $table)) {
            $allExist = true;
            foreach ($keyCols as $col) {
                if (! $this->db->fieldExists($col, $table)) {
                    $allExist = false;
                    break;
                }
            }

            if ($allExist) {
                $makeKey = static function (array $row) use ($keyCols): string {
                    return implode('|', array_map(static fn(string $c): string => (string) ($row[$c] ?? ''), $keyCols));
                };

                $known = [];
                $existingRows = $this->db->table($table)
                    ->select(implode(', ', $keyCols))
                    ->where('diocese_id', $targetId)
                    ->get()
                    ->getResultArray();
                foreach ($existingRows as $row) {
                    $known[$makeKey($row)] = true;
                }

                $candidates = $this->db->table($table)
                    ->select('id, ' . implode(', ', $keyCols))
                    ->whereIn('diocese_id', $predecessorIds)
                    ->orderBy('diocese_id', 'ASC')
                    ->orderBy('id', 'ASC')
                    ->get()
                    ->getResultArray();

                foreach ($candidates as $row) {
                    $k = $makeKey($row);
                    if (! isset($known[$k])) {
                        $this->db->table($table)
                            ->where('id', (int) $row['id'])
                            ->update(['diocese_id' => $targetId]);
                        $known[$k] = true;
                    }
                }
            }
        }

        $this->rebuildSundayRollupBuckets($predecessorIds, $targetId, $now);
    }

    /**
     * Rebuild all weekly and monthly diocesan Sunday buckets from the already-reparented
     * service-level rows across all history (including periods outside the cron window),
     * falling back to summing legacy rollup rows for any periods with no service rows.
     *
     * @param list<int> $predecessorIds
     */
    private function rebuildSundayRollupBuckets(array $predecessorIds, int $targetId, string $now): void
    {
        $serviceWeeklyByPeriod  = [];
        $serviceMonthlyByPeriod = [];

        if (
            $this->db->tableExists('diocesan_sunday_service_metrics')
            && $this->db->fieldExists('diocese_id', 'diocesan_sunday_service_metrics')
            && $this->db->fieldExists('service_date', 'diocesan_sunday_service_metrics')
            && $this->db->fieldExists('present_count', 'diocesan_sunday_service_metrics')
            && $this->db->fieldExists('communion_count', 'diocesan_sunday_service_metrics')
        ) {
            foreach (DiocesanSundayMetricsAggregator::aggregateWeeklyBuckets($this->db, $targetId) as $bucket) {
                $period = (string) $bucket['period_start'];
                $serviceWeeklyByPeriod[$period] = [
                    'sunday_services_count'  => (int) $bucket['sunday_services_count'],
                    'sunday_attended_total'  => (int) $bucket['sunday_attended_total'],
                    'sunday_communion_total' => (int) $bucket['sunday_communion_total'],
                ];
            }

            foreach (DiocesanSundayMetricsAggregator::aggregateMonthlyBuckets($this->db, $targetId) as $bucket) {
                $period = (string) $bucket['period_month'];
                $serviceMonthlyByPeriod[$period] = [
                    'sunday_services_count'  => (int) $bucket['sunday_services_count'],
                    'sunday_attended_total'  => (int) $bucket['sunday_attended_total'],
                    'sunday_communion_total' => (int) $bucket['sunday_communion_total'],
                ];
            }
        }

        $this->reconcileSundayRollupTable(
            'diocesan_sunday_weekly_metrics',
            'period_start',
            $predecessorIds,
            $targetId,
            $serviceWeeklyByPeriod,
            $now,
        );

        $this->reconcileSundayRollupTable(
            'diocesan_sunday_monthly_metrics',
            'period_month',
            $predecessorIds,
            $targetId,
            $serviceMonthlyByPeriod,
            $now,
        );
    }

    /**
     * @param list<int> $predecessorIds
     * @param array<string, array{sunday_services_count: int, sunday_attended_total: int, sunday_communion_total: int}> $serviceBucketsByPeriod
     */
    private function reconcileSundayRollupTable(
        string $table,
        string $periodCol,
        array $predecessorIds,
        int $targetId,
        array $serviceBucketsByPeriod,
        string $now,
    ): void {
        if (
            ! $this->db->tableExists($table)
            || ! $this->db->fieldExists('diocese_id', $table)
            || ! $this->db->fieldExists($periodCol, $table)
        ) {
            return;
        }

        $hasServicesCount = $this->db->fieldExists('sunday_services_count', $table);
        $hasAttendedTotal = $this->db->fieldExists('sunday_attended_total', $table);
        $hasCommunionTotal = $this->db->fieldExists('sunday_communion_total', $table);
        $hasGeneratedAt   = $this->db->fieldExists('generated_at', $table);
        $hasCreatedAt     = $this->db->fieldExists('created_at', $table);
        $hasUpdatedAt     = $this->db->fieldExists('updated_at', $table);

        $selectCols = [$periodCol];
        if ($hasServicesCount) {
            $selectCols[] = 'sunday_services_count';
        }
        if ($hasAttendedTotal) {
            $selectCols[] = 'sunday_attended_total';
        }
        if ($hasCommunionTotal) {
            $selectCols[] = 'sunday_communion_total';
        }

        $allDioceseIds = array_values(array_unique(array_merge([$targetId], $predecessorIds)));

        $existingRows = $this->db->table($table)
            ->select(implode(', ', $selectCols))
            ->whereIn('diocese_id', $allDioceseIds)
            ->orderBy('diocese_id', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $finalBuckets = $serviceBucketsByPeriod;

        foreach ($existingRows as $row) {
            $period = (string) ($row[$periodCol] ?? '');
            if ($period === '' || isset($serviceBucketsByPeriod[$period])) {
                continue;
            }

            if (! isset($finalBuckets[$period])) {
                $finalBuckets[$period] = [
                    'sunday_services_count'  => 0,
                    'sunday_attended_total'  => 0,
                    'sunday_communion_total' => 0,
                ];
            }

            $finalBuckets[$period]['sunday_services_count']  += (int) ($row['sunday_services_count'] ?? 0);
            $finalBuckets[$period]['sunday_attended_total']  += (int) ($row['sunday_attended_total'] ?? 0);
            $finalBuckets[$period]['sunday_communion_total'] += (int) ($row['sunday_communion_total'] ?? 0);
        }

        $this->db->table($table)
            ->whereIn('diocese_id', $allDioceseIds)
            ->delete();

        if ($finalBuckets === []) {
            return;
        }

        ksort($finalBuckets, SORT_STRING);

        foreach ($finalBuckets as $period => $totals) {
            $insert = [
                'diocese_id' => $targetId,
                $periodCol   => $period,
            ];
            if ($hasServicesCount) {
                $insert['sunday_services_count'] = $totals['sunday_services_count'];
            }
            if ($hasAttendedTotal) {
                $insert['sunday_attended_total'] = $totals['sunday_attended_total'];
            }
            if ($hasCommunionTotal) {
                $insert['sunday_communion_total'] = $totals['sunday_communion_total'];
            }
            if ($hasGeneratedAt) {
                $insert['generated_at'] = $now;
            }
            if ($hasCreatedAt) {
                $insert['created_at'] = $now;
            }
            if ($hasUpdatedAt) {
                $insert['updated_at'] = $now;
            }

            $this->db->table($table)->insert($insert);
        }
    }

    /**
     * @param list<int> $predecessorIds
     */
    private function dissolveEmptyPredecessors(array $predecessorIds): void
    {
        $blockingChecks = [
            ['parish', 'diocese_id'],
            ['deanery', 'diocese_id'],
            ['profile', 'diocese_id'],
            ['leadership_position', 'diocese_id'],
            ['event', 'scope_diocese_id'],
            ['event', 'organizer_diocese_id'],
            ['event_calendar', 'diocese_id'],
            ['followup_sequence', 'diocese_id'],
            ['followup_template', 'diocese_id'],
            ['liturgical_calendar_entries', 'owner_diocese_id'],
            ['user_registration_requests', 'diocese_id'],
            ['clergy_canonical_status', 'diocese_id'],
            ['clergy_appointment_request', 'diocese_id'],
            ['parish_report_signature', 'diocese_id'],
        ];

        $cleanupTables = [
            'diocese_setting',
            'diocese_admin_primary',
            'diocese_alias',
            'diocesan_attendance_monthly',
            'diocesan_sunday_monthly_metrics',
            'diocesan_sunday_weekly_metrics',
        ];

        foreach ($predecessorIds as $oldId) {
            $hasRemaining = false;
            foreach ($blockingChecks as [$table, $column]) {
                if ($this->db->tableExists($table) && $this->db->fieldExists($column, $table)) {
                    $cnt = (int) $this->db->table($table)->where($column, $oldId)->countAllResults();
                    if ($cnt > 0) {
                        $hasRemaining = true;
                        break;
                    }
                }
            }

            if ($hasRemaining) {
                continue;
            }

            foreach ($cleanupTables as $table) {
                if ($this->db->tableExists($table) && $this->db->fieldExists('diocese_id', $table)) {
                    $this->db->table($table)->where('diocese_id', $oldId)->delete();
                }
            }

            $this->db->table('diocese')->where('id', $oldId)->delete();
        }
    }

    private function normalizeName(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? $value;

        return trim((string) (preg_replace('/\s+/', ' ', $value) ?? $value));
    }
}
