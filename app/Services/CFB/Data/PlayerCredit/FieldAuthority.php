<?php

namespace App\Services\CFB\Data\PlayerCredit;

use InvalidArgumentException;

/** A descriptive inspection value; proposed effective states are never admission receipts. */
final readonly class FieldAuthority
{
    public function __construct(public FieldState $state, public int|float|null $value, public string $layer, public array $evidence)
    {
        if (! in_array($layer, ['raw', 'proposed_effective'], true)
            || (($state === FieldState::Retired || $state === FieldState::Unavailable) !== ($value === null))
            || ($layer === 'raw' && ! in_array($state, [FieldState::Observed, FieldState::Unavailable], true))
            || ($state !== FieldState::Unavailable && $evidence === [])
            || ($value !== null && ! is_finite((float) $value))) {
            throw new InvalidArgumentException('Invalid descriptive player-credit field state.');
        }
    }

    public function toArray(): array
    {
        return ['state' => $this->state->value, 'value' => $this->value, 'layer' => $this->layer, 'admitted' => false, 'evidence' => $this->evidence];
    }
}
