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
 * Safely extracts .tar.zst archives with the best available method.
 *
 * All methods produce the same result: decompression behaves like the reference zstd implementation, and tar
 * entries go through the same rules (implemented in Rust for the bundled binary, in PHP for the other methods).
 */
final class Extractor
{
    /** the zstd PHP extension, decompressing in memory, then tar extraction in PHP */
    public const METHOD_EXT_ZSTD = 'ext-zstd';
    /** a zstd executable from PATH, then tar extraction in PHP */
    public const METHOD_ZSTD_CLI = 'zstd-cli';
    /** the bundled zstd-extract binary, streaming decompression and extraction */
    public const METHOD_BUNDLED = 'bundled';
    /** the pure PHP decoder, then tar extraction in PHP, much slower than the others */
    public const METHOD_PHP = 'php';

    /** 1024MB */
    public const DEFAULT_MAX_SIZE = 1 << 30;

    public const METHODS = [self::METHOD_BUNDLED, self::METHOD_EXT_ZSTD, self::METHOD_ZSTD_CLI, self::METHOD_PHP];

    /** @var list<self::METHOD_*>|null */
    private $methods;
    /** @var NativeExtractor */
    private $bundled;
    /** @var ZstdCli */
    private $cli;
    /** @var self::METHOD_*|null */
    private $lastMethod;
    /** @var array<string, string> */
    private $unavailable = [];
    /** @var int */
    private $maxSize;

    /**
     * @param string|null                $cacheDir     Composer's cache directory, the bundled binary gets copied to its
     *                                                 "zstd" subdirectory when it cannot run in place (from a phar);
     *                                                 defaults to the location Composer uses
     * @param list<self::METHOD_*>|null  $methods      methods to try, in order; the first available one is used
     *                                                 (defaults to getMethodOrder())
     * @param string|null                $bundledPath  overrides the bundled binary
     * @param string|null                $zstdCliPath  zstd executable to use instead of looking it up in PATH
     * @param int                        $maxSize      archives decompressing to more bytes than this (the size of the
     *                                                 tar stream) are rejected
     * @param (callable(string $name, string $sha256): string)|null $binaryDownloader fetches the binary for this
     *                                                 platform when it is not shipped (e.g. left out of a phar), and
     *                                                 returns its contents; they must match bin/SHA256SUMS
     */
    public function __construct(?string $cacheDir = null, ?array $methods = null, ?string $bundledPath = null, ?string $zstdCliPath = null, int $maxSize = self::DEFAULT_MAX_SIZE, ?callable $binaryDownloader = null)
    {
        if ($maxSize < 1) {
            throw new \InvalidArgumentException('The maximum size must be positive');
        }
        $this->maxSize = $maxSize;
        foreach ($methods ?? [] as $method) {
            if (!\in_array($method, self::METHODS, true)) {
                throw new \InvalidArgumentException('Unknown extraction method '.$method);
            }
        }
        $this->methods = $methods;
        $this->bundled = new NativeExtractor($cacheDir, $bundledPath, $binaryDownloader);
        $this->cli = new ZstdCli($zstdCliPath);
    }

    /**
     * Extracts a .tar.zst archive.
     *
     * A method that is not available is skipped. A method that runs and rejects the archive throws, the next
     * methods are not tried. On failure the destination is removed (or emptied if it existed before).
     *
     * @param string $destination a directory which must not exist or be empty
     * @throws ExtractionException
     */
    public function extract(string $archive, string $destination): void
    {
        $this->prepare($archive, $destination)->run();
    }

