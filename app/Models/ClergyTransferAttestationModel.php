<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/** One Standing Committee member's signature on an issue/accept act (rows are never edited or deleted). */
class ClergyTransferAttestationModel extends Model
{
    protected $table            = 'clergy_transfer_attestation';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'transfer_id', 'action', 'member_id', 'meeting_date', 'minutes_reference',
        'evidence_reference', 'committee_size_snapshot', 'attested_at',
    ];

    protected bool $allowEmptyInserts = false;
    protected bool $updateOnlyChanged = true;

    protected array $casts = [
        'transfer_id'             => '?int',
        'member_id'               => '?int',
        'committee_size_snapshot' => '?int',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = '';

    /**
     * Batch-load attestations keyed by transfer_id to avoid N+1 queries on queue listings.
     *
     * @param list<int> $transferIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function listGroupedByTransferIds(array $transferIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $transferIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === [] || ! $this->db->tableExists($this->table)) {
            return [];
        }

        $rows = $this->db->table('clergy_transfer_attestation cta')
            ->select(
                'cta.*, lp.user_id, lp.role_code, lp.member_class, '
                . 'COALESCE(p.nickname, p.first_name) AS first_name, p.last_name'
            )
            ->join('leadership_position lp', 'lp.id = cta.member_id', 'left')
            ->join('profile p', 'p.user_id = lp.user_id', 'left')
            ->whereIn('cta.transfer_id', $cleanIds)
            ->orderBy('cta.attested_at', 'ASC')
            ->orderBy('cta.id', 'ASC')
            ->get()
            ->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $tid = (int) ($row['transfer_id'] ?? 0);
            if ($tid > 0) {
                $grouped[$tid][] = $row;
            }
        }

        return $grouped;
    }
}
