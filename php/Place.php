<?php

declare(strict_types=1);

namespace Trash;

/** Names and paths. Nothing in here asks the node or the database. */
final class Place
{
    public const string FOLDER = '.trash';

    /**
     * The list is made again from the folder names only down to this many folders. The name of a folder can be written by whoever uses
     * the server, and each level is a request to the node.
     */
    public const int DEEPEST = 100;

    /** A path from the server's own root, without a slash in front. '' is the root itself. Joined the way the node does it. */
    public static function clean(string ...$parts): string
    {
        $path = [];
        foreach (explode('/', implode('/', $parts)) as $part) {
            if ($part === '..') {
                array_pop($path);
            } elseif ($part !== '' && $part !== '.') {
                $path[] = $part;
            }
        }

        return implode('/', $path);
    }

    public static function parent(string $path): string
    {
        $cut = strrpos($path, '/');

        return $cut === false ? '' : substr($path, 0, $cut);
    }

    public static function name(string $path): string
    {
        $cut = strrpos($path, '/');

        return $cut === false ? $path : substr($path, $cut + 1);
    }

    public static function join(string ...$parts): string
    {
        return implode('/', array_filter($parts, fn (string $part): bool => $part !== ''));
    }

    public static function inTrash(string $path): bool
    {
        return $path === self::FOLDER || str_starts_with($path, self::FOLDER.'/');
    }

    /**
     * Without paths that lie inside another one of the list, and without doubles.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public static function outermost(array $paths): array
    {
        $all = array_fill_keys($paths, true);

        return array_values(array_map(strval(...), array_filter(array_keys($all), function (int|string $path) use ($all): bool {
            for ($up = self::parent((string) $path); $up !== ''; $up = self::parent($up)) {
                if (isset($all[$up])) {
                    return false;
                }
            }

            return true;
        })));
    }

    /**
     * The name of a folder in the trash: when, how many folders lead to the deleted things, and something random.
     * With it a list can be made again from the files alone.
     */
    public static function batch(int $time, string $parent): string
    {
        return gmdate('Ymd-His', $time).'-'.($parent === '' ? 0 : substr_count($parent, '/') + 1).'-'.bin2hex(random_bytes(4));
    }

    /** @return array{time: int, depth: int}|null */
    public static function readBatch(string $name): ?array
    {
        if (! preg_match('/^(\d{8}-\d{6})-(\d{1,4})-[0-9a-f]{8}$/D', $name, $found)) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('!Ymd-His', $found[1], new \DateTimeZone('UTC'));

        // A moment that does not exist, such as a thirteenth month, is not one the extension wrote.
        return $time === false || $time->format('Ymd-His') !== $found[1] || (int) $found[2] > self::DEEPEST ? null : ['time' => $time->getTimestamp(), 'depth' => (int) $found[2]];
    }

    /**
     * A name that is not taken: "config (restored).yml", then "config (restored 2).yml".
     *
     * @param  array<array-key, mixed>  $taken  the names as keys
     */
    public static function free(string $name, array $taken, bool $directory): string
    {
        if (! isset($taken[$name])) {
            return $name;
        }
        $dot = $directory ? false : strrpos($name, '.');
        [$start, $end] = $dot === false || $dot === 0 ? [$name, ''] : [substr($name, 0, $dot), substr($name, $dot)];
        for ($n = 1; ; $n++) {
            $mark = $n === 1 ? ' (restored)' : " (restored $n)";
            // A name has at most 255 bytes.
            $try = mb_strcut($start, 0, max(1, 255 - strlen($mark.$end)), 'UTF-8').$mark.$end;
            if (! isset($taken[$try])) {
                return $try;
            }
        }
    }

    /**
     * Whether a pattern of the owner fits: `*.log` and `cache` look at the name, `logs/*` at the whole path. Capital letters do not matter.
     *
     * @param  iterable<mixed>  $patterns
     */
    public static function fits(string $path, iterable $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $pattern = trim((string) $pattern);
            $whole = str_contains(rtrim($pattern, '/'), '/');
            $pattern = trim($pattern, '/');
            if ($pattern === '') {
                continue;
            }
            $wanted = '/^'.str_replace(['\*', '\?'], ['.*', '.'], preg_quote($pattern, '/')).'$/isDu';
            if (preg_match($wanted, $whole ? $path : self::name($path))) {
                return true;
            }
        }

        return false;
    }

    /** The list a backup is given so that the trash stays out of it, or null when there is no room for one more line. */
    public static function leaveOut(string $given): ?string
    {
        $line = '/'.self::FOLDER.'/';
        $lines = array_filter(array_map(trim(...), explode("\n", $given)), fn (string $one): bool => $one !== '' && $one[0] !== '#');
        if (in_array($line, $lines, true)) {
            return $given;
        }
        $next = $given === '' ? $line : rtrim($given, "\n")."\n".$line;

        // What the node accepts: 256 lines, 32 KiB, 16 stars in a line.
        return count($lines) >= 256 || strlen($next) > 32 * 1024 || array_any($lines, fn (string $one): bool => substr_count($one, '*') > 16) ? null : $next;
    }
}
