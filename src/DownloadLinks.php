<?php
/**
 * Large digital files sent by Apache instead of PHP (config digital_download_links, off by default): shared hosting may cut a
 * PHP response after a few minutes, so a slow line never gets a large file whole.
 *
 * The worker keeps a stock of hard links to each large file, in directories with random names below <shop>/download-links/.
 * download.php checks the purchase as always, counts the download, hands one link to the entitlement and redirects to it.
 * The link works for whoever has it until it expires, the order is refunded or the entitlement revoked; then the worker
 * deletes it (a transfer already running goes on). The files themselves stay outside the web root. The links are made by the
 * worker because the web server's PHP may see the two directories as different filesystems, where link() fails.
 */
final class DownloadLinks
{
    public const DIR = 'download-links';
    private const TABLE = 'digital_download_links';
    /** The names .htaccess and deploy/nginx.conf serve below DIR: archives, installers, documents and media, never a script. */
    private const FILE = '/^[A-Za-z0-9._-]+\.(?:zip|7z|rar|gz|exe|msi|dmg|pkg|iso|pdf|epub|mobi|mp3|wav|flac|mp4|mov)$/Di';
    /** Apache may run a handler for any extension of a name (setup.php.zip). */
    private const SCRIPT = '/\.(?:php(?:[0-9]+|s)?|phtml?|phar|cgi|pl|py|sh|var|asis|i?map)\./i';
    /** A directory without a row younger than this may be one another worker is just making. */
    private const ORPHAN_SECONDS = 3600;
    private static ?string $rootOverride = null;

    public static function setRootForTesting(?string $root): void
    {
        self::$rootOverride = $root;
    }

    public static function enabled(): bool
    {
        return (DigitalDelivery::config()['digital_download_links'] ?? false) === true;
    }

    /**
     * The link for a download of $entitlement from byte $rangeStart: its path below the shop's base URL, null when PHP has to
     * send the file (off, a small file, no link in stock, a resume of a download PHP sent), or false when the download limit
     * is spent. A new link counts one download; while it is valid the same entitlement gets it again without counting.
     */
    public static function open(array $entitlement, string $path, int $rangeStart, ?int $now = null): string|false|null
    {
        if (!self::enabled() || !Db::tableExists(self::TABLE)) return null;
        $now ??= time();
        $id = (int)$entitlement['id'];
        $live = self::live($id, $now);
        if ($live !== null) return $live;
        $file = $rangeStart > 0 ? null : self::linkName($path, $entitlement);
        if ($file === null) return null;

        $db = Db::get();
        self::dropWhere('entitlement_id = ? AND expires_at < ?', [$id, $now]); // an entitlement has one link at a time (UNIQUE)
        $stock = $db->prepare('SELECT id, dir, link_file FROM ' . self::TABLE . ' WHERE asset_id = ? AND source = ? AND expires_at IS NULL');
        $stock->execute([(int)$entitlement['asset_id'], self::source($path, $file, $entitlement)]);
        $until = $now + max(1, (int)(DigitalDelivery::config()['digital_download_link_minutes'] ?? 120)) * 60;
        if (($entitlement['expires_at'] ?? null) !== null) $until = min($until, (int)$entitlement['expires_at']);
        $free = $stock->fetchAll(PDO::FETCH_ASSOC);
        shuffle($free); // customers clicking at the same time should not all reach for the same link
        $failed = null;
        foreach ($free as $row) {
            if (!is_file(self::path($row))) continue;
            $db->beginTransaction();
            try {
                $take = $db->prepare('UPDATE ' . self::TABLE . ' SET entitlement_id = ?, expires_at = ? WHERE id = ? AND expires_at IS NULL');
                $take->execute([$id, $until, (int)$row['id']]);
                $taken = $take->rowCount() === 1;
                $counted = $taken && DigitalDelivery::consume($id, $now);
                $counted ? $db->commit() : $db->rollBack();
            } catch (PDOException $e) {
                if ($db->inTransaction()) $db->rollBack();
                // A second click at the same time took a link for this entitlement first (UNIQUE): use that one.
                $live = self::live($id, $now);
                if ($live !== null) return $live;
                $failed = $e; // a deadlock with another customer's click: the next link may work
                continue;
            }
            if ($counted) return self::url($row);
            if ($taken) return false;
        }
        $live = self::live($id, $now);
        if ($live === null && $failed !== null) Logger::exception('download_links.claim_failed', $failed);
        return $live;
    }

