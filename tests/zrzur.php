<?php

// What Zrzur Bot hears about things that go for good. See tests/zstand.php for how to run it.
declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Trash\Item;
use Trash\Rules;
use Trash\Soon;

require __DIR__.'/zstand.php';

Item::query()->delete();
$owner->language = 'ar';
$days = Rules::days();
$item = fn (string $name, int $hoursAgo) => Item::query()->create(['server_id' => $server->id, 'batch' => "z-$name", 'path' => $name, 'name' => $name, 'directory' => false, 'size' => 1,
    'user_id' => $owner->id, 'binned_at' => now()->subHours($hoursAgo)]);
$run = function () use ($server, $owner): void {
    Cache::forget("trash:soon:$server->id:$owner->id");
    (new Soon)->tell();
};
$connect($owner, ['trash.removing_soon' => ['zrzur' => true, 'mail' => false]]);
$heard();
$is('the panel keeps three days or more', true, $days >= 3);
$item('young', 5);
$run();
$is('nothing near its end: nothing', [], $heard());
$item('old-one', $days * 24 - 10);
$item('old-two', $days * 24 - 2);
$run();
$got = $heard('ar');
$is('one message, to who deleted', [['trash.removing_soon', $owner->id]], array_map(fn ($one) => array_slice($one, 0, 2), $got));
$is('with the number', true, isset($got[0]) && str_contains($got[0][2], '2') && $clean($got[0][2]));
(new Soon)->tell();
$is('not again in the same days', [], $heard());
$bot(false);
$run();
$is('without the bot: nothing', [], $heard());
Cache::forget("trash:soon:$server->id:$owner->id");
$end();
