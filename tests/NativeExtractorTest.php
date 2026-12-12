<?php

/*
 * This file is part of composer/zstd.
 *
 * (c) Composer <https://github.com/composer>
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Composer\Zstd\Tests;

use Composer\Zstd\ExtractionException;
use Composer\Zstd\Extractor;
use Composer\Zstd\Filesystem;
use Composer\Zstd\NativeExtractor;

class NativeExtractorTest extends TestCase
{
    private function archive(): string
    {
        return $this->writeArchive((new TarBuilder())->file('a', 'hello')->zst());
    }

    private function requireBinary(): string
    {
        $binary = self::bundledBinary();
        if ($binary === null) {
            self::markTestSkipped('No native binary available for this platform');
        }

        return $binary;
    }

    public function testFallsBackToPhpWhenBinaryIsMissing(): void
    {
        $extractor = self::newExtractor(null, [Extractor::METHOD_BUNDLED, Extractor::METHOD_PHP], $this->tmp.'/missing');
        $extractor->extract($this->archive(), $this->tmp.'/dest');
        self::assertSame('php', $extractor->getLastMethod());
        self::assertStringContainsString('does not exist', (string) ($extractor->getUnavailableReasons()[Extractor::METHOD_BUNDLED] ?? ''));
        self::assertSame(['a' => 'file:hello'], self::tree($this->tmp.'/dest'));
    }

    public function testFallsBackToPhpWhenBinaryCannotRun(): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        file_put_contents($this->tmp.'/garbage', str_repeat("\x7fELF garbage", 10));
        chmod($this->tmp.'/garbage', 0755);
        $extractor = self::newExtractor(null, [Extractor::METHOD_BUNDLED, Extractor::METHOD_PHP], $this->tmp.'/garbage');
        $extractor->extract($this->archive(), $this->tmp.'/dest');
        self::assertSame('php', $extractor->getLastMethod());
        self::assertSame(['a' => 'file:hello'], self::tree($this->tmp.'/dest'));
    }

    /**
     * proc_close() gives the bare signal number for a killed child, SIGHUP must not read as exit code 1.
     */
    public function testKilledBinaryIsNotMistakenForARejection(): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        file_put_contents($this->tmp.'/killed', "#!/bin/sh\n[ \"\$1\" = --version ] && echo 'zstd-extract 0' && exit 0\nkill -HUP \$\$\n");
        chmod($this->tmp.'/killed', 0755);
        $extractor = self::newExtractor(null, [Extractor::METHOD_BUNDLED, Extractor::METHOD_PHP], $this->tmp.'/killed');
        try {
            $extractor->extract($this->archive(), $this->tmp.'/dest');
            self::fail('Expected an exception');
        } catch (ExtractionException $e) {
            // PHP < 7.4 runs it through sh, which adds "Hangup"
            self::assertStringStartsWith('zstd-extract exited with code 129', $e->getMessage());
        }
        self::assertArrayNotHasKey(Extractor::METHOD_BUNDLED, $extractor->getUnavailableReasons());
    }

    public function testDownloadsAMissingBinary(): void
    {
        // what SHA256SUMS lists, not a local build from ZSTD_EXTRACT_BINARY
        $name = (string) NativeExtractor::getPlatformBinaryName();
        $binary = \dirname(__DIR__).'/bin/'.$name;
        if ($name === '' || !is_file($binary)) {
            self::markTestSkipped('No bundled binary for this platform');
        }
        $calls = [];
        $downloader = static function (string $file, string $sha256) use ($binary, &$calls): string {
            $calls[] = [$file, $sha256];

            return (string) file_get_contents($binary);
        };
        $extractor = self::newExtractor($this->tmp.'/cache', [Extractor::METHOD_BUNDLED], $this->tmp.'/'.$name, null, Extractor::DEFAULT_MAX_SIZE, $downloader);
        $extractor->extract($this->archive(), $this->tmp.'/dest');
        self::assertSame(Extractor::METHOD_BUNDLED, $extractor->getLastMethod());
        self::assertSame([[$name, hash_file('sha256', $binary)]], $calls);
        self::assertCount(1, self::glob($this->tmp.'/cache/zstd/*-'.$name));

        // the verified copy is reused
        $extractor = self::newExtractor($this->tmp.'/cache', [Extractor::METHOD_BUNDLED], $this->tmp.'/'.$name, null, Extractor::DEFAULT_MAX_SIZE, $downloader);
        $extractor->extract($this->archive(), $this->tmp.'/dest2');
        self::assertCount(1, $calls);
    }

    /**
     * What SHA256SUMS lists, not a local build from ZSTD_EXTRACT_BINARY.
     */
    private function requireListedBinary(): string
    {
        $name = (string) NativeExtractor::getPlatformBinaryName();
        if ($name === '' || !is_file(\dirname(__DIR__).'/bin/'.$name)) {
            self::markTestSkipped('No bundled binary for this platform');
        }

        return $name;
    }

    public function testInstalledBinaryRunsInPlace(): void
    {
        $name = $this->requireListedBinary();
        mkdir($this->tmp.'/inst');
        $path = Extractor::installBinary($this->tmp.'/inst');
        self::assertSame($this->tmp.'/inst/'.$name, $path);
        self::assertSame(['.', '..', $name], scandir($this->tmp.'/inst'));
        self::assertTrue(is_executable($path));
        self::assertContains($name, Extractor::getBinaryNames());

        // a missing binary and one which has to be copied out (as from a phar) both use the installed one
        foreach ([$this->tmp.'/missing', 'file://'.\dirname(__DIR__).'/bin/'.$name] as $i => $source) {
            $native = new NativeExtractor($this->tmp.'/cache', $source, null, [$this->tmp.'/nope', $path]);
            self::assertTrue($native->extract($this->archive(), $this->tmp.'/dest'.$i, Extractor::DEFAULT_MAX_SIZE), (string) $native->getUnavailableReason());
            self::assertNull($native->getUnavailableReason());
            self::assertSame(['a' => 'file:hello'], self::tree($this->tmp.'/dest'.$i));
            self::assertSame($path, $native->getCommand('a', 'b', 1)[0]);
        }
        self::assertFalse(file_exists($this->tmp.'/cache'));
    }

    public function testBinaryPathIsOnlyUsedWhenItMatchesItsHash(): void
    {
        if (strpos(__FILE__, 'phar://') === 0 || !is_executable(\dirname(__DIR__).'/bin/'.$this->requireListedBinary())) {
            self::markTestSkipped('The bundled binary has to run in place for this test');
        }
        $name = $this->requireListedBinary();
        $path = Extractor::installBinary($this->tmp);
        self::assertSame([$path], \array_slice(NativeExtractor::installedCandidates($this->tmp), 0, 1));
        self::assertSame([$path], \array_slice(NativeExtractor::installedCandidates($path), 0, 1));

        // anything else given as the path never runs, the bundled binary does
        $fake = Filesystem::isWindows() ? 'not the binary' : "#!/bin/sh\necho 'zstd-extract 0'\n";
        file_put_contents($path, $fake);
        chmod($path, 0755);
        $extractor = new Extractor($this->tmp.'/cache', [Extractor::METHOD_BUNDLED], $path);
        $extractor->extract($this->archive(), $this->tmp.'/dest');
        self::assertSame(['a' => 'file:hello'], self::tree($this->tmp.'/dest'));
        self::assertSame(\dirname(__DIR__).'/bin/'.$name, $extractor->prepare($this->archive(), $this->tmp.'/dest2')->getCommand()[0] ?? null);
    }

    public function testInstalledBinaryIsFoundThroughTheEnvironment(): void
    {
        $this->requireListedBinary();
        $path = Extractor::installBinary($this->tmp);
        $previous = $_SERVER['COMPOSER_ZSTD_BINARY'] ?? null;
        try {
            foreach ([$this->tmp, $path] as $value) {
                $_SERVER['COMPOSER_ZSTD_BINARY'] = $value;
                self::assertSame([$path], NativeExtractor::installedCandidates());
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER['COMPOSER_ZSTD_BINARY']);
            } else {
                $_SERVER['COMPOSER_ZSTD_BINARY'] = $previous;
            }
        }
    }

    public function testInstalledBinaryMustMatchItsHash(): void
    {
        $name = $this->requireListedBinary();
        // would report success for anything if it ran
        $fake = Filesystem::isWindows() ? 'not the binary' : "#!/bin/sh\necho 'zstd-extract 0'\n";
        file_put_contents($this->tmp.'/'.$name, $fake);
        chmod($this->tmp.'/'.$name, 0755);

        $native = new NativeExtractor($this->tmp.'/cache', $this->tmp.'/missing', null, [$this->tmp.'/'.$name]);
        self::assertFalse($native->isAvailable());
        self::assertStringContainsString('does not exist', (string) $native->getUnavailableReason());
        self::assertStringContainsString('was ignored: it is not the binary of this version', (string) $native->getUnavailableReason());

        // the copy to the cache directory is still used
        $native = new NativeExtractor($this->tmp.'/cache', 'file://'.\dirname(__DIR__).'/bin/'.$name, null, [$this->tmp.'/'.$name]);
        self::assertTrue($native->extract($this->archive(), $this->tmp.'/dest', Extractor::DEFAULT_MAX_SIZE));
        self::assertCount(1, self::glob($this->tmp.'/cache/zstd/*-'.$name));
        self::assertSame($fake, file_get_contents($this->tmp.'/'.$name));
    }

    public function testInstalledBinaryMustBeExecutable(): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        $this->requireListedBinary();
        $path = Extractor::installBinary($this->tmp);
        chmod($path, 0644);
        $native = new NativeExtractor($this->tmp.'/cache', $this->tmp.'/missing', null, [$path]);
        self::assertFalse($native->isAvailable());
        self::assertStringContainsString('it is not executable', (string) $native->getUnavailableReason());
    }

    public function testInstallReplacesALinkInsteadOfFollowingIt(): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        $name = $this->requireListedBinary();
        mkdir($this->tmp.'/inst');
        file_put_contents($this->tmp.'/victim', 'untouched');
        symlink($this->tmp.'/victim', $this->tmp.'/inst/'.$name);
        $path = Extractor::installBinary($this->tmp.'/inst');
        self::assertFalse(is_link($path));
        self::assertSame('untouched', file_get_contents($this->tmp.'/victim'));
        self::assertSame(hash_file('sha256', \dirname(__DIR__).'/bin/'.$name), hash_file('sha256', $path));
    }

    public function testInstallRejectsUnknownBinaries(): void
    {
        $this->expectException(ExtractionException::class);
        $this->expectExceptionMessage('is not bundled');
        Extractor::installBinary($this->tmp, '../SHA256SUMS');
    }

    /**
     * @return array<string, array{callable(string, string): string, string}>
     */
    public static function provideBadDownloads(): array
    {
        return [
            'wrong content' => [static function (): string {
                return 'not the binary';
            }, 'does not match its SHA-256'],
            'failure' => [static function (): string {
                throw new \RuntimeException('offline');
            }, 'offline'],
        ];
    }

    /**
     * @dataProvider provideBadDownloads
     * @param callable(string, string): string $downloader
     */
    public function testBadDownloadFallsBack(callable $downloader, string $reason): void
    {
        $name = (string) NativeExtractor::getPlatformBinaryName();
        $extractor = self::newExtractor($this->tmp.'/cache', [Extractor::METHOD_BUNDLED, Extractor::METHOD_PHP], $this->tmp.'/'.$name, null, Extractor::DEFAULT_MAX_SIZE, $downloader);
        $extractor->extract($this->archive(), $this->tmp.'/dest');
        self::assertSame(Extractor::METHOD_PHP, $extractor->getLastMethod());
        self::assertStringContainsString($reason, $extractor->getUnavailableReasons()[Extractor::METHOD_BUNDLED] ?? '');
        self::assertSame([], self::glob($this->tmp.'/cache/zstd/*-'.$name));
    }

    public function testRunsInPlace(): void
    {
        $extractor = self::newExtractor($this->tmp.'/cache', [Extractor::METHOD_BUNDLED], $this->requireBinary());
        $extractor->extract($this->archive(), $this->tmp.'/dest');
        self::assertSame(Extractor::METHOD_BUNDLED, $extractor->getLastMethod());
        self::assertFalse(is_dir($this->tmp.'/cache'), 'no copy is made');
    }

    /**
     * Paths with a stream wrapper (e.g. phar://) cannot be executed and get copied to the cache dir.
     */
    public function testCopiesBinaryToPrivateCacheDir(): void
    {
        $binary = $this->requireBinary();
        $source = 'file://'.$binary;
        $cache = $this->tmp.'/cache';

        $extractor = self::newExtractor($cache, [Extractor::METHOD_BUNDLED], $source);
        $extractor->extract($this->archive(), $this->tmp.'/dest1');
        self::assertSame(Extractor::METHOD_BUNDLED, $extractor->getLastMethod());

        $copies = self::glob($cache.'/zstd/*');
        self::assertCount(1, $copies);
        self::assertSame(hash_file('sha256', $binary), hash_file('sha256', $copies[0]));
        if (!Filesystem::isWindows()) {
            self::assertSame(0700, fileperms($cache.'/zstd') & 0777);
        }

        // a tampered copy is detected and replaced
        file_put_contents($copies[0], 'tampered');
        $extractor = self::newExtractor($cache, [Extractor::METHOD_BUNDLED], $source);
        $extractor->extract($this->archive(), $this->tmp.'/dest2');
        self::assertSame(hash_file('sha256', $binary), hash_file('sha256', $copies[0]));
    }

    /**
     * The checks are about the resolved directory, so that is the one the binary must be run from.
     */
    public function testCacheDirBehindASymlinkIsUsedByItsResolvedPath(): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('Not on Windows');
        }
        mkdir($this->tmp.'/real');
        symlink($this->tmp.'/real', $this->tmp.'/link');

        $extractor = self::newExtractor($this->tmp.'/link', [Extractor::METHOD_BUNDLED], 'file://'.$this->requireBinary());
        $command = $extractor->prepare($this->archive(), $this->tmp.'/dest')->getCommand();

        self::assertNotNull($command);
        self::assertSame(realpath($this->tmp.'/real/zstd'), \dirname($command[0]));
    }

    /**
     * On Linux the verified file is executed through its open handle, so swapping it afterwards has no effect.
     */
    public function testSwappingTheCopyAfterVerificationHasNoEffectOnLinux(): void
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux only');
        }
        $cache = $this->tmp.'/cache';
        $extractor = self::newExtractor($cache, [Extractor::METHOD_BUNDLED], 'file://'.$this->requireBinary());
        $extractor->extract($this->archive(), $this->tmp.'/dest1');

        $copies = self::glob($cache.'/zstd/*');
        self::assertCount(1, $copies);
        rename($copies[0], $copies[0].'.old');
        file_put_contents($copies[0], "#!/bin/sh\nexit 0\n");
        chmod($copies[0], 0700);

        $extractor->extract($this->archive(), $this->tmp.'/dest2');
        self::assertSame(['a' => 'file:hello'], self::tree($this->tmp.'/dest2'));
    }

    /**
     * @return array<string, array{callable(string): string}>
     */
    public static function provideInsecureCacheDirs(): array
    {
        return [
            'symlinked dir' => [static function (string $tmp): string {
                mkdir($tmp.'/elsewhere');
                mkdir($tmp.'/cache');
                symlink($tmp.'/elsewhere', $tmp.'/cache/zstd');

                return $tmp.'/cache';
            }],
            'world writable ancestor' => [static function (string $tmp): string {
                mkdir($tmp.'/shared');
                chmod($tmp.'/shared', 0777);

                return $tmp.'/shared/cache';
            }],
        ];
    }

    /**
     * @dataProvider provideInsecureCacheDirs
     * @param callable(string): string $setup
     */
    public function testInsecureCacheDirIsNotUsed(callable $setup): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        $source = 'file://'.$this->requireBinary();
        $extractor = self::newExtractor($setup($this->tmp), [Extractor::METHOD_BUNDLED, Extractor::METHOD_PHP], $source);
        $extractor->extract($this->archive(), $this->tmp.'/dest');
        self::assertSame('php', $extractor->getLastMethod());
        self::assertArrayHasKey(Extractor::METHOD_BUNDLED, $extractor->getUnavailableReasons());
    }

    /**
     * @return array<string, array{array<string, string>, string|null, string}>
     */
    public static function provideCacheDirEnvs(): array
    {
        return [
            'COMPOSER_CACHE_DIR' => [['COMPOSER_CACHE_DIR' => '/custom/cache', 'COMPOSER_HOME' => '/ignored'], null, '/custom/cache'],
            'COMPOSER_HOME' => [['COMPOSER_HOME' => '/composer/home'], null, '/composer/home/cache'],
            'XDG_CACHE_HOME' => [['XDG_CACHE_HOME' => '/xdg/cache'], null, '/xdg/cache/composer'],
            'legacy ~/.composer/cache' => [[], '.composer/cache', '{home}/.composer/cache'],
        ];
    }

    /**
     * Same resolution as Composer\Factory::getCacheDir()
     *
     * @dataProvider provideCacheDirEnvs
     * @param array<string, string> $env
     */
    public function testComposerCacheDirResolution(array $env, ?string $createInHome, string $expected): void
    {
        if (\PHP_OS !== 'Linux') {
            self::markTestSkipped('Linux resolution rules');
        }
        $vars = ['COMPOSER_CACHE_DIR', 'COMPOSER_HOME', 'XDG_CACHE_HOME', 'XDG_CONFIG_HOME', 'HOME'];
        $backup = [];
        foreach ($vars as $var) {
            $backup[$var] = [$_SERVER[$var] ?? null, getenv($var)];
            unset($_SERVER[$var]);
            putenv($var);
        }
        $env += ['HOME' => $this->tmp];
        if ($createInHome !== null) {
            mkdir($this->tmp.'/'.$createInHome, 0777, true);
        }
        try {
            foreach ($env as $var => $value) {
                $_SERVER[$var] = $value;
            }
            self::assertSame(str_replace('{home}', $this->tmp, $expected), NativeExtractor::getComposerCacheDir());
        } finally {
            foreach ($backup as $var => [$server, $value]) {
                unset($_SERVER[$var]);
                if ($server !== null) {
                    $_SERVER[$var] = $server;
                }
                putenv($value === false ? $var : $var.'='.$value);
            }
        }
    }

    public function testAvailableMethods(): void
    {
        $extractor = self::newExtractor(null, [Extractor::METHOD_ZSTD_CLI, Extractor::METHOD_BUNDLED, Extractor::METHOD_PHP], $this->tmp.'/missing', $this->tmp.'/missing-zstd');
        self::assertSame([Extractor::METHOD_PHP], $extractor->getAvailableMethods());
        self::assertSame([Extractor::METHOD_ZSTD_CLI, Extractor::METHOD_BUNDLED], array_keys($extractor->getUnavailableReasons()));

        $extractor = self::newExtractor($this->tmp.'/cache', null, self::bundledBinary(), self::zstdCli());
        $expected = array_values(array_intersect($extractor->getMethodOrder(), self::availableMethods()));
        self::assertSame($expected, $extractor->getAvailableMethods());
    }

    public function testBundledComesFirstAndDecidingCopiesNothing(): void
    {
        $extractor = self::newExtractor($this->tmp.'/cache', null, 'file://'.$this->requireBinary());
        self::assertSame([Extractor::METHOD_BUNDLED, Extractor::METHOD_EXT_ZSTD, Extractor::METHOD_ZSTD_CLI, Extractor::METHOD_PHP], $extractor->getMethodOrder());
        self::assertFalse(is_dir($this->tmp.'/cache'));
    }

    /**
     * prepare() only picks the bundled binary once its copy worked, otherwise it moves on to the next method.
     */
    public function testPrepareSkipsBundledWhenTheCopyFails(): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        mkdir($this->tmp.'/shared');
        chmod($this->tmp.'/shared', 0777);
        $extractor = self::newExtractor($this->tmp.'/shared/cache', null, 'file://'.$this->requireBinary(), $this->tmp.'/missing-zstd');
        $extraction = $extractor->prepare($this->archive(), $this->tmp.'/dest');
        self::assertNotSame(Extractor::METHOD_BUNDLED, $extraction->getMethod());
        self::assertArrayHasKey(Extractor::METHOD_BUNDLED, $extractor->getUnavailableReasons());
    }

    /**
     * A copy that cannot be made safely makes the bundled method unavailable, extraction continues with the next one.
     */
    public function testFailedCopyFallsThrough(): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        mkdir($this->tmp.'/shared');
        chmod($this->tmp.'/shared', 0777);
        $extractor = self::newExtractor($this->tmp.'/shared/cache', [Extractor::METHOD_BUNDLED, Extractor::METHOD_PHP], 'file://'.$this->requireBinary());
        $extractor->extract($this->archive(), $this->tmp.'/dest');
        self::assertSame(Extractor::METHOD_PHP, $extractor->getLastMethod());
        self::assertStringContainsString('writable by other users', $extractor->getUnavailableReasons()[Extractor::METHOD_BUNDLED]);
    }
}
