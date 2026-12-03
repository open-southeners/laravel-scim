<?php

namespace OpenSoutheners\LaravelScim;

use Illuminate\Contracts\Support\Arrayable;

readonly class UserRole implements Arrayable
{
    public function __construct(
        public string $value,
        public ?string $type = null,
        public bool $primary = false,
    ) {
        //
    }

    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'type' => $this->type,
            'primary' => $this->primary,
        ];
    }
}
