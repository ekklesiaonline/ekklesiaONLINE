<?php

namespace App\Database\Seeds;

use App\Models\PersonModel;
use App\Models\ProfileModel;
use CodeIgniter\Database\Seeder;
use CodeIgniter\Shield\Entities\User;
use RuntimeException;

/**
 * Ephemeral CI-only fixture seeder for automated DAST and rate-limit stress runs.
 *
 * Refuses to execute outside CI=true or in production environments.
 */
class CiDastFixtureSeeder extends Seeder
{
    public function run(): void
    {
        if ((defined('ENVIRONMENT') && ENVIRONMENT === 'production') || getenv('CI') !== 'true') {
            throw new RuntimeException('CiDastFixtureSeeder may only run in non-production CI environments (CI=true).');
        }

        $email    = trim((string) getenv('DAST_LOGIN_EMAIL'));
        $password = (string) getenv('DAST_LOGIN_PASSWORD');
        if ($email === '' || $password === '') {
            throw new RuntimeException('DAST_LOGIN_EMAIL and DAST_LOGIN_PASSWORD must be set in the environment.');
        }

        $province = $this->db->table('province')->orderBy('id', 'ASC')->get()->getRowArray();
        if (! is_array($province) || empty($province['id'])) {
            throw new RuntimeException('No province rows found. Run DatabaseSeeder before CiDastFixtureSeeder.');
        }
        $provinceId = (int) $province['id'];

        $diocese = $this->db->table('diocese')
            ->where('province_id', $provinceId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getRowArray();
        if (! is_array($diocese) || empty($diocese['id'])) {
            throw new RuntimeException('No diocese rows found under province ' . $provinceId . '.');
        }
        $dioceseId = (int) $diocese['id'];

        $parish = $this->db->table('parish')
            ->where('diocese_id', $dioceseId)
            ->where('deleted_at', null)
            ->orderBy('id', 'ASC')
            ->get()
            ->getRowArray();
        if (! is_array($parish)) {
            $now = date('Y-m-d H:i:s');
            $this->db->table('parish')->insert([
                'diocese_id'  => $dioceseId,
                'name'        => 'DAST Test Parish',
                'parish_ueid' => '99000001',
                'is_active'   => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
        }

        $users = auth()->getProvider();
        $user  = $users->findByCredentials(['email' => $email]);
        if (! $user instanceof User) {
            $user = new User([
                'username' => 'dast_provinceadmin',
                'email'    => $email,
                'password' => $password,
                'active'   => 1,
            ]);
            $users->save($user);
            $user = $users->findById($users->getInsertID());
            if (! $user instanceof User) {
                throw new RuntimeException('Failed to create DAST provinceadmin user.');
            }
        } else {
            $user->active = true;
            $users->save($user);
        }

        $userId = (int) $user->id;
        if (! $user->inGroup('provinceadmin')) {
            $user->addGroup('provinceadmin');
        }

        $personId = $this->ensurePerson($userId, $email);
        $this->ensureProfile($userId, $personId, $provinceId, $dioceseId);

        $this->call(PermissionRoleSyncSeeder::class);

        echo 'DAST_DIOCESE_ID=' . $dioceseId . PHP_EOL;
    }

    private function ensurePerson(int $userId, string $email): int
    {
        $link = $this->db->table('user_person')->where('user_id', $userId)->get()->getRowArray();
        if (is_array($link) && ! empty($link['person_id'])) {
            return (int) $link['person_id'];
        }

        $personModel = new PersonModel();
        $personModel->insert([
            'first_name' => 'DAST',
            'last_name'  => 'Admin',
            'email'      => $email,
            'is_active'  => 1,
            'source'     => 'ci_dast_seeder',
        ]);
        $personId = (int) $personModel->getInsertID();

        $this->db->table('user_person')->insert([
            'user_id'    => $userId,
            'person_id'  => $personId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $personId;
    }

    private function ensureProfile(int $userId, int $personId, int $provinceId, int $dioceseId): void
    {
        $profileModel = new ProfileModel();
        $existing     = $profileModel->where('user_id', $userId)->first();
        if (is_array($existing)) {
            $profileModel->update((int) $existing['id'], [
                'person_id'     => $personId,
                'province_id'   => $provinceId,
                'diocese_id'    => $dioceseId,
                'portal_access' => 'enabled',
            ]);
            return;
        }

        $profileModel->insert([
            'user_id'           => $userId,
            'person_id'         => $personId,
            'province_id'       => $provinceId,
            'diocese_id'        => $dioceseId,
            'first_name'        => 'DAST',
            'last_name'         => 'Admin',
            'portal_access'     => 'enabled',
            'portal_enabled_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
