<?php

// With Plans: closed means a deletion is the panel's own again; days and room.
// docker cp . <panel>:/tmp/wire-trash && docker exec <panel> php /tmp/wire-trash/tests/plans.php
declare(strict_types=1);

use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Models\Server;
use Trash\Bin;
use Trash\Choice;
use Trash\DeletesIntoTrash;
use Trash\Item;
use Trash\Rules;

require __DIR__.'/stand.php';
$tables();
$begin();
$server->setAttribute('disk', 0);
$days = Rules::days();
$covered = Rules::covers($server);
$room = Rules::room($server);

$is('without: covered', true, $covered);
$is('without: days of the panel', $days, Rules::daysFor($server));
$plans();
$is('defaults change nothing', [$covered, $days, $room], [Rules::covers($server), Rules::daysFor($server), Rules::room($server)]);

$limit([], false);
$is('closed: not covered', false, Rules::covers($server));
$inner = new class implements DeletesFiles
{
    public array $gone = [];

    public function delete(Server $server, ?string $root, array $files): void
    {
        $this->gone = $files;
    }
};
$choice = new Choice;
(new DeletesIntoTrash($inner, app(Bin::class), $choice))->delete($server, '/', ['world.dat']);
$is('closed: the panel deletes for good', ['world.dat'], $inner->gone);
$is('closed: nothing is said to be kept', [0, 1], [$choice->kept, $choice->gone]);

$limit(['days' => 3, 'size' => 1]);
$is('days of the plan', 3, Rules::daysFor($server));
$is('room of the plan', 1024 * 1024, Rules::room($server));

$item = fn (string $name, int $hours, ?string $until, ?int $plan) => Item::query()->create(['server_id' => $server->id, 'batch' => "t-$name", 'path' => $name, 'name' => $name, 'directory' => false,
    'size' => 5 * 1024 * 1024, 'binned_at' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'until' => $until, 'plan_room' => $plan]);
$due = fn (): array => collect(iterator_to_array(app(Bin::class)->due($server), false))->flatten(1)->pluck('name')->all();
Item::query()->where('server_id', $server->id)->delete();
$old = $item('before-the-plan', 5, null, 0);
$is('a smaller room takes nothing by itself', [], $due());
$item('deleted-after', 2, null, 1024 * 1024);
$is('with the next deletion the room counts', ['before-the-plan', 'deleted-after'], $due());
Item::query()->where('server_id', $server->id)->delete();
$limit(['days' => 30]);
$item('keeps-its-days', 48, gmdate('Y-m-d H:i:s', time() + 3600), 0);
$item('past-its-days', 2, gmdate('Y-m-d H:i:s', time() - 60), 0);
$is('each thing keeps the days it was deleted with', ['past-its-days'], $due());
$limit(['days' => 1]);
Item::query()->where('server_id', $server->id)->where('name', 'past-its-days')->delete();
$is('shortened: what lies there stays', [], $due());
$end();
