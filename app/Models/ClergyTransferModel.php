<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/** Letters Dimissory workflow row (Canons III.9.4 / III.7.6.b). State machine lives in ClergyTransferService. */
class ClergyTransferModel extends Model
{
    public const OPEN_STATUSES     = ['requested', 'issued', 'on_hold'];
    public const TERMINAL_STATUSES = ['accepted', 'declined', 'refused', 'withdrawn', 'void'];

    protected $table            = 'clergy_transfer';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'person_id', 'user_id', 'order_code', 'from_diocese_id', 'to_diocese_id', 'to_parish_id',
        'called_to_cure', 'status_code', 'request_evidence_reference',
        'intent_acknowledged_by_user_id', 'intent_acknowledged_at',
        'letters_evidence_reference', 'pension_statement_reference', 'good_standing_certified_at',
        'issued_on', 'valid_until', 'issued_authority_type', 'issued_by_user_id', 'issued_attestation_count',
        'received_on', 'accept_by', 'acceptance_evidence_reference', 'accepted_on',
        'accepted_authority_type', 'accepted_by_user_id', 'accepted_attestation_count',
        'certificate_issued_on', 'certificate_issued_by_user_id', 'prior_refusal_cleared', 'committee_size_snapshot',
        'issued_committee_size_snapshot', 'accepted_committee_size_snapshot',
        'decided_by_user_id', 'decided_at', 'decision_reason_code',
    ];

    protected bool $allowEmptyInserts = false;
    protected bool $updateOnlyChanged = true;

    protected array $casts = [
        'person_id'                => '?int',
        'user_id'                  => '?int',
        'from_diocese_id'          => '?int',
        'to_diocese_id'            => '?int',
        'to_parish_id'             => '?int',
        'called_to_cure'           => '?bool',
        'prior_refusal_cleared'    => '?bool',
        'issued_by_user_id'        => '?int',
        'issued_attestation_count' => '?int',
        'accepted_by_user_id'              => '?int',
        'accepted_attestation_count'       => '?int',
        'certificate_issued_by_user_id'    => '?int',
        'committee_size_snapshot'  => '?int',
        'issued_committee_size_snapshot'   => '?int',
        'accepted_committee_size_snapshot' => '?int',
        'decided_by_user_id'       => '?int',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
}
