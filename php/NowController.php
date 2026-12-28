<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

/** The first page: how it is now, why, and the closer look. */
final class NowController
{
    use Guards;

    public function here(Request $request, Server $server): JsonResponse
    {
        return new JsonResponse(['fits' => $request->user()->can('ext.lag.view', $server) && Place::fits($server)]);
    }

    public function now(Request $request, Server $server): JsonResponse
    {
        $user = $this->let($request, $server);
        $scene = Scene::of($server);
        $use = $scene['use'];
        $picture = Closer::state($server);
        $said = Causes::of($scene);
        $ways = Ticks::ways($scene['software']);

        return new JsonResponse([
            'state' => $use['state'], 'verdict' => $scene['verdict'], 'reading' => $scene['reading'], 'usual' => $scene['reading'] === null ? null : Ticks::usual($scene['reading']), 'use' => $use,
            'software' => ['id' => $scene['software']['id'], 'version' => $scene['software']['version'], 'more' => Ticks::more($scene['software'])], 'heap' => $scene['heap'], 'java' => $scene['java'],
            'ring' => Scene::ring($server), 'causes' => $said['causes'], 'ideas' => $said['ideas'],
            'picture' => ['status' => $picture['status'], 'note' => $picture['note'], 'until' => $picture['until'], 'at' => $picture['at'], 'fresh' => $scene['picture'] !== null, 'data' => self::shown($picture['data'])],
            'closer' => ['can' => in_array('spark', $ways, true) && $use['state'] === 'running', 'may' => $user->can('ext.lag.measure', $server), 'plan' => (bool) Allowed::limit($server, 'closer', true)],
        ]);
    }

    /** How far the closer look is, asked every few seconds while one runs. */
    public function closing(Request $request, Server $server): JsonResponse
    {
        $this->let($request, $server);
        $picture = Closer::state($server);

        return new JsonResponse(['status' => $picture['status'], 'note' => $picture['note'], 'until' => $picture['until'], 'at' => $picture['at']]);
    }

    public function closer(Request $request, Server $server): JsonResponse
    {
        $this->let($request, $server, 'ext.lag.measure');
        throw_unless((bool) Allowed::limit($server, 'closer', true), new Refused('plan', 403));
        Closer::begin($server);

        return $this->closing($request, $server);
    }

    /** @param array<string, mixed>|null $data @return array<string, mixed>|null */
    public static function shown(?array $data): ?array
    {
        return $data === null ? null : array_diff_key($data, ['gc' => 0, 'java' => 0]);
    }
}
