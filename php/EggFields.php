<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Validation\Rule;
use Pterodactyl\Extensions\Fields;

/** What the owner says about one egg, on the page of that egg. */
final class EggFields extends Fields
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Offered to servers with this egg. Empty: what the settings of the extension say.
            'software' => ['nullable', 'array', 'list'],
            'software.*' => [Rule::in(Software::ids())],
            // Servers with another egg may move to this one when they change to this software.
            'target' => ['nullable', 'array', 'list'],
            'target.*' => [Rule::in(Software::ids())],
        ];
    }
}
