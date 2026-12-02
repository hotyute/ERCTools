<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use RuntimeException;

/** Shared upload validation and private-storage rules for Hub attachments. */
final class AttachmentFile
{
    private const MAX_IMAGE_DIMENSION = 12000;
    private const MAX_IMAGE_PIXELS = 40000000;

    /** Expand PHP's single/multiple upload shape without trusting nested field values. */
    public static function uploads(?array $files): array
    {
        if ($files === null || $files === []) return [];
        if (!is_array($files['name'] ?? null)) {
            if (!is_string($files['name'] ?? null)) throw new InvalidArgumentException('Choose valid attachments.');
            $uploads = [$files];
        } else {
            $uploads = [];
            foreach (array_keys($files['name']) as $key) {
                $file = [];
                foreach (['name', 'tmp_name', 'error'] as $field) {
                    if (!is_array($files[$field] ?? null) || !array_key_exists($key, $files[$field])) {
                        throw new InvalidArgumentException('That attachment upload was incomplete.');
                    }
                    $file[$field] = $files[$field][$key];
                }
                $uploads[] = $file;
            }
        }
        foreach ($uploads as $file) {
            if (!is_string($file['name'] ?? null) || !is_string($file['tmp_name'] ?? null)
                || (!is_int($file['error'] ?? null) && !(is_string($file['error'] ?? null) && ctype_digit($file['error'])))) {
                throw new InvalidArgumentException('Choose valid attachments.');
            }
        }
        return array_values(array_filter($uploads, static fn (array $file): bool => (int) $file['error'] !== UPLOAD_ERR_NO_FILE));
    }

    public static function prepare(array $upload, int $maxBytes, bool $allowMedia = false): array
    {
        $limitMb = rtrim(rtrim(number_format($maxBytes / 1048576, 1, '.', ''), '0'), '.');
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'That attachment is larger than the ' . $limitMb . ' MB upload limit.',
                UPLOAD_ERR_PARTIAL => 'The attachment upload was interrupted. Please try again.',
                default => 'That attachment could not be uploaded. Please try again.',
            });
        }
        $temporaryPath = (string) ($upload['tmp_name'] ?? '');
        if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
            throw new InvalidArgumentException('That attachment upload could not be verified.');
        }
        $size = (int) (filesize($temporaryPath) ?: 0);
        if ($size <= 0) throw new InvalidArgumentException('Choose a file that is not empty.');
        if ($size > $maxBytes) {
            throw new InvalidArgumentException('That attachment is larger than the ' . $limitMb . ' MB upload limit.');
        }

        $name = trim((string) preg_replace('/[^\pL\pN._ ()-]+/u', '_', basename(str_replace('\\', '/', (string) ($upload['name'] ?? '')))));
        $name = mb_substr($name, 0, 255);
        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->file($temporaryPath));
        $images = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
        $audio = [
            'mp3' => ['audio/mpeg', 'audio/mp3'],
            'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
            'ogg' => ['audio/ogg', 'application/ogg'],
            'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        ];
        $video = [
            'mp4' => ['video/mp4', 'application/mp4'],
            'webm' => ['video/webm'],
            'ogv' => ['video/ogg', 'application/ogg'],
        ];
        $documents = [
            'pdf' => ['application/pdf'],
            'txt' => ['text/plain'],
            'csv' => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'],
            'rtf' => ['application/rtf', 'text/rtf', 'text/plain'],
            'doc' => ['application/msword', 'application/x-ole-storage', 'application/octet-stream'],
            'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/octet-stream'],
            'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/octet-stream'],
            'docx' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'xlsx' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'pptx' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            'odt' => ['application/zip', 'application/vnd.oasis.opendocument.text'],
            'ods' => ['application/zip', 'application/vnd.oasis.opendocument.spreadsheet'],
            'odp' => ['application/zip', 'application/vnd.oasis.opendocument.presentation'],
        ];
        $width = 0;
        $height = 0;
        $storedMime = 'application/octet-stream';
        $storageExtension = 'bin';
        if (isset($images[$extension]) && $mime === $images[$extension]) {
            $dimensions = @getimagesize($temporaryPath);
            if (!is_array($dimensions) || strtolower((string) ($dimensions['mime'] ?? '')) !== $mime) {
                throw new InvalidArgumentException('Upload a JPEG, PNG, GIF or WebP image.');
            }
            $width = (int) $dimensions[0];
            $height = (int) $dimensions[1];
            if ($width < 1 || $height < 1 || $width > self::MAX_IMAGE_DIMENSION || $height > self::MAX_IMAGE_DIMENSION
                || $width * $height > self::MAX_IMAGE_PIXELS) {
                throw new InvalidArgumentException('That image has dimensions that are too large to display safely.');
            }
            $storedMime = $mime;
            $storageExtension = $extension === 'jpeg' ? 'jpg' : $extension;
        } elseif ($allowMedia && isset($audio[$extension]) && in_array($mime, $audio[$extension], true)) {
            $storedMime = match ($extension) {
                'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
            };
        } elseif ($allowMedia && isset($video[$extension]) && in_array($mime, $video[$extension], true)) {
            $storedMime = match ($extension) {
                'mp4' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg',
            };
        } elseif (isset($documents[$extension]) && in_array($mime, $documents[$extension], true)) {
            if ($extension === 'pdf') {
                $handle = fopen($temporaryPath, 'rb');
                $signature = $handle ? fread($handle, 5) : false;
                if ($handle) fclose($handle);
                if ($signature !== '%PDF-') throw new InvalidArgumentException('That PDF file could not be verified.');
            }
        } else {
            throw new InvalidArgumentException($allowMedia
                ? 'Choose a photo, MP3/M4A/OGG/WAV audio file, MP4/WebM/OGV video, PDF, text file, or Office document.'
                : 'Choose an image, PDF, text file, or Office document.');
        }
        return [
            'temporary_path' => $temporaryPath,
            'storage_name' => bin2hex(random_bytes(24)) . '.' . $storageExtension,
            'original_name' => $name !== '' ? $name : 'attachment.' . $storageExtension,
            'mime_type' => $storedMime,
            'byte_size' => $size,
            'width' => $width,
            'height' => $height,
        ];
    }

    public static function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('The attachment storage folder could not be created.');
        }
        @chmod($path, 0700);
        if (!is_writable($path)) throw new RuntimeException('The attachment storage folder is not writable.');
    }

    public static function path(string $directory, string $storageName): ?string
    {
        return preg_match('/\A[a-f0-9]{48}\.(?:jpg|png|gif|webp|bin)\z/', $storageName)
            ? $directory . DIRECTORY_SEPARATOR . $storageName : null;
    }
}
