<?php

declare(strict_types=1);

namespace Trash;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\FilesClient;

/**
 * The trash of a server: the folder .trash/<batch>/<old path> on the node and a list of it here.
 * Putting something in and taking it out is a rename inside the volume, so it costs neither time nor space.
 */
final class Bin
{
    /** Names per request to the node. */
    private const int SOME = 500;

    /** Folders younger than this are not taken for forgotten ones: their list may still be in the making. */
    private const int SETTLED = 600;

    /** After this moment nothing new is asked of a node. Null: as long as it takes. */
    private ?float $deadline = null;

    /**
     * Does the work with a deadline: looking and removing then stop before the next request to a node.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function until(float $deadline, Closure $work): mixed
    {
        $before = $this->deadline;
        $this->deadline = $deadline;
        try {
            return $work();
        } finally {
            $this->deadline = $before;
        }
    }

    private function late(): bool
    {
        return $this->deadline !== null && microtime(true) >= $this->deadline;
    }

    /**
     * @param  list<string>  $paths  clean paths outside the trash
     * @param  int  $largest  files of more bytes than this are not kept; they come back with those that were not found. 0: every size
     * @return array{batches: list<string>, kept: int, unseen: list<string>}
     */
    public function put(Server $server, array $paths, ?Authenticatable $user, int $largest = 0): array
    {
        $files = $this->files($server);
        $done = ['batches' => [], 'kept' => 0, 'unseen' => []];
        foreach (collect(Place::outermost($paths))->groupBy(Place::parent(...), true) as $parent => $group) {
            $parent = (string) $parent;
            $here = $this->names($server, $parent) ?? [];
            [$found, $unseen] = $group->partition(fn (string $path): bool => isset($here[Place::name($path)])
                && ($largest === 0 || $here[Place::name($path)]['directory'] || $here[Place::name($path)]['size'] <= $largest));
            $done['unseen'] = [...$done['unseen'], ...$unseen->values()->all()];
            if ($found->isEmpty()) {
                continue;
            }
            $now = time();
            $batch = Place::batch($now, $parent);
            $folder = Place::join(Place::FOLDER, $batch, $parent);
            $this->explain($server, $files);
            $files->createDirectory($folder, '/');
            $problem = null;
            try {
                foreach ($found->chunk(self::SOME) as $some) {
                    $files->renameFiles('/', $some->map(fn (string $path): array => ['from' => $path, 'to' => Place::join(Place::FOLDER, $batch, $path)])->values()->all());
                }
            } catch (DaemonConnectionException $problem) {
                // Some may have moved before it went wrong. What did is written down below.
            }
            // The node says nothing about a file it did not find, so look at what really arrived.
            $arrived = $this->names($server, $folder) ?? [];
            // What the plan says now stays with the thing: a plan that is shortened later takes nothing away from what lies here already.
            $days = Rules::planDays($server);
            $plan = ['until' => $days > 0 ? gmdate('Y-m-d H:i:s', $now + $days * 86400) : null, 'plan_room' => Rules::planRoom($server)];
            $rows = $found->map(fn (string $path): string => Place::name($path))->filter(fn (string $name): bool => isset($arrived[$name]))->map(fn (string $name): array => [
                'server_id' => $server->id, 'batch' => $batch, 'path' => Place::join($parent, $name), 'name' => $name, 'directory' => $arrived[$name]['directory'],
                'size' => $arrived[$name]['directory'] ? null : $arrived[$name]['size'], 'user_id' => $user?->getAuthIdentifier(), 'binned_at' => gmdate('Y-m-d H:i:s', $now),
            ] + $plan)->values();
            $rows->chunk(self::SOME)->each(fn (Collection $some) => Item::query()->insert($some->values()->all()));
            if ($rows->isEmpty()) {
                rescue(fn () => $files->deleteFiles('/', [Place::FOLDER.'/'.$batch]), report: false);
            } else {
                $done['batches'][] = $batch;
                $done['kept'] += $rows->count();
                Activity::event('server:file.delete')->subject($server)->property(['directory' => '/'.($parent === '' ? '' : $parent.'/'), 'files' => $rows->pluck('name')->all(), 'trash' => true])->log();
                if ($rows->contains('directory', true)) {
                    MeasureFolders::dispatch($server->id);
                }
            }
            if ($problem !== null) {
                throw $problem;
            }
        }

        return $done;
    }

