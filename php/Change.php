<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Database\Eloquent\Model;

/**
 * Settings that were changed here, with what they were before: that is how they come back.
 *
 * @property int $id
 * @property int $server_id
 * @property string $by
 * @property string $kind settings, start or back
 * @property string $status writing, done, failed or back
 * @property array<string, mixed> $data
 * @property \Carbon\CarbonInterface $created_at
 */
final class Change extends Model
{
    protected $table = 'lag_changes';

    protected $guarded = [];

    protected $casts = ['data' => 'array', 'at' => 'integer'];
}