    /**
     * Prepares an extraction: checks the archive and destination (creating the latter) and picks the method.
     *
     * This allows running the extraction command with your own process runner, e.g. several in parallel:
     *
     *     $extraction = $extractor->prepare($archive, $destination);
     *     $command = $extraction->getCommand();
     *     if ($command === null) {
     *         $extraction->run();
     *     } else {
     *         // run $command, then:
     *         $extraction->complete($exitCode, $stdout, $stderr);
     *     }
     *
     * @param string $destination a directory which must not exist or be empty
     * @throws ExtractionException
     */
    public function prepare(string $archive, string $destination): Extraction
    {
        $this->lastMethod = null;
        if (!is_file($archive)) {
            throw new ExtractionException('Archive '.$archive.' does not exist');
        }

        clearstatcache(true, $destination);
        if (is_link($destination) || (file_exists($destination) && !is_dir($destination))) {
            throw new ExtractionException('Destination '.$destination.' is not a directory');
        }
        $created = false;
        if (is_dir($destination)) {
            if (!Filesystem::isEmptyDir($destination)) {
                throw new ExtractionException('Destination '.$destination.' must be empty');
            }
        }

        $method = $this->nextMethod(null);
        if ($method === null) {
            throw $this->noMethodException();
        }

        if (!is_dir($destination)) {
            if (!@mkdir($destination, 0777, true) && !is_dir($destination)) {
                throw new ExtractionException('Could not create destination '.$destination);
            }
            $created = true;
        }

        return new Extraction($this, $archive, $destination, $created, $method);
    }

    /**
     * Decompresses a plain zstd file (e.g. a .phar.zst), not a tar archive, to $target.
     *
     * Uses the methods in order like extract(). The output is written next to $target and renamed over it, so
     * $target is left alone on failure.
     *
     * @throws ExtractionException
     */
    public function decompress(string $archive, string $target): void
    {
        $this->lastMethod = null;
        if (!is_file($archive)) {
            throw new ExtractionException('Archive '.$archive.' does not exist');
        }
        clearstatcache(true, $target);
        if (is_dir($target)) {
            throw new ExtractionException('Target '.$target.' is a directory');
        }

        $tmp = \dirname($target).'/.'.basename($target).'.'.bin2hex(random_bytes(4)).'.tmp';
        try {
            for ($method = $this->nextMethod(null); $method !== null; $method = $this->nextMethod($method)) {
                if ($method === self::METHOD_BUNDLED) {
                    if (!$this->bundled->decompress($archive, $tmp, $this->maxSize)) {
                        $this->unavailable[$method] = (string) $this->bundled->getUnavailableReason();
                        @unlink($tmp);
                        continue;
                    }
                } else {
                    switch ($method) {
                        case self::METHOD_EXT_ZSTD:
                            $data = ExtZstd::decompress(self::read($archive), $this->maxSize);
                            break;
                        case self::METHOD_ZSTD_CLI:
                            $data = $this->cli->decompress($archive, $this->maxSize);
                            break;
                        default:
                            $data = ZstdDecoder::decompress(self::read($archive), '', $this->maxSize);
                    }
                    if (@file_put_contents($tmp, $data) !== \strlen($data)) {
                        throw new ExtractionException('Could not write '.$target);
                    }
                }
                if (!@rename($tmp, $target)) {
                    throw new ExtractionException('Could not write '.$target);
                }
                $this->lastMethod = $method;

                return;
            }
        } finally {
            if (file_exists($tmp)) {
                @unlink($tmp);
            }
        }

        throw $this->noMethodException();
    }

    /**
     * Writes the directory $source as a .tar.zst archive, compressed at zstd's highest level.
     *
     * The tar holds files, directories and relative symlinks, sorted and without timestamps or owners, so the same
     * tree always gives the same tar. Anything extraction would reject on some platform (names Windows does not
     * allow, links leading out of $source...) fails the whole archive. Compressing needs a zstd executable.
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
        self::checkCreate($source, $archive);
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
     * Writes the directory $source as an uncompressed tar, see create().
     *
     * Uses the bundled binary when it is available and in the method order, PHP otherwise.
     *
     * @param string $tar must not exist, nor be inside $source
     * @throws ExtractionException
     */
    public function createTar(string $source, string $tar): void
    {
        $this->lastMethod = null;
        self::checkCreate($source, $tar);
        $this->lastMethod = $this->writeTar($source, $tar);
    }

