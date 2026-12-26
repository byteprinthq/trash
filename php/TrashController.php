<?php

declare(strict_types=1);

namespace Trash;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;

final readonly class TrashController
{
    private const int PAGE = 50;

    /** Things per request. The page sends longer selections in parts. */
    private const int AT_ONCE = 200;

    private const int TEXT = 128 * 1024;

    public function __construct(private Bin $bin) {}

    public function index(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'ext.trash.view', 'file.read');
        $asked = $request->validate(['search' => 'nullable|string|max:200', 'sort' => 'nullable|in:newest,oldest,name,size', 'page' => 'nullable|integer|min:1|max:100000']);
        $answers = true;
        // Asked once a minute, not with every letter typed into the search. Looking changes nothing: that the list fits the folder is
        // the work of trash:clean.
        if (Cache::add("trash:seen:$server->id", true, 60) && ! ($answers = $this->bin->answers($server))) {
            Cache::forget("trash:seen:$server->id");
        }
        $list = $this->find($server, $asked['search'] ?? null)->with('user:id,username');
        [$by, $way] = ['oldest' => ['binned_at', 'asc'], 'name' => ['name', 'asc'], 'size' => ['size', 'desc']][$asked['sort'] ?? 'newest'] ?? ['binned_at', 'desc'];
        $page = $list->orderBy($by, $way)->orderBy('id', $way)->paginate(self::PAGE, ['*'], 'page', (int) ($asked['page'] ?? 1));
        $days = Rules::days();
        // The earlier one of the panel's setting and what the plan gave this thing.
        $until = fn (Item $item) => collect([$days > 0 ? $item->binned_at->addDays($days) : null, $item->until])->filter()->min()?->toIso8601String();
        $me = $request->user()->id;

        return new JsonResponse([
            'items' => array_map(fn (Item $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'folder' => '/'.Place::parent($item->path),
                'directory' => $item->directory,
                'size' => $item->size,
                'more' => $item->more,
                'by' => $item->user?->username,
                'mine' => $item->user_id === $me,
                'at' => $item->binned_at->toIso8601String(),
                'until' => $until($item),
            ], $page->items()),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'found' => $page->total(),
            'found_mine' => $this->find($server, $asked['search'] ?? null)->where('user_id', $me)->count(),
            'answers' => $answers,
            'removing' => Item::query()->where('server_id', $server->id)->whereNotNull('removing_at')->count(),
            'days' => Rules::daysFor($server),
            'room' => Rules::room($server),
            'most' => max(0, (int) Rules::get('count')),
            'largest' => Rules::largest(),
            'on' => Rules::covers($server),
            ...$this->sum($server),
        ]);
    }

    /** Everything a search finds, to pick it all at once. */
    public function ids(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'ext.trash.view', 'file.read');
        $asked = $request->validate(['search' => 'nullable|string|max:200', 'mine' => 'nullable|boolean']);
        $mine = $request->boolean('mine') ? $request->user()->id : null;

        return new JsonResponse(['ids' => $this->find($server, $asked['search'] ?? null)->when($mine, fn (Builder $query, int $id) => $query->where('user_id', $id))->orderByDesc('id')->limit(10000)->pluck('id')]);
    }

    /** The number beside the file manager. */
    public function summary(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'ext.trash.view', 'file.read');

        return new JsonResponse([...$this->sum($server), 'on' => Rules::covers($server), 'days' => Rules::daysFor($server), 'largest' => Rules::largest()]);
    }

    public function text(Request $request, Server $server, int $item): JsonResponse
    {
        $this->may($request, $server, 'ext.trash.view', 'file.read', 'file.read-content');
        $item = $this->items($server)->findOrFail($item);
        abort_if($item->directory, 422, (string) trans('ext-trash::ui.no_preview', [], request()->user()?->language));
        abort_if($item->size > self::TEXT, 422, (string) trans('ext-trash::ui.too_big', [], request()->user()?->language));
        try {
            $text = $item->size === 0 ? '' : Daemon::server($server)->files()->getContent('/'.$item->place(), self::TEXT);
        } catch (DaemonConnectionException $problem) {
            abort_if($problem->getStatusCode() !== 504 && ! $this->bin->has($server, $item), 404, (string) trans('ext-trash::ui.why_gone', [], request()->user()?->language));
            throw $problem;
        }
        abort_if(strlen($text) > self::TEXT, 422, (string) trans('ext-trash::ui.too_big', [], request()->user()?->language));
        abort_if(str_contains($text, "\0") || ! mb_check_encoding($text, 'UTF-8'), 422, (string) trans('ext-trash::ui.no_preview', [], request()->user()?->language));

        return new JsonResponse(['text' => $text]);
    }

    public function restore(Request $request, Server $server): JsonResponse
    {
        $asked = $request->validate([
            'ids' => 'required_without:batches|array|min:1|max:'.self::AT_ONCE, 'ids.*' => 'integer|min:1',
            'batches' => 'required_without:ids|array|min:1|max:20', 'batches.*' => 'string|max:60',
            'exists' => 'nullable|in:ask,replace,both',
        ]);
        $items = $this->items($server)
            ->when(isset($asked['ids']), fn (Builder $query) => $query->whereIn('id', $asked['ids']))
            ->when(isset($asked['batches']), fn (Builder $query) => $query->whereIn('batch', $asked['batches']))
            ->get();
        // Undo belongs to whoever may delete: one's own things come back without a further right.
        $own = $request->user()->can('file.delete', $server) && $items->isNotEmpty() && $items->every(fn (Item $item): bool => $item->user_id === $request->user()->id);
        if (! $own) {
            $this->may($request, $server, 'ext.trash.restore', 'file.update', 'file.create');
        }
        abort_if($items->isEmpty(), 404, (string) trans('ext-trash::ui.why_gone', [], request()->user()?->language));
        $exists = $asked['exists'] ?? 'ask';
        if ($exists === 'replace') {
            $this->may($request, $server, 'file.delete');
        }
        $done = $this->bin->restore($server, $items, $exists, $request->user());

        return new JsonResponse([
            'back' => $done['back'],
            'failed' => $done['failed'],
            'conflicts' => array_map(fn (Item $item): array => ['id' => $item->id, 'path' => '/'.$item->path], $done['conflicts']),
        ], $done['conflicts'] === [] ? 200 : 409);
    }

    public function remove(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'ext.trash.purge', 'file.delete');
        $asked = $request->validate(['ids' => 'required|array|min:1|max:'.self::AT_ONCE, 'ids.*' => 'integer|min:1']);

        $items = $this->items($server)->whereIn('id', $asked['ids'])->get();
        $gone = $this->bin->remove($server, [$items]);

        return new JsonResponse(['gone' => $gone, 'later' => $items->count() - $gone]);
    }

    public function clear(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'ext.trash.purge', 'file.delete');
        $all = $this->items($server)->count();
        $gone = $this->bin->remove($server, $this->bin->all($server));

        return new JsonResponse(['gone' => $gone, 'later' => max(0, $all - $gone)]);
    }

    /** Files that still stand in the server, deleted for good at once. */
    public function now(Request $request, Server $server, DeletesFiles $files, Choice $choice): JsonResponse
    {
        $this->may($request, $server, 'ext.trash.purge', 'file.delete');
        $asked = $request->validate(['root' => 'nullable|string|max:2048', 'files' => 'required|array|min:1', 'files.*' => 'required|string|max:2048']);
        $choice->pastTheTrash(fn () => $files->delete($server, $asked['root'] ?? '/', array_values($asked['files'])));

        return new JsonResponse(null, 204);
    }

    /** @return Builder<Item> */
    private function items(Server $server): Builder
    {
        return Item::query()->where('server_id', $server->id)->whereNull('removing_at');
    }

    /** @return Builder<Item> */
    private function find(Server $server, ?string $text): Builder
    {
        return $this->items($server)->when($text, fn (Builder $query, string $text) => $query->where('path', 'like', '%'.addcslashes($text, '%_\\').'%'));
    }

    /** @return array{count: int, size: int, counting: bool} */
    private function sum(Server $server): array
    {
        $sum = $this->items($server)->toBase()->selectRaw('count(*) as n, coalesce(sum(size), 0) as bytes, sum(size is null) as open')->first();

        return ['count' => (int) $sum->n, 'size' => (int) $sum->bytes, 'counting' => (int) $sum->open > 0];
    }

    private function may(Request $request, Server $server, string ...$rights): void
    {
        foreach ($rights as $right) {
            abort_unless($request->user()->can($right, $server), 403);
        }
    }
}