    /** The path of the entitlement's link that still works, or null. */
    public static function live(int $entitlementId, ?int $now = null): ?string
    {
        if (!self::enabled() || !Db::tableExists(self::TABLE)) return null;
        $stmt = Db::get()->prepare('SELECT dir, link_file FROM ' . self::TABLE . ' WHERE entitlement_id = ? AND expires_at >= ?');
        $stmt->execute([$entitlementId, $now ?? time()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row && is_file(self::path($row)) ? self::url($row) : null;
    }

    /**
     * Worker, every run: deletes the links that expired, whose order no longer pays for them or whose file changed, and fills
     * the stock of each large file up again. Turned off, it deletes all of them.
     * @return array{created:int, removed:int}
     */
    public static function maintain(?int $now = null): array
    {
        $done = ['created' => 0, 'removed' => 0];
        if (!Db::tableExists(self::TABLE) || (!self::enabled() && !is_dir(self::root()))) return $done;
        $now ??= time();
        clearstatcache();
        $files = self::enabled() ? self::linkedFiles() : [];
        $free = array_fill_keys(array_keys($files), 0);
        $known = [];
        foreach (Db::get()->query('SELECT * FROM ' . self::TABLE)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $asset = (int)$row['asset_id'];
            $taken = $row['expires_at'] !== null;
            $keep = isset($files[$asset]) && is_file(self::path($row)) && ($taken
                ? (int)$row['expires_at'] >= $now && DigitalDelivery::stillCovered((int)$row['entitlement_id'])
                : $row['source'] === $files[$asset]['source']);
            // A free link download.php takes right now is left alone; the next run looks at it again.
            if (!$keep && self::dropWhere('id = ?' . ($taken ? '' : ' AND expires_at IS NULL'), [(int)$row['id']]) === 1) {
                $done['removed']++;
                continue;
            }
            $known[(string)$row['dir']] = true;
            if (!$taken) $free[$asset] = ($free[$asset] ?? 0) + 1;
        }
        foreach (is_dir(self::root()) ? (scandir(self::root()) ?: []) : [] as $dir) {
            if (!preg_match('/^[0-9a-f]{64}$/D', $dir) || isset($known[$dir])) continue;
            if (self::enabled() && (int)@filemtime(self::root() . '/' . $dir) > $now - self::ORPHAN_SECONDS) continue;
            self::removeDirectory($dir);
            $done['removed']++;
        }
        $stock = max(1, (int)(DigitalDelivery::config()['digital_download_link_stock'] ?? 10));
        $failed = [];
        foreach ($files as $asset => $file) {
            for ($i = $free[$asset]; $i < $stock; $i++) {
                if (!self::create($asset, $file, $now)) {
                    $failed[] = $asset;
                    break;
                }
                $done['created']++;
            }
        }
        // Downloads still work, sent by PHP. The web worker cannot link on every hosting, so only cron reports it.
        if ($failed !== [] && !defined('BBE_WEB_WORKER')) Logger::warning('download_links.create_failed', ['assets' => $failed]);
        return $done;
    }

    /** @return array<int, array{path:string, file:string, source:string}> the active files large enough for a link, by asset id */
    private static function linkedFiles(): array
    {
        $files = [];
        foreach (Db::get()->query('SELECT id, storage_path, download_name FROM digital_assets WHERE active = 1')->fetchAll(PDO::FETCH_ASSOC) as $asset) {
            $path = DigitalDelivery::resolvedPath($asset);
            $file = $path === null ? null : self::linkName($path, $asset);
            if ($path !== null && $file !== null) $files[(int)$asset['id']] = ['path' => $path, 'file' => $file, 'source' => self::source($path, $file, $asset)];
        }
        return $files;
    }

    /** The file name of a link to $path, or null when PHP sends the file: it is small, or its type is not served below DIR. */
    private static function linkName(string $path, array $asset): ?string
    {
        if ((int)@filesize($path) < max(0, (int)(DigitalDelivery::config()['digital_download_link_min_mb'] ?? 50)) * 1048576) return null;
        $name = str_replace(' ', '_', DigitalDelivery::safeDownloadName($asset));
        return preg_match(self::FILE, $name) && !preg_match(self::SCRIPT, $name) && $name[0] !== '.' ? $name : null;
    }

    /**
     * Changes when the file is replaced or renamed: a link in stock would still hold the old one. Uses the stored path, not
     * the absolute one: the web server's PHP may see the same file under another absolute path than the worker.
     */
    private static function source(string $path, string $file, array $asset): string
    {
        return hash('sha256', implode('|', [(string)$asset['storage_path'], (int)@filesize($path), (int)@filemtime($path), $file]));
    }

    /** @param array{path:string, file:string, source:string} $file */
    private static function create(int $asset, array $file, int $now): bool
    {
        // The web server reads the link as another user; the directory that holds the file stays private.
        $mode = (int)@fileperms($file['path']) & 0777;
        if (($mode & 0004) === 0 && !@chmod($file['path'], $mode | 0044)) return false;
        $dir = bin2hex(random_bytes(32));
        $target = self::root() . '/' . $dir;
        foreach ([self::root(), $target] as $path) {
            if (is_dir($path)) continue;
            if (!@mkdir($path, 0755) && !is_dir($path)) return false;
            @chmod($path, 0755);
        }
        if (!@link($file['path'], $target . '/' . $file['file'])) {
            @rmdir($target);
            return false;
        }
        Db::get()->prepare('INSERT INTO ' . self::TABLE . ' (asset_id, dir, link_file, source, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$asset, $dir, $file['file'], $file['source'], $now]);
        return true;
    }

    /** Deletes the matching links, the row first: a link another process has just taken no longer matches and stays. */
    private static function dropWhere(string $condition, array $params): int
    {
        $find = Db::get()->prepare('SELECT id, dir FROM ' . self::TABLE . ' WHERE ' . $condition);
        $find->execute($params);
        $dropped = 0;
        foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $delete = Db::get()->prepare('DELETE FROM ' . self::TABLE . ' WHERE id = ? AND ' . $condition);
            $delete->execute([(int)$row['id'], ...$params]);
            if ($delete->rowCount() !== 1) continue;
            self::removeDirectory((string)$row['dir']);
            $dropped++;
        }
        return $dropped;
    }

    private static function removeDirectory(string $dir): void
    {
        $path = self::root() . '/' . $dir;
        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $file) {
            if ($file !== '.' && $file !== '..') @unlink($path . '/' . $file);
        }
        @rmdir($path);
    }

    private static function root(): string
    {
        return (self::$rootOverride ?? dirname(__DIR__)) . '/' . self::DIR;
    }

    private static function path(array $row): string
    {
        return self::root() . '/' . $row['dir'] . '/' . $row['link_file'];
    }

    private static function url(array $row): string
    {
        return '/' . self::DIR . '/' . $row['dir'] . '/' . $row['link_file'];
    }
}
