<?php

declare(strict_types=1);

namespace Trash;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One short turn of tidying, in the queue: it asks nodes, and the panel's scheduler must never wait for one. There is only ever one,
 * and what it does not finish the next one does.
 */
final class TidyJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds after which nothing new is asked of a node. One request that is on its way may still take the panel's limit. */
    private const int TURN = 20;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 120;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(Bin $bin): void
    {
        app(CleanCommand::class)->clean($bin, self::TURN);
    }
}
