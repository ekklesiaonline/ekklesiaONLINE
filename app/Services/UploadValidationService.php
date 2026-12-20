<?php

namespace App\Services;

use CodeIgniter\HTTP\Files\UploadedFile;

class UploadValidationService
{
    public const CODE_FILE_REQUIRED = 'FILE_REQUIRED';
    public const CODE_FILE_TOO_LARGE = 'FILE_TOO_LARGE';
    public const CODE_INVALID_FILE_TYPE = 'INVALID_FILE_TYPE';
    public const CODE_UPLOAD_FAILED = 'UPLOAD_FAILED';

    /**
     * Validate an optional or required uploaded file before any mutation.
     *
     * Supported options:
     * - required: bool
     * - max_bytes: int|null
     * - allowed_mime_types: list<string>
     * - allowed_extensions: list<string>
     * - type_label: human-readable accepted type list
     * - messages: optional overrides keyed by required, too_large, invalid_type,
     *   upload_failed, or post_too_large
     *
     * @return array{ok:bool,code?:string,message?:string}
     */
    public static function validateFile(?UploadedFile $file, array $options = []): array
    {
        $messages = is_array($options['messages'] ?? null) ? $options['messages'] : [];

        if (self::postMaxSizeExceeded()) {
            return self::failure(
                self::CODE_FILE_TOO_LARGE,
                (string) ($messages['post_too_large'] ?? lang('Upload.postTooLarge'))
            );
        }

        $required = (bool) ($options['required'] ?? false);
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            if (!$required) {
                return ['ok' => true];
            }

            return self::failure(
                self::CODE_FILE_REQUIRED,
                (string) ($messages['required'] ?? lang('Upload.fileRequired'))
            );
        }

        $maxBytes = isset($options['max_bytes']) ? max(0, (int) $options['max_bytes']) : null;
        $uploadError = $file->getError();
        if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return self::failure(
                self::CODE_FILE_TOO_LARGE,
                (string) ($messages['too_large'] ?? lang('Upload.fileTooLarge', [self::formatBytes(self::effectiveMaxBytes($maxBytes))]))
            );
        }

        if ($uploadError !== UPLOAD_ERR_OK || !$file->isValid()) {
            return self::failure(
                self::CODE_UPLOAD_FAILED,
                (string) ($messages['upload_failed'] ?? lang('Upload.fileUploadFailed'))
            );
        }

        $fileSize = $file->getSize();
        if ($fileSize === false) {
            return self::failure(
                self::CODE_UPLOAD_FAILED,
                (string) ($messages['upload_failed'] ?? lang('Upload.fileUploadFailed'))
            );
        }

        if ($maxBytes !== null && $maxBytes > 0 && $fileSize > $maxBytes) {
            return self::failure(
                self::CODE_FILE_TOO_LARGE,
                (string) ($messages['too_large'] ?? lang('Upload.fileTooLarge', [self::formatBytes(self::effectiveMaxBytes($maxBytes))]))
            );
        }

        $allowedMimeTypes = array_values(array_filter(array_map(
            static fn ($type): string => strtolower(trim((string) $type)),
            (array) ($options['allowed_mime_types'] ?? [])
        )));
        if ($allowedMimeTypes !== []) {
            $mimeType = strtolower((string) $file->getMimeType());
            if (!in_array($mimeType, $allowedMimeTypes, true)) {
                return self::failure(
                    self::CODE_INVALID_FILE_TYPE,
                    (string) ($messages['invalid_type'] ?? lang('Upload.fileInvalidType', [self::typeLabel($options)]))
                );
            }
        }

        $allowedExtensions = array_values(array_filter(array_map(
            static fn ($extension): string => strtolower(ltrim(trim((string) $extension), '.')),
            (array) ($options['allowed_extensions'] ?? [])
        )));
        if ($allowedExtensions !== []) {
            $extension = strtolower((string) $file->getClientExtension());
            if (!in_array($extension, $allowedExtensions, true)) {
                return self::failure(
                    self::CODE_INVALID_FILE_TYPE,
                    (string) ($messages['invalid_type'] ?? lang('Upload.fileInvalidType', [self::typeLabel($options)]))
                );
            }
        }

        return ['ok' => true];
    }

    public static function postMaxSizeExceeded(): bool
    {
        try {
            $contentLength = (int) (service('request')->getServer('CONTENT_LENGTH') ?? 0);
        } catch (\Throwable) {
            return false;
        }

        $postMaxBytes = self::iniSizeToBytes(ini_get('post_max_size'));

        return $contentLength > 0 && $postMaxBytes !== null && $contentLength > $postMaxBytes;
    }

    public static function iniSizeToBytes(string|false $size): ?int
    {
        if ($size === false || !preg_match('/^\s*(\d+(?:\.\d+)?)\s*([KMG]?)\s*$/i', trim($size), $matches)) {
            return null;
        }

        $number = (float) $matches[1];
        if ($number <= 0) {
            return null;
        }

        $multiplier = match (strtoupper($matches[2])) {
            'G' => 1024 ** 3,
            'M' => 1024 ** 2,
            'K' => 1024,
            default => 1,
        };

        return (int) ($number * $multiplier);
    }

    public static function effectiveMaxBytes(?int $applicationMaxBytes): ?int
    {
        $phpMaxBytes = self::iniSizeToBytes(ini_get('upload_max_filesize'));
        if ($applicationMaxBytes !== null && $applicationMaxBytes > 0) {
            return $phpMaxBytes !== null ? min($applicationMaxBytes, $phpMaxBytes) : $applicationMaxBytes;
        }

        return $phpMaxBytes;
    }

    public static function formatBytes(?int $bytes): string
    {
        if ($bytes === null || $bytes <= 0) {
            return '0 MB';
        }

        if ($bytes % (1024 * 1024) === 0) {
            return (string) (int) ($bytes / (1024 * 1024)) . ' MB';
        }

        if ($bytes % 1024 === 0 && $bytes < 10 * 1024 * 1024) {
            return (string) (int) ($bytes / 1024) . ' KB';
        }

        return rtrim(rtrim(number_format($bytes / (1024 * 1024), 1), '0'), '.') . ' MB';
    }

    /**
     * @return array{ok:false,code:string,message:string}
     */
    private static function failure(string $code, string $message): array
    {
        return [
            'ok' => false,
            'code' => $code,
            'message' => $message,
        ];
    }

    private static function typeLabel(array $options): string
    {
        $configured = trim((string) ($options['type_label'] ?? ''));
        if ($configured !== '') {
            return $configured;
        }

        $extensions = array_map(
            static fn ($extension): string => strtoupper(ltrim(trim((string) $extension), '.')),
            (array) ($options['allowed_extensions'] ?? [])
        );
        $extensions = array_values(array_filter($extensions));

        return $extensions !== [] ? implode(', ', $extensions) : (string) lang('Upload.acceptedFormatsFallback');
    }
}
