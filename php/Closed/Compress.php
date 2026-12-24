<?php

declare(strict_types=1);

namespace Trash\Closed;

use Pterodactyl\Contracts\Files\CompressesFiles;
use Pterodactyl\Models\Server;
use Trash\Listing as Names;
use Trash\Place;

final readonly class Compress implements CompressesFiles
{
    public function __construct(private CompressesFiles $inner) {}

    public function compress(Server $server, ?string $root, array $files): array
    {
        foreach ($files as $file) {
            Door::check($root, (string) $file);
        }
        // The whole server in one archive has the trash in it, so its files are named one by one.
        if (array_any($files, fn (mixed $file): bool => Place::clean($root ?? '', (string) $file) === '')) {
            [$root, $files] = ['/', Names::top($server)];
        }

        return $this->inner->compress($server, $root, $files);
    }
}
