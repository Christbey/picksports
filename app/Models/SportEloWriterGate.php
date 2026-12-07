<?php

namespace App\Models;

use App\Casts\UtcEloDateTime;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

class SportEloWriterGate extends Model
{
    public const SPORTS = ['nfl', 'nba', 'mlb', 'cbb', 'wcbb', 'wnba'];

    protected $primaryKey = 'sport';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        // Managed TIMESTAMP reads require the existing explicit-UTC SQL owner policy.
        return ['protocol_version' => 'integer', 'generation' => 'integer', 'drain_verified_at' => UtcEloDateTime::class];
    }

    public function setSportAttribute(string $sport): void
    {
        if (! in_array($sport, self::SPORTS, true)) {
            throw new InvalidArgumentException('Unsupported Elo integrity sport.');
        }
        $this->attributes['sport'] = $sport;
    }

    public function save(array $options = []): bool
    {
        if ($this->exists && $this->isDirty('sport')) {
            throw new LogicException('Elo sport gate identity cannot change.');
        }

        return parent::save($options);
    }
}
