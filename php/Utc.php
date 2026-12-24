<?php

declare(strict_types=1);

namespace Trash;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A time that is kept in UTC, whatever time zone the panel is set to. Without this the panel reads it as its own time: east of
 * Greenwich what was deleted a moment ago looks an hour or more old, and is removed too early.
 *
 * @implements CastsAttributes<CarbonImmutable, \DateTimeInterface|string>
 */
final class Utc implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value, 'UTC');
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s');
    }
}
