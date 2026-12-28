<?php

declare(strict_types=1);

namespace Lag;

use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Daemon\FilesClient;

/** The files of one server, through the node. Paths are always seen from the root of the server, without a slash in front. */
final class ServerFiles
{
    private const string FRESH = '.lag-new';

    private const string BEFORE = '.lag-old';

    private readonly FilesClient $files;

    /** @var array<string, array<string, array{size: int, changed: string, folder: bool, link: bool}>> */
    private array $listed = [];

    public function __construct(private readonly Server $server)
    {
        $this->files = Daemon::server($server)->files();
    }

    /** @return array<string, array{size: int, changed: string, folder: bool, link: bool}> empty when the folder is not there */
    public function in(string $folder): array
    {
        $folder = trim($folder, '/');
        if (isset($this->listed[$folder])) {
            return $this->listed[$folder];
        }
        // The node answers 500 for a folder that is not there, and writes it into its log. So from the root on, one after the other.
        if ($folder !== '') {
            $above = $this->in(self::above($folder))[basename($folder)] ?? null;
            if ($above === null || ! $above['folder'] || $above['link']) {
                return [];
            }
        }
        // Not getDirectory(): it checks every entry with the validator, which runs out of memory in large folders.
        $body = DaemonConnection::forNode($this->server->node)->request('GET', "/api/servers/{$this->server->uuid}/files/list-directory", ['query' => ['directory' => "/$folder"]])->body();
        throw_if(strlen($body) > 8_000_000, new Refused('unreadable'));
        $found = json_decode($body, true, 16);
        throw_unless(is_array($found), new Refused('unreadable'));
        $all = [];
        foreach ($found as $file) {
            if (is_array($file) && is_string($file['name'] ?? null)) {
                $all[$file['name']] = ['size' => (int) ($file['size'] ?? 0), 'changed' => (string) ($file['modified'] ?? ''), 'folder' => ($file['file'] ?? true) !== true, 'link' => (bool) ($file['symlink'] ?? false)];
            }
        }

        return $this->listed[$folder] = $all;
    }

    /** @return array{size: int, changed: string, folder: bool, link: bool}|null */
    public function entry(string $path): ?array
    {
        return $this->in(self::above($path))[basename($path)] ?? null;
    }

    public function has(string $path): bool
    {
        return $this->entry($path) !== null;
    }

    /** Null: not there, a folder, a link (it could lead anywhere) or larger than asked for. */
    public function text(string $path, int $most = 1_000_000): ?string
    {
        $there = $this->entry($path);
        if ($there === null && isset($this->in(self::above($path))[basename($path).self::BEFORE])) {
            // A write that broke off between its two steps: the file from before is put back.
            $this->files->renameFiles('/', [['from' => $path.self::BEFORE, 'to' => $path]]);
            $this->listed = [];
            $there = $this->entry($path);
        }
        if ($there === null || $there['folder'] || $there['link'] || $there['size'] > $most) {
            return null;
        }

        return $this->files->getContent("/$path");
    }

    /**
     * Never leaves a cut file: the new one is written beside the old one, measured, and only then takes its place.
     *
     * @param  string  $expect  what the file is thought to hold: when it holds something else by then, nothing is written
     */
    public function write(string $path, string $bytes, string $expect): void
    {
        [$new, $old] = [$path.self::FRESH, $path.self::BEFORE];
        try {
            $this->files->putContent("/$new", $bytes);
            $this->listed = [];
            throw_if(($this->entry($new)['size'] ?? null) !== strlen($bytes), new Refused('disk_full', 507));
            throw_if($this->text($path) !== $expect, new Refused('changed', 409, ['file' => $path]));
            isset($this->in(self::above($path))[basename($old)]) && $this->files->deleteFiles('/', [$old]);
            $this->files->renameFiles('/', [['from' => $path, 'to' => $old]]);
        } catch (\Throwable $problem) {
            // Nothing has happened to the file itself yet.
            rescue(fn () => $this->files->deleteFiles('/', [$new]), report: false);
            $this->listed = [];
            throw $problem;
        }
        $this->listed = [];
        try {
            $this->files->renameFiles('/', [['from' => $new, 'to' => $path]]);
        } catch (DaemonConnectionException $problem) {
            // Should this fail too, the next look at the file puts it back.
            rescue(fn () => $this->files->renameFiles('/', [['from' => $old, 'to' => $path]]), report: false);
            rescue(fn () => $this->files->deleteFiles('/', [$new]), report: false);
            throw $problem;
        }
        rescue(fn () => $this->files->deleteFiles('/', [$old]), report: false);
        Activity::event('server:file.write')->subject($this->server)->property('file', "/$path")->log();
    }

    public function remove(string $path): void
    {
        $this->files->deleteFiles('/', [$path]);
        $this->listed = [];
    }

    private static function above(string $path): string
    {
        return str_contains($path, '/') ? dirname($path) : '';
    }
}
