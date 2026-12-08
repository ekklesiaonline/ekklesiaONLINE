<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * A person can hold one canonical record for each order. The application
 * already treats the first row as authoritative; this index makes that
 * invariant enforceable and closes the insert side of concurrent reviews.
 */
class EnforceUniqueClergyOrdinationOrder extends Migration
{
    private const INDEX_NAME = 'uniq_clergy_ordination_person_order';

    public function up()
    {
        if (! $this->db->tableExists('clergy_ordination')) {
            throw new RuntimeException('Missing canonical table: clergy_ordination');
        }

        $duplicates = $this->db->query(
            'SELECT person_id, order_code, COUNT(*) AS row_count
             FROM ' . $this->db->protectIdentifiers('clergy_ordination', true) . '
             GROUP BY person_id, order_code
             HAVING COUNT(*) > 1
             ORDER BY person_id, order_code
             LIMIT 5'
        )->getResultArray();
        if ($duplicates !== []) {
            $examples = array_map(
                static fn (array $row): string => 'person ' . $row['person_id'] . ' / ' . $row['order_code']
                    . ' (' . $row['row_count'] . ' rows)',
                $duplicates
            );
            throw new RuntimeException(
                'Duplicate clergy ordination rows must be reviewed manually before adding the canonical unique key: '
                . implode('; ', $examples)
            );
        }

        if (! isset($this->db->getIndexData('clergy_ordination')[self::INDEX_NAME])) {
            $this->forge->addKey(['person_id', 'order_code'], false, true, self::INDEX_NAME);
            $this->forge->processIndexes('clergy_ordination');
        }
    }

    public function down()
    {
        if (! $this->db->tableExists('clergy_ordination')) {
            return;
        }

        $indexes = $this->db->getIndexData('clergy_ordination');
        if (! isset($indexes[self::INDEX_NAME])) {
            return;
        }

        // The unique composite also satisfies the person_id foreign-key index
        // requirement. Keep an explicit person_id key behind before dropping it.
        if (! isset($indexes['idx_clergy_ordination_person'])) {
            $this->forge->addKey('person_id', false, false, 'idx_clergy_ordination_person');
            $this->forge->processIndexes('clergy_ordination');
        }
        $this->forge->dropKey('clergy_ordination', self::INDEX_NAME);
    }
}
