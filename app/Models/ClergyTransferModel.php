<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/** Letters Dimissory workflow row (Canons III.9.4 / III.7.6.b). State machine lives in ClergyTransferService. */
class ClergyTransferModel extends Model
{
    public const OPEN_STATUSES       = ['requested', 'issued', 'on_hold'];
    public const TERMINAL_STATUSES   = ['accepted', 'declined', 'refused', 'withdrawn', 'void'];
    public const INITIATION_CHANNELS = ['cleric_portal', 'diocesan_office'];
    public const SIGNIFICATION_METHODS = ['written_letter', 'email', 'in_person', 'portal'];
    public const DELIVERY_METHODS    = ['portal_and_email', 'email', 'certified_mail', 'hand_delivered'];

    protected $table            = 'clergy_transfer';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'person_id', 'user_id', 'order_code', 'from_diocese_id', 'to_diocese_id', 'to_parish_id',
        'called_to_cure', 'status_code', 'request_evidence_reference',
        'initiated_by_user_id', 'initiation_channel', 'signified_on', 'signification_method', 'prepared_by_user_id',
        'intent_acknowledged_by_user_id', 'intent_acknowledged_at',
        'letters_evidence_reference', 'pension_statement_reference', 'good_standing_certified_at',
        'issued_on', 'valid_until', 'issued_authority_type', 'issued_by_user_id', 'issued_attestation_count',
        'received_on', 'accept_by', 'acceptance_evidence_reference', 'accepted_on',
        'accepted_authority_type', 'accepted_by_user_id', 'accepted_attestation_count',
        'certificate_issued_on', 'certificate_issued_by_user_id',
        'delivered_to_cleric_at', 'delivered_by_user_id', 'delivery_method', 'delivery_reference',
        'prior_refusal_cleared', 'committee_size_snapshot',
        'issued_committee_size_snapshot', 'accepted_committee_size_snapshot',
        'decided_by_user_id', 'decided_at', 'decision_reason_code', 'withdrawal_evidence_reference',
    ];

    protected bool $allowEmptyInserts = false;
    protected bool $updateOnlyChanged = true;

    protected array $casts = [
        'person_id'                        => '?int',
        'user_id'                          => '?int',
        'from_diocese_id'                  => '?int',
        'to_diocese_id'                    => '?int',
        'to_parish_id'                     => '?int',
        'called_to_cure'                   => '?bool',
        'initiated_by_user_id'             => '?int',
        'prepared_by_user_id'              => '?int',
        'delivered_by_user_id'             => '?int',
        'prior_refusal_cleared'            => '?bool',
        'issued_by_user_id'                => '?int',
        'issued_attestation_count'         => '?int',
        'accepted_by_user_id'              => '?int',
        'accepted_attestation_count'       => '?int',
        'certificate_issued_by_user_id'    => '?int',
        'committee_size_snapshot'          => '?int',
        'issued_committee_size_snapshot'   => '?int',
        'accepted_committee_size_snapshot' => '?int',
        'decided_by_user_id'               => '?int',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Single-query KPI summary counts for a diocese's transfer queue.
     *
     * @return array{
     *   pending_outgoing: int,
     *   pending_incoming: int,
     *   on_hold: int,
     *   awaiting_certificate: int,
     *   expiring_soon: int
     * }
     */
    public function countSummaryForDiocese(int $dioceseId, ?string $asOf = null): array
    {
        $empty = [
            'pending_outgoing'     => 0,
            'pending_incoming'     => 0,
            'on_hold'              => 0,
            'awaiting_certificate' => 0,
            'expiring_soon'        => 0,
        ];
        if ($dioceseId <= 0 || ! $this->db->tableExists($this->table)) {
            return $empty;
        }

        $today = $asOf !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) === 1 ? $asOf : date('Y-m-d');
        $soonCutoff = (new \DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');

        $table = $this->db->prefixTable($this->table);
        $row = $this->db->query(
            'SELECT '
            . "SUM(CASE WHEN from_diocese_id = ? AND status_code IN ('requested','issued','on_hold') THEN 1 ELSE 0 END) AS pending_outgoing, "
            . "SUM(CASE WHEN to_diocese_id = ? AND status_code IN ('requested','issued','on_hold') THEN 1 ELSE 0 END) AS pending_incoming, "
            . "SUM(CASE WHEN status_code = 'on_hold' THEN 1 ELSE 0 END) AS on_hold, "
            . "SUM(CASE WHEN to_diocese_id = ? AND status_code = 'accepted' AND certificate_issued_on IS NULL THEN 1 ELSE 0 END) AS awaiting_certificate, "
            . "SUM(CASE WHEN status_code IN ('issued','on_hold') AND ("
            . "  (received_on IS NULL AND valid_until IS NOT NULL AND valid_until >= ? AND valid_until <= ?) "
            . "  OR (called_to_cure = 1 AND accept_by IS NOT NULL AND accept_by >= ? AND accept_by <= ?)"
            . ") THEN 1 ELSE 0 END) AS expiring_soon "
            . "FROM {$table} "
            . 'WHERE from_diocese_id = ? OR to_diocese_id = ?',
            [$dioceseId, $dioceseId, $dioceseId, $today, $soonCutoff, $today, $soonCutoff, $dioceseId, $dioceseId]
        )->getRowArray();

        if (! is_array($row)) {
            return $empty;
        }

        return [
            'pending_outgoing'     => (int) ($row['pending_outgoing'] ?? 0),
            'pending_incoming'     => (int) ($row['pending_incoming'] ?? 0),
            'on_hold'              => (int) ($row['on_hold'] ?? 0),
            'awaiting_certificate' => (int) ($row['awaiting_certificate'] ?? 0),
            'expiring_soon'        => (int) ($row['expiring_soon'] ?? 0),
        ];
    }
}
