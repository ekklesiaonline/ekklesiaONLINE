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
}
