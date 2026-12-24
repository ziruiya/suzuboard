<?php

namespace App\Services\Archive;

use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;
use ZipArchive;

class SafeZipExtractor
{
    // Leave room for bundled assets while bounding expanded ZIPs and filesystem entries.
    private const MAX_ENTRIES = 4096;
    private const MAX_FILE_BYTES = 32 * 1024 * 1024;
    private const MAX_TOTAL_BYTES = 128 * 1024 * 1024;

    public function __construct(private ZipArchive $zip)
    {
    }

    public function stage(string $archivePath, string $installRoot, Closure $install): bool
    {
        $installRoot = rtrim($installRoot, '/');
        if (is_link($installRoot)) {
            throw new RuntimeException('Invalid package installation root');
        }
        File::ensureDirectoryExists($installRoot);
        $this->sweepStaleStages($installRoot);
        $stage = $installRoot . '/.upload-' . bin2hex(random_bytes(16));
        if (!mkdir($stage, 0700)) {
            throw new RuntimeException('Cannot create package staging directory');
        }

        try {
            $contents = $stage . '/contents';
            $paths = $this->extract($archivePath, $contents);

            // Serialize target checks and publication for uploads to this root.
            $lock = fopen($installRoot, 'r');
            if ($lock === false) {
                throw new RuntimeException('Cannot open package installation root');
            }
            try {
                if (!flock($lock, LOCK_EX)) {
                    throw new RuntimeException('Cannot lock package installation root');
                }
                return $install($contents, $paths);
            } finally {
                fclose($lock);
            }
        } finally {
            // Keep the previous copy recoverable if the filesystem refused to restore it.
            if (!is_dir($stage . '/previous')) {
                File::deleteDirectory($stage);
            }
        }
    }

    /**
     * Publish a validated package. The caller checks upgrade eligibility under the stage lock.
     */
    public function publish(string $source, string $target, bool $upgrade, string $contents, Closure $finish): bool
    {
        clearstatcache(true, $target);
        if (is_link($target) || (!$upgrade && file_exists($target)) || ($upgrade && !is_dir($target))) {
            throw new RuntimeException('Invalid or occupied package installation path');
        }

        $backup = dirname($contents) . '/previous';
        if ($upgrade && !rename($target, $backup)) {
            throw new RuntimeException('Cannot back up the installed package');
        }

        $published = false;
        try {
            if (!rename($source, $target)) {
                throw new RuntimeException('Cannot publish the staged package');
            }
            $published = true;
            if (!$finish()) {
                throw new RuntimeException('Package installation failed');
            }
        } catch (Throwable $failure) {
            if ($published && !rename($target, dirname($contents) . '/failed')) {
                throw new RuntimeException('Cannot remove the failed package from ' . $target, 0, $failure);
            }
            if ($upgrade && !rename($backup, $target)) {
                throw new RuntimeException('Cannot restore the installed package from ' . $backup, 0, $failure);
            }
            throw $failure;
        }

        if ($upgrade) {
            File::deleteDirectory($backup);
        }
        return true;
    }

    /**
     * F-P-15-14: stage() deliberately keeps a staging directory whose
     * 'previous' copy could not be restored, so a failed upgrade stays
     * recoverable. That retention had no reaper: repeated failures would
     * accumulate full package copies under the install root forever.
     * Stages older than the retention window are swept opportunistically
     * on the next stage() call; fresh stages (possibly in use by a
     * concurrent upload) are never touched.
     */
    private const STAGE_RETENTION_SECONDS = 86400;

    private function sweepStaleStages(string $installRoot): void
    {
        $cutoff = time() - self::STAGE_RETENTION_SECONDS;
        foreach (glob($installRoot . '/.upload-*') ?: [] as $dir) {
            if (is_dir($dir) && !is_link($dir) && filemtime($dir) < $cutoff) {
                File::deleteDirectory($dir);
            }
        }
    }