    /**
     * Brings things back. With $exists = 'ask' nothing moves while something with the same name stands in the way; 'replace' puts what stands
     * there into the trash, 'both' gives what comes back another name.
     *
     * @param  Collection<int, Item>  $items
     * @param  'ask'|'replace'|'both'  $exists
     * @return array{back: list<string>, conflicts: list<Item>, failed: list<array{name: string, why: string}>}
     */
    public function restore(Server $server, Collection $items, string $exists, ?Authenticatable $user): array
    {
        return $this->alone($server, function () use ($server, $items, $exists, $user): array {
            $files = $this->files($server);
            $done = ['back' => [], 'conflicts' => [], 'failed' => []];
            // Oldest first: when two versions of one file come back and replace each other, the newest one stays.
            $groups = $items->sortBy([['binned_at', 'asc'], ['id', 'asc']])->groupBy(fn (Item $item): string => Place::parent($item->path));
            $there = [];
            foreach ($groups as $parent => $group) {
                $there[$parent] = $this->names($server, (string) $parent, false);
                $taken = $there[$parent] ?? [];
                foreach ($group as $item) {
                    if (isset($taken[$item->name])) {
                        $done['conflicts'][] = $item;
                    }
                    $taken[$item->name] = true;
                }
            }
            if ($exists === 'ask' && $done['conflicts'] !== []) {
                return $done;
            }
            $done['conflicts'] = [];
            foreach ($groups as $parent => $group) {
                $this->bringBack($server, $files, (string) $parent, $group, $there[$parent], $exists, $user, $done);
            }
            $this->sweep($server, $files, $items->pluck('batch')->unique()->values()->all());
            if ($done['back'] !== []) {
                Activity::event('trash:restore')->subject($server)->description(self::say('restored', $done['back']))->property(['files' => array_slice($done['back'], 0, 100), 'total' => count($done['back'])])->log();
            }

            return $done;
        });
    }

    /**
     * @param  Collection<int, Item>  $group
     * @param  array<array-key, array{directory: bool, size: int}>|null  $there
     * @param  array{back: list<string>, conflicts: list<Item>, failed: list<array{name: string, why: string}>}  $done
     */
    private function bringBack(Server $server, FilesClient $files, string $parent, Collection $group, ?array $there, string $exists, ?Authenticatable $user, array &$done): void
    {
        if ($there === null) {
            try {
                $files->createDirectory($parent, '/');
            } catch (DaemonConnectionException $problem) {
                foreach ($group as $item) {
                    $done['failed'][] = ['name' => $item->name, 'why' => $problem->getStatusCode() === 504 ? 'offline' : 'folder'];
                }

                return;
            }
        }
        $taken = $there ?? [];
        // Doubles go one after the other, everything else in one request.
        foreach ($this->rounds($group) as $round) {
            $moves = [];
            foreach ($round as $item) {
                $name = $item->name;
                if (isset($taken[$name]) && $exists === 'replace') {
                    $this->put($server, [Place::join($parent, $name)], $user);
                } elseif (isset($taken[$name])) {
                    $name = Place::free($name, $taken, $item->directory);
                }
                $taken[$name] = true;
                $moves[] = [$item, $name];
            }
            foreach (array_chunk($moves, self::SOME) as $some) {
                $problem = null;
                try {
                    $files->renameFiles('/', array_map(fn (array $move): array => ['from' => $move[0]->place(), 'to' => Place::join($parent, $move[1])], $some));
                } catch (DaemonConnectionException $problem) {
                }
                $left = [];
                foreach ($some as [$item, $name]) {
                    $left[$item->batch] ??= $this->names($server, Place::parent($item->place())) ?? [];
                    if (isset($left[$item->batch][$item->name])) {
                        $done['failed'][] = ['name' => $item->name, 'why' => 'refused'];

                        continue;
                    }
                    $here ??= $this->names($server, $parent) ?? [];
                    if (isset($here[$name])) {
                        $done['back'][] = '/'.Place::join($parent, $name);
                    } else {
                        // Neither here nor there: somebody took it out of the folder over SFTP.
                        $done['failed'][] = ['name' => $item->name, 'why' => 'gone'];
                    }
                    $item->delete();
                }
                unset($here);
            }
        }
    }

    /**
     * @param  Collection<int, Item>  $group
     * @return list<list<Item>>
     */
    private function rounds(Collection $group): array
    {
        $rounds = $seen = [];
        foreach ($group as $item) {
            $rounds[$seen[$item->name] = ($seen[$item->name] ?? -1) + 1][] = $item;
        }

        return $rounds;
    }

