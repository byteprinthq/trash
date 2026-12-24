<?php

declare(strict_types=1);

namespace Trash;

use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Http\Server\FileSizeTooLargeException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;

/**
 * Backups go without the trash. The server's .pteroignore is never written: the node only reads it when a backup comes without a list
 * of its own, so its lines are read here and sent along together with ours.
 */
final class LeavesTrashOut implements InitiatesBackups
{
    /** @var list<string> */
    private array $ignored = [];

    public function __construct(private readonly InitiatesBackups $inner) {}

    public function setIsLocked(bool $isLocked): InitiatesBackups
    {
        $this->inner->setIsLocked($isLocked);

        return $this;
    }

    public function setIgnoredFiles(?array $ignored): InitiatesBackups
    {
        $this->ignored = $ignored ?? [];
        $this->inner->setIgnoredFiles($ignored);

        return $this;
    }

    public function initiate(Server $server, ?string $name = null, bool $override = false): Backup
    {
        if (Rules::get('backups') && Item::query()->where('server_id', $server->id)->exists()) {
            $given = implode("\n", array_filter($this->ignored, fn (mixed $line): bool => is_string($line) && $line !== ''));
            $given = $given !== '' ? $given : $this->ownList($server);
            $list = $given === null ? null : Place::leaveOut($given);
            if ($list !== null) {
                $this->inner->setIgnoredFiles(explode("\n", $list));
            }
        }

        return $this->inner->initiate($server, $name, $override);
    }

    /** Null when the node did not answer: then the backup had better stay as it is. */
    private function ownList(Server $server): ?string
    {
        $files = Daemon::server($server)->files();
        try {
            // Asked for by looking: for a file that is not there the node answers with an error like any other.
            $there = false;
            Listing::each($server, '/', function (array $file) use (&$there): void {
                $there = $there || ($file['name'] === '.pteroignore' && ! ($file['directory'] ?? false));
            });

            return $there ? $files->getContent('/.pteroignore', 32 * 1024) : '';
        } catch (FileSizeTooLargeException) {
            // The node does not read such a list either.
            return '';
        } catch (DaemonConnectionException) {
            return null;
        }
    }
}
