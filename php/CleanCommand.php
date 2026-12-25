<?php

declare(strict_types=1);

namespace Trash;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Throwable;

final class CleanCommand extends Command
{
    protected $signature = 'trash:clean';

    protected $description = 'Removes for good what has been in the trash of a server for too long or does not fit any more';

    private int $end = 0;

    /** @var array<int, true> nodes that do not answer */
    private array $away = [];

    /** Asked by the scheduler before it starts anything. With every trash empty it is enough to compare the folders once an hour. */
    public static function waits(): bool
    {
        try {
            return Item::query()->exists() || (now()->minute === 0 && Server::query()->exists());
        } catch (Throwable) {
            // The tables are not there yet, or not any more.
            return false;
        }
    }

    public function handle(Bin $bin): int
    {
        $this->end = time() + 240;
        $gone = 0;
        $this->each(Item::query()->distinct()->orderBy('server_id')->pluck('server_id'), function (Server $server) use ($bin, &$gone): void {
            if (Item::query()->where('server_id', $server->id)->whereNull('size')->whereNull('removing_at')->exists()) {
                MeasureFolders::dispatch($server->id);
            }
            $gone += $bin->remove($server, $bin->due($server), 'trash:clean');
        });
        // Once an hour the list is compared with the folder, on every server: somebody may have moved things by hand, or a backup came back.
        $this->each(Server::query()->orderBy('id')->pluck('id'), function (Server $server) use ($bin): void {
            if (Cache::add("trash:looked:$server->id", true, 3500) && ! $bin->look($server)) {
                Cache::forget("trash:looked:$server->id");
                $this->away[$server->node_id] = true;
            }
        });
        rescue(fn () => (new Soon)->tell());
        $this->info("$gone removed");

        return self::SUCCESS;
    }

    /**
     * @param  iterable<int, int>  $ids
     * @param  Closure(Server): void  $work
     */
    private function each(iterable $ids, Closure $work): void
    {
        foreach ($ids as $id) {
            if (time() > $this->end) {
                return;
            }
            $server = Server::query()->with('node')->find($id);
            // Nothing is touched while the server is being installed, moved or filled from a backup.
            if (! $server instanceof Server || isset($this->away[$server->node_id]) || $server->transfer !== null || ! in_array($server->status, [null, Server::STATUS_SUSPENDED], true)) {
                continue;
            }
            try {
                $work($server);
            } catch (\Throwable $problem) {
                if ($problem instanceof DaemonConnectionException && $problem->getStatusCode() === 504) {
                    $this->away[$server->node_id] = true;
                }
                $this->warn("$server->name: {$problem->getMessage()}");
            }
        }
    }
}