    /**
     * Deletes for good. Returns how many are gone; a very large folder may take the node longer than it is asked to answer, the rest is then
     * finished in the background.
     *
     * @param  iterable<Collection<int, Item>>  $parts  each is asked for when the one before it is done, so a trash of any size fits
     */
    public function remove(Server $server, iterable $parts, string $event = 'trash:remove'): int
    {
        return $this->alone($server, function () use ($server, $parts, $event): int {
            $files = $this->files($server);
            $gone = $asked = 0;
            $names = [];
            $whole = false;
            try {
                foreach ($parts as $items) {
                    if ($this->late()) {
                        break;
                    }
                    if ($items->isNotEmpty()) {
                        $names = [...$names, ...$items->take(100 - count($names))->map(fn (Item $item): string => '/'.$item->path)->values()->all()];
                        $asked += $items->count();
                        $gone += $this->removeSome($server, $files, $items);
                    }
                }
                $whole = true;
            } finally {
                // Also when the node went away halfway: what is gone by then is written down.
                if ($gone > 0 || ($whole && $asked > 0)) {
                    Activity::event($event)->subject($server)->description(self::say($event === 'trash:clean' ? 'cleaned' : 'removed', $names, $whole ? $asked : $gone))->property(['files' => $names, 'total' => $whole ? $asked : $gone])->log();
                }
            }

            return $gone;
        });
    }

    /** @param Collection<int, Item> $items */
    private function removeSome(Server $server, FilesClient $files, Collection $items): int
    {
        $gone = 0;
        $ids = $items->pluck('id');
        $mark = fn (?\DateTimeInterface $when) => $ids->chunk(self::SOME)->each(fn (Collection $some) => Item::query()->whereIn('id', $some)->update(['removing_at' => $when]));
        $mark(now());
        $staying = Item::query()->where('server_id', $server->id)->whereNull('removing_at')->whereIn('batch', $items->pluck('batch')->unique())->pluck('batch')->flip();
        $where = $items->groupBy(fn (Item $item): string => $staying->has($item->batch) ? $item->place() : Place::FOLDER.'/'.$item->batch);
        foreach ($where->chunk(100) as $some) {
            // What is marked and not reached now is the first thing the next turn takes.
            if ($this->late()) {
                break;
            }
            $here = $some->flatten(1)->pluck('id');
            try {
                $files->deleteFiles('/', $some->keys()->map(strval(...))->all());
            } catch (DaemonConnectionException $problem) {
                if ($problem->getStatusCode() === 504 && ($this->late() || $this->answers($server))) {
                    // Still at it. The schedule asks again and strikes them off the list.
                    continue;
                }
                $mark(null);
                throw $problem;
            }
            $here->chunk(self::SOME)->each(fn (Collection $some) => Item::query()->whereIn('id', $some)->delete());
            $gone += $here->count();
        }

        return $gone;
    }

    /**
     * Everything in the trash, in parts. What a part held is gone or marked before the next one is asked for.
     *
     * @return \Generator<int, Collection<int, Item>>
     */
    public function all(Server $server): \Generator
    {
        while (($items = $this->waiting($server)->limit(self::SOME)->get())->isNotEmpty()) {
            yield $items;
        }
    }

    /** @return Builder<Item> oldest first */
    private function waiting(Server $server): Builder
    {
        return Item::query()->where('server_id', $server->id)->whereNull('removing_at')->orderBy('binned_at')->orderBy('id');
    }

    /**
     * Makes the list fit the folder: forgets what somebody took out over SFTP or a restored backup swept away, and takes in what the list
     * does not know, for example after the extension was away. False when the node does not answer.
     */
    public function look(Server $server): bool
    {
        $files = $this->files($server);
        $known = Item::query()->where('server_id', $server->id)->distinct()->pluck('batch');
        try {
            $there = $this->names($server, Place::FOLDER, false) ?? [];
        } catch (DaemonConnectionException) {
            return false;
        }
        $known->reject(fn (string $batch): bool => isset($there[$batch]))->chunk(self::SOME)->each(fn (Collection $some) => Item::query()->where('server_id', $server->id)->whereIn('batch', $some)->delete());

        $listed = $known->flip();
        $new = array_filter(array_keys($there), function (int|string $name) use ($listed, $there): bool {
            $batch = Place::readBatch((string) $name);

            return $batch !== null && $there[$name]['directory'] && ! $listed->has($name) && $batch['time'] < time() - self::SETTLED;
        });
        // Two people who open the page at once must not take a folder in twice.
        if ($new !== [] && Cache::add("trash:look:$server->id", true, 30)) {
            try {
                foreach (array_slice($new, 0, 50) as $batch) {
                    try {
                        $this->takeIn($server, $files, (string) $batch);
                    } catch (OutOfTime $late) {
                        throw $late;
                    } catch (DaemonConnectionException $problem) {
                        if ($problem->getStatusCode() === 504) {
                            return false;
                        }
                    } catch (\Throwable) {
                        // This one folder cannot be taken in; the others still can.
                    }
                }
            } catch (OutOfTime $late) {
                Cache::forget("trash:look:$server->id");
                throw $late;
            }
        }

        return true;
    }

