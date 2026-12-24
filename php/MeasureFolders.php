<?php

declare(strict_types=1);

namespace Trash;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Adds up the files of deleted folders. The node cannot say how big a folder is, so every folder in it is looked at, in steps. */
final class MeasureFolders implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds per step, well under the 60 a job may take. */
    private const int STEP = 30;

    /** A folder with more folders in it than this is not counted to the end. */
    private const int FOLDERS = 5000;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $server)
    {
        $this->onQueue('low');
    }

    public function uniqueId(): string
    {
        return (string) $this->server;
    }

    public function handle(): void
    {
        $server = Server::query()->find($this->server);
        $lock = Cache::lock("trash:measure:$this->server", 60);
        if (! $server instanceof Server || ! $lock->get()) {
            return;
        }
        try {
            $end = time() + self::STEP;
            while (time() < $end && ($item = $this->next()) instanceof Item) {
                $this->measure($server, $item, $end);
            }
        } catch (DaemonConnectionException) {
            // The node is away. The schedule starts this again.
            return;
        } finally {
            $lock->release();
        }
        if ($this->next() instanceof Item) {
            self::dispatch($this->server);
        }
    }

    private function next(): ?Item
    {
        return Item::query()->where('server_id', $this->server)->where('directory', true)->whereNull('size')->whereNull('removing_at')->orderByDesc('id')->first();
    }

    private function measure(Server $server, Item $item, int $end): void
    {
        $key = "trash:count:$item->id";
        $state = Cache::get($key) ?? ['left' => [''], 'size' => 0, 'seen' => 0];
        // A worker that dies runs no catch: the try is counted before the work, so that this thing does not kill it again and again.
        $tried = "trash:tried:$item->id";
        Cache::add($tried, 0, 86400);
        if (Cache::increment($tried) > 3) {
            $item->update(['size' => $state['size'], 'more' => true]);

            return;
        }
        while ($state['left'] !== [] && $state['seen'] < self::FOLDERS) {
            if (time() >= $end) {
                Cache::put($key, $state, 3600);
                Cache::forget($tried);

                return;
            }
            $folder = array_pop($state['left']);
            $state['seen']++;
            try {
                Listing::each($server, '/'.Place::join($item->place(), $folder), function (array $file) use (&$state, $folder): void {
                    if ($file['directory'] ?? false) {
                        $state['left'][] = Place::join($folder, $file['name']);
                    } else {
                        $state['size'] += (int) ($file['size'] ?? 0);
                    }
                });
            } catch (DaemonConnectionException $problem) {
                if ($problem->getStatusCode() === 504) {
                    // The node is away: that was no try.
                    Cache::forget($tried);
                    throw $problem;
                }
                // Gone or not readable: it counts for nothing.
            } catch (HttpException) {
                // Too many in one folder to be listed: the sum is "at least".
                $state['more'] = true;
            }
        }
        Cache::forget($key);
        Cache::forget($tried);
        $item->update(['size' => $state['size'], 'more' => $state['left'] !== [] || ($state['more'] ?? false)]);
    }
}
