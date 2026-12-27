<?php

namespace App\Controllers;

use App\Services\DirectoryReadinessService;
use CodeIgniter\Controller;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class Health extends Controller
{
    public function index(): ResponseInterface
    {
        return $this->response->setJSON([
            'success' => true,
            'status' => 'healthy',
            'message' => 'Application is healthy.',
            'meta' => [
                'http_status' => 200,
                'ts' => gmdate(DATE_ATOM),
            ],
        ]);
    }

    public function ready(): ResponseInterface
    {
        if (!$this->isSystemAdmin()) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'status' => 'error',
                'message' => 'Access denied.',
                'error' => [
                    'code' => 'HEALTH_READINESS_FORBIDDEN',
                    'message' => 'Access denied.',
                    'details' => [],
                ],
                'errors' => [],
                'meta' => [
                    'http_status' => 403,
                    'ts' => gmdate(DATE_ATOM),
                ],
            ]);
        }

        $components = [
            'database' => $this->databaseReady() ? 'ready' : 'unavailable',
            'writable' => $this->writableReady() ? 'ready' : 'unavailable',
            'directory' => $this->directoryReady() ? 'ready' : 'unavailable',
        ];
        $release = $this->releaseMetadata();
        $ready = !in_array('unavailable', $components, true);

        if (!$ready) {
            log_message('error', 'Deployment readiness check failed.');

            return $this->response->setStatusCode(503)->setJSON([
                'success' => false,
                'status' => 'error',
                'message' => 'Application is not ready.',
                'error' => [
                    'code' => 'HEALTH_READINESS_FAILED',
                    'message' => 'Application is not ready.',
                    'details' => ['components' => $components],
                ],
                'errors' => [],
                'release' => $release,
                'meta' => [
                    'http_status' => 503,
                    'ts' => gmdate(DATE_ATOM),
                ],
            ]);
        }

        return $this->response->setStatusCode(200)->setJSON([
            'success' => true,
            'status' => 'ready',
            'message' => 'Application is ready.',
            'components' => $components,
            'release' => $release,
            'meta' => [
                'http_status' => 200,
                'ts' => gmdate(DATE_ATOM),
            ],
        ]);
    }

    protected function releaseMetadataPath(): string
    {
        return WRITEPATH . 'release-meta.json';
    }

    /**
     * @return array<string, mixed>
     */
    protected function releaseMetadata(): array
    {
        $path = $this->releaseMetadataPath();
        if (!is_file($path)) {
            return ['status' => 'missing'];
        }

        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            return ['status' => 'invalid'];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return ['status' => 'invalid'];
        }

        if (!is_array($decoded)) {
            return ['status' => 'invalid'];
        }

        $sha = $decoded['sha'] ?? null;
        $tree = $decoded['tree'] ?? null;
        $tag = $decoded['tag'] ?? null;
        $syncedAt = $decoded['synced_at_utc'] ?? null;
        $source = $decoded['source'] ?? null;
        $workspaceClean = $decoded['workspace_clean'] ?? null;

        if (!is_string($sha) || preg_match('/\A[0-9a-f]{40}\z/', $sha) !== 1) {
            return ['status' => 'invalid'];
        }
        if (!is_string($tree) || preg_match('/\A[0-9a-f]{40}\z/', $tree) !== 1) {
            return ['status' => 'invalid'];
        }
        if ($tag !== null && (!is_string($tag) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._\/-]{0,127}\z/', $tag) !== 1)) {
            return ['status' => 'invalid'];
        }
        if (!is_string($syncedAt) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $syncedAt) !== 1) {
            return ['status' => 'invalid'];
        }
        if (!is_string($source) || preg_match('/\A[A-Za-z0-9._\/-]{1,80}\z/', $source) !== 1) {
            return ['status' => 'invalid'];
        }
        if (!is_bool($workspaceClean)) {
            return ['status' => 'invalid'];
        }

        return [
            'status' => 'present',
            'sha' => $sha,
            'tree' => $tree,
            'tag' => $tag,
            'synced_at_utc' => $syncedAt,
            'source' => $source,
            'workspace_clean' => $workspaceClean,
        ];
    }

    protected function isSystemAdmin(): bool
    {
        if (!function_exists('auth') || !auth()->loggedIn()) {
            return false;
        }

        $user = auth()->user();

        return $user !== null && ($user->can('system.admin') || $user->inGroup('systemadmin'));
    }

    protected function databaseReady(): bool
    {
        try {
            $connection = db_connect();
            if (!$connection instanceof BaseConnection) {
                return false;
            }

            return $connection->query('SELECT 1')->getRow() !== null;
        } catch (Throwable) {
            return false;
        }
    }

    protected function writableReady(): bool
    {
        $directories = ['cache', 'logs', 'session', 'uploads', 'backups'];

        foreach ($directories as $directory) {
            $path = WRITEPATH . $directory;
            if (!is_dir($path) || !is_writable($path)) {
                return false;
            }
        }

        return true;
    }

    protected function directoryReady(): bool
    {
        return (new DirectoryReadinessService())->isReady();
    }
}
