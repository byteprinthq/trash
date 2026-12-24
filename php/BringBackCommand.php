<?php

declare(strict_types=1);

namespace Trash;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

final class BringBackCommand extends Command
{
    protected $signature = 'trash:bring-back {--server= : Only this server (its id or the short id from its address)}';

    protected $description = 'Puts everything from the trash back to where it was. Without --server it also switches the trash off, ready to be removed';

    public function handle(Bin $bin): int
    {
        $one = $this->option('server');
        $servers = Server::query()->with('node')->when($one !== null, fn ($query) => $query->where(fn ($query) => $query->where('id', ctype_digit($one) ? (int) $one : 0)->orWhere('uuidShort', $one)));
        if ($one !== null && ! $servers->clone()->exists()) {
            $this->error("There is no server $one.");

            return self::FAILURE;
        }
        if ($one === null) {
            if (! $this->confirm('Switch the trash off and bring back everything on every server?', ! $this->input->isInteractive())) {
                return self::FAILURE;
            }
            Extensions::settings('trash')->set('on', false);
        }
        $left = 0;
        foreach ($servers->lazyById(100) as $server) {
            try {
                if (! $bin->look($server)) {
                    throw new \RuntimeException('the node does not answer');
                }
                $back = 0;
                Item::query()->where('server_id', $server->id)->whereNull('removing_at')->chunkById(200, function (Collection $some) use ($bin, $server, &$back, &$left): void {
                    $done = $bin->restore($server, $some, 'both', null);
                    $back += count($done['back']);
                    foreach ($done['failed'] as $file) {
                        $this->warn("$server->name: {$file['name']} stays in the trash ({$file['why']})");
                        $left++;
                    }
                });
                if ($one === null && ! $bin->dissolve($server)) {
                    $this->warn("$server->name: the folder .trash still holds something and stays");
                    $left++;
                }
                if ($back > 0) {
                    $this->line("$server->name: $back brought back");
                }
            } catch (\Throwable $problem) {
                $this->warn("$server->name: {$problem->getMessage()}");
                $left++;
            }
        }
        $this->info($left === 0 ? ($one === null ? 'Done, nothing is left in any trash.' : 'Done, its trash is empty.') : "Done, $left to look at. Run it again when the node is back.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }
}
