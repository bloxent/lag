<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Database\Eloquent\Model;

/**
 * A slow time, with what was seen around it.
 *
 * @property int $id
 * @property int $server_id
 * @property int $at
 * @property array<string, mixed> $data
 */
final class Moment extends Model
{
    public $timestamps = false;

    protected $table = 'lag_moments';

    protected $guarded = [];

    protected $casts = ['data' => 'array', 'at' => 'integer'];
}