    private function takeIn(Server $server, FilesClient $files, string $batch): void
    {
        ['time' => $time, 'depth' => $depth] = Place::readBatch($batch) ?? throw new \LogicException('Not a folder of the trash.');
        $parent = '';
        for ($step = 0; $step < $depth; $step++) {
            $inside = $this->names($server, Place::join(Place::FOLDER, $batch, $parent)) ?? [];
            if (count($inside) !== 1) {
                // Nothing in it any more, or somebody changed it by hand.
                $this->sweep($server, $files, [$batch]);

                return;
            }
            $parent = Place::join($parent, (string) array_key_first($inside));
        }
        $rows = [];
        foreach ($this->names($server, Place::join(Place::FOLDER, $batch, $parent)) ?? [] as $name => $file) {
            $rows[] = ['server_id' => $server->id, 'batch' => $batch, 'path' => Place::join($parent, (string) $name), 'name' => (string) $name, 'directory' => $file['directory'], 'size' => $file['directory'] ? null : $file['size'], 'user_id' => null, 'binned_at' => gmdate('Y-m-d H:i:s', $time)];
        }
        if ($rows === []) {
            $this->sweep($server, $files, [$batch]);
        }
        foreach (array_chunk($rows, self::SOME) as $some) {
            Item::query()->insert($some);
        }
        if (array_any($rows, fn (array $row): bool => $row['directory'])) {
            MeasureFolders::dispatch($server->id);
        }
        if ($rows !== []) {
            $names = array_map(fn (array $row): string => '/'.$row['path'], $rows);
            Activity::event('trash:found')->subject($server)->description(self::say('found', $names))->property(['files' => array_slice($names, 0, 100), 'total' => count($names)])->log();
        }
    }

    /**
     * What is due: too old, or over the limit of this server. The limit never takes what was deleted within the last hour,
     * so that a slip can always be undone.
     *
     * @return \Generator<int, Collection<int, Item>>
     */
    public function due(Server $server): \Generator
    {
        // Begun earlier and not finished.
        for ($last = 0; ($items = Item::query()->where('server_id', $server->id)->whereNotNull('removing_at')->where('id', '>', $last)->orderBy('id')->limit(self::SOME)->get())->isNotEmpty();) {
            $last = $items->last()->id;
            yield $items;
        }
        // Those whose plan gave them less time, whatever lies before them.
        for ($last = 0; ($items = Item::query()->where('server_id', $server->id)->whereNull('removing_at')->where('until', '<', now()->utc()->format('Y-m-d H:i:s'))->where('id', '>', $last)->orderBy('id')->limit(self::SOME)->get())->isNotEmpty();) {
            $last = $items->last()->id;
            yield $items;
        }
        $old = Rules::days() > 0 ? now()->subDays(Rules::days()) : null;
        $young = now()->subHour();
        // A smaller room of a plan counts from the next thing that is deleted: the newest one remembers the room of its moment.
        $then = (int) Item::query()->where('server_id', $server->id)->whereNull('removing_at')->orderByDesc('binned_at')->orderByDesc('id')->value('plan_room');
        $now = Rules::planRoom($server);
        $room = Rules::room($server, $now === 0 || $then === 0 ? 0 : max($now, $then));
        $size = (int) $this->waiting($server)->sum('size');
        $most = max(0, (int) Rules::get('count'));
        $count = $this->waiting($server)->count();
        do {
            $items = $this->waiting($server)->limit(self::SOME)->get();
            // Oldest first: where one may stay, all after it may.
            $due = $items->takeWhile(function (Item $item) use (&$size, &$count, $room, $most, $old, $young): bool {
                $due = ($old !== null && $item->binned_at < $old) || (($room !== null && $size > $room || $most > 0 && $count > $most) && $item->binned_at < $young);
                $size -= $due ? (int) $item->size : 0;
                $count -= $due ? 1 : 0;

                return $due;
            });
            if ($due->isNotEmpty()) {
                yield $due;
            }
        } while ($due->count() === self::SOME);
    }

