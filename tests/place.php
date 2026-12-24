<?php

// Names, paths and patterns, without a panel: php tests/place.php
declare(strict_types=1);

require __DIR__.'/../php/Place.php';
use Trash\Place;

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$is('clean', 'a/b', Place::clean('/a/', './b/'));
$is('climb', 'c', Place::clean('/a/b', '../../c'));
$is('climb out', 'x', Place::clean('/', '../../x'));
$is('root', '', Place::clean('/', '.'));
$is('root by climbing', '', Place::clean('/a', '..'));
$is('hidden way in', true, Place::inTrash(Place::clean('/plugins', '../.trash/x')));
$is('only looks alike', false, Place::inTrash('.trash2/x'));
$is('folder itself', true, Place::inTrash('.trash'));
$is('parent', 'a/b', Place::parent('a/b/c'));
$is('parent of root file', '', Place::parent('c'));
$is('outermost', ['a', 'c/d'], Place::outermost(['a', 'a/b', 'a/b/c', 'c/d', 'a']));
$is('numbers as names', ['1', '2'], Place::outermost(['1', '2', '1/3']));
$is('similar names', ['a', 'ab'], Place::outermost(['a', 'ab']));

$batch = Place::batch(1766450000, 'a/b');
$is('batch reads back', ['time' => 1766450000, 'depth' => 2], Place::readBatch($batch));
$is('batch in root', 0, Place::readBatch(Place::batch(1766450000, ''))['depth']);
foreach (['READ-ME.txt', 'x', '20251223-000000-1-zzzzzzzz', '20251223-000000-1-abcdef01/..', "20251223-000000-1-abcdef01\n"] as $name) {
    $is("not a batch: $name", null, Place::readBatch($name));
}

$is('free', 'a.yml', Place::free('a.yml', [], false));
$is('taken', 'a (restored).yml', Place::free('a.yml', ['a.yml' => 1], false));
$is('taken twice', 'a (restored 2).yml', Place::free('a.yml', ['a.yml' => 1, 'a (restored).yml' => 1], false));
$is('folder with a dot', 'v1.2 (restored)', Place::free('v1.2', ['v1.2' => 1], true));
$is('hidden file', '.env (restored)', Place::free('.env', ['.env' => 1], false));
$long = str_repeat('ü', 125).'.yml';
$is('long name fits', true, strlen(Place::free($long, [$long => 1], false)) <= 255 && mb_check_encoding(Place::free($long, [$long => 1], false), 'UTF-8'));

$is('star', true, Place::fits('logs/latest.LOG', ['*.log']));
$is('name anywhere', true, Place::fits('a/b/cache', ['cache']));
$is('name with slash behind', true, Place::fits('a/cache', ['cache/']));
$is('name is whole', false, Place::fits('mycache', ['cache']));
$is('path', true, Place::fits('logs/a.gz', ['logs/*']));
$is('path from the root', false, Place::fits('x/logs/a.gz', ['logs/*']));
$is('no pattern', false, Place::fits('a', ['', '  ', '/']));
$is('letters of a pattern mean themselves', false, Place::fits('axb', ['a.b', '[a]xb', '(axb']));

$is('leave out', '/.trash/', Place::leaveOut(''));
$is('leave out after', "*.log\n/.trash/", Place::leaveOut("*.log\n"));
$is('leave out once', "/.trash/\na", Place::leaveOut("/.trash/\na"));
$is('no room for a line', null, Place::leaveOut(implode("\n", range(1, 256))));
$is('comments do not count', true, Place::leaveOut(str_repeat("# x\n", 300)) !== null);
$is('list the node refuses', null, Place::leaveOut(str_repeat('*a', 17)));
echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
