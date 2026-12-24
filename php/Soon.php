<?php

declare(strict_types=1);

namespace Trash;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Tells who deleted something that it goes for good within a day. Only through Zrzur Bot, only to those who asked for it, and at
 * most once in six days for a person and a server: a trash that empties itself is no news. What was kept for less than three days
 * is not announced.
 */
final class Soon
{
    public function tell(): void
    {
        if (! class_exists(\ZrzurBot\Hand::class)) {
            return;
        }
        $days = Rules::days();
        $now = now()->utc()->toImmutable();
        $rows = Item::query()->whereNull('removing_at')->whereNotNull('user_id')
            ->where(function ($query) use ($days, $now): void {
                // Either the days of the panel or those of a plan run out within the next 24 hours.
                $query->whereBetween('until', [$now->format('Y-m-d H:i:s'), $now->addDay()->format('Y-m-d H:i:s')]);
                if ($days > 0) {
                    $query->orWhereBetween('binned_at', [$now->subDays($days)->format('Y-m-d H:i:s'), $now->subDays($days)->addDay()->format('Y-m-d H:i:s')]);
                }
            })->orderBy('id')->limit(2000)->get();
        $rows->filter(function (Item $item) use ($days, $now): bool {
            $ends = array_filter([$days > 0 ? $item->binned_at->addDays($days) : null, $item->until]);
            $end = $ends === [] ? null : min($ends);

            return $end !== null && $end > $now && $end <= $now->addDay() && $item->binned_at->diffInHours($end) >= 72;
        })->groupBy(fn (Item $item): string => "$item->server_id:$item->user_id")->each(function ($items, string $who): void {
            if (! Cache::add("trash:soon:$who", true, now()->addDays(6))) {
                return;
            }
            $server = Server::query()->find($items->first()->server_id);
            $user = User::query()->find($items->first()->user_id);
            // Only who may still open the trash of that server, and only where things can be brought back.
            if ($server instanceof Server && $user instanceof User && Rules::covers($server) && $user->can('ext.trash.view', $server) && $user->can('file.read', $server)) {
                Zrzur::person($user, 'removing_soon', ['server' => $server->name, 'count' => $items->count()], url("/server/$server->uuidShort/trash"));
            }
        });
    }
}
