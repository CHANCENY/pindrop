<?php

declare(strict_types=1);

namespace Simp\Pindrop\System;

use PDOStatement;
use RuntimeException;
use Simp\Pindrop\Database\DatabaseService;
use ZipArchive;

class System
{
    private const string RELEASES_URL = 'https://api.github.com/repos/CHANCENY/pindrop/tags';
    private const string DOWNLOAD_URL = 'https://github.com/CHANCENY/pindrop/archive/refs/tags/%s.zip';
    private const int MAX_ARCHIVE_SIZE = 536870912;
    private const int MAX_UNPACKED_SIZE = 1073741824;
    private const int MAX_ARCHIVE_ENTRIES = 50000;

    private string $version = 'unknown';
    private ?string $lastBackupDirectory = null;
    private string $oldLabel = '';

    public function __construct(private readonly DatabaseService $databaseService)
    {
        $result = $this->databaseService->queryRaw(
            'SELECT version FROM system_information ORDER BY id LIMIT 1'
        );

        if ($result instanceof PDOStatement) {
            $version = $result->fetchColumn();
            if (\is_string($version) && $version !== '') {
                $this->version = $version;
            }
        } else {
            throw new RuntimeException('Could not read the installed system version.');
        }
    }

    public static function isValidVersion(string $version): bool
    {
        return preg_match('/^v?\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/D', trim($version)) === 1;
    }

    public function checkLatestVersion(): string
    {
        $versions = [];
        $page = 1;

        do {
            $response = $this->request(
                self::RELEASES_URL . '?per_page=100&page=' . $page,
                15
            );
            try {
                $tags = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new RuntimeException('GitHub returned invalid JSON for release tags.', 0, $exception);
            }
            if (!\is_array($tags)) {
                throw new RuntimeException('GitHub returned an invalid release-tag response.');
            }

            foreach ($tags as $tag) {
                $name = $tag['name'] ?? null;
                if (\is_string($name) && self::isValidVersion($name)) {
                    $versions[] = $name;
                }
            }

            $page++;
        } while (\count($tags) === 100 && $page <= 10);
        if (\count($tags) === 100 && $page > 10) {
            throw new RuntimeException('Too many release tags to determine the latest version safely.');
        }

        if ($versions === []) {
            throw new RuntimeException('No valid version tags were found on GitHub.');
        }

        usort(
            $versions,
            static fn (string $left, string $right): int =>
                version_compare(ltrim($right, 'v'), ltrim($left, 'v'))
        );

        return $versions[0];
    }

    public function checkSystemVersion(): string
    {
        return $this->version;
    }

    public function getLastBackupDirectory(): ?string
    {
        return $this->lastBackupDirectory;
    }

    public function downloadVersion(string $version, ?callable $progress = null): bool
    {
        $version = $this->validateVersion($version);
        $root = $this->getRootDirectory();
        $downloadDirectory = $root . '/storage/downloads/pindrop-' . $version;
        $this->ensureDirectory($downloadDirectory);

        $zipFile = $downloadDirectory . '/pindrop-' . $version . '.zip';
        if (is_link($zipFile)) {
            throw new RuntimeException("Refusing to use a symlink as the release archive: $zipFile");
        }
        if (is_file($zipFile)) {
            try {
                $this->inspectArchive($zipFile);
                $this->reportProgress($progress, 1, 1, 'Verified archive already available');
                return true;
            } catch (RuntimeException) {
                if (!unlink($zipFile)) {
                    throw new RuntimeException("Cannot remove the invalid archive: $zipFile");
                }
            }
        }

        $temporaryFile = tempnam($downloadDirectory, '.pindrop-download-');
        if ($temporaryFile === false) {
            throw new RuntimeException("Cannot create a temporary download in $downloadDirectory");
        }

        try {
            $this->reportProgress($progress, 0, 1, 'Connecting to GitHub');
            $this->downloadArchive(
                \sprintf(self::DOWNLOAD_URL, rawurlencode($version)),
                $temporaryFile,
                $progress
            );
            $this->inspectArchive($temporaryFile);

            if (!rename($temporaryFile, $zipFile)) {
                throw new RuntimeException("Cannot move the verified archive into place: $zipFile");
            }
            $this->reportProgress($progress, 1, 1, 'Download verified');
        } finally {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }

        return true;
    }

