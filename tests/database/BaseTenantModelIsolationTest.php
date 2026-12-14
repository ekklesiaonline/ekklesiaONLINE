<?php

use App\Models\DonationModel;
use App\Models\ExpenseModel;
use App\Models\FundModel;
use App\Models\ParishBudgetModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Regression suite for Phase 1 BaseTenantModel write/count/read isolation
 * and Finance model migration (FundModel, ExpenseModel, ParishBudgetModel).
 *
 * @internal
 */
final class BaseTenantModelIsolationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rebuildSchema();
        session()->remove('selected_parish_id');
        session()->remove('default_parish_id');
        auth()->logout();
    }

    protected function tearDown(): void
    {
        session()->remove('selected_parish_id');
        session()->remove('default_parish_id');
        auth()->logout();
        parent::tearDown();
    }

    public function testCrossParishReadsAndCountsAreIsolatedAcrossFinanceModels(): void
    {
        $parishA = $this->insertParish('St. Jude Parish');
        $parishB = $this->insertParish('St. Mark Parish');

        $fundA = $this->insertFund($parishA, 'Parish A Operating');
        $fundB = $this->insertFund($parishB, 'Parish B Operating');

        $coaIncome  = $this->insertChartAccount('4010', 'General Offering', 'income', 'offering');
        $coaExpense = $this->insertChartAccount('6010', 'Utilities', 'expense', 'utilities');

        $expenseA = $this->insertExpense($parishA, $fundA, $coaExpense, 'Electric Bill A', 125.50);
        $expenseB = $this->insertExpense($parishB, $fundB, $coaExpense, 'Electric Bill B', 250.75);

        $budgetA = $this->insertBudget($parishA, $coaIncome, 2026, 5000.00);
        $budgetB = $this->insertBudget($parishB, $coaIncome, 2026, 8000.00);

        $donationA = $this->insertDonation($parishA, $fundA, $coaIncome, '100.00');
        $donationB = $this->insertDonation($parishB, $fundB, $coaIncome, '200.00');

        session()->set('selected_parish_id', $parishA);

        $fundModel     = new FundModel();
        $expenseModel  = new ExpenseModel();
        $budgetModel   = new ParishBudgetModel();
        $donationModel = new DonationModel();

        // Cross-parish find() returns null
        $this->assertNotNull($fundModel->find($fundA));
        $this->assertNull($fundModel->find($fundB));
        $this->assertNotNull($expenseModel->find($expenseA));
        $this->assertNull($expenseModel->find($expenseB));
        $this->assertNotNull($budgetModel->find($budgetA));
        $this->assertNull($budgetModel->find($budgetB));
        $this->assertNotNull($donationModel->find($donationA));
        $this->assertNull($donationModel->find($donationB));

        // findAll() & first() only return Parish A rows
        $this->assertCount(1, $fundModel->findAll());
        $this->assertSame($fundA, (int) $fundModel->first()['id']);
        $this->assertCount(1, $expenseModel->findAll());
        $this->assertSame($expenseA, (int) $expenseModel->first()['id']);
        $this->assertCount(1, $budgetModel->findAll());
        $this->assertSame($budgetA, (int) $budgetModel->first()['id']);
        $this->assertCount(1, $donationModel->findAll());
        $this->assertSame($donationA, (int) $donationModel->first()['id']);

        // countAllResults() only counts Parish A rows
        $this->assertSame(1, $fundModel->countAllResults());
        $this->assertSame(1, $expenseModel->countAllResults());
        $this->assertSame(1, $budgetModel->countAllResults());
        $this->assertSame(1, $donationModel->countAllResults());
    }

    public function testCrossParishUpdateAndDeleteAffectZeroRows(): void
    {
        $parishA = $this->insertParish('Parish Alpha');
        $parishB = $this->insertParish('Parish Beta');

        $fundB = $this->insertFund($parishB, 'Beta Untouched Fund');
        $coaExpense = $this->insertChartAccount('6020', 'Supplies', 'expense', 'supplies');
        $expenseB = $this->insertExpense($parishB, $fundB, $coaExpense, 'Beta Supplies', 75.00);
        $budgetB = $this->insertBudget($parishB, $coaExpense, 2026, 1200.00);

        session()->set('selected_parish_id', $parishA);

        $fundModel    = new FundModel();
        $expenseModel = new ExpenseModel();
        $budgetModel  = new ParishBudgetModel();

        // Attempt cross-parish updates while scoped to Parish A
        $fundModel->update($fundB, ['name' => 'Tampered Fund']);
        $this->assertSame(0, $this->db->affectedRows());

        $expenseModel->update($expenseB, ['description' => 'Tampered Expense']);
        $this->assertSame(0, $this->db->affectedRows());

        $budgetModel->update($budgetB, ['budget_amount' => 99999.00]);
        $this->assertSame(0, $this->db->affectedRows());

        // Attempt cross-parish deletes while scoped to Parish A
        $fundModel->delete($fundB);
        $this->assertSame(0, $this->db->affectedRows());

        $expenseModel->delete($expenseB);
        $this->assertSame(0, $this->db->affectedRows());

        $budgetModel->delete($budgetB);
        $this->assertSame(0, $this->db->affectedRows());

        // Verify Parish B records remain completely intact in DB
        $storedFund = $this->db->table('fund')->where('id', $fundB)->get()->getRowArray();
        $this->assertNotNull($storedFund);
        $this->assertSame('Beta Untouched Fund', $storedFund['name']);

        $storedExpense = $this->db->table('expense')->where('id', $expenseB)->get()->getRowArray();
        $this->assertNotNull($storedExpense);
        $this->assertSame('Beta Supplies', $storedExpense['description']);

        $storedBudget = $this->db->table('parish_budget')->where('id', $budgetB)->get()->getRowArray();
        $this->assertNotNull($storedBudget);
        $this->assertEqualsWithDelta(1200.00, (float) $storedBudget['budget_amount'], 0.01);
    }

    public function testNoSessionFailsClosedOnReadsCountsUpdatesAndDeletes(): void
    {
        $parishA = $this->insertParish('Isolated Parish');
        $fundA   = $this->insertFund($parishA, 'Protected Fund');

        $fundModel = new FundModel();

        $this->assertNull($fundModel->find($fundA));
        $this->assertSame([], $fundModel->findAll());
        $this->assertNull($fundModel->first());
        $this->assertSame(0, $fundModel->countAllResults());

        $fundModel->update($fundA, ['name' => 'Hijacked']);
        $this->assertSame(0, $this->db->affectedRows());

        $fundModel->delete($fundA);
        $this->assertSame(0, $this->db->affectedRows());

        $stored = $this->db->table('fund')->where('id', $fundA)->get()->getRowArray();
        $this->assertNotNull($stored);
        $this->assertSame('Protected Fund', $stored['name']);
    }

    public function testForParishAndWithoutTenantScopeAreOneShot(): void
    {
        $parishA = $this->insertParish('Parish One');
        $parishB = $this->insertParish('Parish Two');

        $fundA = $this->insertFund($parishA, 'Fund One');
        $fundB = $this->insertFund($parishB, 'Fund Two');

        $fundModel = new FundModel();

        // forParish() works for one call and resets immediately
        $foundB = $fundModel->forParish($parishB)->find($fundB);
        $this->assertIsArray($foundB);
        $this->assertSame($fundB, (int) $foundB['id']);

        // Next call falls back to fail-closed (no session)
        $this->assertNull($fundModel->find($fundB));
        $this->assertSame(0, $fundModel->countAllResults());

        // withoutTenantScope() returns all rows for one call and resets
        $allFunds = $fundModel->withoutTenantScope()->findAll();
        $this->assertCount(2, $allFunds);
        $this->assertSame([], $fundModel->findAll());

        // With session set to Parish A, forParish(B) only affects that one call
        session()->set('selected_parish_id', $parishA);
        $this->assertSame($fundB, (int) $fundModel->forParish($parishB)->find($fundB)['id']);
        $this->assertNull($fundModel->find($fundB));
        $this->assertSame($fundA, (int) $fundModel->find($fundA)['id']);
    }

    public function testCountAllResultsFalsePreservesOneShotOverrideForPaginatePattern(): void
    {
        $parishA = $this->insertParish('Paginate Parish A');
        $parishB = $this->insertParish('Paginate Parish B');

        $this->insertFund($parishA, 'Fund A1');
        $this->insertFund($parishB, 'Fund B1');
        $this->insertFund($parishB, 'Fund B2');

        $fundModel = new FundModel();

        // Simulate Model::paginate(): countAllResults(false) followed by findAll()
        $count = $fundModel->forParish($parishB)->countAllResults(false);
        $rows  = $fundModel->findAll();

        $this->assertSame(2, $count);
        $this->assertCount(2, $rows);

        // Override is now consumed; subsequent call fails closed
        $this->assertSame(0, $fundModel->countAllResults());
    }

    public function testUnscopedUpdateWithoutIdOrWhereStillThrowsDatabaseException(): void
    {
        $parishA = $this->insertParish('Guard Parish');
        $this->insertFund($parishA, 'Guard Fund');
        session()->set('selected_parish_id', $parishA);

        $fundModel = new FundModel();

        $this->expectException(DatabaseException::class);
        $fundModel->update(null, ['name' => 'Should Not Run']);
    }

    public function testExpenseModelPreservesCastsWhenExtendingBaseTenantModel(): void
    {
        $parishA    = $this->insertParish('Cast Parish');
        $fundA      = $this->insertFund($parishA, 'Cast Fund');
        $coaExpense = $this->insertChartAccount('6030', 'Office', 'expense', 'office');
        $expenseId  = $this->insertExpense($parishA, $fundA, $coaExpense, 'Printer Ink', 42.25);

        session()->set('selected_parish_id', $parishA);

        $expense = (new ExpenseModel())->find($expenseId);

        $this->assertIsArray($expense);
        $this->assertIsInt($expense['id']);
        $this->assertIsInt($expense['parish_id']);
        $this->assertIsFloat($expense['amount']);
        $this->assertEqualsWithDelta(42.25, $expense['amount'], 0.001);
    }

    private function insertParish(string $name): int
    {
        $this->db->table('parish')->insert([
            'name'       => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertFund(int $parishId, string $name): int
    {
        $this->db->table('fund')->insert([
            'parish_id'  => $parishId,
            'name'       => $name,
            'fund_type'  => 'unrestricted',
            'is_active'  => 1,
            'is_locked'  => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertChartAccount(string $code, string $name, string $type, string $category): int
    {
        $this->db->table('chart_of_accounts')->insert([
            'code'         => $code,
            'name'         => $name,
            'account_type' => $type,
            'category'     => $category,
            'is_active'    => 1,
            'allow_budget' => 1,
            'sort_order'   => 10,
            'scope_type'   => 'system',
            'scope_id'     => null,
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function insertExpense(int $parishId, int $fundId, int $coaId, string $desc, float $amount): int
    {
        return (int) (new ExpenseModel())->insert([
            'parish_id'        => $parishId,
            'fund_id'          => $fundId,
            'description'      => $desc,
            'amount'           => $amount,
            'category'         => 'utilities',
            'chart_account_id' => $coaId,
            'date'             => '2026-10-01',
        ], true);
    }

    private function insertBudget(int $parishId, int $coaId, int $year, float $amount): int
    {
        return (int) (new ParishBudgetModel())->insert([
            'parish_id'        => $parishId,
            'chart_account_id' => $coaId,
            'fiscal_year'      => $year,
            'budget_amount'    => $amount,
        ], true);
    }

    private function insertDonation(int $parishId, int $fundId, int $coaId, string $amount): int
    {
        return (int) (new DonationModel())->insert([
            'parish_id'        => $parishId,
            'fund_id'          => $fundId,
            'chart_account_id' => $coaId,
            'date'             => '2026-10-01',
            'amount'           => $amount,
            'category'         => 'offering',
        ], true);
    }

    private function rebuildSchema(): void
    {
        $forge = \Config\Database::forge();
        foreach (['donation', 'parish_budget', 'expense', 'fund', 'chart_of_accounts', 'parish'] as $table) {
            $forge->dropTable($table, true);
        }

        $forge->addField([
            'id'         => ['type' => 'INTEGER', 'auto_increment' => true],
            'name'       => ['type' => 'VARCHAR', 'constraint' => 255],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('parish', true);

        $forge->addField([
            'id'           => ['type' => 'INTEGER', 'auto_increment' => true],
            'code'         => ['type' => 'VARCHAR', 'constraint' => 50],
            'name'         => ['type' => 'VARCHAR', 'constraint' => 255],
            'account_type' => ['type' => 'VARCHAR', 'constraint' => 50],
            'category'     => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'is_active'    => ['type' => 'INTEGER', 'default' => 1],
            'allow_budget' => ['type' => 'INTEGER', 'default' => 1],
            'sort_order'   => ['type' => 'INTEGER', 'default' => 0],
            'scope_type'   => ['type' => 'VARCHAR', 'constraint' => 50, 'default' => 'system'],
            'scope_id'     => ['type' => 'INTEGER', 'null' => true],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
            'updated_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('chart_of_accounts', true);

        $forge->addField([
            'id'                  => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'           => ['type' => 'INTEGER'],
            'name'                => ['type' => 'VARCHAR', 'constraint' => 255],
            'description'         => ['type' => 'TEXT', 'null' => true],
            'fund_type'           => ['type' => 'VARCHAR', 'constraint' => 50],
            'restriction_purpose' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'chart_account_id'    => ['type' => 'INTEGER', 'null' => true],
            'is_active'           => ['type' => 'INTEGER', 'default' => 1],
            'is_locked'           => ['type' => 'INTEGER', 'default' => 0],
            'created_by'          => ['type' => 'INTEGER', 'null' => true],
            'created_at'          => ['type' => 'DATETIME', 'null' => true],
            'updated_at'          => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('fund', true);

        $forge->addField([
            'id'                    => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'             => ['type' => 'INTEGER'],
            'fund_id'               => ['type' => 'INTEGER', 'null' => true],
            'description'           => ['type' => 'TEXT'],
            'amount'                => ['type' => 'DECIMAL', 'constraint' => '12,2'],
            'category'              => ['type' => 'VARCHAR', 'constraint' => 100],
            'category_id'           => ['type' => 'INTEGER', 'null' => true],
            'chart_account_id'      => ['type' => 'INTEGER', 'null' => true],
            'date'                  => ['type' => 'DATE'],
            'approved_by'           => ['type' => 'INTEGER', 'null' => true],
            'notes'                 => ['type' => 'TEXT', 'null' => true],
            'is_capital'            => ['type' => 'INTEGER', 'default' => 0],
            'receipt_path'          => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'receipt_original_name' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'receipt_mime_type'     => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'receipt_file_size'     => ['type' => 'INTEGER', 'null' => true],
            'created_at'            => ['type' => 'DATETIME', 'null' => true],
            'updated_at'            => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('expense', true);

        $forge->addField([
            'id'               => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'        => ['type' => 'INTEGER'],
            'chart_account_id' => ['type' => 'INTEGER'],
            'fiscal_year'      => ['type' => 'INTEGER'],
            'budget_amount'    => ['type' => 'DECIMAL', 'constraint' => '12,2'],
            'created_by'       => ['type' => 'INTEGER', 'null' => true],
            'updated_by'       => ['type' => 'INTEGER', 'null' => true],
            'created_at'       => ['type' => 'DATETIME', 'null' => true],
            'updated_at'       => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('parish_budget', true);

        $forge->addField([
            'id'                  => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'           => ['type' => 'INTEGER'],
            'fund_id'             => ['type' => 'INTEGER', 'null' => true],
            'user_id'             => ['type' => 'INTEGER', 'null' => true],
            'person_id'           => ['type' => 'INTEGER', 'null' => true],
            'date'                => ['type' => 'DATE'],
            'amount'              => ['type' => 'VARCHAR', 'constraint' => 512],
            'category'            => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'category_id'         => ['type' => 'INTEGER', 'null' => true],
            'chart_account_id'    => ['type' => 'INTEGER', 'null' => true],
            'payment_method'      => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'notes'               => ['type' => 'TEXT', 'null' => true],
            'is_restricted'       => ['type' => 'INTEGER', 'default' => 0],
            'restriction_purpose' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'deleted_at'          => ['type' => 'DATETIME', 'null' => true],
            'created_at'          => ['type' => 'DATETIME', 'null' => true],
            'updated_at'          => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('donation', true);
    }
}
