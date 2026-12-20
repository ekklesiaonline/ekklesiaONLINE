<?php

namespace App\Services;

use CodeIgniter\HTTP\Files\UploadedFile;

class EventCoverUploadService
{
    public static function validateCover(?UploadedFile $file): array
    {
        return UploadValidationService::validateFile($file, [
            'max_bytes' => 4 * 1024 * 1024,
            'allowed_mime_types' => ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'],
            'type_label' => 'JPG, PNG, GIF, WEBP',
            'messages' => [
                'invalid_type' => lang('Events.errorInvalidCoverType'),
                'too_large' => lang('Events.errorInvalidCoverSize'),
            ],
        ]);
    }

    public static function handleUpload(int $eventId, ?string $existingCoverPath, ?UploadedFile $file, bool $removeCover): string
    {
        $existingCoverPath = trim((string) $existingCoverPath);
        $validation = self::validateCover($file);
        if (!$validation['ok']) {
            throw new \RuntimeException((string) $validation['message']);
        }

        $hasNewCover = $file !== null
            && $file->isValid()
            && !$file->hasMoved()
            && $file->getError() !== UPLOAD_ERR_NO_FILE;

        if (!$removeCover && !$hasNewCover) {
            return $existingCoverPath;
        }

        if ($removeCover && !$hasNewCover) {
            self::removeCoverFile($existingCoverPath, $eventId);
            return '';
        }

        $relativeDir = UploadPathService::eventCoverRelativeDir($eventId);
        $targetDir = UploadPathService::absoluteUploadDir($relativeDir);
        if ($targetDir === null) {
            throw new \RuntimeException(lang('Upload.fileNotStored'));
        }

        if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            throw new \RuntimeException(lang('Upload.fileNotStored'));
        }

        try {
            $storedName = $file->getRandomName();
            $file->move($targetDir, $storedName, true);
        } catch (\Throwable $e) {
            log_message('error', 'Event cover storage failed for event {event}: {message}', [
                'event' => $eventId,
                'message' => $e->getMessage(),
            ]);
            throw new \RuntimeException(lang('Upload.fileNotStored'), 0, $e);
        }

        if ($existingCoverPath !== '') {
            self::removeCoverFile($existingCoverPath, $eventId);
        }

        return $relativeDir . '/' . $storedName;
    }

    public static function removeCoverFile(string $storedPath, int $eventId): void
    {
        $storedPath = trim($storedPath);
        if ($storedPath === '') {
            return;
        }

        $path = self::resolveAbsolutePath($storedPath, $eventId);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    public static function resolveAbsolutePath(string $storedPath, int $eventId): ?string
    {
        $normalized = str_replace('\\', '/', trim($storedPath));
        $normalized = ltrim($normalized, '/');
        if ($normalized === '' || str_contains($normalized, '../') || str_starts_with($normalized, '..')) {
            return null;
        }

        $uploadsRoot = realpath(rtrim(WRITEPATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'uploads');
        if ($uploadsRoot === false) {
            return null;
        }

        $candidates = [$normalized];
        if (!str_starts_with($normalized, 'event/' . $eventId . '/cover/')) {
            $candidates[] = 'event/' . $eventId . '/cover/' . $normalized;
            $candidates[] = 'events/' . $eventId . '/' . $normalized;
        }

        foreach ($candidates as $candidate) {
            $fullPath = realpath($uploadsRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $candidate));
            if ($fullPath === false || !is_file($fullPath)) {
                continue;
            }

            $uploadsRootPrefix = rtrim($uploadsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (str_starts_with($fullPath, $uploadsRootPrefix)) {
                return $fullPath;
            }
        }

        return null;
    }
}
