<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use App\Models\PersonModel;
use App\Models\ProfileModel;
use App\Services\PersonContactService;
use CodeIgniter\Database\Seeder;
use CodeIgniter\Shield\Entities\User;
use RuntimeException;
use Throwable;

/**
 * Guarded synthetic fixture seeder for the protected staging environment.
 *
 * This seeder is intentionally not called by DatabaseSeeder. It creates only
 * synthetic smoke-test infrastructure and aborts before mutation unless every
 * staging guard is present.
 */
class StagingSmokeFixtureSeeder extends Seeder
{
    private const STAGING_PROVINCE_NAME          = 'Staging Test Province';
    private const STAGING_PROVINCE_NUMBER        = '90';
    private const STAGING_DIOCESE_NAME           = 'Staging Test Diocese';
    private const STAGING_PARISH_NAME            = 'Staging Vacant Parish';
    private const STAGING_PARISH_UEID            = '9999-9901';
    private const STAGING_PUBLIC_TOKEN           = 'stagingvacantparish001';
    private const STAGING_REFERENCE_DIOCESE_NAME = 'Staging Reference Diocese';
    private const STAGING_REFERENCE_PARISH_NAME  = 'Staging Reference Parish';
    private const STAGING_REFERENCE_PARISH_UEID  = '9999-9902';
    private const STAGING_REFERENCE_PUBLIC_TOKEN = 'stagingreferenceparish01';

    /** @var list<string> */
    private const PLACEHOLDER_DIOCESES = [
        'Sample Diocese One',
        'Sample Diocese Two',
    ];

    public function run(): void
    {
        try {
            $this->runFixtureSeed();
        } catch (Throwable $exception) {
            $this->abortForSeedCommand($exception);
        }
    }

