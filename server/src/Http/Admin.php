<?php

declare(strict_types=1);

namespace GdlWeb\Http;

use GdlWeb\Settings;
use GdlWeb\Storage\LibraryFolders;
use GdlWeb\Storage\LibrarySync;
use GdlWeb\Storage\ObjectStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * Admin page (admin.html): collections, upload, visibility, links. Actions "admin-…" of api.php.
 *
 * Login: the password of config.json "admin" (password_hash), a session of 8 hours as a random token in an
 * HttpOnly cookie (only its hash is stored, storage/admin/). Without a password it works only where config.json allows
 * this computer ("admin": {"local": true}, api.php checks the loopback address too), else it is off. Every changing request needs the header
 * "X-GDL-Admin: 1" — a page of another site cannot send it (no CORS) — and the cookie is SameSite=Strict.
 */
final class Admin
{
    public const string COOKIE = 'gdlweb_admin';
    public const int LIFETIME = 8 * 3600;

    public function __construct(
        private readonly ObjectStore $store,
        private readonly LibraryFolders $folders,
        private readonly string $stateDir,
        private readonly string $client,
        private readonly bool $local,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>, 2?: ?string} status, payload, new cookie value ("" = delete)
     */
    public function handle(string $action, string $method, array $body, ?string $cookie, bool $headerOk): array
    {
        $enabled = Settings::adminPassword() !== null || $this->local;
        if (!$enabled) {
            return [403, ['ok' => false, 'error' => 'Die Verwaltung ist auf diesem Server nicht eingerichtet (Passwort in config.json, siehe Handbuch)']];
        }
        $loggedIn = Settings::adminPassword() === null ? $this->local : $this->session($cookie);
        if ($action === 'admin-status') {
            return [200, ['ok' => true, 'loggedIn' => $loggedIn, 'password' => Settings::adminPassword() !== null, 'embed' => Settings::embed(),
                'writable' => Settings::libraryWritable()]];
        }
        if ($method !== 'POST' || !$headerOk) {
            return [400, ['ok' => false, 'error' => 'Ungültige Anfrage']];
        }
        if ($action === 'admin-login') {
            return $this->login((string) ($body['password'] ?? ''));
        }
        if ($action === 'admin-logout') {
            $this->endSession($cookie);
            return [200, ['ok' => true], ''];
        }
        if (!$loggedIn) {
            return [401, ['ok' => false, 'error' => 'Bitte anmelden']];
        }
        $id = is_string($body['id'] ?? null) ? $body['id'] : '';
        if (!Settings::libraryWritable() && in_array($action, ['admin-create', 'admin-delete', 'admin-upload', 'admin-delete-object'], true)) {
            return [403, ['ok' => false, 'error' => 'Der Hauptordner wird hier nur gelesen – Ordner und Dateien bitte im Finder bzw. Explorer ändern']];
        }
        try {
            return match ($action) {
                'admin-folders' => [200, ['ok' => true, 'folders' => $this->folderList()]],
                'admin-create' => [200, ['ok' => true, 'id' => $this->folders->create((string) ($body['title'] ?? ''))]],
                'admin-save' => $this->save($id, $body),
                'admin-delete' => (function () use ($id) {
                    $this->folders->delete($id);
                    return [200, ['ok' => true]];
                })(),
                'admin-upload' => [200, ['ok' => true] + $this->folders->upload($id, is_array($body['files'] ?? null) ? $body['files'] : [])],
                'admin-sync' => [200, ['ok' => true] + $this->sync($id)],
                'admin-delete-object' => (function () use ($id, $body) {
                    $this->folders->deleteObject($id, (string) ($body['object'] ?? ''));
                    return [200, ['ok' => true] + $this->sync($id)];
                })(),
                default => [404, ['ok' => false, 'error' => 'Unbekannte Aktion']],
            };
        } catch (InvalidArgumentException|RuntimeException $e) {
            return [400, ['ok' => false, 'error' => $e->getMessage()]];
        }
    }

    /** Collections with their objects (for links and deleting). */
    private function folderList(): array
    {
        $objects = [];
        foreach ($this->store->list() as $o) {
            if ($o['placeable'] && $o['library'] !== null) {
                $objects[$o['library']][] = ['id' => $o['id'], 'name' => $o['name'], 'folder' => $o['folder']];
            }
        }

        return array_map(fn ($f) => $f + ['list' => $objects[$f['id']] ?? []], $this->folders->list());
    }

    /** @param array<string, mixed> $body */
    private function save(string $id, array $body): array
    {
        $changes = [];
        foreach (['title' => 'is_string', 'visible' => 'is_bool', 'openSource' => 'is_bool'] as $k => $check) {
            if (array_key_exists($k, $body) && $check($body[$k])) {
                $changes[$k] = $body[$k];
            }
        }
        $this->folders->save($id, $changes);
        // a new title or openSource goes into the library of the store with the next import
        if ($this->folders->hasSources($id) && (isset($changes['title']) || isset($changes['openSource']))) {
            $this->sync($id);
        }

        return [200, ['ok' => true]];
    }

    /** Import a collection now (after an upload) instead of waiting for the next automatic check. */
    private function sync(string $id): array
    {
        if (!$this->folders->hasSources($id)) {
            // emptied: the objects of an own collection go away with it
            if ($this->store->libraryInfo($id) !== null && str_starts_with((string) ($this->store->libraryInfo($id)['source'] ?? ''), $this->folders->root() . '/')) {
                $this->store->removeLibrary($id);
            }
            return ['status' => 'leer', 'message' => 'Keine Objekte im Ordner'];
        }
        @set_time_limit(600);
        $r = (new LibrarySync($this->store))->run(only: $id, foldersOnly: true)[0] ?? null;

        return $r === null ? ['status' => 'fehler', 'message' => 'Ordner nicht gefunden'] : ['status' => $r['status'], 'message' => $r['message']];
    }

    private function login(string $password): array
    {
        $hash = Settings::adminPassword();
        if ($hash === null) {
            return [200, ['ok' => true]]; // this computer, no password
        }
        if (!(new RateLimiter("$this->stateDir/ratelimit", 5))->allow($this->client)) {
            return [429, ['ok' => false, 'error' => 'Zu viele Versuche – bitte eine Minute warten']];
        }
        if (!password_verify($password, $hash)) {
            return [401, ['ok' => false, 'error' => 'Passwort falsch']];
        }
        $token = bin2hex(random_bytes(32));
        $dir = "$this->stateDir/sessions";
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            return [500, ['ok' => false, 'error' => 'Sitzung kann nicht gespeichert werden']];
        }
        foreach (glob("$dir/*") ?: [] as $f) {
            if (filemtime($f) < time() - self::LIFETIME) {
                @unlink($f);
            }
        }
        touch("$dir/" . hash('sha256', $token));

        return [200, ['ok' => true], $token];
    }

    private function session(?string $cookie): bool
    {
        if (!is_string($cookie) || preg_match('/^[a-f0-9]{64}$/', $cookie) !== 1) {
            return false;
        }
        $f = "$this->stateDir/sessions/" . hash('sha256', $cookie);

        return is_file($f) && filemtime($f) >= time() - self::LIFETIME;
    }

    private function endSession(?string $cookie): void
    {
        if (is_string($cookie) && preg_match('/^[a-f0-9]{64}$/', $cookie) === 1) {
            @unlink("$this->stateDir/sessions/" . hash('sha256', $cookie));
        }
    }
}
