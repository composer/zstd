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

use Composer\Zstd\Archiver;
use Composer\Zstd\ExtractionException;
use Composer\Zstd\Extractor;
use Composer\Zstd\Filesystem;
use Composer\Zstd\ZstdCli;

/**
 * Tar creation, by zstd-extract --create and by TarWriter, checked against each other and by extracting the output
 * with every method.
 */
class CreateTarTest extends TestCase
{
    private function requireCreate(): string
    {
        $binary = self::bundledBinary();
        if ($binary === null) {
            self::markTestSkipped('No native binary available for this platform');
        }
        @mkdir($this->tmp.'/probe');
        if ($this->create($this->tmp.'/probe', '-')[0] === 2) {
            self::markTestSkipped('The native binary predates --create');
        }

        return $binary;
    }

    /**
     * For what the binary only does since --case-sensitive exists.
     */
    private function requireCaseFlag(string $writer = Archiver::METHOD_BUNDLED): void
    {
        if ($writer !== Archiver::METHOD_BUNDLED) {
            return;
        }
        $this->requireCreate();
        if ($this->create($this->tmp.'/probe', '-', ['--case-sensitive'])[0] === 2) {
            self::markTestSkipped('The native binary predates --case-sensitive');
        }
    }

    /**
     * @param list<string> $options
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function create(string $src, string $out, array $options = []): array
    {
        $binary = self::bundledBinary();
        self::assertNotNull($binary);
        $process = self::startProcess(array_merge([$binary, '--create'], $options, [$src, $out]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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
     * Names and link targets around the ustar and pax length boundaries.
     */
    private function boundaryTree(string $dir): void
    {
        mkdir($dir);
        foreach ([99, 100, 101] as $len) {
            file_put_contents($dir.'/'.str_repeat('f', $len), (string) $len);
            mkdir($dir.'/'.str_repeat('d', $len - 1));
            if (!Filesystem::isWindows()) {
                symlink(str_repeat('./', 40).str_repeat('f', $len - 80), $dir.'/link'.$len);
            }
        }
        // macOS limits paths to 1024 bytes
        if (\PHP_OS_FAMILY !== 'Linux') {
            return;
        }
        // pax records whose length crosses 1000 between the first guess and the final one
        $deep = $dir.'/'.implode('/', array_fill(0, 4, str_repeat('x', 200)));
        mkdir($deep, 0777, true);
        for ($len = 186; $len <= 192; $len++) {
            file_put_contents($deep.'/'.str_repeat('g', $len), str_repeat('z', $len * 7));
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideWriters(): array
    {
        return ['bundled' => [Archiver::METHOD_BUNDLED], 'php' => [Archiver::METHOD_PHP]];
    }

    private function writer(string $writer): Archiver
    {
        if ($writer !== Archiver::METHOD_BUNDLED) {
            return self::newArchiver($this->tmp.'/cache', [Archiver::METHOD_PHP], null, self::zstdCli());
        }
        $this->requireCreate();

        return self::newArchiver($this->tmp.'/cache', [Archiver::METHOD_BUNDLED], self::bundledBinary(), self::zstdCli());
    }

    private function writeTar(string $writer, string $src, string $out): void
    {
        $archiver = $this->writer($writer);
        $archiver->createTar($src, $out);
        self::assertSame($writer, $archiver->getLastMethod());
    }

    public function testPhpWriterMatchesTheBinary(): void
    {
        $this->requireCreate();
        $this->sampleTree($this->tmp.'/src');
        $this->boundaryTree($this->tmp.'/src/boundary');
        $this->writeTar(Archiver::METHOD_BUNDLED, $this->tmp.'/src', $this->tmp.'/bundled.tar');
        $this->writeTar(Archiver::METHOD_PHP, $this->tmp.'/src', $this->tmp.'/php.tar');
        self::assertSame(sha1_file($this->tmp.'/bundled.tar'), sha1_file($this->tmp.'/php.tar'));

        mkdir($this->tmp.'/empty');
        $this->writeTar(Archiver::METHOD_PHP, $this->tmp.'/empty', $this->tmp.'/empty.tar');
        self::assertSame(str_repeat("\0", 1024), file_get_contents($this->tmp.'/empty.tar'));
    }

    /**
     * @dataProvider provideWriters
     */
    public function testCreateRoundTrip(string $writer): void
    {
        if (!(new ZstdCli(self::zstdCli()))->isAvailable()) {
            self::markTestSkipped('zstd is not available');
        }
        $this->sampleTree($this->tmp.'/src');
        $this->boundaryTree($this->tmp.'/src/boundary');
        $archiver = $this->writer($writer);
        $archiver->create($this->tmp.'/src', $this->tmp.'/out.tar.zst');
        self::assertSame($writer, $archiver->getLastMethod());
        self::assertSame(['out.tar.zst'], array_values(array_diff((array) scandir($this->tmp), ['.', '..', 'src', 'cache', 'probe'])));

        foreach (self::availableMethods() as $method) {
            $this->extractor($method)->extract($this->tmp.'/out.tar.zst', $this->tmp.'/dest-'.$method);
            self::assertSame(self::tree($this->tmp.'/src'), self::tree($this->tmp.'/dest-'.$method), $method);
        }
    }

    public function testCreateRequiresZstd(): void
    {
        mkdir($this->tmp.'/src');
        $archiver = self::newArchiver($this->tmp.'/cache', [Archiver::METHOD_PHP], null, $this->tmp.'/missing-zstd');
        self::assertFalse($archiver->canCompress());
        try {
            $archiver->create($this->tmp.'/src', $this->tmp.'/out.tar.zst');
            self::fail('Expected an exception');
        } catch (ExtractionException $e) {
            self::assertStringContainsString('requires a zstd executable', $e->getMessage());
        }
        self::assertFalse(file_exists($this->tmp.'/out.tar.zst'));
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
            'symlink through a file' => [static function (string $dir): void {
                // in this order: symlink() refuses such a target once the file exists
                symlink('later/..', $dir.'/link');
                file_put_contents($dir.'/later', '');
            }, 'unsafe symlink "link" -> "later/..": leads through a file'],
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

    /**
     * @return iterable<string, array{string, callable(string): void, string}>
     */
    public static function provideWritersAndUnsafeTrees(): iterable
    {
        foreach (self::provideWriters() as $name => [$writer]) {
            foreach (self::provideUnsafeTrees() as $case => [$setup, $message]) {
                yield $name.': '.$case => [$writer, $setup, $message];
            }
        }
    }

    /**
     * @dataProvider provideWritersAndUnsafeTrees
     * @param callable(string): void $setup
     */
    public function testWritersRejectTheSameTrees(string $writer, callable $setup, string $message): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        $archiver = $this->writer($writer);
        mkdir($this->tmp.'/src');
        file_put_contents($this->tmp.'/src/ok', 'fine');
        $setup($this->tmp.'/src');
        try {
            $archiver->createTar($this->tmp.'/src', $this->tmp.'/out.tar');
            self::fail('Expected an exception');
        } catch (ExtractionException $e) {
            self::assertStringContainsStringIgnoringCase($message, $e->getMessage());
        } finally {
            @unlink($this->tmp.'/src/fifo');
        }
        self::assertFalse(file_exists($this->tmp.'/out.tar'));
    }

    /**
     * @dataProvider provideWriters
     */
    public function testWriterUsageErrors(string $writer): void
    {
        $archiver = $this->writer($writer);
        mkdir($this->tmp.'/src');
        file_put_contents($this->tmp.'/exists', 'keep');
        $cases = [
            [$this->tmp.'/src', $this->tmp.'/exists', 'already exists'],
            [$this->tmp.'/src', $this->tmp.'/src/out.tar', 'must not be inside the source directory'],
            [$this->tmp.'/exists', $this->tmp.'/out.tar', 'is not a directory'],
        ];
        foreach ($cases as [$src, $out, $message]) {
            try {
                $archiver->createTar($src, $out);
                self::fail('Expected an exception');
            } catch (ExtractionException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        self::assertSame('keep', file_get_contents($this->tmp.'/exists'));
        self::assertSame(['exists', 'src'], array_values(array_diff((array) scandir($this->tmp), ['.', '..', 'cache', 'probe'])));
    }

    /**
     * @dataProvider provideWriters
     */
    public function testNamesDifferingByCaseAreRejectedUnlessAllowed(string $writer): void
    {
        $this->requireCaseFlag($writer);
        mkdir($this->tmp.'/src/sub', 0777, true);
        file_put_contents($this->tmp.'/src/sub/Readme', 'upper');
        if (@file_get_contents($this->tmp.'/src/sub/readme') !== false) {
            self::markTestSkipped('The filesystem is not case sensitive');
        }
        file_put_contents($this->tmp.'/src/sub/readme', 'lower');
        // not a clash: only ASCII is folded, and only within a directory
        file_put_contents($this->tmp.'/src/README', '');
        file_put_contents($this->tmp.'/src/É', '');
        file_put_contents($this->tmp.'/src/é', '');

        $archiver = $this->writer($writer);
        try {
            $archiver->createTar($this->tmp.'/src', $this->tmp.'/out.tar');
            self::fail('Expected an exception');
        } catch (ExtractionException $e) {
            self::assertSame('Unsafe entry "sub/readme": differs only by case from "Readme"', $e->getMessage());
        }
        self::assertFalse(file_exists($this->tmp.'/out.tar'));

        $archiver->createTar($this->tmp.'/src', $this->tmp.'/out.tar', true);
        $this->extractor(Extractor::METHOD_PHP)->extract(
            $this->writeArchive(TarBuilder::zstdFrame((string) file_get_contents($this->tmp.'/out.tar'))),
            $this->tmp.'/dest'
        );
        self::assertSame(self::tree($this->tmp.'/src'), self::tree($this->tmp.'/dest'));
    }

    public function testWritersAgreeOnCaseSensitiveTrees(): void
    {
        $this->requireCaseFlag();
        mkdir($this->tmp.'/src');
        file_put_contents($this->tmp.'/src/A', '1');
        if (@file_get_contents($this->tmp.'/src/a') !== false) {
            self::markTestSkipped('The filesystem is not case sensitive');
        }
        mkdir($this->tmp.'/src/a');
        file_put_contents($this->tmp.'/src/a/B', '2');
        $this->writer(Archiver::METHOD_BUNDLED)->createTar($this->tmp.'/src', $this->tmp.'/bundled.tar', true);
        $this->writer(Archiver::METHOD_PHP)->createTar($this->tmp.'/src', $this->tmp.'/php.tar', true);
        self::assertSame(sha1_file($this->tmp.'/bundled.tar'), sha1_file($this->tmp.'/php.tar'));
    }

    /**
     * The source is used as given: a symlink to a directory is followed, and nothing is trimmed off its name.
     *
     * @dataProvider provideWriters
     */
    public function testSourcePathIsTakenAsGiven(string $writer): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        $this->requireCaseFlag($writer);
        $archiver = $this->writer($writer);
        mkdir($this->tmp.'/src/sub', 0777, true);
        file_put_contents($this->tmp.'/src/sub/a', 'right');
        symlink('a', $this->tmp.'/src/sub/link');
        $archiver->createTar($this->tmp.'/src', $this->tmp.'/expected.tar');

        rename($this->tmp.'/src', $this->tmp.'/src\\');
        mkdir($this->tmp.'/src');
        file_put_contents($this->tmp.'/src/wrong', '');
        symlink('src\\', $this->tmp.'/link');
        foreach (['/src\\', '/src\\/', '/link', '/link/'] as $i => $source) {
            $archiver->createTar($this->tmp.$source, $this->tmp.'/out'.$i.'.tar');
            self::assertSame(sha1_file($this->tmp.'/expected.tar'), sha1_file($this->tmp.'/out'.$i.'.tar'), $source);
        }
    }

    /**
     * @dataProvider provideWriters
     */
    public function testOutputIsNeverWrittenThroughASymlink(string $writer): void
    {
        if (Filesystem::isWindows()) {
            self::markTestSkipped('POSIX only');
        }
        $zstd = new ZstdCli(self::zstdCli());
        if (!$zstd->isAvailable()) {
            self::markTestSkipped('zstd is not available');
        }
        // a zstd that plants a symlink at the archive's path first, like someone else could while the tar is written
        $shim = $this->tmp.'/zstd-shim';
        file_put_contents($shim, "#!/bin/sh\n[ \"\$1\" = -V ] || ln -s ".escapeshellarg($this->tmp.'/elsewhere').' '.escapeshellarg($this->tmp.'/out.tar.zst')."\nexec ".escapeshellarg($zstd->getCommand('x')[0]).' "$@"'."\n");
        chmod($shim, 0755);
        if ($writer === Archiver::METHOD_BUNDLED) {
            $this->requireCreate();
            $archiver = self::newArchiver($this->tmp.'/cache', [Archiver::METHOD_BUNDLED], self::bundledBinary(), $shim);
        } else {
            $archiver = self::newArchiver($this->tmp.'/cache', [Archiver::METHOD_PHP], null, $shim);
        }
        mkdir($this->tmp.'/src');
        file_put_contents($this->tmp.'/src/a', 'data');
        try {
            $archiver->create($this->tmp.'/src', $this->tmp.'/out.tar.zst');
            self::fail('Expected an exception');
        } catch (ExtractionException $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }
        self::assertFalse(file_exists($this->tmp.'/elsewhere'));
        self::assertTrue(is_link($this->tmp.'/out.tar.zst'));
        self::assertSame(['out.tar.zst', 'src', 'zstd-shim'], array_values(array_diff((array) scandir($this->tmp), ['.', '..', 'cache', 'probe'])));
    }
}