    private function runFixtureSeed(): void
    {
        $credentials = $this->assertExecutionAllowed();

        $this->db->transBegin();

        try {
            $provinceId = $this->ensureProvince();
            $this->removeEmptyPlaceholderDioceses();
            $dioceseId = $this->ensureDiocese($provinceId, self::STAGING_DIOCESE_NAME);
            $parishId  = $this->ensureSyntheticParish(
                $dioceseId,
                self::STAGING_PARISH_NAME,
                self::STAGING_PARISH_UEID,
                self::STAGING_PUBLIC_TOKEN,
            );
            $referenceDioceseId = $this->ensureDiocese($provinceId, self::STAGING_REFERENCE_DIOCESE_NAME);
            $referenceParishId  = $this->ensureSyntheticParish(
                $referenceDioceseId,
                self::STAGING_REFERENCE_PARISH_NAME,
                self::STAGING_REFERENCE_PARISH_UEID,
                self::STAGING_REFERENCE_PUBLIC_TOKEN,
            );

            $systemUserId = $this->ensureSmokeUser(
                'systemadmin',
                'staging_systemadmin',
                $credentials['systemadmin']['email'],
                $credentials['systemadmin']['password'],
                null,
                null,
            );
            $provinceUserId = $this->ensureSmokeUser(
                'provinceadmin',
                'staging_provinceadmin',
                $credentials['provinceadmin']['email'],
                $credentials['provinceadmin']['password'],
                $provinceId,
                null,
            );
            $dioceseUserId = $this->ensureSmokeUser(
                'dioceseadmin',
                'staging_dioceseadmin',
                $credentials['dioceseadmin']['email'],
                $credentials['dioceseadmin']['password'],
                $provinceId,
                $dioceseId,
            );

            $this->ensureSystemPrimary($systemUserId);
            $this->ensureScopedPrimary('province_admin_primary', 'province_id', $provinceId, $provinceUserId, $systemUserId);
            $this->ensureScopedPrimary('diocese_admin_primary', 'diocese_id', $dioceseId, $dioceseUserId, $systemUserId);

            $this->call(PermissionRoleSyncSeeder::class);

            if (! $this->db->transStatus()) {
                throw new RuntimeException('Staging fixture transaction failed.');
            }

            $this->db->transCommit();
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        echo 'STAGING_FIXTURE_PROVINCE_ID=' . $provinceId . PHP_EOL;
        echo 'STAGING_FIXTURE_DIOCESE_ID=' . $dioceseId . PHP_EOL;
        echo 'STAGING_FIXTURE_PARISH_ID=' . $parishId . PHP_EOL;
        echo 'STAGING_FIXTURE_PARISH_UEID=' . self::STAGING_PARISH_UEID . PHP_EOL;
        echo 'STAGING_FIXTURE_REFERENCE_DIOCESE_ID=' . $referenceDioceseId . PHP_EOL;
        echo 'STAGING_FIXTURE_REFERENCE_PARISH_ID=' . $referenceParishId . PHP_EOL;
        echo 'STAGING_FIXTURE_REFERENCE_PARISH_UEID=' . self::STAGING_REFERENCE_PARISH_UEID . PHP_EOL;
        echo 'STAGING_FIXTURE_USER_IDS=systemadmin:' . $systemUserId
            . ',provinceadmin:' . $provinceUserId
            . ',dioceseadmin:' . $dioceseUserId . PHP_EOL;
    }

    private function abortForSeedCommand(Throwable $exception): never
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? '') === \CodeIgniter\Commands\Database\Seed::class
                && $frame['function'] === 'run') {
                fwrite(STDERR, 'StagingSmokeFixtureSeeder failed: ' . $exception->getMessage() . PHP_EOL);
                exit(1);
            }
        }

        throw $exception;
    }

    /**
     * @return array{systemadmin: array{email: string, password: string}, provinceadmin: array{email: string, password: string}, dioceseadmin: array{email: string, password: string}}
     */
    private function assertExecutionAllowed(): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('StagingSmokeFixtureSeeder may only run from the CLI.');
        }

        if (getenv('STAGING_FIXTURES_ENABLED') !== '1') {
            throw new RuntimeException('StagingSmokeFixtureSeeder requires STAGING_FIXTURES_ENABLED=1 in the process environment.');
        }

        $baseURL = (string) (config('App')->baseURL ?? '');
        $host = parse_url($baseURL, PHP_URL_HOST);
        if (! is_string($host) || ! str_starts_with(strtolower($host), 'staging.')) {
            throw new RuntimeException('StagingSmokeFixtureSeeder requires app.baseURL to use a staging.* host.');
        }

        $this->assertFixtureConfigurationNotPersisted();

        $credentials = [];
        foreach ([
            'systemadmin' => ['STAGING_SYSTEMADMIN_EMAIL', 'STAGING_SYSTEMADMIN_PASSWORD'],
            'provinceadmin' => ['STAGING_PROVINCEADMIN_EMAIL', 'STAGING_PROVINCEADMIN_PASSWORD'],
            'dioceseadmin' => ['STAGING_DIOCESANADMIN_EMAIL', 'STAGING_DIOCESANADMIN_PASSWORD'],
        ] as $role => [$emailEnv, $passwordEnv]) {
            $email = trim((string) getenv($emailEnv));
            $password = (string) getenv($passwordEnv);

            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException($emailEnv . ' must be a valid email address.');
            }
            $this->assertPasswordMeetsRequirements($password, $passwordEnv);

            $credentials[$role] = [
                'email' => $email,
                'password' => $password,
            ];
        }

        $emails = array_map(static fn (array $entry): string => strtolower($entry['email']), $credentials);
        if (count(array_unique($emails)) !== count($emails)) {
            throw new RuntimeException('Staging smoke accounts must use distinct email addresses.');
        }

        $passwords = array_map(static fn (array $entry): string => $entry['password'], $credentials);
        if (count(array_unique($passwords)) !== count($passwords)) {
            throw new RuntimeException('Staging smoke accounts must use distinct passwords.');
        }

        /** @var array{systemadmin: array{email: string, password: string}, provinceadmin: array{email: string, password: string}, dioceseadmin: array{email: string, password: string}} $credentials */
        return $credentials;
    }

    private function assertPasswordMeetsRequirements(string $password, string $envName): void
    {
        $distinctCharacters = count(count_chars($password, 1));
        if (strlen($password) < 20 || $distinctCharacters < 10) {
            throw new RuntimeException($envName . ' must be at least 20 characters and contain at least 10 distinct characters.');
        }
    }

    private function assertFixtureConfigurationNotPersisted(): void
    {
        $path = $this->fixtureEnvFilePath();
        if (! is_file($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException('Unable to inspect .env for persisted staging fixture configuration.');
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^(?:export\s+)?STAGING_(?:FIXTURES_ENABLED|SYSTEMADMIN_EMAIL|SYSTEMADMIN_PASSWORD|PROVINCEADMIN_EMAIL|PROVINCEADMIN_PASSWORD|DIOCESANADMIN_EMAIL|DIOCESANADMIN_PASSWORD)\s*=/i', $line) === 1) {
                throw new RuntimeException('Staging fixture configuration must be shell-only; remove STAGING_* fixture keys from .env.');
            }
        }
    }

    protected function fixtureEnvFilePath(): string
    {
        return ROOTPATH . '.env';
    }

    private function ensureProvince(): int
    {
        $byNumber = $this->db->table('province')
            ->where('province_number', self::STAGING_PROVINCE_NUMBER)
            ->limit(1)
            ->get()
            ->getRowArray();
        $byName = $this->db->table('province')
            ->where('name', self::STAGING_PROVINCE_NAME)
            ->limit(1)
            ->get()
            ->getRowArray();

        $numberId = is_array($byNumber) ? (int) ($byNumber['id'] ?? 0) : 0;
        $nameId = is_array($byName) ? (int) ($byName['id'] ?? 0) : 0;
        if ($numberId > 0 && $nameId > 0 && $numberId !== $nameId) {
            throw new RuntimeException('The synthetic staging province number and name are assigned to different rows.');
        }
        if ($numberId > 0 && (string) ($byNumber['name'] ?? '') !== self::STAGING_PROVINCE_NAME) {
            throw new RuntimeException('The synthetic staging province number is already assigned to another province.');
        }
        if ($nameId > 0 && (string) ($byName['province_number'] ?? '') !== self::STAGING_PROVINCE_NUMBER) {
            throw new RuntimeException('The synthetic staging province name is already assigned to another province number.');
        }

        if ($numberId > 0) {
            return $numberId;
        }

        $now = date('Y-m-d H:i:s');
        $data = [
            'province_number' => self::STAGING_PROVINCE_NUMBER,
            'name' => self::STAGING_PROVINCE_NAME,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if ($this->db->fieldExists('sort_order', 'province')) {
            $data['sort_order'] = 90;
        }
        $this->db->table('province')->insert($data);

        return (int) $this->db->insertID();
    }

    private function removeEmptyPlaceholderDioceses(): void
    {
        if (! $this->db->tableExists('diocese')) {
            throw new RuntimeException('The diocese table is missing; run migrations before staging fixtures.');
        }

        $rows = $this->db->table('diocese')
            ->whereIn('name', self::PLACEHOLDER_DIOCESES)
            ->get()
            ->getResultArray();

        foreach ($rows as $row) {
            $dioceseId = (int) ($row['id'] ?? 0);
            $name = (string) ($row['name'] ?? 'unknown');
            if ($dioceseId <= 0) {
                continue;
            }

            $references = $this->dioceseReferenceCounts($dioceseId);

            if ($references !== []) {
                $details = [];
                foreach ($references as $column => $count) {
                    $details[] = $column . '=' . $count;
                }

                throw new RuntimeException(
                    'Placeholder diocese "' . $name . '" is referenced by staging data; refusing removal ('
                    . implode(', ', $details) . ').',
                );
            }

            $this->db->table('diocese')->where('id', $dioceseId)->delete();
        }
    }

    /**
     * Count every schema-visible column whose name ends in diocese_id, including
     * scope/owner/from/to variants, so future operational tables fail closed too.
     *
     * @return array<string, int>
     */
    private function dioceseReferenceCounts(int $dioceseId): array
    {
        $references = [];

        foreach ($this->db->listTables() as $table) {
            if ($table === 'diocese') {
                continue;
            }

            $columns = $this->db->getFieldNames($table);
            if (! is_array($columns)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! str_ends_with(strtolower((string) $column), 'diocese_id')) {
                    continue;
                }

                $count = $this->countWhere($table, $column, $dioceseId);
                if ($count > 0) {
                    $references[$table . '.' . $column] = $count;
                }
            }
        }

        return $references;
    }

    private function countWhere(string $table, string $column, int $value): int
    {
        if (! $this->db->tableExists($table) || ! $this->db->fieldExists($column, $table)) {
            return 0;
        }

        return (int) $this->db->table($table)->where($column, $value)->countAllResults();
    }

    private function ensureDiocese(int $provinceId, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $alias = strtolower($name);
        $existing = $this->db->table('diocese')
            ->where('province_id', $provinceId)
            ->where('name', $name)
            ->limit(1)
            ->get()
            ->getRowArray();

        if (is_array($existing) && (int) ($existing['id'] ?? 0) > 0) {
            $this->db->table('diocese')->where('id', (int) $existing['id'])->update([
                'alias_norm' => $alias,
                'updated_at' => $now,
            ]);

            return (int) $existing['id'];
        }

        $this->db->table('diocese')->insert([
            'province_id' => $provinceId,
            'name' => $name,
            'alias_norm' => $alias,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function ensureSyntheticParish(int $dioceseId, string $name, string $ueid, string $publicToken): int
    {
        if (! $this->db->tableExists('parish')) {
            throw new RuntimeException('The parish table is missing; run migrations before staging fixtures.');
        }

        $tokenOwner = $this->db->table('parish')
            ->select('id')
            ->where('public_token', $publicToken)
            ->limit(1)
            ->get()
            ->getRowArray();
        $existing = $this->db->table('parish')
            ->where('parish_ueid', $ueid)
            ->limit(1)
            ->get()
            ->getRowArray();

        $existingId = is_array($existing) ? (int) ($existing['id'] ?? 0) : 0;
        $tokenOwnerId = is_array($tokenOwner) ? (int) ($tokenOwner['id'] ?? 0) : 0;
        if ($existingId > 0 && (string) ($existing['public_token'] ?? '') !== $publicToken) {
            throw new RuntimeException('The synthetic staging parish UEID is already assigned to a non-fixture parish.');
        }
        if ($tokenOwnerId > 0 && $tokenOwnerId !== $existingId) {
            throw new RuntimeException('The synthetic staging parish public token is already assigned to another parish.');
        }

        $now = date('Y-m-d H:i:s');
        $data = [
            'name' => $name,
            'parish_ueid' => $ueid,
            'is_active' => 1,
            'diocese_id' => $dioceseId,
            'street' => '1 Staging Way',
            'city' => 'Staging City',
            'state' => 'ST',
            'zip' => '00000',
            'country' => 'United States',
            'public_token' => $publicToken,
            'updated_at' => $now,
            'deleted_at' => null,
        ];
        if ($this->db->fieldExists('congregation_type', 'parish')) {
            $data['congregation_type'] = 'parish';
        }

        if ($existingId > 0) {
            $this->db->table('parish')->where('id', $existingId)->update($data);

            return $existingId;
        }

        $data['created_at'] = $now;
        $this->db->table('parish')->insert($data);

        return (int) $this->db->insertID();
    }

    private function ensureSmokeUser(
        string $group,
        string $username,
        string $email,
        string $password,
        ?int $provinceId,
        ?int $dioceseId,
    ): int {
        $users = auth()->getProvider();
        $user = $users->findByCredentials(['email' => $email]);

        if (! $user instanceof User) {
            $user = new User([
                'username' => $username,
                'email' => $email,
                'password' => $password,
                'active' => 1,
            ]);
        } else {
            if (strtolower((string) ($user->username ?? '')) !== $username) {
                throw new RuntimeException('A non-fixture user already uses a staging smoke email; refusing credential reset.');
            }
            $this->assertExistingSmokeUserIsFixture((int) $user->id);

            $user->active = true;
            $user->setPassword($password);
        }

        $usernameOwner = $this->db->table('users')
            ->select('id')
            ->where('username', $username)
            ->limit(1)
            ->get()
            ->getRowArray();
        if (is_array($usernameOwner) && (int) ($usernameOwner['id'] ?? 0) > 0 && (int) $usernameOwner['id'] !== (int) ($user->id ?? 0)) {
            throw new RuntimeException('The staging smoke username is already assigned to another user.');
        }

        if (! $users->save($user)) {
            throw new RuntimeException('Failed to persist a staging smoke user.');
        }

        if ((int) ($user->id ?? 0) <= 0) {
            $user = $users->findByCredentials(['email' => $email]);
        }
        if (! $user instanceof User || (int) ($user->id ?? 0) <= 0) {
            throw new RuntimeException('Failed to load a persisted staging smoke user.');
        }

        $userId = (int) $user->id;
        $this->db->table('auth_groups_users')
            ->where('user_id', $userId)
            ->where('group !=', $group)
            ->delete();
        if (! $user->inGroup($group)) {
            $user->addGroup($group);
        }

        $personId = $this->ensurePerson($userId, $email, $group);
        $this->ensureProfile($userId, $personId, $group, $provinceId, $dioceseId);

        return $userId;
    }

    private function assertExistingSmokeUserIsFixture(int $userId): void
    {
        $link = $this->db->table('user_person')->where('user_id', $userId)->limit(1)->get()->getRowArray();
        $personId = is_array($link) ? (int) ($link['person_id'] ?? 0) : 0;
        if ($personId <= 0) {
            throw new RuntimeException('An existing staging smoke account has no fixture person link; refusing credential reset.');
        }

        $person = $this->db->table('person')->where('id', $personId)->limit(1)->get()->getRowArray();
        if (! is_array($person) || (string) ($person['source'] ?? '') !== 'staging_smoke_fixture') {
            throw new RuntimeException('An existing staging smoke account is linked to a non-fixture person; refusing credential reset.');
        }
    }

    private function ensurePerson(int $userId, string $email, string $group): int
    {
        $link = $this->db->table('user_person')->where('user_id', $userId)->limit(1)->get()->getRowArray();
        if (is_array($link) && (int) ($link['person_id'] ?? 0) > 0) {
            $personId = (int) $link['person_id'];
            $person = $this->db->table('person')->where('id', $personId)->limit(1)->get()->getRowArray();
            if (! is_array($person)) {
                throw new RuntimeException('A staging smoke user_person row points to a missing person.');
            }
            if ((string) ($person['source'] ?? '') !== 'staging_smoke_fixture') {
                throw new RuntimeException('A staging smoke user is linked to a non-fixture person; refusing identity reuse.');
            }

            return $personId;
        }

        $personModel = new PersonModel();
        $existingPerson = $personModel->findByEmailHash(PersonContactService::emailIndex($email));
        if (is_array($existingPerson) && (int) ($existingPerson['id'] ?? 0) > 0) {
            $personId = (int) $existingPerson['id'];
            if ((string) ($existingPerson['source'] ?? '') !== 'staging_smoke_fixture') {
                throw new RuntimeException('A non-fixture person already uses a staging smoke email; refusing identity reuse.');
            }

            $otherLink = $this->db->table('user_person')
                ->where('person_id', $personId)
                ->where('user_id !=', $userId)
                ->limit(1)
                ->get()
                ->getRowArray();
            if (is_array($otherLink)) {
                throw new RuntimeException('A staging smoke person is already linked to another user; refusing identity reuse.');
            }
        } else {
            $personId = $personModel->insert([
                'first_name' => 'Staging',
                'last_name' => ucfirst(str_replace('admin', ' admin', $group)),
                'email' => $email,
                'is_active' => 1,
                'source' => 'staging_smoke_fixture',
            ], true);

            if (! is_int($personId) || $personId <= 0) {
                throw new RuntimeException('Failed to create a synthetic staging person.');
            }
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('user_person')->insert([
            'user_id' => $userId,
            'person_id' => $personId,
            'is_primary' => 1,
            'linked_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $personId;
    }

    private function ensureProfile(int $userId, int $personId, string $group, ?int $provinceId, ?int $dioceseId): void
    {
        $profileModel = new ProfileModel();
        $profileModel->skipValidation(true);
        $existing = $this->db->table('profile')->where('user_id', $userId)->limit(1)->get()->getRowArray();
        $now = date('Y-m-d H:i:s');

        $data = [
            'user_id' => $userId,
            'person_id' => $personId,
            'parish_id' => null,
            'province_id' => $provinceId,
            'diocese_id' => $dioceseId,
            'first_name' => 'Staging',
            'last_name' => ucfirst(str_replace('admin', ' admin', $group)),
            'portal_access' => 'enabled',
            'portal_enabled_at' => is_array($existing) && ! empty($existing['portal_enabled_at']) ? $existing['portal_enabled_at'] : $now,
            'locale' => 'en',
        ];

        if (is_array($existing) && (int) ($existing['id'] ?? 0) > 0) {
            if (! $profileModel->update((int) $existing['id'], $data)) {
                throw new RuntimeException('Failed to update a synthetic staging profile.');
            }

            return;
        }

        if (! $profileModel->insert($data, true)) {
            throw new RuntimeException('Failed to create a synthetic staging profile.');
        }
    }

    private function ensureSystemPrimary(int $userId): void
    {
        if (! $this->db->tableExists('system_admin_primary')) {
            throw new RuntimeException('The system_admin_primary table is missing; run migrations before staging fixtures.');
        }

        $existing = $this->db->table('system_admin_primary')->where('id', 1)->limit(1)->get()->getRowArray();
        if (is_array($existing)) {
            if ((int) ($existing['user_id'] ?? 0) !== $userId) {
                throw new RuntimeException('A different system primary administrator already exists in staging; refusing reassignment.');
            }

            return;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('system_admin_primary')->insert([
            'id' => 1,
            'user_id' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function ensureScopedPrimary(string $table, string $scopeColumn, int $scopeId, int $userId, int $createdBy): void
    {
        if (! $this->db->tableExists($table)) {
            throw new RuntimeException('The ' . $table . ' table is missing; run migrations before staging fixtures.');
        }

        $existing = $this->db->table($table)->where($scopeColumn, $scopeId)->limit(1)->get()->getRowArray();
        if (is_array($existing)) {
            if ((int) ($existing['user_id'] ?? 0) !== $userId) {
                throw new RuntimeException('A different primary administrator already exists for a staging scope; refusing reassignment.');
            }

            return;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table($table)->insert([
            $scopeColumn => $scopeId,
            'user_id' => $userId,
            'created_by' => $createdBy,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