    private function extract(string $archivePath, string $destination): array
    {
        $zip = $this->zip;
        if ($zip->open($archivePath, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Invalid ZIP package');
        }

        try {
            if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
                throw new RuntimeException('ZIP entry count exceeds package limits');
            }
            $this->checkRawNames($archivePath, $zip->numFiles);

            $paths = [];
            $parents = [];
            $total = 0;
            File::ensureDirectoryExists($destination);

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if ($entry === false || !$zip->getExternalAttributesIndex($index, $system, $attributes)) {
                    throw new RuntimeException('Cannot read ZIP entry metadata');
                }

                $name = str_replace('\\', '/', $entry['name']);
                $segments = array_values(array_filter(explode('/', $name), fn ($part) => $part !== '' && $part !== '.'));
                if (!$segments || str_starts_with($name, '/') || str_contains($name, "\0")
                    || preg_match('~(?:^|/)[A-Za-z]:~', $name) || in_array('..', $segments, true)) {
                    throw new RuntimeException('Invalid ZIP entry path');
                }

                $path = implode('/', $segments);
                $mode = ($attributes >> 16) & 0170000;
                $directory = str_ends_with($name, '/') || $mode === 0040000 || ($attributes & 0x10) !== 0;
                $expectedMode = $directory ? 0040000 : 0100000;
                if (($mode !== 0 && $mode !== $expectedMode) || ($attributes & 0x08) !== 0) {
                    throw new RuntimeException('Unsupported ZIP entry type');
                }

                if (isset($paths[$path]) || (!$directory && isset($parents[$path]))) {
                    throw new RuntimeException('Conflicting ZIP entry paths');
                }
                for ($parent = dirname($path); $parent !== '.'; $parent = dirname($parent)) {
                    if (($paths[$parent] ?? null) === false) {
                        throw new RuntimeException('Conflicting ZIP entry paths');
                    }
                    $parents[$parent] = true;
                    if (count($parents) > self::MAX_ENTRIES) {
                        throw new RuntimeException('ZIP directory count exceeds package limits');
                    }
                }
                $paths[$path] = $directory;

                $size = $entry['size'];
                if ($size < 0 || $size > self::MAX_FILE_BYTES || $size > self::MAX_TOTAL_BYTES - $total
                    || ($directory && $size !== 0)) {
                    throw new RuntimeException('ZIP entry size exceeds package limits');
                }
                $total += $size;

                $target = $destination . '/' . $path;
                if ($directory) {
                    File::ensureDirectoryExists($target);
                } else {
                    File::ensureDirectoryExists(dirname($target));
                    $this->extractFile($zip, $index, $target, $size);
                }
            }
            return $paths;
        } finally {
            $zip->close();
        }
    }

    private function extractFile(ZipArchive $zip, int $index, string $target, int $size): void
    {
        $input = $zip->getStreamIndex($index);
        if ($input === false) {
            throw new RuntimeException('Cannot open ZIP entry');
        }
        try {
            $output = fopen($target, 'xb');
            if ($output === false) {
                throw new RuntimeException('Cannot create staged file');
            }
            try {
                if (stream_copy_to_stream($input, $output, $size + 1) !== $size || !feof($input)
                    || !fflush($output)) {
                    throw new RuntimeException('Cannot extract complete ZIP entry');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
    }

    private function checkRawNames(string $archivePath, int $count): void
    {
        // Older libzip versions replace NUL bytes in names before returning entry metadata.
        // Read the original central/local names from the small, single-volume ZIP layout.
        $file = fopen($archivePath, 'rb');
        if ($file === false) {
            throw new RuntimeException('Cannot read ZIP package');
        }
        try {
            $length = fstat($file)['size'];
            $tailOffset = max(0, $length - 65557); // End record plus maximum ZIP comment.
            $tail = $this->readAt($file, $tailOffset, $length - $tailOffset);
            $end = strrpos($tail, "PK\x05\x06");
            // A ZIP comment can contain the end-record signature.
            while ($end !== false) {
                if (strlen($tail) - $end >= 22) {
                    $directory = unpack('vdisk/vstart/vdiskCount/vcount/Vsize/Voffset/vcomment', $tail, $end + 4);
                    if ($end + 22 + $directory['comment'] === strlen($tail)
                        && $directory['disk'] === 0 && $directory['start'] === 0
                        && $directory['diskCount'] === $count && $directory['count'] === $count
                        && $directory['offset'] + $directory['size'] === $tailOffset + $end) {
                        break;
                    }
                }
                $end = strrpos(substr($tail, 0, $end), "PK\x05\x06");
            }
            if ($end === false) {
                throw new RuntimeException('Invalid ZIP directory');
            }

            $offset = $directory['offset'];
            for ($index = 0; $index < $count; $index++) {
                $header = $this->readAt($file, $offset, 46);
                if (!str_starts_with($header, "PK\x01\x02")) {
                    throw new RuntimeException('Invalid ZIP directory entry');
                }
                $entry = unpack('vname/vextra/vcomment/vdisk/x6/Vlocal', $header, 28);
                $name = $this->readAt($file, $offset + 46, $entry['name']);
                $local = $this->readAt($file, $entry['local'], 30);
                $localLengths = unpack('vname/vextra', $local, 26);
                if (!str_starts_with($local, "PK\x03\x04") || $entry['disk'] !== 0
                    || $localLengths['name'] !== strlen($name)
                    || $name === '' || str_contains($name, "\0")
                    || $this->readAt($file, $entry['local'] + 30, strlen($name)) !== $name) {
                    throw new RuntimeException('Invalid raw ZIP entry name');
                }
                $this->checkUnicodePath($this->readAt($file, $offset + 46 + $entry['name'], $entry['extra']));
                $this->checkUnicodePath($this->readAt($file, $entry['local'] + 30 + strlen($name), $localLengths['extra']));
                $offset += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
            }
            if ($offset !== $directory['offset'] + $directory['size']) {
                throw new RuntimeException('Invalid ZIP directory size');
            }
        } finally {
            fclose($file);
        }
    }

    private function checkUnicodePath(string $extra): void
    {
        for ($offset = 0; $offset + 4 <= strlen($extra); $offset += 4 + $field['length']) {
            $field = unpack('vid/vlength', $extra, $offset);
            // The Unicode Path extra field stores the UTF-8 name after version and CRC.
            if ($field['id'] === 0x7075 && str_contains(substr($extra, $offset + 9, max(0, $field['length'] - 5)), "\0")) {
                throw new RuntimeException('Invalid Unicode ZIP entry name');
            }
        }
    }

    private function readAt($file, int $offset, int $length): string
    {
        if ($length === 0) {
            return '';
        }
        if (fseek($file, $offset) !== 0 || strlen($value = (string) fread($file, $length)) !== $length) {
            throw new RuntimeException('Incomplete ZIP metadata');
        }
        return $value;
    }
}
