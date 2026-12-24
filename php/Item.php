<?php

declare(strict_types=1);

namespace Trash;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\User;

/**
 * One deleted file or folder.
 *
 * @property int $id
 * @property int $server_id
 * @property string $batch
 * @property string $path
 * @property string $name
 * @property bool $directory
 * @property int|null $size
 * @property bool $more
 * @property CarbonImmutable|null $removing_at
 * @property int|null $user_id
 * @property CarbonImmutable $binned_at
 * @property CarbonImmutable|null $until
 * @property int|null $plan_room
 */
final class Item extends Model
{
    public $timestamps = false;

    protected $table = 'trash_items';

    protected $guarded = [];

    protected $casts = [
        'directory' => 'boolean',
        'size' => 'integer',
        'more' => 'boolean',
        'removing_at' => 'immutable_datetime',
        'binned_at' => Utc::class,
        'until' => Utc::class,
        'plan_room' => 'integer',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Where it lies now. */
    public function place(): string
    {
        return Place::join(Place::FOLDER, $this->batch, $this->path);
    }
}