    public function updateSystem(string $version, ?callable $progress = null): bool
    {
        $version = $this->validateVersion($version);
        $root = $this->getRootDirectory();
        $this->ensureDirectory($root . '/storage');
        $lockPath = $root . '/storage/system-update.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Refusing to use a symlink as the update lock.');
        }
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the system update lock.');
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('Another system update is already in progress.');
        }

        try {
            return $this->applySystemUpdate($version, $root, $progress);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function applySystemUpdate(string $version, string $root, ?callable $progress): bool
    {
        $this->lastBackupDirectory = null;
        $downloadDirectory = $root . '/storage/downloads/pindrop-' . $version;
        $zipFile = $downloadDirectory . '/pindrop-' . $version . '.zip';

        if (is_link($zipFile) || !is_file($zipFile)) {
            throw new RuntimeException("Version $version has not been downloaded.");
        }

        $this->inspectArchive($zipFile);

        $extractionDirectory = $root . '/.pindrop-update-' . bin2hex(random_bytes(8));
        $this->ensureDirectory($extractionDirectory);
        $backupDirectory = null;
        $changes = [];

        try {
            $archive = new ZipArchive();
            if ($archive->open($zipFile) !== true) {
                throw new RuntimeException("Cannot open the downloaded archive for version $version.");
            }

            try {
                $archiveRoot = $this->inspectArchiveContents($archive);
                $this->extractArchive($archive, $extractionDirectory, $progress);
            } finally {
                $archive->close();
            }

            $payloadDirectory = $extractionDirectory . '/' . rtrim($archiveRoot, '/');
            $this->assertDependencyCompatibility(
                $root . '/composer.json',
                $payloadDirectory . '/composer.json'
            );
            $targets = [
                'pindrop' => true,
                'themes' => true,
                'modules' => true,
                'cli' => true,
                'docs' => true,
                'bootstrap.inc' => false,
                'errors' => true,
                'tests'  => true,
                'core'   => true,
                'security' => true,
                'security.php' => false,
                'rector.php'   => false,
                'cron'         => false,
                '.env.example' => false,
                'index.php'    => false,
                'phpunit.xml'  => false,
                'pindro'       => false,
                '.htaccess'     => false,
                'README.md'    => false,
            ];
            $backupDirectory = $root . '/backups/' . $this->backupName($version);

            $installStep = 0;
            foreach ($targets as $relativePath => $isDirectory) {
                $source = $payloadDirectory . '/' . $relativePath;
                $target = $root . '/' . $relativePath;

                if ($isDirectory ? !is_dir($source) : !is_file($source)) {
                    throw new RuntimeException("The release is missing required path: $relativePath");
                }
                if (is_link($target)) {
                    throw new RuntimeException("Refusing to replace a symlink: $target");
                }
                if (
                    \in_array($relativePath, ['pindrop', 'themes', 'modules', 'cli', 'bootstrap.inc'], true)
                    && !file_exists($target)
                ) {
                    throw new RuntimeException("The current installation is missing required path: $target");
                }
                if (
                    file_exists($target)
                    && ($isDirectory ? !is_dir($target) : !is_file($target))
                ) {
                    throw new RuntimeException("The current installation has an unexpected path type: $target");
                }

                $backupPath = null;
                if (file_exists($target)) {
                    $backupPath = $backupDirectory . '/' . $relativePath;
                }

                $changes[] = [
                    'target' => $target,
                    'backup' => $backupPath,
                    'hadOriginal' => file_exists($target),
                ];

                if ($backupPath !== null) {
                    $this->ensureDirectory(dirname($backupPath));
                    if (!rename($target, $backupPath)) {
                        throw new RuntimeException("Cannot back up the existing path: $target");
                    }
                }

                if (!rename($source, $target)) {
                    throw new RuntimeException("Cannot install the new path: $target");
                }

                $installStep++;            
                $this->reportProgress(
                    $progress,
                    $installStep,
                    \count($targets) + 1,
                    "Installing $relativePath"
                );
            }

            // Put back the user's modules from contrib and custom that the release does not ship.
            $backupModules = $backupDirectory . '/modules';
            if (is_dir($backupModules)) {
                $this->restoreModuleAdditions($backupModules, $root . '/modules');
            }

            // Put back the user's themes that the release does not ship.
            $backupThemes = $backupDirectory . '/themes';
            if (is_dir($backupThemes)) {
                $this->restoreThemeAdditions($backupThemes, $root . '/themes');
            }

            if (!$this->removePath($extractionDirectory)) {
                throw new RuntimeException('Could not clean the temporary extraction directory.');
            }

            $this->changeVersion($version);
            $this->lastBackupDirectory = $backupDirectory;
            $this->reportProgress(
                $progress,
                \count($targets) + 1,
                \count($targets) + 1,
                'System update complete'
            );
            return true;
        } catch (\Exception $exception) {
            $rollbackErrors = $this->rollbackChanges($changes);
            if (is_dir($extractionDirectory) && !$this->removePath($extractionDirectory)) {
                $rollbackErrors[] = "cannot remove the temporary extraction directory $extractionDirectory";
            }
            if ($backupDirectory !== null && is_dir($backupDirectory)) {
                $this->removeEmptyDirectories($backupDirectory);
            }

            $message = 'Update failed: ' . $exception->getMessage();
            if ($rollbackErrors !== []) {
                $message .= ' Rollback was incomplete: ' . implode('; ', $rollbackErrors);
            } else {
                $message .= ' The previous files were restored.';
            }
            if ($backupDirectory !== null && $this->directoryContainsFiles($backupDirectory)) {
                $message .= " Backup files are retained at $backupDirectory.";
            }

            throw new RuntimeException($message, 0, $exception);
        } finally {
            $this->removePath($extractionDirectory);
        }
    }

    public function changeVersion(string $version): void
    {
        $version = $this->validateVersion($version);
        $existing = $this->databaseService->queryRaw(
            'SELECT id FROM system_information ORDER BY id LIMIT 1'
        );

        if (!$existing instanceof PDOStatement) {
            throw new RuntimeException('Could not read the system version record.');
        }

        $id = $existing->fetchColumn();
        if ($id === false) {
            $result = $this->databaseService->queryRaw(
                'INSERT INTO system_information (version) VALUES (?)',
                $version
            );
        } else {
            $result = $this->databaseService->queryRaw(
                'UPDATE system_information SET version = ? WHERE id = ?',
                $version,
                $id
            );
        }

        if (!$result instanceof PDOStatement) {
            throw new RuntimeException('Could not save the system version.');
        }

        $this->version = $version;
    }

    private function validateVersion(string $version): string
    {
        $version = trim($version);
        if (!self::isValidVersion($version)) {
            throw new RuntimeException(
                'Invalid version. Use a release tag such as 1.2.3 or v1.2.3.'
            );
        }

        return $version;
    }

    private function getRootDirectory(): string
    {
        $root = $_ENV['ROOT'] ?? getenv('ROOT');
        if (!\is_string($root) || $root === '' || !is_dir($root)) {
            throw new RuntimeException('The Pindrop ROOT directory is not configured or does not exist.');
        }

        $resolvedRoot = realpath($root);
        if ($resolvedRoot === false) {
            throw new RuntimeException('Cannot resolve the Pindrop ROOT directory.');
        }

        return $resolvedRoot;
    }

    private function request(string $url, int $timeout): string
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is required for system updates.');
        }

        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Cannot initialize the HTTPS request.');
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Pindrop-System-Updater',
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
            CURLOPT_FAILONERROR => true,
        ]);

        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);

        if (!\is_string($response) || $status < 200 || $status >= 300) {
            throw new RuntimeException(
                'The HTTPS request failed' . ($error !== '' ? ": $error" : " with HTTP status $status") . '.'
            );
        }

        return $response;
    }

    private function downloadArchive(
        string $url,
        string $destination,
        ?callable $progress
    ): void
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is required for system updates.');
        }

        $file = fopen($destination, 'wb');
        if ($file === false) {
            throw new RuntimeException("Cannot write the downloaded archive to $destination");
        }

        $handle = curl_init($url);
        if ($handle === false) {
            fclose($file);
            throw new RuntimeException('Cannot initialize the archive download.');
        }

        $downloadedBytes = 0;
        $lastProgressPercent = -1;
        $lastUnknownSizeUpdate = 0.0;
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Pindrop-System-Updater',
            CURLOPT_FAILONERROR => true,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => function (
                $curl,
                float $downloadTotal,
                float $downloaded,
                float $uploadTotal,
                float $uploaded
            ) use (
                $progress,
                &$lastProgressPercent,
                &$lastUnknownSizeUpdate
            ): int {
                unset($curl, $uploadTotal, $uploaded);
                if ($progress === null) {
                    return 0;
                }

                if ($downloadTotal > 0) {
                    $percent = (int) floor($downloaded / $downloadTotal * 100);
                    if ($percent !== $lastProgressPercent) {
                        $lastProgressPercent = $percent;
                        $this->reportProgress(
                            $progress,
                            $downloaded,
                            $downloadTotal,
                            $this->formatBytes($downloaded) . ' / ' . $this->formatBytes($downloadTotal)
                        );
                    }
                } elseif ($downloaded - $lastUnknownSizeUpdate >= 1048576) {
                    $lastUnknownSizeUpdate = $downloaded;
                    $this->reportProgress(
                        $progress,
                        0,
                        1,
                        $this->formatBytes($downloaded) . ' downloaded (size unknown)'
                    );
                }

                return 0;
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $data) use ($file, &$downloadedBytes): int {
                unset($curl);
                $length = \strlen($data);
                if ($downloadedBytes + $length > self::MAX_ARCHIVE_SIZE) {
                    return 0;
                }

                $written = fwrite($file, $data);
                if ($written === false) {
                    return 0;
                }

                $downloadedBytes += $written;
                return $written;
            },
        ]);

        $result = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        fclose($file);

        if ($result === false || $status < 200 || $status >= 300 || $downloadedBytes === 0) {
            throw new RuntimeException(
                'The release archive download failed'
                . ($error !== '' ? ": $error" : " with HTTP status $status")
                . '.'
            );
        }
    }

    private function extractArchive(
        ZipArchive $archive,
        string $destination,
        ?callable $progress
    ): void {
        $totalBytes = 0;
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $stat = $archive->statIndex($index);
            if (\is_array($stat)) {
                $totalBytes += (int) ($stat['size'] ?? 0);
            }
        }

        $progressMaximum = max(1, $totalBytes);
        $extractedBytes = 0;
        $lastProgressPercent = -1;
        $directoryPermissions = [];
        $this->reportProgress($progress, 0, $progressMaximum, 'Extracting release');

        for ($index = 0; $index < $archive->numFiles; $index++) {
            $stat = $archive->statIndex($index);
            if (!\is_array($stat) || !isset($stat['name'])) {
                throw new RuntimeException('Cannot read a release archive entry while extracting.');
            }

            $name = $stat['name'];
            $target = $destination . '/' . $name;
            $opsys = 0;
            $attributes = 0;
            $archive->getExternalAttributesIndex($index, $opsys, $attributes, ZipArchive::FL_UNCHANGED);
            $fileType = ($attributes >> 16) & 0170000;
            $isDirectory = str_ends_with($name, '/') || $fileType === 0040000;

            if ($isDirectory) {
                $directory = rtrim($target, '/');
                $this->ensureExtractDirectory($directory);
                $permissions = ($attributes >> 16) & 0777;
                if ($permissions > 0) {
                    $directoryPermissions[$directory] = ($permissions & 0755) | 0500;
                }
                continue;
            }

            $this->ensureExtractDirectory(dirname($target));
            $input = $archive->getStreamIndex($index);
            if ($input === false) {
                throw new RuntimeException("Cannot read release archive entry: $name");
            }

            $output = fopen($target, 'xb');
            if ($output === false) {
                fclose($input);
                throw new RuntimeException("Cannot create extracted release file: $target");
            }

            try {
                while (!feof($input)) {
                    $chunk = fread($input, 1048576);
                    if ($chunk === false || ($chunk === '' && !feof($input))) {
                        throw new RuntimeException("Cannot read release archive entry: $name");
                    }
                    if ($chunk === '') {
                        break;
                    }

                    $chunkLength = \strlen($chunk);
                    $written = 0;
                    while ($written < $chunkLength) {
                        $bytesWritten = fwrite($output, substr($chunk, $written));
                        if ($bytesWritten === false || $bytesWritten === 0) {
                            throw new RuntimeException("Cannot write extracted release file: $target");
                        }
                        $written += $bytesWritten;
                    }

                    $extractedBytes += $chunkLength;
                    $percent = (int) floor($extractedBytes / $progressMaximum * 100);
                    if ($percent !== $lastProgressPercent) {
                        $lastProgressPercent = $percent;
                        $this->reportProgress(
                            $progress,
                            $extractedBytes,
                            $progressMaximum,
                            $this->formatBytes($extractedBytes) . ' / ' . $this->formatBytes($progressMaximum)
                        );
                    }
                }
            } finally {
                fclose($input);
                fclose($output);
            }

            $permissions = ($attributes >> 16) & 0777;
            if ($permissions > 0 && !chmod($target, ($permissions & 0755) | 0400)) {
                throw new RuntimeException("Cannot set release file permissions: $target");
            }
        }

        foreach ($directoryPermissions as $directory => $permissions) {
            if (!chmod($directory, $permissions)) {
                throw new RuntimeException("Cannot set release directory permissions: $directory");
            }
        }

        $this->reportProgress($progress, $progressMaximum, $progressMaximum, 'Release extracted');
    }

    private function inspectArchive(string $path): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP ZIP extension is required for system updates.');
        }
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > self::MAX_ARCHIVE_SIZE) {
            throw new RuntimeException('The release archive is missing or exceeds the allowed size.');
        }

        $archive = new ZipArchive();
        if ($archive->open($path) !== true) {
            throw new RuntimeException('The release archive is not a valid ZIP file.');
        }

        try {
            return $this->inspectArchiveContents($archive);
        } finally {
            $archive->close();
        }
    }

    private function inspectArchiveContents(ZipArchive $archive): string
    {
        if ($archive->numFiles === 0 || $archive->numFiles > self::MAX_ARCHIVE_ENTRIES) {
            throw new RuntimeException('The release archive has an invalid number of entries.');
        }

        $roots = [];
        $paths = [];
        $unpackedBytes = 0;

        for ($index = 0; $index < $archive->numFiles; $index++) {
            $stat = $archive->statIndex($index);
            if (!\is_array($stat) || !isset($stat['name'])) {
                throw new RuntimeException('The release archive contains an unreadable entry.');
            }

            $name = $stat['name'];
            if (
                $name === ''
                || str_contains($name, "\0")
                || str_contains($name, '\\')
                || str_starts_with($name, '/')
                || preg_match('/^[A-Za-z]:/', $name) === 1
            ) {
                throw new RuntimeException('The release archive contains an unsafe path.');
            }

            $parts = explode('/', rtrim($name, '/'));
            if (
                $parts === []
                || \in_array('', $parts, true)
                || \in_array('..', $parts, true)
                || \in_array('.', $parts, true)
            ) {
                throw new RuntimeException('The release archive contains an unsafe path.');
            }
            if (isset($paths[$name])) {
                throw new RuntimeException('The release archive contains a duplicate path.');
            }

            $roots[$parts[0]] = true;
            $paths[$name] = true;
            $unpackedBytes += (int) ($stat['size'] ?? 0);
            if ($unpackedBytes > self::MAX_UNPACKED_SIZE) {
                throw new RuntimeException('The release archive exceeds the allowed uncompressed size.');
            }

            $opsys = 0;
            $attributes = 0;
            if (
                $archive->getExternalAttributesIndex($index, $opsys, $attributes, ZipArchive::FL_UNCHANGED)
                && $opsys === ZipArchive::OPSYS_UNIX
            ) {
                $fileType = ($attributes >> 16) & 0170000;
                if (!\in_array($fileType, [0, 0100000, 0040000], true)) {
                    throw new RuntimeException('The release archive contains a non-regular file.');
                }
            }
        }

        if (\count($roots) !== 1) {
            throw new RuntimeException('The release archive must contain one top-level directory.');
        }

        $root = (string) array_key_first($roots);
        $requiredFiles = [
            $root . '/composer.json',
            $root . '/bootstrap.inc',
        ];
        foreach ($requiredFiles as $requiredFile) {
            if (!isset($paths[$requiredFile])) {
                throw new RuntimeException('The release archive is missing a required file.');
            }
        }

        foreach (['pindrop', 'themes', 'modules', 'cli', 'docs'] as $directory) {
            $prefix = $root . '/' . $directory . '/';
            $hasDirectory = array_any($paths, fn($_, $archivePath) => str_starts_with($archivePath, $prefix));
            if (!$hasDirectory) {
                throw new RuntimeException("The release archive is missing the $directory directory.");
            }
        }

        return $root . '/';
    }

    private function ensureDirectory(string $directory): void
    {
        $current = DIRECTORY_SEPARATOR;
        $parts = explode(DIRECTORY_SEPARATOR, trim($directory, DIRECTORY_SEPARATOR));

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            $current = rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $part;
            if (is_link($current)) {
                throw new RuntimeException("Refusing to use a symlinked directory: $current");
            }
            if (is_dir($current)) {
                continue;
            }
            if (file_exists($current) || !mkdir($current, 0750)) {
                throw new RuntimeException("Cannot create directory: $current");
            }
        }
    }

    private function ensureExtractDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new RuntimeException("Refusing to extract through a symlink: $directory");
        }
        if (is_dir($directory)) {
            return;
        }
        if (file_exists($directory) || !mkdir($directory, 0755, true)) {
            throw new RuntimeException("Cannot create extracted release directory: $directory");
        }
    }

    private function reportProgress(?callable $progress, float $value, float $maximum, string $label): void
    {
        
        if ($progress !== null) {
            $progress($value, $maximum, $label);
        }
    }

    private function formatBytes(float $bytes): string
    {
        return number_format($bytes / 1048576, 1) . ' MB';
    }

    private function assertDependencyCompatibility(string $currentManifest, string $releaseManifest): void
    {
        if (is_link($currentManifest) || !is_file($currentManifest)) {
            throw new RuntimeException('The current composer.json is missing or is a symlink.');
        }

        try {
            $current = json_decode(
                (string) file_get_contents($currentManifest),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
            $release = json_decode(
                (string) file_get_contents($releaseManifest),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $exception) {
            throw new RuntimeException('Cannot validate Composer dependency requirements.', 0, $exception);
        }

        if (!\is_array($current) || !\is_array($release)) {
            throw new RuntimeException('The current or release composer.json has an invalid structure.');
        }

        $currentRequirements = $current['require'] ?? [];
        $releaseRequirements = $release['require'] ?? [];
        if (!\is_array($currentRequirements) || !\is_array($releaseRequirements)) {
            throw new RuntimeException('Composer require sections must be valid objects.');
        }

        $changedRequirements = [];
        foreach ($releaseRequirements as $package => $constraint) {
            if (
                !\is_string($package)
                || !\is_string($constraint)
                || ($currentRequirements[$package] ?? null) !== $constraint
            ) {
                $changedRequirements[] = (string) $package;
            }
        }

        if ($changedRequirements !== []) {
            throw new RuntimeException(
                'The release changes Composer requirements for: '
                . implode(', ', $changedRequirements)
                . '. Resolve and install those dependencies before applying the release.'
            );
        }
    }

    private function backupName(string $version): string
    {
        return date('Ymd-His') . '-' . preg_replace('/[^A-Za-z0-9.-]/', '_', $version)
            . '-' . bin2hex(random_bytes(4));
    }

    private function directoryContainsFiles(string $directory): bool
    {
        if (!is_dir($directory)) {
            return false;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;
            if (is_link($path) || is_file($path) || (is_dir($path) && $this->directoryContainsFiles($path))) {
                return true;
            }
        }

        return false;
    }

    private function removeEmptyDirectories(string $directory): void
    {
        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeEmptyDirectories($path);
            }
        }

        if (!$this->directoryContainsFiles($directory)) {
            rmdir($directory);
        }
    }

    private function restoreModuleAdditions(string $backupModules, string $newModules): void
    {
        foreach (['contrib', 'custom'] as $group) {
            $source = $backupModules . '/' . $group;
            $target = $newModules . '/' . $group;
            if (is_link($source) || !is_dir($source)) {
                continue;
            }
            if (is_link($target)) {
                throw new RuntimeException("Refusing to restore modules into a symlinked directory: $target");
            }
            $this->ensureDirectory($target);

            $entries = scandir($source);
            if ($entries === false) {
                throw new RuntimeException("Cannot read the previous $group modules: $source");
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $sourcePath = $source . '/' . $entry;
                $targetPath = $target . '/' . $entry;
                if (is_link($sourcePath)) {
                    throw new RuntimeException("Refusing to restore a symlinked module: $sourcePath");
                }
                if (file_exists($targetPath) || is_link($targetPath)) {
                    // Keep the module that the release ships.
                    continue;
                }
                if (!$this->copyPath($sourcePath, $targetPath)) {
                    throw new RuntimeException("Cannot restore the previous module: $sourcePath");
                }
            }
        }
    }

    private function restoreThemeAdditions(string $backupThemes, string $newThemes): void
    {
        if (is_link($backupThemes) || !is_dir($backupThemes)) {
            return;
        }
        if (is_link($newThemes)) {
            throw new RuntimeException("Refusing to restore themes into a symlinked directory: $newThemes");
        }
        $this->ensureDirectory($newThemes);

        $entries = scandir($backupThemes);
        if ($entries === false) {
            throw new RuntimeException("Cannot read the previous themes: $backupThemes");
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $sourcePath = $backupThemes . '/' . $entry;
            $targetPath = $newThemes . '/' . $entry;
            if (is_link($sourcePath)) {
                throw new RuntimeException("Refusing to restore a symlinked theme: $sourcePath");
            }
            if (file_exists($targetPath) || is_link($targetPath)) {
                // Keep the theme that the release ships.
                continue;
            }
            if (!$this->copyPath($sourcePath, $targetPath)) {
                throw new RuntimeException("Cannot restore the previous theme: $sourcePath");
            }
        }
    }

    private function copyPath(string $source, string $destination): bool
    {
        if (is_link($source)) {
            return false;
        }
        if (is_file($source)) {
            $this->ensureDirectory(dirname($destination));
            if (!copy($source, $destination)) {
                return false;
            }
            $permissions = fileperms($source);
            if ($permissions !== false) {
                chmod($destination, $permissions & 0777);
            }
            return true;
        }
        if (!is_dir($source)) {
            return false;
        }
        $this->ensureDirectory($destination);
        $entries = scandir($source);
        if ($entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!$this->copyPath($source . '/' . $entry, $destination . '/' . $entry)) {
                return false;
            }
        }
        return true;
    }

    private function rollbackChanges(array $changes): array
    {
        $errors = [];
        foreach (array_reverse($changes) as $change) {
            $target = $change['target'];
            $backup = $change['backup'];

            if ($backup !== null && file_exists($backup)) {
                if (file_exists($target) && !$this->removePath($target)) {
                    $errors[] = "cannot remove the new path $target";
                    continue;
                }
                if (!rename($backup, $target)) {
                    $errors[] = "cannot restore $target from $backup";
                }
            } elseif (!$change['hadOriginal'] && file_exists($target) && !$this->removePath($target)) {
                $errors[] = "cannot remove the incomplete path $target";
            }
        }

        return $errors;
    }

    private function removePath(string $path): bool
    {
        if (is_link($path) || is_file($path)) {
            return unlink($path);
        }
        if (!is_dir($path)) {
            return true;
        }

        $entries = scandir($path);
        if ($entries === false) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!$this->removePath($path . '/' . $entry)) {
                return false;
            }
        }

        return rmdir($path);
    }
}
