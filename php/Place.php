<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** Whether a server runs Minecraft (Java), and which program and version it is, seen from its files. */
final class Place
{
    /** Programs that write the settings files of Paper. */
    public const array PAPER = ['paper', 'purpur', 'folia'];

    public static function fits(Server $server): bool
    {
        $name = mb_strtolower((string) $server->egg->name);
        $chosen = array_filter(array_map(fn (mixed $one): string => mb_strtolower(trim((string) $one)), (array) (new ExtensionSettings('lag')->get('eggs') ?? [])));
        if ($chosen !== []) {
            return in_array($name, $chosen, true);
        }
        // Proxies have no ticks, and Bedrock none of the commands used here.
        if (preg_match('/bungee|velocity|waterfall|travertine|geyser|bedrock|pocketmine|nukkit|powernukkit/', $name) === 1) {
            return false;
        }

        return in_array('eula', (array) ($server->egg->inherit_features ?? $server->egg->features ?? []), true)
            || (preg_match('/minecraft|paper|purpur|folia|spigot|bukkit|vanilla|forge|fabric|quilt|sponge|curseforge|modrinth|ftb/', $name) === 1 && preg_match('/\bjava\b|\.jar/', (string) $server->startup) === 1);
    }

    /**
     * @return array{id: string, version: string|null, folia: bool, plugins: int, worlds: int, spark: bool}
     */
    public static function software(Server $server, ServerFiles $files): array
    {
        return Cache::remember("lag:software:{$server->id}", 600, fn (): array => self::look($files));
    }

    private static function look(ServerFiles $files): array
    {
        $root = $files->in('');
        $global = isset($root['config']) ? $files->in('config') : [];
        $modern = isset($global['paper-global.yml']);
        // Folia writes a part of its own into the same file.
        $folia = $modern && preg_match('/^threaded-regions:/m', (string) $files->text('config/paper-global.yml')) === 1;
        $libraries = isset($root['libraries']) ? $files->in('libraries/net') : [];
        $id = match (true) {
            isset($root['purpur.yml']) => 'purpur',
            $folia => 'folia',
            $modern || isset($root['paper.yml']) => 'paper',
            isset($root['spigot.yml']) || isset($root['bukkit.yml']) => 'spigot',
            isset($libraries['neoforged']) => 'neoforge',
            isset($libraries['minecraftforge']) => 'forge',
            isset($root['.quilt']) || isset($root['quilt-server-launch.jar']) => 'quilt',
            isset($root['.fabric']) || isset($root['fabric-server-launch.jar']) => 'fabric',
            isset($root['server.properties']) => 'vanilla',
            default => 'unknown',
        };
        $worlds = $looked = 0;
        foreach ($root as $name => $entry) {
            // Worlds lie in the root; the look into each is left out where there are very many folders.
            if ($entry['folder'] && ! $entry['link'] && ! in_array($name, ['config', 'plugins', 'mods', 'logs', 'libraries', 'versions', 'cache', '.cache'], true) && ++$looked <= 30) {
                $worlds += isset($files->in((string) $name)['level.dat']) ? 1 : 0;
            }
        }
        $jars = fn (string $folder): array => array_filter(isset($root[$folder]) ? $files->in($folder) : [], fn (array $one, string|int $name): bool => ! $one['folder'] && str_ends_with((string) $name, '.jar'), ARRAY_FILTER_USE_BOTH);
        $all = $jars('plugins') + $jars('mods');

        return ['id' => $id, 'version' => self::version($files, $id, $root), 'folia' => $folia, 'plugins' => count($all), 'worlds' => $worlds, 'spark' => array_any(array_keys($all), fn (string|int $name): bool => stripos((string) $name, 'spark') !== false)];
    }

    /** @param array<string, array{size: int, changed: string, folder: bool, link: bool}> $root */
    private static function version(ServerFiles $files, string $id, array $root): ?string
    {
        if (isset($root['version_history.json'])) {
            $said = (string) (json_decode((string) $files->text('version_history.json', 20_000), true)['currentVersion'] ?? '');
            if (preg_match('/MC: (\d+(?:\.\d+)+)/', $said, $part) === 1 || preg_match('/^(\d+(?:\.\d+)+)/', $said, $part) === 1) {
                return $part[1];
            }
        }
        if ($id === 'forge') {
            return self::newest($files->in('libraries/net/minecraftforge/forge'));
        }
        // The program unpacks itself into a folder named after the version.
        return self::newest(isset($root['versions']) ? $files->in('versions') : []);
    }

    /** @param array<string, array{size: int, changed: string, folder: bool, link: bool}> $folders */
    private static function newest(array $folders): ?string
    {
        $folders = array_filter($folders, fn (array $one, string|int $name): bool => $one['folder'] && preg_match('/^\d+\.\d/', (string) $name) === 1, ARRAY_FILTER_USE_BOTH);
        uasort($folders, fn (array $one, array $other): int => strcmp($other['changed'], $one['changed']));

        return preg_match('/^\d+(?:\.\d+)+/', (string) array_key_first($folders), $part) === 1 ? $part[0] : null;
    }

    /** Whether a version is at least this one. The versions with the year in front are newer than all of 1.x. */
    public static function from(?string $version, string $least): bool
    {
        return $version !== null && version_compare($version, $least, '>=');
    }

    /** The Java the makers name for a version. Null: not known. Source: docs.papermc.io, "Getting started", and Minecraft's own version files. */
    public static function java(?string $version): ?int
    {
        return match (true) {
            $version === null => null,
            self::from($version, '26.1') => 25,
            self::from($version, '1.20') => 21,
            self::from($version, '1.17') => 17,
            default => null,
        };
    }
}
