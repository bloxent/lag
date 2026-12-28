<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

/** Measurements, and two of them side by side. */
final class CompareController
{
    use Guards;

    private const int KEPT = 20;

    public function index(Request $request, Server $server): JsonResponse
    {
        $user = $this->let($request, $server);
        $asked = $request->validate(['before' => ['nullable', 'integer'], 'after' => ['nullable', 'integer']]);
        $all = Measure::query()->where('server_id', $server->id)->latest('id')->limit(self::KEPT)->get();
        $done = $all->where('status', 'done')->values();
        $after = isset($asked['after']) ? $done->firstWhere('id', (int) $asked['after']) : $done->first();
        $before = isset($asked['before']) ? $done->firstWhere('id', (int) $asked['before']) : $done->first(fn (Measure $one): bool => $after !== null && $one->id < $after->id);
        $pair = null;
        if ($before !== null && $after !== null && $before->id !== $after->id) {
            if ($before->at > $after->at) {
                [$before, $after] = [$after, $before];
            }
            $between = Change::query()->where('server_id', $server->id)->whereIn('status', ['done', 'back'])->whereBetween('created_at', [now()->setTimestamp($before->at), now()->setTimestamp($after->at)])->orderBy('id')->limit(10)->get();
            $pair = ['before' => $before->id, 'after' => $after->id, 'one' => Compare::middle($before->data['samples']), 'two' => Compare::middle($after->data['samples']),
                'changes' => $between->map(fn (Change $one): array => ['kind' => $one->kind, 'set' => $one->data['set'] ?? null, 'status' => $one->status, 'values' => (object) array_map(fn (array $v): array => ['was' => $v['was'], 'to' => $v['to']], $one->data['values'] ?? [])])->all()]
                + Compare::of($before->data['samples'], $after->data['samples']);
        }

        return new JsonResponse(['may' => $user->can('ext.lag.measure', $server), 'pair' => $pair, 'measures' => $all->map(fn (Measure $one): array => [
            'id' => $one->id, 'at' => $one->at, 'minutes' => $one->minutes, 'status' => $one->status, 'by' => $one->by, 'note' => $one->data['note'] ?? null, 'samples' => $one->data['samples'] ?? [],
        ])->all()]);
    }

    public function begin(Request $request, Server $server): JsonResponse
    {
        $user = $this->let($request, $server, 'ext.lag.measure');
        $minutes = (int) $request->validate(['minutes' => ['required', 'integer', 'in:3,5,10']])['minutes'];
        $console = new Console($server);
        throw_if($console->use()['state'] !== 'running', new Refused('offline'));
        throw_if(Ticks::ways(Place::software($server, new ServerFiles($server))) === [], new Refused('no_numbers'));
        $one = Refused::locked("lag:measure:$server->id", 10, 3, function () use ($server, $user, $minutes): Measure {
            throw_if(Measure::query()->where('server_id', $server->id)->where('status', 'running')->exists(), new Refused('measuring'));

            return Measure::query()->create(['server_id' => $server->id, 'by' => $user->username, 'status' => 'running', 'minutes' => $minutes, 'at' => time(), 'data' => ['samples' => []]]);
        });
        ServerLook::dispatch($server->id);
        $old = Measure::query()->where('server_id', $server->id)->latest('id')->skip(self::KEPT)->take(100)->pluck('id');
        $old->isEmpty() || Measure::query()->whereIn('id', $old)->delete();

        return new JsonResponse(['id' => $one->id]);
    }

    /** Calls one off that runs, or deletes one that is over. */
    public function drop(Request $request, Server $server, int $measure): JsonResponse
    {
        $this->let($request, $server, 'ext.lag.measure');
        $one = Measure::query()->where('server_id', $server->id)->find($measure) ?? throw new Refused('gone', 404);
        $one->delete();

        return new JsonResponse(['done' => true]);
    }
}
