<?php

declare(strict_types=1);

namespace Simp\Pindrop\FileSystem;

use InvalidArgumentException;
use RuntimeException;
use Simp\Pindrop\Entity\File\File;
use Simp\Pindrop\Events\SystemEvents\Events;
use Simp\Pindrop\Logger\LoggerInterface;
use Simp\StreamWrapper\WrapperRegister\WrapperRegister;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * FileSystem Service
 *
 * Provides unified file operations using stream wrappers.
 * Integrates with simp/streamwrapper for protocol support.
 *
 * Expected config (one entry per wrapper):
 * [
 *     [
 *         'protocol'  => 'public://',                      // required
 *         'class'     => CustomWrapper::class,             // optional
 *         'base_path' => '/var/www/web/files',             // required unless public
 *         'base_url'  => '/files',                         // optional, for web URLs
 *     ],
 *     [
 *         'protocol'  => 'private://',
 *         'base_path' => '/var/www/private',
 *     ],
 * ]
 */
class FileSystem implements FileSystemInterface
{
    /** @var array<string, string> protocol => wrapper class registered by this instance */
    private array $registeredWrappers = [];

    /** @var array<string, array> protocol => config entry */
    private array $wrappers = [];

    public array $extensions;

    public function __construct(private array $config = [], private readonly ?LoggerInterface $logger = null)
    {
        $this->extensions = $this->loadExtensions();

        $this->initializeStreamWrappers();
    }

    /**
     * Register every stream wrapper listed in the configuration
     */
    private function initializeStreamWrappers(): void
    {
        $definitions = $this->config ?: [['protocol' => 'public://']];

        foreach ($definitions as $index => $definition) {
            if (!is_array($definition)) {
                throw new InvalidArgumentException("Stream wrapper config at [{$index}] must be an array");
            }

            $this->registerStreamWrapper($definition);
        }
    }

    /**
     * Register a single stream wrapper
     */
    private function registerStreamWrapper(array $definition): void
    {
        $protocol = str_replace('://', '', (string) ($definition['protocol'] ?? ''));
        // PHP only allows letters, digits, "+", "-" and "." (no underscores)
        if (!preg_match('/^[a-z0-9+.\-]+$/i', $protocol)) {
            throw new InvalidArgumentException("Invalid or missing stream protocol: '{$protocol}'");
        }

        if (isset($this->wrappers[$protocol])) {
            throw new InvalidArgumentException("Stream protocol configured twice: {$protocol}");
        }

        $wrapperClass = $definition['class'] ?? ConfigurableStreamWrapper::class;

        if (!class_exists($wrapperClass)) {
            throw new InvalidArgumentException("Stream wrapper class not found: {$wrapperClass}");
        }

        if (is_a($wrapperClass, ConfigurableStreamWrapper::class, true)) {
            if (isset($definition['base_path'])) {
                $wrapperClass::configure($protocol, $definition['base_path']);
            } elseif ($protocol !== 'public') {
                throw new InvalidArgumentException("base_path is required for {$protocol}://");
            }
        } else {
            // A custom class decides which protocol it serves, so the config must agree
            $served = (new $wrapperClass())->getStreamName();

            if ($served !== $protocol) {
                throw new InvalidArgumentException("{$wrapperClass} serves '{$served}', not '{$protocol}'");
            }
        }

        $this->wrappers[$protocol] = $definition;

        // The library's isWrapperRegistered() misses already registered names
        if (!in_array($protocol, stream_get_wrappers(), true)) {
            (new WrapperRegister())->addWrapper($protocol, $wrapperClass);
            $this->registeredWrappers[$protocol] = $wrapperClass;

            $this->logger?->info("Registered stream wrapper: {$protocol}");
        }
    }

