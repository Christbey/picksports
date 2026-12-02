<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Read model only. Owned services insert via PDO; administrative bulk SQL is a trusted boundary. */
final class CfbFinalStartRecoveryRecord extends Model
{
    protected $table = 'cfb_final_start_recovery_records';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    public function save(array $options = [])
    {
        throw new LogicException('CFB recovery records are append only through the owned service.');
    }

    public function delete()
    {
        throw new LogicException('CFB recovery records cannot be deleted.');
    }

    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        throw new LogicException('CFB recovery records cannot be numerically mutated.');
    }
}
