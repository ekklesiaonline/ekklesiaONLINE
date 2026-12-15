<?php

use App\Models\CallTaskModel;
use App\Models\PersonNoteModel;
use App\Models\ServiceModel;
use App\Models\ServiceWorshipItemModel;
use App\Models\TeamModel;
use App\Models\VestryMeetingModel;
use App\Models\VolunteerTeamModel;
use App\Models\WorshipSongModel;
use App\Services\CallTaskSyncService;
use CodeIgniter\Shield\Auth;
use CodeIgniter\Shield\Authentication\Authenticators\Session as SessionAuthenticator;
use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;

/**
 * Regression suite for Wave 2 BaseTenantModel migration across Worship,
 * Volunteer, Clergy, and Parish models.
 *
 * @internal
 */
final class BaseTenantModelWave2IsolationTest extends CIUnitTestCase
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
        Services::reset(true);
        parent::tearDown();
    }

    public function testCrossParishReadsAndCountsAreIsolatedAcrossWave2Models(): void
    {
        $parishA = $this->insertParish('St. John Parish');
        $parishB = $this->insertParish('St. Paul Parish');

        $personA = $this->insertPerson('Alice', 'Member');
        $personB = $this->insertPerson('Bob', 'Visitor');
        $userA   = $this->insertUser('alice_wave2', 'alice.wave2@example.org');

        $songA    = $this->insertWorshipSong($parishA, 'Amazing Grace A');
        $songB    = $this->insertWorshipSong($parishB, 'Amazing Grace B');
        $serviceA = $this->insertService($parishA, '2026-12-06');
        $serviceB = $this->insertService($parishB, '2026-12-06');
        $itemA    = $this->insertWorshipItem($parishA, $serviceA, 'Opening Hymn A');
        $itemB    = $this->insertWorshipItem($parishB, $serviceB, 'Opening Hymn B');
        $teamA    = $this->insertTeam($parishA, 'Altar Guild A');
        $teamB    = $this->insertTeam($parishB, 'Altar Guild B');
        $vestryA  = $this->insertVestryMeeting($parishA, '2026-11-15');
        $vestryB  = $this->insertVestryMeeting($parishB, '2026-11-15');
        $noteA    = $this->insertPersonNote($parishA, $personA, $userA, 'Note for Parish A');
        $noteB    = $this->insertPersonNote($parishB, $personB, $userA, 'Note for Parish B');
        $taskA    = $this->insertCallTask($parishA, $personA, 'Call Alice');
        $taskB    = $this->insertCallTask($parishB, $personB, 'Call Bob');

        session()->set('selected_parish_id', $parishA);

        $models = [
            [new WorshipSongModel(), $songA, $songB],
            [new ServiceModel(), $serviceA, $serviceB],
            [new ServiceWorshipItemModel(), $itemA, $itemB],
            [new TeamModel(), $teamA, $teamB],
            [new VolunteerTeamModel(), $teamA, $teamB],
            [new VestryMeetingModel(), $vestryA, $vestryB],
            [new PersonNoteModel(), $noteA, $noteB],
            [new CallTaskModel(), $taskA, $taskB],
        ];

        foreach ($models as [$model, $idA, $idB]) {
            $class = get_class($model);
            $this->assertNotNull($model->find($idA), $class . ' should find Parish A row');
            $this->assertNull($model->find($idB), $class . ' must not find Parish B row');
            $this->assertCount(1, $model->findAll(), $class . ' findAll() must return only Parish A');
            $this->assertSame($idA, (int) $model->first()['id'], $class . ' first() must return Parish A');
            $this->assertSame(1, $model->countAllResults(), $class . ' countAllResults() must count only Parish A');
        }
    }

    public function testCrossParishUpdateAndDeleteAffectZeroRows(): void
    {
        $parishA = $this->insertParish('Parish One');
        $parishB = $this->insertParish('Parish Two');

        $personB = $this->insertPerson('Target', 'Person');
        $userA   = $this->insertUser('writer_wave2', 'writer.wave2@example.org');

        $songB    = $this->insertWorshipSong($parishB, 'Untouched Song');
        $serviceB = $this->insertService($parishB, '2026-12-13');
        $itemB    = $this->insertWorshipItem($parishB, $serviceB, 'Untouched Item');
        $teamB    = $this->insertTeam($parishB, 'Untouched Team');
        $vestryB  = $this->insertVestryMeeting($parishB, '2026-11-20');
        $noteB    = $this->insertPersonNote($parishB, $personB, $userA, 'Untouched Note');
        $taskB    = $this->insertCallTask($parishB, $personB, 'Untouched Task');

        session()->set('selected_parish_id', $parishA);

        $songModel    = new WorshipSongModel();
        $serviceModel = new ServiceModel();
        $itemModel    = new ServiceWorshipItemModel();
        $teamModel    = new VolunteerTeamModel();
        $vestryModel  = new VestryMeetingModel();
        $noteModel    = new PersonNoteModel();
        $taskModel    = new CallTaskModel();

        // Cross-parish updates while scoped to Parish A must affect 0 rows
        $songModel->update($songB, ['title' => 'Tampered Song']);
        $this->assertSame(0, $this->db->affectedRows());

        $serviceModel->update($serviceB, ['notes' => 'Tampered Service']);
        $this->assertSame(0, $this->db->affectedRows());

        $itemModel->update($itemB, ['title' => 'Tampered Item']);
        $this->assertSame(0, $this->db->affectedRows());

        $teamModel->update($teamB, ['name' => 'Tampered Team']);
        $this->assertSame(0, $this->db->affectedRows());

        $vestryModel->update($vestryB, ['minutes_text' => 'Tampered Minutes']);
        $this->assertSame(0, $this->db->affectedRows());

        $noteModel->update($noteB, ['note' => 'Tampered Note']);
        $this->assertSame(0, $this->db->affectedRows());

        $taskModel->markCompleted($taskB);
        $this->assertSame(0, $this->db->affectedRows());

        // Cross-parish deletes while scoped to Parish A must affect 0 rows
        foreach ([
            [$songModel, $songB],
            [$serviceModel, $serviceB],
            [$itemModel, $itemB],
            [$teamModel, $teamB],
            [$vestryModel, $vestryB],
            [$noteModel, $noteB],
            [$taskModel, $taskB],
        ] as [$model, $idB]) {
            $model->delete($idB);
            $this->assertSame(0, $this->db->affectedRows(), get_class($model) . ' delete must affect 0 cross-parish rows');
            $this->assertNotNull($model->forParish($parishB)->find($idB));
        }

        $this->assertSame('Untouched Song', $songModel->forParish($parishB)->find($songB)['title']);
        $this->assertSame('pending', $taskModel->forParish($parishB)->find($taskB)['status']);
    }

    public function testFailClosedWithoutParishScopeAndAutoResetOverrides(): void
    {
        $parishB = $this->insertParish('Isolated Parish');
        $songB   = $this->insertWorshipSong($parishB, 'Hymn In Parish B');

        // No logged-in user and no session parish -> fail closed
        $songModel = new WorshipSongModel();
        $this->assertNull($songModel->find($songB));
        $this->assertSame([], $songModel->findAll());
        $this->assertSame(0, $songModel->countAllResults());

        // forParish() works for one call and auto-resets
        $this->assertSame('Hymn In Parish B', $songModel->forParish($parishB)->find($songB)['title']);
        $this->assertNull($songModel->find($songB));

        // withoutTenantScope() works for one call and auto-resets
        $this->assertSame(1, $songModel->withoutTenantScope()->countAllResults());
        $this->assertSame(0, $songModel->countAllResults());
    }

    public function testCallTaskSyncServiceWorksInCliWithoutSessionScope(): void
    {
        $parishId = $this->insertParish('CLI Cron Parish');
        $personId = $this->insertPerson('CLI', 'Visitor');

        $this->db->table('followup_sequence')->insert([
            'parish_id'  => $parishId,
            'name'       => 'Welcome Seq',
            'is_active'  => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $seqId = (int) $this->db->insertID();

        $this->db->table('followup_action')->insert([
            'sequence_id'  => $seqId,
            'channel'      => 'call',
            'instructions' => 'Call visitor',
        ]);
        $actionId = (int) $this->db->insertID();

        $this->db->table('followup_log')->insert([
            'parish_id'      => $parishId,
            'person_id'      => $personId,
            'sequence_id'    => $seqId,
            'action_id'      => $actionId,
            'status'         => 'scheduled',
            'scheduled_date' => date('Y-m-d'),
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);
        $logId = (int) $this->db->insertID();

        $sync   = new CallTaskSyncService($this->db);
        $taskId = $sync->materializeForLog($logId, 'pending', 'Initial CLI note');

        $this->assertNotNull($taskId);

        $taskModel = new CallTaskModel();
        $this->assertSame('pending', $taskModel->forParish($parishId)->find($taskId)['status']);

        $sync->resolveForLog($logId, 'completed', 'Completed via CLI');
        $updated = $taskModel->forParish($parishId)->find($taskId);
        $this->assertSame('completed', $updated['status']);
        $this->assertSame('Completed via CLI', $updated['notes']);
    }

    public function testNonElevatedUserHomeParishOverridesStaleSessionParish(): void
    {
        $parishA = $this->insertParish('Old Home Parish A');
        $parishB = $this->insertParish('New Home Parish B');
        $userId  = $this->insertUser('moved_staff', 'moved.staff@example.org');

        $this->db->table('profile')->insert([
            'user_id'   => $userId,
            'parish_id' => $parishB,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'      => $parishB,
            'linked_user_id' => $userId,
            'is_primary'     => 1,
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        $teamA = $this->insertTeam($parishA, 'Team Parish A');
        $teamB = $this->insertTeam($parishB, 'Team Parish B');

        $this->injectMockAuthUser($userId, 'parishadmin');
        session()->set('selected_parish_id', $parishA);

        $teamModel = new TeamModel();
        $foundB    = $teamModel->find($teamB);
        $this->assertIsArray($foundB);
        $this->assertSame($teamB, (int) $foundB['id']);
        $this->assertNull($teamModel->find($teamA));
    }

    public function testElevatedAdminSessionParishOverridesHomeParish(): void
    {
        $parishA = $this->insertParish('Selected Session Parish A');
        $parishB = $this->insertParish('Home Parish B');
        $userId  = $this->insertUser('diocese_admin_user', 'diocese.admin@example.org');

        $this->db->table('profile')->insert([
            'user_id'   => $userId,
            'parish_id' => $parishB,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'      => $parishB,
            'linked_user_id' => $userId,
            'is_primary'     => 1,
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        $teamA = $this->insertTeam($parishA, 'Team Parish A');
        $teamB = $this->insertTeam($parishB, 'Team Parish B');

        $this->injectMockAuthUser($userId, 'dioceseadmin');
        session()->set('selected_parish_id', $parishA);

        $teamModel = new TeamModel();
        $foundA    = $teamModel->find($teamA);
        $this->assertIsArray($foundA);
        $this->assertSame($teamA, (int) $foundA['id']);
        $this->assertNull($teamModel->find($teamB));
    }

    public function testDetachedPrimaryAffiliationFallsThroughToRemainingActiveParish(): void
    {
        $parishA = $this->insertParish('Detached Primary Parish A');
        $parishB = $this->insertParish('Remaining Active Parish B');
        $userId  = $this->insertUser('detached_primary', 'detached.primary@example.org');

        $this->db->table('profile')->insert([
            'user_id'   => $userId,
            'parish_id' => $parishA,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => $parishA,
            'linked_user_id'    => $userId,
            'membership_status' => 'visitor',
            'is_primary'        => 1,
            'end_date'          => date('Y-m-d'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => $parishB,
            'linked_user_id'    => $userId,
            'membership_status' => 'member',
            'is_primary'        => 0,
            'end_date'          => null,
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        $teamA = $this->insertTeam($parishA, 'Team Parish A');
        $teamB = $this->insertTeam($parishB, 'Team Parish B');

        $this->injectMockAuthUser($userId, 'parishadmin');
        session()->set('selected_parish_id', $parishA);

        $teamModel = new TeamModel();
        $foundB    = $teamModel->find($teamB);
        $this->assertIsArray($foundB);
        $this->assertSame($teamB, (int) $foundB['id']);
        $this->assertNull($teamModel->find($teamA));
    }

    public function testDetachedSoleAffiliationFailsClosedDespiteStaleSessionAndProfile(): void
    {
        $parishA = $this->insertParish('Detached Sole Parish A');
        $userId  = $this->insertUser('detached_sole', 'detached.sole@example.org');

        $this->db->table('profile')->insert([
            'user_id'   => $userId,
            'parish_id' => $parishA,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'      => $parishA,
            'linked_user_id' => $userId,
            'is_primary'     => 1,
            'end_date'       => date('Y-m-d'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        $teamA = $this->insertTeam($parishA, 'Team Parish A');

        $this->injectMockAuthUser($userId, 'parishadmin');
        session()->set('selected_parish_id', $parishA);

        $teamModel = new TeamModel();
        $this->assertNull($teamModel->find($teamA));
        $this->assertSame([], $teamModel->findAll());
    }

    public function testDetachedPrimaryAffiliationDoesNotPromoteSelfServiceSecondaryVisitorLink(): void
    {
        $parishA = $this->insertParish('Detached Primary Parish A');
        $parishB = $this->insertParish('Self-Service Visitor Parish B');
        $userId  = $this->insertUser('visitor_link_user', 'visitor.link@example.org');

        $this->db->table('profile')->insert([
            'user_id'   => $userId,
            'parish_id' => $parishA,
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => $parishA,
            'linked_user_id'    => $userId,
            'membership_status' => 'visitor',
            'is_primary'        => 1,
            'end_date'          => date('Y-m-d'),
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('parish_affiliation')->insert([
            'parish_id'         => $parishB,
            'linked_user_id'    => $userId,
            'membership_status' => 'visitor',
            'is_primary'        => 0,
            'end_date'          => null,
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        $teamA = $this->insertTeam($parishA, 'Team Parish A');
        $teamB = $this->insertTeam($parishB, 'Team Parish B');

        $this->injectMockAuthUser($userId, 'parishadmin');
        session()->set('selected_parish_id', $parishA);

        $teamModel = new TeamModel();
        $this->assertNull($teamModel->find($teamA));
        $this->assertNull($teamModel->find($teamB));
        $this->assertSame([], $teamModel->findAll());
    }

    private function rebuildSchema(): void
    {
        $forge = \Config\Database::forge();
        $tables = [
            'call_task',
            'followup_log',
            'followup_action',
            'followup_sequence',
            'person_note',
            'vestry_meeting',
            'team',
            'service_worship_item',
            'service',
            'worship_song',
            'parish_affiliation',
            'profile',
            'person',
            'users',
            'parish',
        ];
        foreach ($tables as $table) {
            $forge->dropTable($table, true);
        }

        $forge->addField([
            'id'         => ['type' => 'INTEGER', 'auto_increment' => true],
            'diocese_id' => ['type' => 'INTEGER', 'default' => 1],
            'name'       => ['type' => 'VARCHAR', 'constraint' => 255],
            'is_active'  => ['type' => 'INTEGER', 'default' => 1],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('parish', true);

        $forge->addField([
            'id'       => ['type' => 'INTEGER', 'auto_increment' => true],
            'username' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'active'   => ['type' => 'INTEGER', 'default' => 1],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('users', true);

        $forge->addField([
            'id'         => ['type' => 'INTEGER', 'auto_increment' => true],
            'first_name' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'last_name'  => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'email'      => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'phone'      => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('person', true);

        $forge->addField([
            'id'         => ['type' => 'INTEGER', 'auto_increment' => true],
            'user_id'    => ['type' => 'INTEGER'],
            'parish_id'  => ['type' => 'INTEGER', 'null' => true],
            'first_name' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'last_name'  => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('profile', true);

        $forge->addField([
            'id'                => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'         => ['type' => 'INTEGER'],
            'linked_user_id'    => ['type' => 'INTEGER', 'null' => true],
            'membership_status' => ['type' => 'VARCHAR', 'constraint' => 30, 'default' => 'member'],
            'is_primary'        => ['type' => 'INTEGER', 'default' => 0],
            'end_date'          => ['type' => 'DATE', 'null' => true],
            'updated_at'        => ['type' => 'DATETIME', 'null' => true],
            'deleted_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('parish_affiliation', true);

        $forge->addField([
            'id'            => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'     => ['type' => 'INTEGER'],
            'title'         => ['type' => 'VARCHAR', 'constraint' => 255],
            'artist'        => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'key_signature' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'tempo'         => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'ccli'          => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'notes'         => ['type' => 'TEXT', 'null' => true],
            'lyrics'        => ['type' => 'TEXT', 'null' => true],
            'is_active'     => ['type' => 'INTEGER', 'default' => 1],
            'created_at'    => ['type' => 'DATETIME', 'null' => true],
            'updated_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('worship_song', true);

        $forge->addField([
            'id'             => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'      => ['type' => 'INTEGER'],
            'service_date'   => ['type' => 'DATE'],
            'liturgical_day' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'service'        => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'place'          => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'service_time'   => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'preacher'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'celebrant'      => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'notes'          => ['type' => 'TEXT', 'null' => true],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
            'updated_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('service', true);

        $forge->addField([
            'id'          => ['type' => 'INTEGER', 'auto_increment' => true],
            'service_id'  => ['type' => 'INTEGER'],
            'parish_id'   => ['type' => 'INTEGER'],
            'song_id'     => ['type' => 'INTEGER', 'null' => true],
            'item_type'   => ['type' => 'VARCHAR', 'constraint' => 50],
            'title'       => ['type' => 'VARCHAR', 'constraint' => 255],
            'leader_name' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'notes'       => ['type' => 'TEXT', 'null' => true],
            'sort_order'  => ['type' => 'INTEGER', 'default' => 0],
            'created_at'  => ['type' => 'DATETIME', 'null' => true],
            'updated_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('service_worship_item', true);

        $forge->addField([
            'id'          => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'   => ['type' => 'INTEGER'],
            'name'        => ['type' => 'VARCHAR', 'constraint' => 255],
            'description' => ['type' => 'TEXT', 'null' => true],
            'leader_id'   => ['type' => 'INTEGER', 'null' => true],
            'created_at'  => ['type' => 'DATETIME', 'null' => true],
            'updated_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('team', true);

        $forge->addField([
            'id'           => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'    => ['type' => 'INTEGER'],
            'meeting_date' => ['type' => 'DATE'],
            'meeting_type' => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'minutes_text' => ['type' => 'TEXT', 'null' => true],
            'created_by'   => ['type' => 'INTEGER', 'null' => true],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
            'updated_at'   => ['type' => 'DATETIME', 'null' => true],
            'deleted_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('vestry_meeting', true);

        $forge->addField([
            'id'         => ['type' => 'INTEGER', 'auto_increment' => true],
            'person_id'  => ['type' => 'INTEGER'],
            'parish_id'  => ['type' => 'INTEGER'],
            'user_id'    => ['type' => 'INTEGER'],
            'note'       => ['type' => 'TEXT'],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'deleted_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('person_note', true);

        $forge->addField([
            'id'         => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'  => ['type' => 'INTEGER'],
            'name'       => ['type' => 'VARCHAR', 'constraint' => 255],
            'is_active'  => ['type' => 'INTEGER', 'default' => 1],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('followup_sequence', true);

        $forge->addField([
            'id'           => ['type' => 'INTEGER', 'auto_increment' => true],
            'sequence_id'  => ['type' => 'INTEGER'],
            'channel'      => ['type' => 'VARCHAR', 'constraint' => 50],
            'instructions' => ['type' => 'TEXT', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('followup_action', true);

        $forge->addField([
            'id'             => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'      => ['type' => 'INTEGER'],
            'person_id'      => ['type' => 'INTEGER'],
            'sequence_id'    => ['type' => 'INTEGER'],
            'action_id'      => ['type' => 'INTEGER'],
            'status'         => ['type' => 'VARCHAR', 'constraint' => 50],
            'scheduled_date' => ['type' => 'DATE'],
            'assigned_to'    => ['type' => 'INTEGER', 'null' => true],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
            'updated_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('followup_log', true);

        $forge->addField([
            'id'             => ['type' => 'INTEGER', 'auto_increment' => true],
            'parish_id'      => ['type' => 'INTEGER'],
            'person_id'      => ['type' => 'INTEGER', 'null' => true],
            'log_id'         => ['type' => 'INTEGER', 'null' => true],
            'assigned_to'    => ['type' => 'INTEGER', 'null' => true],
            'task_type'      => ['type' => 'VARCHAR', 'constraint' => 30, 'default' => 'call'],
            'title'          => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'phone'          => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'notes'          => ['type' => 'TEXT', 'null' => true],
            'status'         => ['type' => 'VARCHAR', 'constraint' => 30, 'default' => 'pending'],
            'scheduled_date' => ['type' => 'DATE'],
            'completed_at'   => ['type' => 'DATETIME', 'null' => true],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
            'updated_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('call_task', true);
    }

    private function insertParish(string $name): int
    {
        $this->db->table('parish')->insert(['diocese_id' => 1, 'name' => $name, 'is_active' => 1]);
        return (int) $this->db->insertID();
    }

    private function insertUser(string $username, string $email): int
    {
        $this->db->table('users')->insert(['username' => $username, 'active' => 1]);
        return (int) $this->db->insertID();
    }

    private function insertPerson(string $first, string $last): int
    {
        $this->db->table('person')->insert(['first_name' => $first, 'last_name' => $last]);
        return (int) $this->db->insertID();
    }

    private function insertWorshipSong(int $parishId, string $title): int
    {
        $this->db->table('worship_song')->insert(['parish_id' => $parishId, 'title' => $title, 'is_active' => 1]);
        return (int) $this->db->insertID();
    }

    private function insertService(int $parishId, string $date): int
    {
        $this->db->table('service')->insert(['parish_id' => $parishId, 'service_date' => $date, 'service' => 'Holy Eucharist']);
        return (int) $this->db->insertID();
    }

    private function insertWorshipItem(int $parishId, int $serviceId, string $title): int
    {
        $this->db->table('service_worship_item')->insert([
            'service_id' => $serviceId,
            'parish_id'  => $parishId,
            'item_type'  => 'song',
            'title'      => $title,
            'sort_order' => 1,
        ]);
        return (int) $this->db->insertID();
    }

    private function insertTeam(int $parishId, string $name): int
    {
        $this->db->table('team')->insert(['parish_id' => $parishId, 'name' => $name]);
        return (int) $this->db->insertID();
    }

    private function insertVestryMeeting(int $parishId, string $date): int
    {
        $this->db->table('vestry_meeting')->insert(['parish_id' => $parishId, 'meeting_date' => $date, 'meeting_type' => 'regular']);
        return (int) $this->db->insertID();
    }

    private function insertPersonNote(int $parishId, int $personId, int $userId, string $note): int
    {
        $this->db->table('person_note')->insert([
            'person_id' => $personId,
            'parish_id' => $parishId,
            'user_id'   => $userId,
            'note'      => $note,
        ]);
        return (int) $this->db->insertID();
    }

    private function insertCallTask(int $parishId, int $personId, string $title): int
    {
        $this->db->table('call_task')->insert([
            'parish_id'      => $parishId,
            'person_id'      => $personId,
            'task_type'      => 'call',
            'title'          => $title,
            'status'         => 'pending',
            'scheduled_date' => date('Y-m-d'),
        ]);
        return (int) $this->db->insertID();
    }

    private function injectMockAuthUser(int $userId, string $group): void
    {
        $fakeUser = new class($userId, $group) extends User {
            public function __construct(private int $testUserId, private string $groupForTest)
            {
                parent::__construct([
                    'id'       => $testUserId,
                    'username' => 'wave2.user.' . $testUserId,
                    'email'    => 'wave2.user.' . $testUserId . '@example.org',
                ]);
            }

            public function inGroup(string ...$groups): bool
            {
                return in_array($this->groupForTest, $groups, true);
            }
        };

        $auth = new class(config('Auth'), $fakeUser, $userId) extends Auth {
            public function __construct($config, private User $fakeUser, private int $testUserId)
            {
                parent::__construct($config);
            }

            public function loggedIn(): bool
            {
                return true;
            }

            public function id(): int
            {
                return $this->testUserId;
            }

            public function user(): ?User
            {
                return $this->fakeUser;
            }

            public function getAuthenticator(): AuthenticatorInterface
            {
                return new class($this->fakeUser) extends SessionAuthenticator {
                    public function __construct(private User $fakeUser) {}

                    public function loggedIn(): bool
                    {
                        return true;
                    }

                    public function getUser(): ?User
                    {
                        return $this->fakeUser;
                    }

                    public function check(array $credentials): Result
                    {
                        return new Result(['success' => false, 'reason' => 'not-used-in-test']);
                    }
                };
            }
        };

        Services::injectMock('auth', $auth);
    }
}
