<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

/** The speed settings, the start of Java, and the way back. */
final class SettingsController
{
    use Guards;

    public function index(Request $request, Server $server): JsonResponse
    {
        $user = $this->let($request, $server, 'ext.lag.settings', 'file.read', 'file.read-content');
        $files = new ServerFiles($server);
        $software = Place::software($server, $files);
        $settings = new Settings($server, $files, $software);
        $seen = DB::table('lag_seen')->where('server_id', $server->id)->first();
        // What was seen long ago says nothing about now.
        $verdict = $seen !== null && $seen->at > time() - 7200 ? $seen->verdict : 'unknown';
        $picture = Closer::state($server);
        $shares = Causes::shares($picture['at'] > time() - 86400 ? $picture['data'] : null);
        $rows = [];
        foreach ($settings->found as $id => $here) {
            $dial = Dials::all()[$id];
            $rows[] = ['id' => $id, 'group' => $dial['group'], 'type' => $dial['type'], 'file' => $here['file'], 'place' => $here['place'], 'value' => $here['value'], 'usual' => $dial['usual'],
                'advice' => $settings->advice($id, $verdict, $shares), 'min' => $dial['min'] ?? null, 'max' => $dial['max'] ?? null, 'choices' => $dial['choices'] ?? []];
        }
        $start = Start::of($server, $files);
        $java = Start::java($server);
        // The node gives the container a little more than the plan says; Java counts from that.
        $limit = rescue(fn (): int => (new Console($server))->use()['memory_limit'], 0, false) ?: $server->memory;

        return new JsonResponse([
            'rows' => $rows, 'marks' => (object) $settings->marks(), 'closed' => (object) $settings->closed, 'verdict' => $verdict, 'closer' => $shares !== [],
            'sets' => array_map($settings->set(...), array_flip(Dials::SETS)),
            'writes' => $user->can('file.update', $server) && $user->can('file.create', $server) && $user->can('file.delete', $server), 'software' => $software['id'],
            'start' => ['way' => $start->way, 'open' => $start->open($user), 'flags' => $start->shows($user) ? $start->flags : null, 'collector' => $start->collector(), 'java' => $java, 'heap' => $start->heap($limit), 'memory' => $limit,
                'sets' => (object) ($start->shows($user) ? $start->sets($java) : [])],
            'changes' => Change::query()->where('server_id', $server->id)->where(fn ($some) => $some->whereIn('status', ['done', 'back'])->orWhere('updated_at', '<', now()->subMinutes(3)))->latest('id')->limit(20)->get()->map(fn (Change $one): array => [
                'id' => $one->id, 'by' => $one->by, 'kind' => $one->kind, 'status' => $one->status === 'back' ? 'back' : 'done', 'at' => $one->created_at->toAtomString(),
                'values' => (object) array_map(fn (array $v): array => ['was' => $v['was'], 'to' => $v['to']], $one->data['values'] ?? []), 'set' => $one->data['set'] ?? null,
            ])->all(),
        ]);
    }

    public function save(Request $request, Server $server): JsonResponse
    {
        $user = $this->let($request, $server, 'ext.lag.settings', 'file.read', 'file.read-content', 'file.update', 'file.create', 'file.delete');
        $values = $request->input('values');
        $marks = $request->input('marks');
        throw_unless(is_array($values) && $values !== [] && count($values) <= 60 && is_array($marks), new Refused('value', 422));
        $change = $this->alone($server, fn (): ?Change => Settings::of($server)->save($user, $values, $marks));

        return new JsonResponse(['id' => $change?->id, 'running' => $this->running($server)]);
    }

    public function start(Request $request, Server $server): JsonResponse
    {
        $user = $this->let($request, $server, 'ext.lag.start', 'startup.read');
        $asked = $request->validate(['set' => ['required', 'string', 'in:g1,zgc'], 'saw' => ['present', 'nullable', 'string', 'max:5000']]);
        $change = $this->alone($server, fn (): Change => Start::of($server->fresh(), new ServerFiles($server))->save($user, $asked['set'], (string) $asked['saw'], Start::java($server)));

        return new JsonResponse(['id' => $change->id, 'running' => $this->running($server)]);
    }

    public function back(Request $request, Server $server, int $change): JsonResponse
    {
        $user = $this->let($request, $server);
        $one = Change::query()->where('server_id', $server->id)->find($change) ?? throw new Refused('gone', 404);
        $this->let($request, $server, ...($one->kind === 'start' ? ['ext.lag.start', 'startup.read'] : ['ext.lag.settings', 'file.read', 'file.read-content', 'file.update', 'file.create', 'file.delete']));
        $left = $this->alone($server, function () use ($server, $user, $one): array {
            // "writing" is left where the panel was ended in the middle; what was written then can still come back.
            throw_if($one->refresh()->status === 'back', new Refused('nothing_back'));
            if ($one->kind === 'start') {
                Start::of($server->fresh(), new ServerFiles($server))->back($user, $one);

                return [];
            }

            return Settings::of($server)->back($one);
        });

        return new JsonResponse(['left' => $left, 'running' => $this->running($server)]);
    }

    private function alone(Server $server, \Closure $do): mixed
    {
        try {
            return Refused::locked("lag:files:$server->id", 90, 3, $do);
        } finally {
            Cache::forget("lag:values:$server->id");
        }
    }

    /** Whether it has to be started anew for this to count. The change is made; not knowing this is no reason to say it failed. */
    private function running(Server $server): bool
    {
        return (bool) rescue(fn (): bool => (new Console($server))->use()['state'] !== 'offline', true, false);
    }
}
