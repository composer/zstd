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

use Composer\Zstd\Filesystem;

/**
 * zstd-extract --create, checked by extracting its output with every method.
 */
class CreateTarTest extends TestCase
{
    private function requireCreate(): string
    {
        $binary = self::bundledBinary();
        if ($binary === null) {
            self::markTestSkipped('No native binary available for this platform');
        }
        mkdir($this->tmp.'/probe');
        if ($this->create($this->tmp.'/probe', '-')[0] === 2) {
            self::markTestSkipped('The native binary predates --create');
        }

        return $binary;
    }

    /**
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function create(string $src, string $out): array
    {
        $binary = self::bundledBinary();
        self::assertNotNull($binary);
        $process = self::startProcess([$binary, '--create', $src, $out], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private function sampleTree(string $dir): void
    {
        mkdir($dir.'/sub/empty', 0777, true);
        file_put_contents($dir.'/a', 'hello');
        file_put_contents($dir.'/sub/b', str_repeat('data', 1000));
        file_put_contents($dir.'/zero', '');
        $long = str_repeat('d', 60).'/'.str_repeat('e', 60);
        mkdir($dir.'/'.\dirname($long));
        file_put_contents($dir.'/'.$long, 'long name');
        if (!Filesystem::isWindows()) {
            file_put_contents($dir.'/run.sh', '#!/bin/sh');
            chmod($dir.'/run.sh', 0755);
            symlink('sub/b', $dir.'/link');
            symlink('../'.$long, $dir.'/sub/'.str_repeat('l', 120));
        }
    }

    /**
     * @dataProvider provideMethods
     */
    public function testRoundTrip(string $method): void
    {
        $this->requireCreate();
        $this->sampleTree($this->tmp.'/src');
        [$code, , $stderr] = $this->create($this->tmp.'/src', $this->tmp.'/out.tar');
        self::assertSame(0, $code, $stderr);

        $archive = $this->writeArchive(TarBuilder::zstdFrame((string) file_get_contents($this->tmp.'/out.tar')));
        $this->extractor($method)->extract($archive, $this->tmp.'/dest');
        self::assertSame(self::tree($this->tmp.'/src'), self::tree($this->tmp.'/dest'));
    }

    public function testOutputIsReproducibleAndCanGoToStdout(): void
    {
        $this->requireCreate();
        $this->sampleTree($this->tmp.'/src');
        [$code, , $stderr] = $this->create($this->tmp.'/src', $this->tmp.'/out.tar');
        self::assertSame(0, $code, $stderr);
        touch($this->tmp.'/src/a', 1000000000);
        [$code, $stdout] = $this->create($this->tmp.'/src', '-');
        self::assertSame(0, $code);
        self::assertSame(file_get_contents($this->tmp.'/out.tar'), $stdout);
    }

    public function testEmptyDirectory(): void
    {
        $this->requireCreate();
        mkdir($this->tmp.'/src');
        [$code, $stdout] = $this->create($this->tmp.'/src', '-');
        self::assertSame(0, $code);
        self::assertSame(str_repeat("\0", 1024), $stdout);
    }

    /**
     * @return array<string, array{callable(string): void, string}>
     */
    public static function provideUnsafeTrees(): array
    {
        return [
            'symlink leaving the directory' => [static function (string $dir): void {
                symlink('../outside', $dir.'/link');
            }, 'unsafe symlink "link" -> "../outside": resolves outside of the source directory'],
            'symlink through another symlink' => [static function (string $dir): void {
                mkdir($dir.'/sub');
                symlink('..', $dir.'/sub/up');
                symlink('sub/up/..', $dir.'/link');
            }, 'resolves outside of the source directory'],
            'absolute symlink' => [static function (string $dir): void {
                symlink('/etc/passwd', $dir.'/link');
            }, 'unsafe symlink "link" -> "/etc/passwd"'],
            'name not allowed on Windows' => [static function (string $dir): void {
                file_put_contents($dir.'/a:b', '');
            }, 'unsafe entry "a:b": character not allowed on Windows'],
            'reserved Windows name' => [static function (string $dir): void {
                file_put_contents($dir.'/nul.txt', '');
            }, 'unsafe entry "nul.txt": name not allowed on Windows'],
            'backslash' => [static function (string $dir): void {
                file_put_contents($dir.'/a\\b', '');
            }, 'unsafe entry "a\\b": forbidden character'],
            'invalid UTF-8' => [static function (string $dir): void {
                if (\PHP_OS_FAMILY === 'Darwin') {
                    self::markTestSkipped('APFS refuses file names that are not UTF-8');
                }
                file_put_contents($dir."/\xff", '');
            }, 'invalid UTF-8'],
            'fifo' => [static function (string $dir): void {
                if (!\function_exists('posix_mkfifo')) {
                    self::markTestSkipped('posix_mkfifo() is not available');
                }
                posix_mkfifo($dir.'/fifo', 0644);
            }, 'unsafe entry "fifo": unsupported file type'],
        ];
    }

    /**
     * Anything extraction would reject on some platform fails, and the output is removed.
     *
     * @dataProvider provideUnsafeTrees
     * @param callable(string): void $setup
     */
    public function testRejectsWhatExtractionWouldReject(callable $setup, string $message): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        $this->requireCreate();
        mkdir($this->tmp.'/src');
        file_put_contents($this->tmp.'/src/ok', 'fine');
        $setup($this->tmp.'/src');
        [$code, , $stderr] = $this->create($this->tmp.'/src', $this->tmp.'/out.tar');
        self::assertSame(1, $code);
        self::assertStringContainsString($message, $stderr);
        self::assertFalse(file_exists($this->tmp.'/out.tar'));
        @unlink($this->tmp.'/src/fifo'); // Filesystem::remove() only handles files, directories and links
    }

    public function testUsageErrors(): void
    {
        $this->requireCreate();
        mkdir($this->tmp.'/src');
        file_put_contents($this->tmp.'/exists', 'keep');

        [$code, , $stderr] = $this->create($this->tmp.'/src', $this->tmp.'/exists');
        self::assertSame(3, $code);
        self::assertStringContainsString('cannot create', $stderr);
        self::assertSame('keep', file_get_contents($this->tmp.'/exists'));

        [$code, , $stderr] = $this->create($this->tmp.'/src', $this->tmp.'/src/out.tar');
        self::assertSame(2, $code);
        self::assertStringContainsString('must not be inside the source directory', $stderr);

        [$code, , $stderr] = $this->create($this->tmp.'/exists', '-');
        self::assertSame(2, $code);
        self::assertStringContainsString('is not a directory', $stderr);
    }
}
