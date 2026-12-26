<?php

declare(strict_types=1);

namespace Trash;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What the owner of the panel decided. */
final class Rules
{
    private const array DEFAULTS = ['on' => true, 'days' => 14, 'percent' => 25, 'megabytes' => 0, 'count' => 0, 'largest' => 0, 'names' => ['*.tmp', '.cache'], 'eggs' => [], 'backups' => true];

    /** @return list<Setting> */
    public static function form(): array
    {
        $say = fn (string $key): string => (string) trans("ext-trash::settings.$key");
        $make = fn (string $key, array $rules): Setting => Setting::make($key, $key, self::DEFAULTS[$key], $rules)->label($say($key))->help($say("{$key}_help"));

        return [
            $make('on', ['boolean'])->field('toggle'),
            $make('days', ['integer', 'min:0', 'max:3650'])->field('number'),
            $make('percent', ['integer', 'min:0', 'max:100'])->field('number'),
            $make('megabytes', ['integer', 'min:0', 'max:100000000'])->field('number'),
            $make('count', ['integer', 'min:0', 'max:100000'])->field('number'),
            $make('largest', ['integer', 'min:0', 'max:100000000'])->field('number'),
            $make('names', ['array'])->list(['max:255'], 100),
            $make('eggs', ['array'])->list(['max:191', function (string $field, mixed $value, \Closure $fail) use ($say): void {
                if (is_string($value) && trim($value) !== '' && ! Egg::query()->where('name', trim($value))->exists()) {
                    $fail(str_replace(':name', $value, $say('eggs_unknown')));
                }
            }], 100),
            $make('backups', ['boolean'])->field('toggle'),
        ];
    }

    public static function get(string $key): mixed
    {
        return Extensions::settings('trash')->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key];
    }

    /** Whether deleted files of this server are kept at all. */
    public static function covers(Server $server): bool
    {
        if (! Allowed::open($server) || ! self::get('on') || self::offFor($server)) {
            return false;
        }
        $off = array_map(fn (mixed $name): string => mb_strtolower(trim((string) $name)), (array) self::get('eggs'));

        return $off === [] || ! in_array(mb_strtolower((string) $server->egg?->name), $off, true);
    }

    /** Whether the owner switched the trash off for this one server. */
    public static function offFor(Server $server): bool
    {
        return (bool) (new ExtensionSettings('trash'))->fields($server)->get('off', false);
    }

    /** Files of more bytes than this are not kept. 0: every size. */
    public static function largest(): int
    {
        return max(0, (int) self::get('largest')) * 1024 * 1024;
    }

    /** Days until a thing is removed for good. 0: never. */
    public static function days(): int
    {
        return max(0, (int) self::get('days'));
    }

    /** For how many days a thing deleted on this server now stays: the stricter of the panel's setting and the plan. 0: never removed by age. */
    public static function daysFor(Server $server): int
    {
        $limits = array_filter([self::days(), self::planDays($server)]);

        return $limits === [] ? 0 : min($limits);
    }

    /** The days the plan of this server gives. 0: it sets none. */
    public static function planDays(Server $server): int
    {
        return max(0, (int) Allowed::limit($server, 'days', 0));
    }

    /** The most bytes the plan of this server gives its trash. 0: it sets none. */
    public static function planRoom(Server $server): int
    {
        return max(0, (int) Allowed::limit($server, 'size', 0)) * 1024 * 1024;
    }

    /** The most bytes the trash of a server may hold. Null: no limit. */
    public static function room(Server $server, ?int $plan = null): ?int
    {
        $limits = array_map(fn (int $size): int => $size * 1024 * 1024, [(int) self::get('megabytes'), intdiv($server->disk * (int) self::get('percent'), 100)]);
        $limits = array_filter([...$limits, $plan ?? self::planRoom($server)], fn (int $size): bool => $size > 0);

        return $limits === [] ? null : min($limits);
    }
}
