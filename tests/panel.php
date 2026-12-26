<?php

// Everything through the real panel and a real node, on a server of its own that is deleted again.
// docker cp tests/panel.php <panel>:/tmp/trash-test.php && docker exec <panel> php /tmp/trash-test.php
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Backups\DeletesBackups;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Trash\Item;
use Trash\MeasureFolders;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$last = null;
$ask = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel, &$last, &$server): int {
    $app->forgetScopedInstances();
    $query = $method === 'GET' ? $body : [];
    $request = Request::create("/api/client/servers/$server->uuid$path", $method, $query, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $last = $kernel->handle($request);
    if ($last->getStatusCode() === 500) {
        echo "500 $path: ", substr($last->getContent(), 0, 600), "\n";
    }

    return $last->getStatusCode();
};
$json = function (?string $key = null) use (&$last): mixed {
    return data_get(json_decode($last->getContent(), true), $key);
};

// The cleaner runs with tiny limits further down, and it runs for every server.
if (Item::query()->exists()) {
    echo "NOT RUN: there is something in the trash of a server here, and this test would remove it. Empty it first.\n";
    exit(1);
}

// People and a server of our own.
$admin = User::query()->where('username', 'admin')->firstOrFail();
$person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "trash-$name", 'email' => "trash-$name@example.test", 'name_first' => 'Trash', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
User::query()->where('username', 'like', 'trash-%')->delete();
[$full, $plain, $stranger, $viewer, $editor, $keeper] = [$person('full'), $person('plain'), $person('stranger'), $person('viewer'), $person('editor'), $person('keeper')];
$server = app(CreatesServers::class)->create(['name' => 'Trash test', 'description' => '', 'owner_id' => $admin->id, 'egg_id' => Egg::query()->where('name', 'Test game')->value('id'), 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 128, 'swap' => 0, 'disk' => 100, 'io' => 500, 'cpu' => 50, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 5, 'allocation_id' => Allocation::query()->whereNull('server_id')->value('id')]);
$settings = Extensions::settings('trash');
$before = collect(['on', 'days', 'percent', 'megabytes', 'count', 'largest', 'names', 'eggs', 'backups'])->mapWithKeys(fn ($key) => [$key => $settings->get($key)]);
$set = fn (array $values) => $settings->setMany($values);

try {
    for ($wait = 0; $wait < 60 && $server->fresh()->status !== null; $wait++) {
        sleep(1);
    }
    $server = $server->fresh();
    $is('installed', null, $server->status);
    $set(['on' => true, 'days' => 14, 'percent' => 25, 'megabytes' => 0, 'names' => ['*.tmp'], 'eggs' => [], 'backups' => true]);
    foreach ([[$full, ['file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'ext.trash.view', 'ext.trash.restore', 'ext.trash.purge']], [$plain, ['file.read', 'file.delete']], [$viewer, ['file.read', 'ext.trash.view']], [$editor, ['file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive']], [$keeper, ['file.read', 'file.create', 'file.update', 'ext.trash.view', 'ext.trash.restore']]] as [$user, $rights]) {
        Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
    }
    $files = Daemon::server($server)->files();
    $write = fn (string $path, string $text = 'x') => $files->putContent($path, $text);
    $names = function (string $folder) use ($files): ?array {
        try {
            $names = array_column($files->getDirectory($folder), 'name');
            sort($names);

            return $names;
        } catch (Throwable) {
            return null;
        }
    };
    $newest = fn (): Item => Item::query()->where('server_id', $server->id)->orderByDesc('id')->firstOrFail();
    $count = fn (): int => Item::query()->where('server_id', $server->id)->count();
    $t = '/extensions/trash';

    // Who may do what.
    $write('/right.txt');
    $is('delete', 204, $ask($admin, 'POST', '/files/delete', ['root' => '/', 'files' => ['right.txt']]));
    $id = $newest()->id;
    $is('header', '1', $last->headers->get('X-Trash-Kept'));
    $is('header batch', $newest()->batch, $last->headers->get('X-Trash'));
    $routes = [['GET', '', []], ['GET', '/ids', []], ['GET', '/summary', []], ['GET', "/$id/text", []], ['POST', '/restore', ['ids' => [$id]]], ['POST', '/remove', ['ids' => [$id]]], ['POST', '/empty', []], ['POST', '/now', ['root' => '/', 'files' => ['nothing']]]];
    foreach ($routes as [$method, $path, $body]) {
        $is("nobody $path", 401, $ask(null, $method, $t.$path, $body));
        $is("stranger $path", 404, $ask($stranger, $method, $t.$path, $body));
        $is("plain $path", 403, $ask($plain, $method, $t.$path, $body));
    }
    foreach ($routes as [$method, $path, $body]) {
        $is("viewer $path", in_array($path, ['', '/ids', '/summary'], true) ? 200 : 403, $ask($viewer, $method, $t.$path, $body));
    }
    $is('nothing happened', 1, $count());
    $is('look inside', 200, $ask($full, 'GET', "$t/$id/text"));
    $is('text', 'x', $json('text'));

    // Wrong input.
    foreach ([[], ['ids' => []], ['ids' => 'x'], ['ids' => ['x']], ['ids' => range(1, 201)], ['ids' => [$id], 'exists' => 'no'], ['batches' => [['x']]]] as $n => $body) {
        $is("restore wrong $n", 422, $ask($admin, 'POST', "$t/restore", $body));
    }
    foreach ([[], ['ids' => []], ['ids' => ['x']]] as $n => $body) {
        $is("remove wrong $n", 422, $ask($admin, 'POST', "$t/remove", $body));
    }
    foreach ([[], ['files' => 'x'], ['files' => [['x']]], ['files' => [str_repeat('x', 3000)]]] as $n => $body) {
        $is("now wrong $n", 422, $ask($admin, 'POST', "$t/now", $body));
    }
    $is('sort wrong', 422, $ask($admin, 'GET', $t, ['sort' => 'id; drop']));
    $is('unknown text', 404, $ask($admin, 'GET', "$t/99999999/text"));
    $is('unknown item', 404, $ask($admin, 'POST', "$t/restore", ['ids' => [99999999]]));
    $here = $server;
    $server = Server::query()->where('name', 'Creative')->firstOrFail();
    $is('item of another server', 404, $ask($admin, 'POST', "$t/restore", ['ids' => [$id]]));
    $is('text of another server', 404, $ask($admin, 'GET', "$t/$id/text"));
    $is('remove on another server', 0, $ask($admin, 'POST', "$t/remove", ['ids' => [$id]]) === 200 ? $json('gone') : -1);
    $server = $here;
    $is('still there', 1, $count());

    // There and back.
    $is('hidden in the list', false, $ask($admin, 'GET', '/files/list', ['directory' => '/']) !== 200 || in_array('.trash', array_column(array_column($json('data'), 'attributes'), 'name'), true));
    $is('back', 200, $ask($full, 'POST', "$t/restore", ['ids' => [$id]]));
    $is('back where', ['/right.txt'], $json('back'));
    $is('contents', 'x', $files->getContent('/right.txt'));
    $is('empty batch swept', ['READ-ME.txt'], $names('/.trash'));

    // A person without any right on the trash can undo only their own slip.
    $ask($plain, 'POST', '/files/delete', ['root' => '/', 'files' => ['right.txt']]);
    $is('own undo', 200, $ask($plain, 'POST', "$t/restore", ['batches' => [$last->headers->get('X-Trash')]]));
    $ask($admin, 'POST', '/files/delete', ['root' => '/', 'files' => ['right.txt']]);
    $is('not the undo of others', 403, $ask($plain, 'POST', "$t/restore", ['ids' => [$newest()->id]]));
    $ask($admin, 'POST', "$t/empty");
    $is('emptied', 0, $count());

    // Folders, the way back is gone, funny names.
    foreach (['a/deep/one.yml', 'a/deep/two.yml', 'a/deep/sub/three.yml', 'a/ü %& "\'.txt', 'a/123'] as $path) {
        $write("/$path", $path);
    }
    $is('several', 204, $ask($full, 'POST', '/files/delete', ['root' => '/a/deep', 'files' => ['one.yml', 'sub', '../123', "../ü %& \"'.txt"]]));
    $is('all four', '4', $last->headers->get('X-Trash-Kept'));
    $back = explode(',', $last->headers->get('X-Trash'));
    $is('one batch per folder', 2, count($back));
    $files->deleteFiles('/', ['a']);
    $is('folder is made again', 200, $ask($full, 'POST', "$t/restore", ['batches' => $back]));
    $is('four back', 4, count($json('back')));
    $is('deep', ['one.yml', 'sub'], $names('/a/deep'));
    $is('names', 'a/ü %& "\'.txt', $files->getContent('/a/ü %& "\'.txt'));
    $is('inside', 'a/deep/sub/three.yml', $files->getContent('/a/deep/sub/three.yml'));

    // A folder and something in it at once; a file that is not there.
    $is('nested and missing', 204, $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['a', 'a/deep', 'a/deep/one.yml', 'missing.txt']]));
    $is('one thing', '1', $last->headers->get('X-Trash-Kept'));
    $is('only missing', 204, $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['missing.txt']]));
    $is('no header', null, $last->headers->get('X-Trash-Kept'));
    $is('the root', true, $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['.']]) >= 400);
    (new MeasureFolders($server->id))->handle();
    $is('folder measured', strlen('a/deep/one.yml'.'a/deep/sub/three.yml'.'a/ü %& "\'.txt'.'a/123'), $newest()->size);

    // The old place is a file now.
    $a = $newest()->id;
    $write('/b/c/file.txt');
    $ask($full, 'POST', '/files/delete', ['root' => '/b/c', 'files' => ['file.txt']]);
    $blocked = $newest()->id;
    $files->deleteFiles('/', ['b']);
    $write('/b', 'I am a file');
    $is('old folder is a file', 200, $ask($full, 'POST', "$t/restore", ['ids' => [$blocked]]));
    $is('said why', 'folder', $json('failed.0.why'));
    $is('kept', true, Item::query()->whereKey($blocked)->exists());

    // Names that are taken.
    $write('/c.yml', 'old');
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['c.yml']]);
    $old = $newest()->id;
    $write('/c.yml', 'new');
    $is('ask', 409, $ask($full, 'POST', "$t/restore", ['ids' => [$old, $a]]));
    $is('which', ['/c.yml'], array_column($json('conflicts'), 'path'));
    $is('nothing moved', null, $names('/a'));
    $is('replacing deletes', 403, $ask($keeper, 'POST', "$t/restore", ['ids' => [$old], 'exists' => 'replace']));
    $is('nothing was replaced', 'new', $files->getContent('/c.yml'));
    $is('both', 200, $ask($keeper, 'POST', "$t/restore", ['ids' => [$old], 'exists' => 'both']));
    $is('both there', ['new', 'old'], [$files->getContent('/c.yml'), $files->getContent('/c (restored).yml')]);
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['c (restored).yml']]);
    $write('/d.yml', '1');
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['d.yml']]);
    $one = $newest()->id;
    $write('/d.yml', '2');
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['d.yml']]);
    $two = $newest()->id;
    $write('/d.yml', '3');
    $is('replace', 200, $ask($full, 'POST', "$t/restore", ['ids' => [$one, $two], 'exists' => 'replace']));
    $is('the newest stays', '2', $files->getContent('/d.yml'));
    $is('what was there is in the trash', 2, Item::query()->where('server_id', $server->id)->where('name', 'd.yml')->count());

    // Taken out by hand.
    $write('/e.txt');
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['e.txt']]);
    $files->renameFiles('/', [['from' => $newest()->place(), 'to' => 'e2.txt']]);
    $is('gone by hand', 200, $ask($full, 'POST', "$t/restore", ['ids' => [$newest()->id]]));
    $is('says gone', 'gone', $json('failed.0.why'));
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['e2.txt']]);
    $files->renameFiles('/', [['from' => $newest()->place(), 'to' => 'e.txt']]);
    $is('text of what is gone', 404, $ask($full, 'GET', "$t/".$newest()->id.'/text'));

    // Inside the trash: only with the right, and for good.
    $write('/f.txt');
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['f.txt']]);
    $f = $newest();
    $is('past the right', 403, $ask($plain, 'POST', '/files/delete', ['root' => '/', 'files' => ['.trash']]));
    $is('climbing in', 403, $ask($plain, 'POST', '/files/delete', ['root' => '/a', 'files' => ['../.trash/'.$f->batch]]));
    $is('with the right', 204, $ask($full, 'POST', '/files/delete', ['root' => '/.trash', 'files' => [$f->batch]]));
    $is('off the list', false, Item::query()->whereKey($f->id)->exists());

    // Nobody gets at it by writing its path, whatever rights to files they have.
    $write('/w.txt', 'secret');
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['w.txt']]);
    $w = $newest();
    $write('/own.txt', 'own');
    $write('/in/x.txt');
    $place = '/'.$w->place();
    $batch = dirname($place);
    $rows = $count();
    $lies = $names($batch);
    foreach (['editor' => $editor, 'admin' => $admin] as $who => $user) {
        foreach ([
            ['GET', '/files/list', ['directory' => '/.trash']], ['GET', '/files/list', ['directory' => $batch]], ['GET', '/files/list', ['directory' => '/in/.././.trash/']],
            ['GET', '/files/contents', ['file' => $place]], ['GET', '/files/contents', ['file' => "/in/..$place"]],
            ['GET', '/files/download', ['file' => $place]], ['GET', '/files/download', ['file' => str_replace('.trash', '%2Etrash', $place)]],
            ['PUT', '/files/rename', ['root' => '/', 'files' => [['from' => ltrim($place, '/'), 'to' => 'stolen.txt']]]],
            ['PUT', '/files/rename', ['root' => $batch, 'files' => [['from' => 'w.txt', 'to' => '../../stolen.txt']]]],
            ['PUT', '/files/rename', ['root' => '/in', 'files' => [['from' => "..$place", 'to' => 'stolen.txt']]]],
            ['PUT', '/files/rename', ['root' => '/', 'files' => [['from' => '.trash', 'to' => 'stolen']]]],
            ['PUT', '/files/rename', ['root' => '/', 'files' => [['from' => 'own.txt', 'to' => '.trash/own.txt']]]],
            ['POST', '/files/copy', ['location' => $place]],
            ['POST', "/files/write?file=$place", ['text' => 'changed']],
            ['POST', '/files/create-folder', ['root' => '/.trash', 'name' => 'mine']], ['POST', '/files/create-folder', ['root' => '/in', 'name' => '../.trash/mine']],
            ['POST', '/files/compress', ['root' => '/', 'files' => ['own.txt', '.trash']]], ['POST', '/files/compress', ['root' => $batch, 'files' => ['w.txt']]],
            ['POST', '/files/decompress', ['root' => '/.trash', 'file' => 'x.zip']],
            ['POST', '/files/chmod', ['root' => $batch, 'files' => [['file' => 'w.txt', 'mode' => '0777']]]],
            ['POST', '/files/pull', ['directory' => '/.trash', 'url' => 'https://example.com/x.txt']],
        ] as $n => [$method, $path, $body]) {
            $is("$who by path $n $path", 403, $ask($user, $method, $path, $body));
        }
    }
    $is('nothing left it', [$rows, $lies, 'secret'], [$count(), $names($batch), $files->getContent($place)]);
    $is('nothing came of it', [], array_values(array_intersect($names('/'), ['stolen', 'stolen.txt'])));
    $is('nothing came in', false, in_array('own.txt', $names('/.trash'), true) || in_array('mine', $names('/.trash'), true));
    // Beside it everything works as before.
    foreach ([['GET', '/files/list', ['directory' => '/in'], 200], ['GET', '/files/contents', ['file' => '/own.txt'], 200], ['GET', '/files/download', ['file' => '/own.txt'], 200],
        ['PUT', '/files/rename', ['root' => '/', 'files' => [['from' => 'own.txt', 'to' => '.trashed.txt']]], 204], ['POST', '/files/copy', ['location' => '/.trashed.txt'], 204],
        ['POST', '/files/create-folder', ['root' => '/in', 'name' => '.trash'], 204], ['POST', '/files/chmod', ['root' => '/', 'files' => [['file' => '.trashed.txt', 'mode' => '0644']]], 204],
        ['POST', '/files/compress', ['root' => '/', 'files' => ['in']], 200]] as [$method, $path, $body, $code]) {
        $is("editor beside it $path", $code, $ask($editor, $method, $path, $body));
    }
    $is('archive of everything', 200, $ask($editor, 'POST', '/files/compress', ['root' => '/', 'files' => ['.']]));
    $archive = $json('attributes.name');
    $files->createDirectory('open', '/');
    $files->renameFiles('/', [['from' => $archive, 'to' => "open/$archive"]]);
    $files->decompressFile('/open', $archive);
    $is('is without the trash', [false, true], [in_array('.trash', $names('/open'), true), in_array('in', $names('/open'), true)]);

    // Not kept: by name, by egg, switched off, at once.
    $n = $count();
    foreach (['g.tmp', 'g.txt', 'h.txt', 'i.txt', 'j.txt'] as $name) {
        $write("/$name");
    }
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['g.tmp', 'g.txt']]);
    $is('some by name', ['1', '1'], [$last->headers->get('X-Trash-Kept'), $last->headers->get('X-Trash-Gone')]);
    $is('now', 204, $ask($full, 'POST', "$t/now", ['root' => '/', 'files' => ['h.txt']]));
    $set(['eggs' => ['test GAME']]);
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['i.txt']]);
    $set(['eggs' => [], 'on' => false]);
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['j.txt']]);
    $set(['on' => true]);
    $is('only one more in the trash', $n + 1, $count());
    $is('all gone', [], array_values(array_intersect($names('/'), ['g.tmp', 'g.txt', 'h.txt', 'i.txt', 'j.txt'])));

    // Text that is none.
    $write('/pic.png', "\x89PNG\0\0");
    $write('/big.txt', str_repeat('a', 200000));
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['pic.png', 'big.txt']]);
    foreach (['pic.png', 'big.txt'] as $name) {
        $is("no text: $name", 422, $ask($full, 'GET', "$t/".Item::query()->where('server_id', $server->id)->where('name', $name)->value('id').'/text'));
    }

    // Search and order.
    $ask($full, 'GET', $t, ['search' => 'c.y%']);
    $is('% means itself', 0, $json('found'));
    $ask($full, 'GET', $t, ['sort' => 'size']);
    $is('biggest first', 'big.txt', $json('items.0.name'));
    $own = Item::query()->where('server_id', $server->id)->where('user_id', $full->id)->orderByDesc('id')->pluck('id')->all();
    $is('count of own', count($own), $json('found_mine'));
    $ask($full, 'GET', "$t/ids", ['mine' => 1]);
    $is('only own', $own, $json('ids'));
    $ask($viewer, 'GET', "$t/ids", ['mine' => 1]);
    $is('none of others', [], $json('ids'));

    // The list is lost: it comes back from the folder alone.
    $all = Item::query()->where('server_id', $server->id)->where('name', '!=', 'e2.txt')->orderBy('path')->pluck('path')->all();
    Item::query()->where('server_id', $server->id)->delete();
    foreach (array_diff($names('/.trash'), ['READ-ME.txt']) as $batch) {
        [$day, $time, $rest] = explode('-', $batch, 3);
        $files->renameFiles('/.trash', [['from' => $batch, 'to' => ($day - 1)."-$time-$rest"]]);
    }
    Cache::forget("trash:seen:$server->id");
    Cache::forget("trash:look:$server->id");
    $still = fn (): array => [$count(), $names('/.trash'), $server->activity()->count()];
    $was = $still();
    foreach (['', '/ids', '/summary'] as $path) {
        $is("reading $path", 200, $ask($viewer, 'GET', $t.$path));
    }
    $is('reading changes nothing', $was, $still());
    Cache::forget("trash:looked:$server->id");
    Artisan::call('trash:clean');
    $is('taking in is written down', true, $server->activity()->where('event', 'trash:found')->exists());
    $is('list made again', $all, Item::query()->where('server_id', $server->id)->orderBy('path')->pluck('path')->all());

    $is('empty folder is swept', count(Item::query()->where('server_id', $server->id)->distinct()->pluck('batch')) + 1, count($names('/.trash')));

    // Backups go without it.
    $is('backup without a list', 200, $ask($admin, 'POST', '/backups', ['name' => 'trash test']));
    $is('only the trash', ['/.trash/'], $server->backups()->latest('id')->first()->ignored_files);
    $is('backup with a list', 200, $ask($admin, 'POST', '/backups', ['name' => 'trash test', 'ignored' => "logs\n*.zip"]));
    $is('the list and the trash', ['logs', '*.zip', '/.trash/'], $server->backups()->latest('id')->first()->ignored_files);
    $write('/.pteroignore', "*.jar\n");
    $server->backups()->update(['created_at' => now()->subDay()]);
    $is('backup', 200, $ask($admin, 'POST', '/backups', ['name' => 'trash test']));
    $is('ignored', ['*.jar', '/.trash/'], $server->backups()->latest('id')->first()->ignored_files);
    $is('.pteroignore untouched', "*.jar\n", $files->getContent('/.pteroignore'));
    $backup = null;
    for ($wait = 0; $wait < 30 && ! $backup?->completed_at; $wait++) {
        sleep(1);
        $backup = $server->backups()->latest('id')->first();
    }
    $is('backup done', true, $backup->is_successful);
    echo "backup $server->uuid $backup->uuid\n";
    if (($argv[1] ?? '') === 'pause') {
        sleep(20);
    }

    // Age and size.
    $set(['megabytes' => 1]);
    $write('/m1.bin', str_repeat('m', 700000));
    $write('/m2.bin', str_repeat('m', 700000));
    $is('m1 goes to the trash', 204, $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['m1.bin']]));
    $is('m2 goes to the trash', 204, $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['m2.bin']]));
    $mine = fn () => Item::query()->where('server_id', $server->id);
    // The time of a deletion is right in every time zone the panel may be set to.
    $zone = date_default_timezone_get();
    foreach (['Asia/Tokyo', 'America/New_York', 'UTC', $zone] as $try) {
        date_default_timezone_set($try);
        $is("just deleted, in $try", true, abs($mine()->where('name', 'm2.bin')->first()->binned_at->getTimestamp() - time()) < 120);
    }
    $mine()->whereNotIn('name', ['m1.bin', 'm2.bin'])->update(['binned_at' => now()->subDays(20)]);
    Artisan::call('trash:clean');
    $is('old ones went, young ones stay over the limit', ['m1.bin', 'm2.bin'], $mine()->orderBy('name')->pluck('name')->all());
    $mine()->where('name', 'm1.bin')->update(['binned_at' => now()->subHours(3)]);
    Artisan::call('trash:clean');
    $is('the oldest makes room', ['m2.bin'], $mine()->pluck('name')->all());
    $is('gone on the node too', 2, count($names('/.trash')));
    $set(['megabytes' => 0]);

    // A number of things, a size of one file, and one server without a trash.
    $set(['count' => 1]);
    $write('/c1.txt');
    $is('c1 goes', 204, $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['c1.txt']]));
    Artisan::call('trash:clean');
    $is('over the number, but all of them young', 2, $mine()->count());
    $mine()->update(['binned_at' => now()->subHours(3)]);
    $mine()->where('name', 'm2.bin')->update(['binned_at' => now()->subHours(4)]);
    Artisan::call('trash:clean');
    $is('the oldest goes over the number', ['c1.txt'], $mine()->pluck('name')->all());
    $set(['count' => 0, 'largest' => 1]);
    $write('/big.bin', str_repeat('b', 1100000));
    $write('/small.bin', 'small');
    $is('a large and a small one', 204, $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['big.bin', 'small.bin']]));
    $is('one kept, one gone for good', ['1', '1'], [$last->headers->get('X-Trash-Kept'), $last->headers->get('X-Trash-Gone')]);
    $is('the large one is nowhere', [false, false], [in_array('big.bin', $names('/'), true), $mine()->where('name', 'big.bin')->exists()]);
    $set(['largest' => 0]);
    $own = (new Pterodactyl\Services\Extensions\ExtensionSettings('trash'))->fields($server);
    $own->set('off', true);
    $write('/off.txt');
    $is('switched off for this server', 204, $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['off.txt']]));
    $is('gone for good there', [null, false], [$last->headers->get('X-Trash-Kept'), $mine()->where('name', 'off.txt')->exists()]);
    $own->set('off', false);
    $mine()->whereIn('name', ['c1.txt', 'small.bin'])->pluck('id')->each(fn ($id) => $ask($full, 'POST', "$t/remove", ['ids' => [$id]]));
    $write('/m2.bin', str_repeat('m', 100));
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['m2.bin']]);

    // The node is away.
    $write('/k.txt');
    // Only for this script; the node itself goes on for everybody else.
    $wire = Http::getFacadeRoot();
    Http::swap((new Factory)->fake(fn () => throw new ConnectionException('away')));
    try {
        $is('offline delete fails', 504, $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['k.txt']]));
        Cache::forget("trash:seen:$server->id");
        $is('offline list', false, $ask($full, 'GET', $t) === 200 ? $json('answers') : null);
        $is('offline restore', 504, $ask($full, 'POST', "$t/restore", ['ids' => [$newest()->id]]));
        $is('offline remove', 504, $ask($full, 'POST', "$t/empty"));
    } finally {
        Http::swap($wire);
    }
    $is('nothing lost', ['m2.bin'], $mine()->whereNull('removing_at')->pluck('name')->all());
    $is('file still there', 'x', $files->getContent('/k.txt'));

    // Very many.
    for ($n = 0; $n < 600; $n++) {
        $write("/many/$n.txt");
    }
    $start = microtime(true);
    $is('600 at once', 204, $ask($full, 'POST', '/files/delete', ['root' => '/many', 'files' => array_map(fn ($n) => "$n.txt", range(0, 599))]));
    $in = microtime(true);
    $is('600 back', 600, $ask($full, 'POST', "$t/restore", ['batches' => [$last->headers->get('X-Trash')]]) === 200 ? count($json('back')) : -1);
    printf("600 files: %.1f s in, %.1f s back\n", $in - $start, microtime(true) - $in);
    $ask($full, 'POST', '/files/delete', ['root' => '/many', 'files' => array_map(fn ($n) => "$n.txt", range(0, 599))]);
    $log = $server->activity()->where('event', 'trash:remove')->count();
    $all = $mine()->count();
    $is('empty more than one part', $all, $ask($full, 'POST', "$t/empty") === 200 ? $json('gone') : -1);
    $is('nothing left', [0, ['READ-ME.txt'], $log + 1], [$count(), $names('/.trash'), $server->activity()->where('event', 'trash:remove')->count()]);
    for ($n = 0; $n < 600; $n++) {
        $write("/many/$n.txt");
    }
    $ask($full, 'POST', '/files/delete', ['root' => '/many', 'files' => array_map(fn ($n) => "$n.txt", range(0, 599))]);
    $mine()->update(['binned_at' => now()->subDays(20)]);
    $write('/young.txt');
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['young.txt']]);
    Artisan::call('trash:clean');
    $is('cleaning more than one part', ['young.txt'], $mine()->pluck('name')->all());
    $write('/many/0.txt');
    $write('/m2.bin');
    $ask($full, 'POST', '/files/delete', ['root' => '/', 'files' => ['many', 'm2.bin']]);

    // Before removing the extension.
    $write('/many/0.txt', 'other');
    Artisan::call('trash:bring-back', ['--server' => $server->uuidShort]);
    $is('all back', 0, $count());
    $is('beside what was there', true, in_array('many (restored)', $names('/'), true) && in_array('m2.bin', $names('/'), true));
    $is('still on', true, (bool) $settings->get('on'));
    $is('folder can go', true, app(Trash\Bin::class)->dissolve($server));
    $is('folder is gone', false, in_array('.trash', $names('/'), true));
    $log = $server->activity()->where('event', 'like', 'trash:%')->pluck('event')->unique()->sort()->values()->all();
    $is('activity', ['trash:clean', 'trash:found', 'trash:remove', 'trash:restore'], $log);
} finally {
    $settings->setMany($before->reject(fn ($value) => $value === null)->all());
    foreach ($before->filter(fn ($value) => $value === null)->keys() as $key) {
        $settings->forget($key);
    }
    $id = $server->id;
    $server->backups()->get()->each(fn ($backup) => rescue(fn () => app(DeletesBackups::class)->delete($backup->forceFill(['is_locked' => false])), report: false));
    app(DeletesServers::class)->withForce()->delete($server);
    User::query()->where('username', 'like', 'trash-%')->delete();
}
$is('rows went with the server', 0, Item::query()->where('server_id', $id)->count());
echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
