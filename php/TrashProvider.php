<?php

declare(strict_types=1);

namespace Trash;

use Pterodactyl\Exceptions\Extensions\InvalidExtensionException;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Events\Extensions\ExtensionRemoving;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;
use Trash\Closed\Door;

final class TrashProvider extends ExtensionProvider
{
    public function register(): void
    {
        $this->app->scoped(Choice::class);
    }

    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), Rules::form()));
        $this->registerFields(Server::class, ServerFields::class);
        $this->registerPermissions((string) trans('ext-trash::settings.rights'), [
            'view' => (string) trans('ext-trash::settings.right_view'),
            'restore' => (string) trans('ext-trash::settings.right_restore'),
            'purge' => (string) trans('ext-trash::settings.right_purge'),
        ]);
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The panel takes away the files and the settings. Tables are ours to take, while the migrations are still here. What lies on a
        // server must not be forgotten with them: the owner is told first, with the one command.
        Event::listen(ExtensionRemoving::class, function (ExtensionRemoving $event): void {
            if ($event->manifest->id !== $this->id()) {
                return;
            }
            throw_if(Schema::hasTable('trash_items') && Item::query()->whereNull('removing_at')->exists(), InvalidExtensionException::class, trans('ext-trash::ui.removing_kept'));
            rescue(fn () => $this->app->make('migrator')->reset([$this->extensionPath('database', 'migrations')]));
        });
        $this->registerCommands([CleanCommand::class, BringBackCommand::class]);
        // The scheduler only puts one job into the queue, every ten minutes, at minutes of its own: tidying asks nodes, and the schedules
        // of all servers wait for whatever runs inside the scheduler.
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->call(function (): void {
            TidyJob::dispatch();
        })->name('trash:clean')->cron('7-59/10 * * * *')->when(CleanCommand::waits(...)));

        $this->wrapAction(DeletesFiles::class, fn (DeletesFiles $inner): DeletesFiles => new DeletesIntoTrash($inner, $this->app->make(Bin::class), $this->app->make(Choice::class)));
        foreach (Door::ACTIONS as $action => $closed) {
            $this->wrapAction($action, fn (object $inner): object => new $closed($inner));
        }
        Event::listen(RouteMatched::class, Door::download(...));
        $this->wrapAction(InitiatesBackups::class, fn (InitiatesBackups $inner): InitiatesBackups => new LeavesTrashOut($inner));

        // Whoever deleted something learns where it went: the page offers to undo it, a script can do the same.
        Event::listen(RequestHandled::class, function (RequestHandled $event): void {
            // Nothing was deleted. Also the request that removes this extension, when the class is gone already.
            if (! $this->app->resolved(Choice::class)) {
                return;
            }
            $choice = $this->app->make(Choice::class);
            if ($choice->kept > 0 && $event->response->isSuccessful()) {
                $event->response->headers->set('X-Trash-Kept', (string) $choice->kept);
                $event->response->headers->set('X-Trash-Gone', (string) $choice->gone);
                if (count($choice->batches) <= 20) {
                    $event->response->headers->set('X-Trash', implode(',', $choice->batches));
                }
            }
        });
    }
}
