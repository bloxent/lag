<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Database\Eloquent\Model;

/**
 * The last closer look at a server.
 *
 * @property int $server_id
 * @property string $status running, done or failed
 * @property string|null $note
 * @property int $until
 * @property int $at
 * @property array<string, mixed>|null $data what Profile::read() gives
 */
final class Picture extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'lag_profiles';

    protected $primaryKey = 'server_id';

    protected $guarded = [];

    protected $casts = ['data' => 'array', 'until' => 'integer', 'at' => 'integer'];
}
