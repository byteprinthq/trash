<?php

declare(strict_types=1);

namespace Trash;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Throwable;

final class CleanCommand extends Command
{
    protected $signature = 'trash:clean';

    protected $description = 'Removes for good what has been in the trash of a server for too long or does not fit any more';

    /** Seconds a node that did not answer is left alone. Longer than the time between two turns. */
    private const int AWAY = 1800;

    private float $end = 0;

    /** Asked by the scheduler before every run: with every trash empty there is nothing to do. */
    public static function waits(): bool
    {
        try {
            return Item::query()->exists();
        } catch (Throwable) {
            // The tables are not there yet, or not any more.
            return false;
        }
    }

    public function handle(Bin $bin): int
    {
        $this->info($this->clean($bin, 240).' removed');

        return self::SUCCESS;
    }

    /** What does not fit into the seconds of this run is done by the next one. */
    public function clean(Bin $bin, int $seconds): int
    {
        $this->end = microtime(true) + $seconds;

        return $bin->until($this->end, fn (): int => $this->rounds($bin));
    }

    private function rounds(Bin $bin): int
    {
        $gone = 0;
        $this->each('items', Item::query()->distinct()->orderBy('server_id')->pluck('server_id'), function (Server $server) use ($bin, &$gone): void {
            if (Item::query()->where('server_id', $server->id)->whereNull('size')->whereNull('removing_at')->exists()) {
                MeasureFolders::dispatch($server->id);
            }
            $gone += $bin->remove($server, $bin->due($server), 'trash:clean');
        });
        // Once an hour the list is compared with the folder, on every server: somebody may have moved things by hand, or a backup came back.
        $this->each('look', Server::query()->orderBy('id')->pluck('id'), function (Server $server) use ($bin): void {
            if (! Cache::add("trash:looked:$server->id", true, 3500)) {
                return;
            }
            $done = false;
            try {
                $done = $bin->look($server);
                if (! $done) {
                    $this->away($server->node_id);
                }
            } finally {
                // Not looked to the end: again in the next round, not only in an hour.
                if (! $done) {
                    Cache::forget("trash:looked:$server->id");
                }
            }
        });
        rescue(fn () => (new Soon)->tell());

        return $gone;
    }

    /** The turn ends with the first node that does not answer: the wait for it has used up enough. */
    private function away(int $node): void
    {
        Cache::put("trash:away:$node", true, self::AWAY);
        $this->end = 0;
    }

    /**
     * @param  Collection<int, int>  $ids
     * @param  Closure(Server): void  $work
     */
    private function each(string $round, Collection $ids, Closure $work): void
    {
        // Goes on behind the server where the last run had to stop, so that the last ones get their turn too.
        $last = (int) Cache::get("trash:at:$round", 0);
        [$later, $before] = $ids->partition(fn (int $id): bool => $id > $last);
        foreach ($later->concat($before) as $id) {
            if (microtime(true) >= $this->end) {
                return;
            }
            Cache::put("trash:at:$round", $id, 86400);
            $server = Server::query()->with('node')->find($id);
            // Nothing is touched while the server is being installed, moved or filled from a backup.
            if (! $server instanceof Server || Cache::has("trash:away:$server->node_id") || $server->transfer !== null || ! in_array($server->status, [null, Server::STATUS_SUSPENDED], true)) {
                continue;
            }
            try {
                $work($server);
            } catch (OutOfTime) {
                return;
            } catch (\Throwable $problem) {
                if ($problem instanceof DaemonConnectionException && $problem->getStatusCode() === 504) {
                    $this->away($server->node_id);
                }
                // Run by the queue there is nobody to read it: then it goes to the panel's log.
                $this->output ? $this->warn("$server->name: {$problem->getMessage()}") : report($problem);
            }
        }
    }
}
