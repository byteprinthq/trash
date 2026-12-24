<?php

declare(strict_types=1);

namespace Trash\Closed;

use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Models\Server;
use Trash\Place;

final readonly class Listing implements ListsDirectories
{
    public function __construct(private ListsDirectories $inner) {}

    public function list(Server $server, string $directory = '/'): array
    {
        Door::check($directory);
        $files = $this->inner->list($server, $directory);

        return Place::clean($directory) !== '' ? $files : array_values(array_filter($files, fn (array $file): bool => $file['name'] !== Place::FOLDER));
    }
}
