<?php

declare(strict_types=1);

namespace Trash\Closed;

use Illuminate\Routing\Events\RouteMatched;
use Pterodactyl\Contracts\Files;
use Pterodactyl\Http\Controllers\Api\Client\Servers\FileController;
use Trash\Place;

/**
 * The trash has rights and a page of its own, so nobody gets at it by writing its path: not to look, not to take something out, not to put
 * something in. A class of this folder stands in front of each thing the file manager can do; deleting has DeletesIntoTrash.
 *
 * They are not one class with ten interfaces: Laravel gives a controller that asks for two of them the same object twice then.
 */
final class Door
{
    /** @var array<class-string, class-string> */
    public const array ACTIONS = [
        Files\ChangesFilePermissions::class => Permissions::class,
        Files\CompressesFiles::class => Compress::class,
        Files\CopiesFiles::class => Copy::class,
        Files\CreatesDirectories::class => Create::class,
        Files\DecompressesFiles::class => Decompress::class,
        Files\ListsDirectories::class => Listing::class,
        Files\PullsFiles::class => Pull::class,
        Files\ReadsFileContents::class => Read::class,
        Files\RenamesFiles::class => Rename::class,
        Files\WritesFileContents::class => Write::class,
    ];

    public static function check(?string ...$parts): void
    {
        abort_if(Place::inTrash(Place::clean(...array_map(strval(...), $parts))), 403, (string) trans('ext-trash::ui.closed', [], request()->user()?->language));
    }

    /** A download is a signed address, which the panel makes without asking any of the classes here. */
    public static function download(RouteMatched $event): void
    {
        $file = $event->request->input('file');
        if (is_string($file) && $event->route->getActionName() === FileController::class.'@download') {
            // The panel decodes the path once more before it signs it.
            self::check(rawurldecode($file));
        }
    }
}
