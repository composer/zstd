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
     * @param string|null               $bundledPath overrides the bundled binary
     * @param string|null               $zstdCliPath zstd executable to use instead of looking it up in PATH
     * @param (callable(string $name, string $sha256): string)|null $binaryDownloader see Extractor
     */
    public function __construct(?string $cacheDir = null, ?array $methods = null, ?string $bundledPath = null, ?string $zstdCliPath = null, ?callable $binaryDownloader = null)
    {
        foreach ($methods ?? [] as $method) {
            if (!\in_array($method, self::METHODS, true)) {
                throw new \InvalidArgumentException('Unknown archiving method '.$method);
            }
        }
        $this->methods = $methods ?? self::METHODS;
        $this->bundled = new NativeExtractor($cacheDir, $bundledPath, $binaryDownloader);
        $this->cli = new ZstdCli($zstdCliPath);
    }

    /**
     * Writes the directory $source as a .tar.zst archive, compressed at zstd's highest level.
     *
     * The tar holds files, directories and relative symlinks, sorted and without timestamps or owners, so the same
     * tree always gives the same tar. Anything extraction would reject on some platform (names Windows does not
     * allow, links leading out of $source...) fails the whole archive.
     *
     * @param string $archive must not exist, nor be inside $source
     * @throws ExtractionException
     */
    public function create(string $source, string $archive): void
    {
        $this->lastMethod = null;
        if (!$this->cli->isAvailable()) {
            throw new ExtractionException('Creating archives requires a zstd executable: '.$this->cli->getUnavailableReason());
        }
        self::check($source, $archive);
        $tar = \dirname($archive).'/.'.basename($archive).'.'.bin2hex(random_bytes(4)).'.tar';
        try {
            $method = $this->writeTar($source, $tar);
            $this->cli->compress($tar, $archive);
        } finally {
            if (file_exists($tar)) {
                @unlink($tar);
            }
        }
        $this->lastMethod = $method;
    }

    /**
     * Writes the directory $source as an uncompressed tar, see create(). Does not need zstd.
     *
     * @param string $tar must not exist, nor be inside $source
     * @throws ExtractionException
     */
    public function createTar(string $source, string $tar): void
    {
        $this->lastMethod = null;
        self::check($source, $tar);
        $this->lastMethod = $this->writeTar($source, $tar);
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
     * @return self::METHOD_*
     */
    private function writeTar(string $source, string $tar): string
    {
        foreach ($this->methods as $method) {
            if ($method === self::METHOD_PHP) {
                TarWriter::create($source, $tar);

                return $method;
            }
            // false when the binary cannot run here, before it created anything
            if ($this->bundled->createTar($source, $tar)) {
                return $method;
            }
        }

        throw new ExtractionException('No archiving method is available (bundled: '.$this->bundled->getUnavailableReason().')');
    }
}