    private static function checkCreate(string $source, string $target): void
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
     * @return self::METHOD_BUNDLED|self::METHOD_PHP
     */
    private function writeTar(string $source, string $tar): string
    {
        if (\in_array(self::METHOD_BUNDLED, $this->getMethodOrder(), true) && $this->isAvailable(self::METHOD_BUNDLED)) {
            if ($this->bundled->createTar($source, $tar)) {
                return self::METHOD_BUNDLED;
            }
            $this->unavailable[self::METHOD_BUNDLED] = (string) $this->bundled->getUnavailableReason();
            @unlink($tar);
        }
        TarWriter::create($source, $tar);

        return self::METHOD_PHP;
    }

    /**
     * The order in which methods are tried.
     *
     * By default the bundled binary comes first: it is the fastest, and the only method extracting entirely in
     * another process, so extractions run in parallel scale (see Extraction::getCommand()). From a phar it first
     * gets copied to the cache directory; prepare() only picks it once that worked and the copy runs.
     * ext-zstd and zstd-cli decompress natively but write files from PHP.
     *
     * @return list<self::METHOD_*>
     */
    public function getMethodOrder(): array
    {
        return $this->methods ?? self::METHODS;
    }

    /**
     * Checks that a file is a complete zstd stream, without decompressing it, e.g. to detect truncated downloads.
     *
     * Only the structure is checked (frame headers, block sizes, truncation, trailing data). Corrupted compressed
     * data inside a block is only detected when extracting.
     *
     * @throws ExtractionException when the file is not a complete zstd stream
     */
    public static function validateFile(string $archive): void
    {
        $handle = @fopen($archive, 'rb');
        if ($handle === false) {
            throw new ExtractionException('Could not read '.$archive);
        }
        // only a few bytes per block are needed, not the default 8KB per seek
        stream_set_read_buffer($handle, 0);
        try {
            ZstdDecoder::scanStream($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * The methods that can be used here, in the order they would be tried.
     *
     * This checks each of them, which for the bundled binary means copying it out of a phar and running it once.
     * Unless another method is available, extraction falls back to the much slower METHOD_PHP.
     *
     * @return list<self::METHOD_*>
     */
    public function getAvailableMethods(): array
    {
        $available = [];
        foreach ($this->getMethodOrder() as $method) {
            if ($this->isAvailable($method)) {
                $available[] = $method;
            }
        }

        return $available;
    }

    /**
     * Which method the last successful extract() or decompress() call used, or wrote the tar for create().
     *
     * @return self::METHOD_*|null
     */
    public function getLastMethod(): ?string
    {
        return $this->lastMethod;
    }

    /**
     * Why methods were found unavailable so far.
     *
     * @return array<string, string> method => reason
     */
    public function getUnavailableReasons(): array
    {
        return $this->unavailable;
    }

    /**
     * @param self::METHOD_* $method
     */
    private function isAvailable(string $method): bool
    {
        if (isset($this->unavailable[$method])) {
            return false;
        }
        // only the bundled binary does not parse zstd frames in PHP, which needs 64-bit ints
        if (\PHP_INT_SIZE < 8 && $method !== self::METHOD_BUNDLED) {
            $this->unavailable[$method] = 'requires a 64-bit PHP build';

            return false;
        }
        switch ($method) {
            case self::METHOD_EXT_ZSTD:
                $reason = ExtZstd::isAvailable() ? null : 'the zstd extension is not loaded';
                break;
            case self::METHOD_ZSTD_CLI:
                $reason = $this->cli->isAvailable() ? null : (string) $this->cli->getUnavailableReason();
                break;
            case self::METHOD_BUNDLED:
                $reason = $this->bundled->isAvailable() ? null : (string) $this->bundled->getUnavailableReason();
                break;
            default:
                $reason = null;
        }
        if ($reason !== null) {
            $this->unavailable[$method] = $reason;
        }

        return $reason === null;
    }

    /**
     * The first available method after $after (or the first one at all).
     *
     * @param self::METHOD_*|null $after
     * @return self::METHOD_*|null
     */
    private function nextMethod(?string $after): ?string
    {
        $order = $this->getMethodOrder();
        $index = $after === null ? 0 : (int) array_search($after, $order, true) + 1;
        for ($count = \count($order); $index < $count; $index++) {
            if ($this->isAvailable($order[$index])) {
                return $order[$index];
            }
        }

        return null;
    }

    private function noMethodException(): ExtractionException
    {
        $reasons = [];
        foreach ($this->unavailable as $method => $reason) {
            $reasons[] = $method.': '.$reason;
        }

        return new ExtractionException('No extraction method is available ('.implode(', ', $reasons).')');
    }

    /**
     * @internal used by Extraction
     * @param self::METHOD_* $method
     * @return list<string>|null
     */
    public function getCommandFor(string $method, string $archive, string $destination): ?array
    {
        switch ($method) {
            case self::METHOD_BUNDLED:
                return $this->bundled->getCommand($archive, $destination, $this->maxSize);
            case self::METHOD_ZSTD_CLI:
                return $this->cli->getCommand($archive);
            default:
                return null;
        }
    }

    /**
     * Runs $method, falling back to the next ones when it turns out it cannot run.
     *
     * @internal used by Extraction
     * @param self::METHOD_* $method
     */
    public function runFrom(string $method, string $archive, string $destination): void
    {
        switch ($method) {
            case self::METHOD_BUNDLED:
                if (!$this->bundled->extract($archive, $destination, $this->maxSize)) {
                    $this->fallBack($method, (string) $this->bundled->getUnavailableReason(), $archive, $destination);

                    return;
                }
                break;

            case self::METHOD_EXT_ZSTD:
                (new TarExtractor())->extract(ExtZstd::decompress(self::read($archive), $this->maxSize), $destination);
                break;

            case self::METHOD_ZSTD_CLI:
                (new TarExtractor())->extract($this->cli->decompress($archive, $this->maxSize), $destination);
                break;

            default:
                (new TarExtractor())->extract(ZstdDecoder::decompress(self::read($archive), '', $this->maxSize), $destination);
        }
        $this->lastMethod = $method;
    }

    /**
     * Finishes $method after its command ran.
     *
     * @internal used by Extraction
     * @param self::METHOD_* $method
     */
    public function completeFrom(string $method, string $archive, string $destination, int $exitCode, string $output, string $errorOutput): void
    {
        if ($method === self::METHOD_BUNDLED) {
            if (!$this->bundled->handleResult($exitCode, $errorOutput)) {
                $this->fallBack($method, (string) $this->bundled->getUnavailableReason(), $archive, $destination);

                return;
            }
        } elseif ($method === self::METHOD_ZSTD_CLI) {
            if (\strlen($output) > $this->maxSize) {
                throw ZstdDecoder::tooLarge($this->maxSize);
            }
            (new TarExtractor())->extract($this->cli->handleResult($exitCode, $output, $errorOutput), $destination);
        } else {
            throw new \LogicException($method.' has no command, call run() instead');
        }
        $this->lastMethod = $method;
    }

    /**
     * @param self::METHOD_* $failed
     */
    private function fallBack(string $failed, string $reason, string $archive, string $destination): void
    {
        $this->unavailable[$failed] = $reason;
        Filesystem::clear($destination);
        $next = $this->nextMethod($failed);
        if ($next === null) {
            throw $this->noMethodException();
        }
        $this->runFrom($next, $archive, $destination);
    }

    private static function read(string $archive): string
    {
        $data = @file_get_contents($archive);
        if ($data === false) {
            throw new ExtractionException('Could not read '.$archive);
        }

        return $data;
    }
}
