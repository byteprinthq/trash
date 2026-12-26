<?php

declare(strict_types=1);

namespace Trash;

use Pterodactyl\Extensions\Fields;

/** What the owner says about one server, on the page of that server. */
final class ServerFields extends Fields
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['off' => ['nullable', 'boolean']];
    }
}
