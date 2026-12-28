<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Database\Eloquent\Model;

/**
 * Some minutes in which the ticks were written down, to compare them with others.
 *
 * @property int $id
 * @property int $server_id
 * @property string $by
 * @property string $status running, done or failed
 * @property int $minutes
 * @property int $at
 * @property array{samples?: list<array<string, mixed>>, note?: string} $data
 */
final class Measure extends Model
{
    protected $table = 'lag_measures';

    protected $guarded = [];

    protected $casts = ['data' => 'array', 'at' => 'integer'];
}