    public function write(string $uri, string $content, int $flags = 0): bool|int
    {
        try {
            $this->ensureDirectoryExists($this->parentDirectory($uri));

            $result = file_put_contents($uri, $content, $flags);

            if ($result === false) {
                $this->logger?->error("Failed to write file: {$uri}");
                return false;
            }

            \appEvents()->invokeEvents(Events::FILE_CREATED, ['uri' => $uri]);

            $this->logger?->debug("File written: {$uri}", ['bytes' => $result]);

            return $result;
        } catch (\Exception $e) {
            $this->logger?->error("Failed to write file: {$uri}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function read(string $uri): string|false
    {
        try {
            if (!$this->exists($uri)) {
                $this->logger?->warning("File not found: {$uri}");
                return false;
            }

            $content = file_get_contents($uri);

            if ($content !== false) {
                $this->logger?->debug("File read: {$uri}", ['bytes' => strlen($content)]);
            }

            return $content;
        } catch (\Exception $e) {
            $this->logger?->error("Failed to read file: {$uri}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function exists(string $uri): bool
    {
        return file_exists($uri);
    }

    public function delete(string $uri): bool
    {
        try {
            if (!$this->exists($uri)) {
                return true;
            }

            $result = unlink($uri);

            if ($result) {
                \appEvents()->invokeEvents(Events::FILE_DELETED, ['uri' => $uri]);
            }

            $this->logger?->debug("File deleted: {$uri}", ['success' => $result]);

            return $result;
        } catch (\Exception $e) {
            $this->logger?->error("Failed to delete file: {$uri}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function copy(string $sourceUri, string $destinationUri): bool
    {
        try {
            $this->ensureDirectoryExists($this->parentDirectory($destinationUri));

            $result = copy($sourceUri, $destinationUri);

            if ($result) {
                \appEvents()->invokeEvents(Events::FILE_COPY, ['source' => $sourceUri, 'dest' => $destinationUri]);
            }

            $this->logger?->debug("File copied: {$sourceUri} -> {$destinationUri}", ['success' => $result]);

            return $result;
        } catch (\Exception $e) {
            $this->logger?->error("Failed to copy file: {$sourceUri} -> {$destinationUri}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function move(string $sourceUri, string $destinationUri): bool
    {
        try {
            $this->ensureDirectoryExists($this->parentDirectory($destinationUri));

            // PHP cannot rename() across different wrappers, so copy then delete
            if ($this->scheme($sourceUri) === $this->scheme($destinationUri)) {
                $result = rename($sourceUri, $destinationUri);
            } else {
                $result = copy($sourceUri, $destinationUri) && unlink($sourceUri);
            }

            if ($result) {
                \appEvents()->invokeEvents(Events::FILE_MOVED, ['old_uri' => $sourceUri, 'new_uri' => $destinationUri]);
            }

            $this->logger?->debug("File moved: {$sourceUri} -> {$destinationUri}", ['success' => $result]);

            return $result;
        } catch (\Exception $e) {
            $this->logger?->error("Failed to move file: {$sourceUri} -> {$destinationUri}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function size(string $uri): int|false
    {
        return filesize($uri);
    }

    public function modified(string $uri): int|false
    {
        return filemtime($uri);
    }

    public function mkdir(string $uri, int $mode = 0755, bool $recursive = true): bool
    {
        try {
            $result = mkdir($uri, $mode, $recursive);

            $this->logger?->debug("Directory created: {$uri}", ['success' => $result]);

            return $result;
        } catch (\Exception $e) {
            $this->logger?->error("Failed to create directory: {$uri}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function rmdir(string $uri, bool $recursive = false): bool
    {
        try {
            $result = $recursive ? $this->removeDirectoryRecursive($uri) : rmdir($uri);

            $this->logger?->debug("Directory removed: {$uri}", ['recursive' => $recursive, 'success' => $result]);

            return $result;
        } catch (\Exception $e) {
            $this->logger?->error("Failed to remove directory: {$uri}", ['error' => $e->getMessage()]);
            return false;
        }
    }

    public function listFiles(string $uri, bool $recursive = false): array
    {
        try {
            if (!$this->isDir($uri)) {
                return [];
            }

            $iterator = $recursive
                ? new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($uri, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                )
                : new \FilesystemIterator($uri, \FilesystemIterator::SKIP_DOTS);

            $files = [];

            foreach ($iterator as $file) {
                // Some wrappers return "." and ".." even with SKIP_DOTS
                if (in_array($file->getFilename(), ['.', '..'], true)) {
                    continue;
                }

                $files[] = [
                    'uri' => $file->getPathname(),
                    'name' => $file->getFilename(),
                    'type' => $file->isDir() ? 'directory' : 'file',
                    'size' => $file->isFile() ? $file->getSize() : 0,
                    'modified' => $file->getMTime(),
                    'extension' => $file->isFile() ? $file->getExtension() : ''
                ];
            }

            return $files;
        } catch (\Exception $e) {
            $this->logger?->error("Failed to list files: {$uri}", ['error' => $e->getMessage()]);
            return [];
        }
    }

    public function isDir(string $uri): bool
    {
        return is_dir($uri);
    }

    public function isFile(string $uri): bool
    {
        return is_file($uri);
    }

    public function mimeType(string $uri): string|false
    {
        if (!function_exists('finfo_file')) {
            return false;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        return finfo_file($finfo, $uri);
    }

    public function extension(string $uri): string
    {
        return pathinfo($uri, PATHINFO_EXTENSION);
    }

    public function realPath(string $uri): string|false
    {
        // realpath() does not understand stream wrappers
        return realpath($this->resolvedRealPath($uri));
    }

    public function uploadFile(array $file, string $destinationUri, array $options = []): array
    {
        try {
            $validation = $this->validateUpload($file, $options['allowed_types'] ?? [], $options['max_size'] ?? null);

            if (!$validation['valid']) {
                return [
                    'success' => false,
                    'message' => $validation['message'],
                    'errors' => $validation['errors']
                ];
            }

            $directory = $this->parentDirectory($destinationUri);
            $this->ensureDirectoryExists($directory);

            // Generate unique filename if needed
            if ($options['unique'] ?? false) {
                $extension = $this->extension($file['name']);
                $suffix = $extension !== '' ? '.' . $extension : '';
                $basename = pathinfo($file['name'], PATHINFO_FILENAME);
                $counter = 1;

                while ($this->exists($destinationUri)) {
                    $destinationUri = $this->joinPath($directory, $basename . '_' . $counter . $suffix);
                    $counter++;
                }
            }

            if (!move_uploaded_file($file['tmp_name'], $destinationUri)) {
                throw new \Exception('Failed to move uploaded file');
            }

            $fileInfo = [
                'name' => basename($destinationUri),
                'original_name' => $file['name'],
                'uri' => $destinationUri,
                'size' => $file['size'],
                'mime_type' => $this->mimeType($destinationUri),
                'extension' => $this->extension($destinationUri)
            ];

            \appEvents()->invokeEvents(Events::FILE_CREATED, ['uri' => $destinationUri, 'file' => $fileInfo]);

            $this->logger?->info("File uploaded successfully: {$destinationUri}", $fileInfo);

            return [
                'success' => true,
                'data' => [$fileInfo],
                'message' => 'File uploaded successfully'
            ];
        } catch (\Exception $e) {
            $this->logger?->error("File upload failed: {$destinationUri}", ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'message' => 'File upload failed: ' . $e->getMessage()
            ];
        }
    }

    public function validateUpload(array $file, array $allowedTypes = [], ?int $maxSize = null): array
    {
        $errors = [];

        // Check upload error
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = $this->getUploadErrorMessage($file['error']);
            return [
                'valid' => false,
                'message' => 'Upload error',
                'errors' => $errors
            ];
        }

        // Check file size
        if ($maxSize && $file['size'] > $maxSize) {
            $errors[] = "File size exceeds maximum allowed size of " . $this->formatBytes($maxSize);
        }

        // Check file type ("*" allows any type, but the size limit still applies)
        if (!empty($allowedTypes) && !in_array('*', $allowedTypes, true)) {
            $extension = strtolower($this->extension($file['name']));
            if (!in_array($extension, $allowedTypes) && !in_array('.' . $extension, $allowedTypes)) {
                $errors[] = "File type '{$extension}' is not allowed. Allowed types: " . implode(', ', $allowedTypes);
            }
        }

        return [
            'valid' => empty($errors),
            'message' => empty($errors) ? 'File is valid' : 'Validation failed',
            'errors' => $errors
        ];
    }

    public function getPublicUrl(string $uri, ?string $style = null): string
    {
        $scheme = $this->scheme($uri);

        if ($scheme === null) {
            return $uri;
        }

        $baseUrl = $this->wrappers[$scheme]['base_url']
            ?? ($scheme === 'public' ? ($_ENV['PUBLIC_WEB_FILE_ROOT'] ?? null) : null);

        // Wrappers without a base_url (e.g. private) are not web accessible
        if ($baseUrl === null) {
            return $uri;
        }

        $results = \appEvents()->invokeEvents(Events::FILE_PUBLIC_URI,['uri'=>$uri,'style'=>$style]);
        if (is_string($results['uri'] ?? null) && $results['uri'] !== ''){
            $uri = $results['uri'];
        }

        // Recompute the scheme/base URL in case a subscriber changed the URI
        // (for example, to a derivative that uses another stream wrapper).
        $newScheme = $this->scheme($uri);
        if ($newScheme !== null && $newScheme !== $scheme) {
            $scheme = $newScheme;
            $baseUrl = $this->wrappers[$scheme]['base_url']
                ?? ($scheme === 'public' ? ($_ENV['PUBLIC_WEB_FILE_ROOT'] ?? null) : null);
            if ($baseUrl === null) {
                return $uri;
            }
        }
        return rtrim($baseUrl, '/') . '/' . ltrim(substr($uri, strlen($scheme) + 3), '/');
    }

    /**
     * Ensure directory exists
     */
    private function ensureDirectoryExists(string $uri): void
    {
        if (!$this->exists($uri)) {
            $this->mkdir($uri, 0755, true);
        }
    }

    /**
     * Get the protocol of a URI, or null for a plain path
     */
    private function scheme(string $uri): ?string
    {
        return preg_match('#^([a-z0-9+.\-]+)://#i', $uri, $matches) ? $matches[1] : null;
    }

    /**
     * Stream-safe dirname(): plain dirname('public://a.txt') returns "public:"
     */
    private function parentDirectory(string $uri): string
    {
        $scheme = $this->scheme($uri);

        if ($scheme === null) {
            return dirname($uri);
        }

        $parent = dirname(trim(substr($uri, strlen($scheme) + 3), '/'));

        return $scheme . '://' . ($parent === '.' ? '' : $parent);
    }

    private function joinPath(string $directory, string $name): string
    {
        return str_ends_with($directory, '://')
            ? $directory . $name
            : rtrim($directory, '/') . '/' . $name;
    }

    /**
     * Remove directory recursively
     */
    private function removeDirectoryRecursive(string $uri): bool
    {
        if (!is_dir($uri)) {
            return false;
        }

        $files = array_diff(scandir($uri), ['.', '..']);
        foreach ($files as $file) {
            $path = $this->joinPath($uri, $file);
            is_dir($path) ? $this->removeDirectoryRecursive($path) : unlink($path);
        }

        return rmdir($uri);
    }

    /**
     * Get upload error message
     */
    private function getUploadErrorMessage(int $errorCode): string
    {
        return match ($errorCode) {
            UPLOAD_ERR_INI_SIZE => 'The uploaded file exceeds the upload_max_filesize directive in php.ini',
            UPLOAD_ERR_FORM_SIZE => 'The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form',
            UPLOAD_ERR_PARTIAL => 'The uploaded file was only partially uploaded',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload',
            default => 'Unknown upload error'
        };
    }

    /**
     * Format bytes to human readable format
     */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = (int) floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= 1024 ** $pow;

        return round($bytes, 2) . ' ' . $units[$pow];
    }

    public function resolvedRealPath(string $uri)
    {
        $scheme = $this->scheme($uri);

        if ($scheme === null) {
            return $uri;
        }

        $basePath = $this->wrappers[$scheme]['base_path'] ?? null;

        if ($basePath === null && $scheme === 'public') {
            /** @var ConfigurableStreamWrapper $publicWrapper */
            $publicWrapper = getAppContainer()->get('filesystem.public_stream');
            $basePath = $publicWrapper->getbase_path();
        }

        if ($basePath === null) {
            return $uri;
        }

        return rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR . ltrim(substr($uri, strlen($scheme) + 3), '/');
    }

    public function getExtension(string $uri): ?string
    {
        $mime_type = mime_content_type($uri);
        if (!empty($mime_type)) {
            $type = explode('/', $mime_type);
            return $this->extensions[$mime_type] ?? $type[1] ?? null;
        }
        return null;
    }

    private function loadExtensions(): array
    {
        $filePath = __DIR__ . DIRECTORY_SEPARATOR . "application.csv";
        if (!file_exists($filePath)) {
            throw new InvalidArgumentException("File not found: {$filePath}");
        }

        $handle = fopen($filePath, 'r');
        if (!$handle) {
            throw new RuntimeException("Unable to open file: {$filePath}");
        }

        $map = [];

        // Skip header
        fgetcsv($handle, 0, ',', '"', '\\');

        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if (empty($row[0]) || !isset($row[1])) {
                continue;
            }

            $name = trim($row[0]); // subtype name
            $mime = trim($row[1]);
            $map[$mime] = $name;
        }

        fclose($handle);

        return $map;
    }

    public function getImageDimession(string $uri)
    {
        $mime_type = mime_content_type($uri);

        if ($mime_type && str_starts_with($mime_type, 'image')) {
            $size = getimagesize($uri); // false for e.g. SVG

            if ($size !== false) {
                return ['width' => $size[0], 'height' => $size[1]];
            }
        }

        return ['width' => 0, 'height' => 0];
    }

    public function uploadFromSymfonyObject(UploadedFile $uploadedFile, string $dest, array $options): array
    {
        $isValid = $uploadedFile->getError() === UPLOAD_ERR_OK;

        return $this->uploadFile([
            'name' => $uploadedFile->getClientOriginalName(),
            'error' => $uploadedFile->getError(),
            'tmp_name' => $uploadedFile->getPathname(),
            // getSize() throws when the upload failed and there is no temp file
            'size' => $isValid ? $uploadedFile->getSize() : 0,
            'type' => $uploadedFile->getClientMimeType()
        ], $dest, $options);
    }

    public function uploadAndSaveFileEntity(array|UploadedFile $uploadedFile, string $dest, array $options): ?File
    {
        $result = is_array($uploadedFile)
            ? $this->uploadFile($uploadedFile, $dest, $options)
            : $this->uploadFromSymfonyObject($uploadedFile, $dest, $options);

        if (($result['success'] ?? false) !== true) {
            return null;
        }

        $object = $result['data'][0];

        $dem = [];

        if (str_starts_with((string) $object['mime_type'], 'image')) {
            $dem = $this->getImageDimession($object['uri']);
        }

        $file = new File([
            'uri' => $object['uri'],
            'filename' => $object['name'],
            'filesize' => $object['size'],
            'filemime' => $object['mime_type'],
            'uid'      => $options['uid'] ?? null,
            'alt'      => $options['alt'] ?? null,
            'title'    => $options['title'] ?? null,
            'description' => $options['description'] ?? null,
            'width'    => $dem['width'] ?? null,
            'height'   => $dem['height'] ?? null,
        ], getAppContainer()->get('database'), getAppContainer()->get('logger'));

        return $file->save() ? $file : null;
    }
}
