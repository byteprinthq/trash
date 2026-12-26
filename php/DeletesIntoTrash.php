<?php

declare(strict_types=1);

namespace Trash;

use Illuminate\Support\Facades\Auth;
use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Models\Server;

/** Stands in front of the panel's own delete: file manager, client API and other extensions all come through here. */
final readonly class DeletesIntoTrash implements DeletesFiles
{
    public function __construct(private DeletesFiles $inner, private Bin $bin, private Choice $choice) {}

    public function delete(Server $server, ?string $root, array $files): void
    {
        $inside = $for_good = $keep = [];
        $covers = ! $this->choice->now && Rules::covers($server);
        foreach ($files as $file) {
            $path = Place::clean($root ?? '', (string) $file);
            if (Place::inTrash($path)) {
                $inside[] = $file;
            } elseif (! $covers || $path === '' || Place::fits($path, (array) Rules::get('names'))) {
                $for_good[] = $file;
            } else {
                $keep[] = $path;
            }
        }
        $user = Auth::user();
        if ($inside !== []) {
            // What lies in the trash can only be deleted for good, and that is a right of its own.
            abort_if($user !== null && ! $user->can('ext.trash.purge', $server), 403, (string) trans('ext-trash::ui.no_purge', [], request()->user()?->language));
            $for_good = [...$for_good, ...$inside];
        }
        if ($keep !== []) {
            $done = $this->bin->put($server, $keep, $user, Rules::largest());
            $this->choice->batches = [...$this->choice->batches, ...$done['batches']];
            $this->choice->kept += $done['kept'];
            // Too large to keep, or the node did not show them: gone already, or protected by the egg. The panel's own delete does it and answers.
            $for_good = [...$for_good, ...array_map(fn (string $path): string => self::from($root, $path), $done['unseen'])];
        }
        if ($for_good !== [] || $files === []) {
            $this->inner->delete($server, $root, $for_good);
            $this->choice->gone += count($for_good);
        }
        if ($inside !== []) {
            $this->bin->look($server);
        }
    }

    /** The panel sends names together with the folder they are in; a path from the root climbs out of it first. */
    private static function from(?string $root, string $path): string
    {
        $folder = Place::clean($root ?? '');

        return $folder === '' ? $path : str_repeat('../', substr_count($folder, '/') + 1).$path;
    }
}
