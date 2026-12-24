<?php

declare(strict_types=1);

namespace Trash;

/** What was asked for in this request, and what came of it. */
final class Choice
{
    /** Delete for good, past the trash. */
    public bool $now = false;

    /** @var list<string> the folders in the trash that took something in */
    public array $batches = [];

    public int $kept = 0;

    public int $gone = 0;

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    public function pastTheTrash(\Closure $work): mixed
    {
        $before = $this->now;
        $this->now = true;
        try {
            return $work();
        } finally {
            $this->now = $before;
        }
    }
}
