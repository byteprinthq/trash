<?php

// The tidying of the trash and the panel's minute: the scheduler only queues one job, a slow or silent node ends the turn in time, a
// folder name with a huge depth is refused, and what one turn leaves the next ones finish. The nodes are pretended by a small server
// inside the panel. Every write to the database is rolled back; no real node is asked.
// docker cp tests/schedule.php <panel>:/tmp/trash-schedule.php && docker exec <panel> php /tmp/trash-schedule.php
declare(strict_types=1);

use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Trash\Bin;
use Trash\CleanCommand;
use Trash\Item;
use Trash\Place;
use Trash\TidyJob;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};

// The pretended node: answers after as many milliseconds as the file "wait" says and writes down what was asked.
$dir = '/tmp/trash-node';
@mkdir($dir);
file_put_contents("$dir/node.php", <<<'PHP'
<?php
usleep((int) file_get_contents(__DIR__.'/wait') * 1000);
file_put_contents(__DIR__.'/asked', $_SERVER['REQUEST_METHOD'].' '.urldecode($_SERVER['REQUEST_URI'])."\n", FILE_APPEND);
if (str_ends_with(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/files/delete')) {
    http_response_code(204);
    return;
}
$at = trim((string) ($_GET['directory'] ?? ''), '/');
$deep = is_file(__DIR__.'/deep') ? trim(file_get_contents(__DIR__.'/deep')) : '';
$name = $at === '' ? '.trash' : ($at === '.trash' ? $deep : 'd');
header('Content-Type: application/json');
echo json_encode($name === '' ? [] : [['name' => $name, 'directory' => true, 'size' => 0]]);
PHP);
$node = function (int $milliseconds, string $deep = '') use ($dir): void {
    file_put_contents("$dir/wait", (string) $milliseconds);
    file_put_contents("$dir/deep", $deep);
    file_put_contents("$dir/asked", '');
};
$node(0);
$process = proc_open(['php', '-S', '127.0.0.1:18999', "$dir/node.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(500000);
$requests = fn (): array => array_filter(explode("\n", (string) file_get_contents("$dir/asked")));

// The extension hands its jobs to the scheduler when a console command first runs.
Artisan::call('schedule:list');
$jobs = array_values(array_filter($app->make(Schedule::class)->events(), fn ($event): bool => $event->description === 'trash:clean'));
$is('one job', 1, count($jobs));
$job = $jobs[0];
$is('a call inside the scheduler, no program of its own', true, $job instanceof CallbackEvent);
$is('at minutes of its own', '7-59/10 * * * *', $job->expression);

$is('a depth the extension writes', 100, Place::readBatch('20260101-000000-100-0123abcd')['depth'] ?? null);
$is('one level more is not ours', null, Place::readBatch('20260101-000000-101-0123abcd'));
$is('a huge depth is refused', null, Place::readBatch('20260101-000000-9999-0123abcd'));
$is('a moment that does not exist is refused', null, Place::readBatch('20261399-996199-1-0123abcd'));

$forget = function (): void {
    foreach (DB::table('servers')->pluck('id') as $id) {
        foreach (["trash:looked:$id", "trash:look:$id", "trash:seen:$id"] as $key) {
            Cache::forget($key);
        }
    }
    foreach (DB::table('nodes')->pluck('id') as $id) {
        Cache::forget("trash:away:$id");
    }
    Cache::forget('trash:at:items');
    Cache::forget('trash:at:look');
};
$server = (int) DB::table('servers')->whereNull('status')->value('id');
$things = function (int $count) use ($server): void {
    Item::query()->delete();
    foreach (array_chunk(range(1, $count), 500) as $some) {
        DB::table('trash_items')->insert(array_map(fn (int $i): array => ['server_id' => $server, 'batch' => sprintf('20260101-000000-0-%08x', $i), 'path' => "f$i.txt", 'name' => "f$i.txt", 'directory' => 0, 'size' => 1, 'binned_at' => now()->subDays(400)], $some));
    }
};

DB::beginTransaction();
try {
    DB::table('nodes')->update(['scheme' => 'http', 'fqdn' => '127.0.0.1', 'daemonListen' => 18999]);
    DB::table('servers')->where('id', '!=', $server)->update(['status' => 'installing']);

    Item::query()->delete();
    $is('nothing with every trash empty', false, $job->filtersPass($app));
    $things(1);
    $is('runs when a trash holds something', true, $job->filtersPass($app));

    // The scheduler never waits for a node: it only queues, and only once.
    Queue::fake();
    (new UniqueLock(Cache::store()))->release(new TidyJob);
    $node(60000);
    $from = microtime(true);
    $job->run($app);
    $job->run($app);
    $ms = (int) ((microtime(true) - $from) * 1000);
    echo "two ticks: $ms ms\n";
    $is('the ticks do not wait for the node', true, $ms < 2000);
    $is('nothing asked by the scheduler', 0, count($requests()));
    $is('queued once though dispatched twice', 1, count(Queue::pushed(TidyJob::class)));
    $is('one try, with a limit', [1, 60], [(new TidyJob)->tries, (new TidyJob)->timeout]);
    (new UniqueLock(Cache::store()))->release(new TidyJob);

    $bin = $app->make(Bin::class);
    $clean = fn (int $seconds): int => $app->make(CleanCommand::class)->clean($app->make(Bin::class), $seconds);

    // A slow node and a folder 100 deep: the turn ends, nothing is half done.
    $forget();
    $node(700, '20260101-000000-100-0123abcd');
    Item::query()->delete();
    DB::table('trash_items')->insert(['server_id' => $server, 'batch' => '20260101-000000-0-00000001', 'path' => 'a.txt', 'name' => 'a.txt', 'directory' => 0, 'size' => 1, 'binned_at' => now()]);
    $from = microtime(true);
    $clean(5);
    $took = microtime(true) - $from;
    echo 'slow node: ', round($took, 1), ' s, ', count($requests()), " requests\n";
    $is('a slow node: the job ends in time', true, $took < 8);
    $is('a slow node: nothing was taken in half', 0, Item::query()->where('batch', '20260101-000000-100-0123abcd')->count());
    $is('a slow node: looked at again next time', false, Cache::has("trash:looked:$server"));

    // A huge depth written by a user of the server is not walked.
    $forget();
    $node(0, '20260101-000000-9999-0123abcd');
    Item::query()->delete();
    DB::table('trash_items')->insert(['server_id' => $server, 'batch' => '20260101-000000-0-00000001', 'path' => 'a.txt', 'name' => 'a.txt', 'directory' => 0, 'size' => 1, 'binned_at' => now()]);
    $clean(5);
    $is('a huge depth costs no steps', true, count($requests()) < 5);

    // A backlog is finished over several turns.
    $forget();
    $node(400);
    $things(3000);
    $turns = 0;
    while (Item::query()->exists() && $turns < 30) {
        $forget();
        $clean(1);
        $turns++;
    }
    echo "backlog of 3000: $turns turns\n";
    $is('the backlog is finished', 0, Item::query()->count());
    $is('over several turns', true, $turns > 1);

    // A node that never answers: the turn ends, the node is left alone, and the next turn does not ask it.
    $forget();
    proc_terminate($process);
    $process = proc_open(['php', '-S', '127.0.0.1:18999', "$dir/node.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    usleep(500000);
    $node(60000);
    $things(3);
    $from = microtime(true);
    $clean(20);
    $took = microtime(true) - $from;
    echo 'silent node: ', round($took, 1), " s\n";
    $is('a silent node: the job ends within its limit', true, $took < 40);
    $is('a silent node: the things stay', 3, Item::query()->whereNull('removing_at')->count());
    $is('a silent node is left alone', true, Cache::has('trash:away:'.DB::table('servers')->where('id', $server)->value('node_id')));
    $from = microtime(true);
    $clean(20);
    $is('the next turn does not ask it', true, microtime(true) - $from < 2);
} finally {
    DB::rollBack();
    $forget();
    proc_terminate($process);
}
echo "$asked checked, ", $wrong ? "$wrong wrong" : 'all right', "\n";
exit($wrong ? 1 : 0);
