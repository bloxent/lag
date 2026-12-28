<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What every action asks first: may this person, is this a server of ours, does the plan of the server leave it open. */
trait Guards
{
    private function let(Request $request, Server $server, string ...$rights): User
    {
        $user = $request->user();
        foreach (['ext.lag.view', ...$rights] as $right) {
            throw_unless($user?->can($right, $server), new AuthorizationException);
        }
        throw_unless(Place::fits($server), new Refused('game', 404));
        throw_unless(Allowed::open($server), new AuthorizationException);

        return $user;
    }
}