    /**
     * Empty folders that are left when everything in them went back.
     *
     * @param  list<string>  $batches
     */
    private function sweep(Server $server, FilesClient $files, array $batches): void
    {
        $used = Item::query()->where('server_id', $server->id)->whereIn('batch', $batches)->pluck('batch')->flip();
        $empty = array_values(array_filter($batches, fn (string $batch): bool => ! $used->has($batch) && $this->isEmpty($server, Place::FOLDER.'/'.$batch)));
        if ($empty !== [] && ! $this->late()) {
            rescue(fn () => $files->deleteFiles('/', array_map(fn (string $batch): string => Place::FOLDER.'/'.$batch, $empty)), report: false);
        }
    }

    /** Only folders in it, one in another. A single file somewhere, and it stays. */
    private function isEmpty(Server $server, string $folder): bool
    {
        for ($step = 0; $step < 100; $step++) {
            $inside = rescue(fn () => $this->names($server, $folder), false, false);
            if ($inside === null || $inside === []) {
                return true;
            }
            if ($inside === false || count($inside) !== 1 || ! reset($inside)['directory']) {
                return false;
            }
            $folder .= '/'.array_key_first($inside);
        }

        return false;
    }

    /** Takes the whole folder away. Only when nothing is listed any more and nothing can come in. */
    public function dissolve(Server $server): bool
    {
        $files = $this->files($server);
        $there = $this->names($server, Place::FOLDER, false);
        if ($there === null) {
            return true;
        }
        unset($there['READ-ME.txt']);
        if ($there !== [] || Item::query()->where('server_id', $server->id)->exists()) {
            return false;
        }
        $files->deleteFiles('/', [Place::FOLDER]);

        return true;
    }

    /** A word for whoever finds the folder over SFTP, or after the extension is gone. */
    private function explain(Server $server, FilesClient $files): void
    {
        if (Item::query()->where('server_id', $server->id)->exists()) {
            return;
        }
        rescue(fn () => $files->putContent('/'.Place::FOLDER.'/READ-ME.txt', (string) trans('ext-trash::ui.read_me')."\n"), report: false);
    }

    /**
     * What is in a folder by name, null when there is no such folder. The node writes an error into its log when it is asked for one that is
     * not there. So where that is likely ($sure is false), the way down to it is looked at first.
     *
     * @return array<array-key, array{directory: bool, size: int}>|null
     */
    private function names(Server $server, string $folder, bool $sure = true): ?array
    {
        if ($this->late()) {
            throw new OutOfTime;
        }
        if (! $sure && $folder !== '' && ! ($this->names($server, Place::parent($folder), false)[Place::name($folder)]['directory'] ?? false)) {
            return null;
        }
        try {
            $list = [];
            Listing::each($server, '/'.$folder, function (array $file) use (&$list): void {
                $list[$file['name']] = ['directory' => (bool) ($file['directory'] ?? false), 'size' => (int) ($file['size'] ?? 0)];
            });

            return $list;
        } catch (DaemonConnectionException $problem) {
            if ($problem->getStatusCode() === 404) {
                return null;
            }
            // The node also answers 500 when there is no such folder. The folder above knows better.
            if ($problem->getStatusCode() === 504 || $folder === '') {
                throw $problem;
            }
            $above = $this->names($server, Place::parent($folder));

            return $above === null || ! ($above[Place::name($folder)]['directory'] ?? false) ? null : throw $problem;
        }
    }

    /** Whether a thing on the list really lies in the trash. */
    public function has(Server $server, Item $item): bool
    {
        return isset(($this->names($server, Place::parent($item->place())) ?? [])[$item->name]);
    }

    /** Whether the node of this server is there. */
    public function answers(Server $server): bool
    {
        return rescue(function () use ($server): bool {
            $this->names($server, '');

            return true;
        }, false, false);
    }

    private function files(Server $server): FilesClient
    {
        return Daemon::server($server)->files();
    }

    /**
     * Taking out, deleting and looking never run at the same time on one server.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function alone(Server $server, Closure $work): mixed
    {
        /** @var Lock $lock */
        $lock = Cache::lock("trash:$server->id", 150);
        abort_unless($lock->get() || rescue(fn (): bool => (bool) $lock->block(8), false, false), 409, (string) trans('ext-trash::ui.busy', [], request()->user()?->language));
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /** @param list<string> $names  the first of them are enough when $count is given */
    private static function say(string $what, array $names, ?int $count = null): string
    {
        $count ??= count($names);

        return $count === 1 ? (string) trans("ext-trash::ui.log_{$what}_name", ['name' => $names[0]]) : (string) trans("ext-trash::ui.log_{$what}", ['count' => $count]);
    }
}
