<?php

/*
 * This file is part of composer/zstd.
 *
 * (c) Composer <https://github.com/composer>
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Composer\Zstd;

/**
 * Creates .tar.zst archives that Extractor accepts on every platform.
 *
 * The tar is written by the bundled binary when it is available, in PHP otherwise, with the same bytes either way.
 * Compressing needs a zstd executable.
 */
final class Archiver
{
    /** the bundled zstd-extract binary writes the tar */
    public const METHOD_BUNDLED = 'bundled';
    /** PHP writes the tar */
    public const METHOD_PHP = 'php';

    public const METHODS = [self::METHOD_BUNDLED, self::METHOD_PHP];

    /** @var list<self::METHOD_*> */
    private $methods;
    /** @var NativeExtractor */
    private $bundled;
    /** @var ZstdCli */
    private $cli;
    /** @var self::METHOD_*|null */
    private $lastMethod;

    /**
     * @param string|null               $cacheDir    see Extractor
     * @param list<self::METHOD_*>|null $methods     methods to write the tar with, in order (defaults to METHODS)
     * @param string|null               $binaryPath  see Extractor
     * @param string|null               $zstdCliPath zstd executable to use instead of looking it up in PATH
     * @param (callable(string $name, string $sha256): string)|null $binaryDownloader see Extractor
     */
    public function __construct(?string $cacheDir = null, ?array $methods = null, ?string $binaryPath = null, ?string $zstdCliPath = null, ?callable $binaryDownloader = null)
    {
        foreach ($methods ?? [] as $method) {
            if (!\in_array($method, self::METHODS, true)) {
                throw new \InvalidArgumentException('Unknown archiving method '.$method);
            }
        }
        $this->methods = $methods ?? self::METHODS;
        $this->bundled = new NativeExtractor($cacheDir, null, $binaryDownloader, $binaryPath !== null ? NativeExtractor::installedCandidates($binaryPath) : null);
        $this->cli = new ZstdCli($zstdCliPath);
    }

    /**
     * Writes the directory $source as a .tar.zst archive, compressed at zstd's highest level.
     *
     * The tar holds files, directories and relative symlinks, sorted and without timestamps or owners, so the same
     * tree always gives the same tar. Anything extraction would reject on some platform (names Windows does not
     * allow, links leading out of $source...) fails the whole archive.
     *
     * @param string $archive       must not exist, nor be inside $source
     * @param bool   $caseSensitive allow names in a directory that only differ by case (ASCII), which fail by default
     *                              as they are one file on Windows and macOS
     * @throws ExtractionException
     */
    public function create(string $source, string $archive, bool $caseSensitive = false): void
    {
        $this->lastMethod = null;
        if (!$this->cli->isAvailable()) {
            throw new ExtractionException('Creating archives requires a zstd executable: '.$this->cli->getUnavailableReason());
        }
        self::check($source, $archive);
        $dir = self::makeWorkDir($archive);
        try {
            $method = $this->writeTar($source, $dir.'/tar', $caseSensitive);
            $this->cli->compress($dir.'/tar', $dir.'/zst');
            self::publish($dir.'/zst', $archive);
        } finally {
            self::removeWorkDir($dir);
        }
        $this->lastMethod = $method;
    }

    /**
     * Writes the directory $source as an uncompressed tar, see create(). Does not need zstd.
     *
     * @param string $tar           must not exist, nor be inside $source
     * @param bool   $caseSensitive see create()
     * @throws ExtractionException
     */
    public function createTar(string $source, string $tar, bool $caseSensitive = false): void
    {
        $this->lastMethod = null;
        self::check($source, $tar);
        $dir = self::makeWorkDir($tar);
        try {
            $method = $this->writeTar($source, $dir.'/tar', $caseSensitive);
            self::publish($dir.'/tar', $tar);
        } finally {
            self::removeWorkDir($dir);
        }
        $this->lastMethod = $method;
    }

    /**
     * Whether create() can compress, which needs a zstd executable.
     */
    public function canCompress(): bool
    {
        return $this->cli->isAvailable();
    }

    /**
     * Which method wrote the tar in the last successful create() or createTar() call.
     *
     * @return self::METHOD_*|null
     */
    public function getLastMethod(): ?string
    {
        return $this->lastMethod;
    }

    private static function check(string $source, string $target): void
    {
        if (!is_dir($source)) {
            throw new ExtractionException($source.' is not a directory');
        }
        clearstatcache(true, $target);
        if (file_exists($target) || is_link($target)) {
            throw new ExtractionException($target.' already exists');
        }
        $src = realpath($source);
        $parent = realpath(\dirname($target));
        if ($src !== false && $parent !== false && strpos($parent.\DIRECTORY_SEPARATOR, rtrim($src, '/\\').\DIRECTORY_SEPARATOR) === 0) {
            throw new ExtractionException($target.' must not be inside the source directory');
        }
    }

    /**
     * A directory next to $target that only this user can write to.
     *
     * The output is written there first: fopen() and zstd write through a symlink someone planted at their output
     * path, which takes long enough to be raced when $target is in a shared directory.
     */
    private static function makeWorkDir(string $target): string
    {
        $dir = \dirname($target).'/.zstd-'.bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700)) {
            throw new ExtractionException('Cannot create a temporary directory next to '.$target);
        }

        return $dir;
    }

    private static function removeWorkDir(string $dir): void
    {
        @unlink($dir.'/tar');
        @unlink($dir.'/zst');
        @rmdir($dir);
    }

    private static function publish(string $file, string $target): void
    {
        clearstatcache(true, $target);
        if (file_exists($target) || is_link($target)) {
            throw new ExtractionException($target.' already exists');
        }
        // rename() replaces a link that appears now rather than writing through it
        if (!@rename($file, $target)) {
            throw new ExtractionException('Cannot create '.$target);
        }
    }

    /**
     * @return self::METHOD_*
     */
    private function writeTar(string $source, string $tar, bool $caseSensitive): string
    {
        foreach ($this->methods as $method) {
            if ($method === self::METHOD_PHP) {
                TarWriter::create($source, $tar, $caseSensitive);

                return $method;
            }
            // false when the binary cannot run here, before it created anything
            if ($this->bundled->createTar($source, $tar, $caseSensitive)) {
                return $method;
            }
        }

        throw new ExtractionException('No archiving method is available (bundled: '.$this->bundled->getUnavailableReason().')');
    }
}
