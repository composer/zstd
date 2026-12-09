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
 * Writes a directory as an uncompressed tar that extraction accepts on every platform.
 *
 * Must produce the same bytes and reject the same trees as native/src/create.rs (zstd-extract --create).
 *
 * The tree may be changed by someone else meanwhile. A file swapped for a symlink is noticed, but PHP cannot hold
 * on to directories like the binary does: one swapped for a symlink and back while it is read goes unnoticed.
 *
 * @internal
 */
final class TarWriter
{
    /** tar numbers are 11 octal digits; base-256 is not supported by extraction either */
    private const MAX_SIZE = \PHP_INT_SIZE === 4 ? \PHP_INT_MAX : (1 << 33) - 1;

    /** @var TarExtractor applies extraction's Windows rules to every name */
    private $rules;
    /** @var resource */
    private $out;
    /** @var list<array{string, string}> */
    private $links = [];
    /** @var bool */
    private $caseSensitive = false;

    private function __construct()
    {
        $this->rules = new TarExtractor(true);
    }

    /**
     * @param string $tar           a path which must not exist, where nobody else can create files: fopen() writes
     *                              through a dangling symlink even in "x" mode
     * @param bool   $caseSensitive allow names in a directory that only differ by case
     * @throws ExtractionException $tar is removed on failure
     */
    public static function create(string $source, string $tar, bool $caseSensitive = false): void
    {
        // the source itself may be a symlink to a directory
        $stat = @stat($source);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000) {
            throw new ExtractionException($source.' is not a directory');
        }
        $out = @fopen($tar, 'xb');
        if ($out === false) {
            throw new ExtractionException('Cannot create '.$tar.': '.self::lastError());
        }
        $writer = new self();
        $writer->out = $out;
        $writer->caseSensitive = $caseSensitive;
        try {
            $writer->walk($source, '', $stat);
            $writer->checkLinks($source);
            $writer->write(str_repeat("\0", 1024), 'the archive');
            if (!fclose($out)) {
                throw new ExtractionException('Cannot write '.$tar);
            }
        } catch (\Throwable $e) {
            if (\is_resource($out)) {
                fclose($out);
            }
            @unlink($tar);
            throw $e;
        }
    }

    /**
     * @param array<int|string, int> $dirStat what $dir was when its parent listed it
     */
    private function walk(string $dir, string $rel, array $dirStat): void
    {
        $names = @scandir($dir);
        if ($names === false) {
            throw new ExtractionException('Cannot read directory '.$rel.': '.self::lastError());
        }
        $names = array_values(array_diff($names, ['.', '..']));
        sort($names, \SORT_STRING);
        if (!$this->caseSensitive) {
            $this->checkCase($names, $rel);
        }
        foreach ($names as $name) {
            $path = $dir.'/'.$name;
            $entry = $rel === '' ? $name : $rel.'/'.$name;
            $this->checkName($entry);
            $stat = @lstat($path);
            if ($stat === false) {
                throw new ExtractionException('Cannot read '.$entry.': '.self::lastError());
            }
            $type = $stat['mode'] & 0170000;
            if ($type === 0120000 || is_link($path)) {
                $target = @readlink($path);
                if ($target === false) {
                    throw new ExtractionException('Cannot read symlink '.$entry.': '.self::lastError());
                }
                if (Filesystem::isWindows()) {
                    $target = str_replace('\\', '/', $target);
                }
                if (!TarExtractor::isValidLinkTarget($target) || strpos($target, ':') !== false || preg_match('//u', $target) !== 1) {
                    throw new ExtractionException(sprintf('Unsafe symlink "%s" -> "%s"', TarExtractor::printable($entry), TarExtractor::printable($target)));
                }
                $this->links[] = [$entry, $target];
                $this->header($entry, '2', 0777, 0, $target);
            } elseif ($type === 0040000) {
                $this->header($entry.'/', '5', 0755, 0, '');
                $this->walk($path, $entry, $stat);
            } elseif ($type === 0100000) {
                $this->writeFile($path, $entry, $stat);
            } else {
                throw new ExtractionException(sprintf('Unsafe entry "%s": unsupported file type', TarExtractor::printable($entry)));
            }
        }
        // a directory swapped for a symlink since it was listed would have been read through the link
        $now = $rel === '' ? @stat($dir) : @lstat($dir);
        if ($now === false || !self::isSame($dirStat, $now)) {
            throw self::changed($rel);
        }
    }

    /**
     * Names that only differ by case are one file on Windows and macOS. Only ASCII is folded, like the binary.
     *
     * @param list<string> $names
     */
    private function checkCase(array $names, string $rel): void
    {
        // sorted rather than indexed by name: PHP's array hashing is not randomized
        $folded = [];
        foreach ($names as $name) {
            $folded[] = strtr($name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')."\0".$name;
        }
        sort($folded, \SORT_STRING);
        $previous = null;
        foreach ($folded as $pair) {
            [$key, $name] = explode("\0", $pair, 2);
            if ($previous !== null && $previous[0] === $key) {
                throw new ExtractionException(sprintf(
                    'Unsafe entry "%s": differs only by case from "%s"',
                    TarExtractor::printable($rel === '' ? $name : $rel.'/'.$name),
                    TarExtractor::printable($previous[1])
                ));
            }
            $previous = [$key, $name];
        }
    }

    /**
     * Whether two stat results are the same file of the same type.
     *
     * @param array<int|string, int> $a
     * @param array<int|string, int> $b
     */
    private static function isSame(array $a, array $b): bool
    {
        if (($a['mode'] & 0170000) !== ($b['mode'] & 0170000)) {
            return false;
        }

        // Windows does not give stat() and fstat() the same device and inode on every PHP version
        return Filesystem::isWindows() || ($a['dev'] === $b['dev'] && $a['ino'] === $b['ino']);
    }

    private static function changed(string $rel): ExtractionException
    {
        return new ExtractionException(($rel === '' ? 'The source directory' : $rel).' changed while being archived');
    }

    /**
     * Names extraction accepts everywhere: its Windows rules, and UTF-8 for Windows paths.
     */
    private function checkName(string $rel): void
    {
        $why = null;
        $normalized = $this->rules->normalizeEntry($rel, $why);
        if ($normalized === null) {
            $why = (string) $why;
        } elseif ($normalized !== $rel) {
            $why = 'not a normalized path';
        } elseif (preg_match('//u', $rel) !== 1) {
            $why = 'invalid UTF-8';
        } else {
            return;
        }

        throw new ExtractionException(sprintf('Unsafe entry "%s": %s', TarExtractor::printable($rel), $why));
    }

    /**
     * @param array<int|string, int> $stat from lstat()
     */
    private function writeFile(string $path, string $rel, array $stat): void
    {
        $in = @fopen($path, 'rb');
        if ($in === false) {
            throw new ExtractionException('Cannot open '.$rel.': '.self::lastError());
        }
        try {
            // fopen() follows a symlink the file was swapped for since lstat()
            $opened = fstat($in);
            if ($opened === false || !self::isSame($stat, $opened)) {
                throw self::changed($rel);
            }
            $size = $opened['size'];
            if ($size > self::MAX_SIZE) {
                throw new ExtractionException(sprintf('Unsafe entry "%s": file too large', TarExtractor::printable($rel)));
            }
            $exec = !Filesystem::isWindows() && ($opened['mode'] & 0111) !== 0;
            $this->header($rel, '0', $exec ? 0755 : 0644, $size, '');
            $copied = $size > 0 ? stream_copy_to_stream($in, $this->out, $size) : 0;
            if ($copied === false) {
                throw new ExtractionException('Cannot write '.$rel.': '.self::lastError());
            }
            if ($copied !== $size) {
                throw self::changed($rel);
            }
        } finally {
            fclose($in);
        }
        $this->pad($size, $rel);
    }

    /**
     * The same check extraction makes once the links exist, on the source tree.
     */
    private function checkLinks(string $source): void
    {
        foreach ($this->links as [$rel, $target]) {
            // without symlinks to follow, only check that the target stays inside lexically
            if (Filesystem::isWindows() && !self::staysInsideLexically($rel, $target)) {
                throw self::unsafeLink($rel, $target, 'resolves outside of the source directory');
            }
        }
        if (!Filesystem::isWindows()) {
            $unsafe = $this->rules->findEscapingLink($source, $this->links);
            if ($unsafe !== null) {
                throw self::unsafeLink($unsafe[0], $unsafe[1], $unsafe[2]);
            }
        }
    }

    private static function staysInsideLexically(string $rel, string $target): bool
    {
        $depth = substr_count($rel, '/');
        foreach (explode('/', $target) as $c) {
            if ($c === '' || $c === '.') {
                continue;
            }
            if ($c !== '..') {
                $depth++;
            } elseif ($depth-- === 0) {
                return false;
            }
        }

        return true;
    }

    private static function unsafeLink(string $rel, string $target, string $why): ExtractionException
    {
        return new ExtractionException(sprintf('Unsafe symlink "%s" -> "%s": %s', $rel, $target, $why));
    }

    /**
     * A header, preceded by a pax header when the name or link target does not fit.
     */
    private function header(string $name, string $type, int $mode, int $size, string $link): void
    {
        $pax = '';
        if (\strlen($name) > 100) {
            $pax .= self::paxRecord('path', $name);
        }
        if (\strlen($link) > 100) {
            $pax .= self::paxRecord('linkpath', $link);
        }
        if ($pax !== '') {
            $this->write(self::rawHeader('././@PaxHeader', 'x', 0644, \strlen($pax), '').$pax, $name);
            $this->pad(\strlen($pax), $name);
        }
        $this->write(self::rawHeader(substr($name, 0, 100), $type, $mode, $size, substr($link, 0, 100)), $name);
    }

    private static function rawHeader(string $name, string $type, int $mode, int $size, string $link): string
    {
        $h = str_pad($name, 100, "\0")
            .self::octal($mode, 8).self::octal(0, 8).self::octal(0, 8).self::octal($size, 12).self::octal(0, 12)
            .'        '.$type.str_pad($link, 100, "\0")."ustar\0".'00';
        $h = str_pad($h, 512, "\0");
        $sum = array_sum(array_map('ord', str_split($h)));

        // 6 digits, then the spaces the field was summed with
        return substr_replace($h, str_pad(decoct($sum), 6, '0', \STR_PAD_LEFT), 148, 6);
    }

    /**
     * @param int $width field width, the last byte is NUL
     */
    private static function octal(int $value, int $width): string
    {
        return str_pad(decoct($value), $width - 1, '0', \STR_PAD_LEFT)."\0";
    }

    private static function paxRecord(string $key, string $value): string
    {
        // the length counts its own digits
        $base = \strlen($key) + \strlen($value) + 3;
        $n = $base + 1;
        while (\strlen((string) $n) + $base !== $n) {
            $n++;
        }

        return $n.' '.$key.'='.$value."\n";
    }

    private function pad(int $size, string $rel): void
    {
        $this->write(str_repeat("\0", (512 - $size % 512) % 512), $rel);
    }

    private function write(string $data, string $rel): void
    {
        if ($data !== '' && @fwrite($this->out, $data) !== \strlen($data)) {
            throw new ExtractionException('Cannot write '.$rel.': '.self::lastError());
        }
    }

    private static function lastError(): string
    {
        $e = error_get_last();

        return $e !== null ? preg_replace('{^\w+\(.*?\): }', '', $e['message']) ?? $e['message'] : 'unknown error';
    }
}
