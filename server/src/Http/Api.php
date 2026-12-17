<?php

declare(strict_types=1);

namespace GdlWeb\Http;

use GdlWeb\Service\ModelService;
use GdlWeb\Service\ParameterService;
use GdlWeb\Storage\ObjectStore;
use GdlWeb\Version;

/**
 * JSON API. Never returns GDL source code or file paths.
 */
final class Api
{
    /**
     * @param array<string, mixed>|null $dev local live preview: which object is shown (see public/api.php)
     */
    public function __construct(
        private readonly ObjectStore $objects,
        private readonly bool $detailedErrors = false,
        private readonly ?array $dev = null,
        private readonly ?ResultCache $cache = null,
        private readonly ?\GdlWeb\Storage\LibraryFolders $folders = null,
    )
    {
    }

    /**
     * Objects that can be shown on their own: placeable library parts only (macros are
     * reached through CALL). Optional filters: lib= or ordner=<collection id>[,<id>…], gsm=<name>[,<name>…];
     * objects named with gsm= are listed even if they are not placeable. Collections hidden by the admin
     * (LibraryFolders) are left out unless named in lib=/ordner=; id=<object> is always listed (embedding).
     */
    private function objectList(array $query): array
    {
        $libParam = is_string($query['ordner'] ?? null) && $query['ordner'] !== '' ? $query['ordner'] : (is_string($query['lib'] ?? null) ? $query['lib'] : '');
        $libs = $libParam !== '' ? array_map('trim', explode(',', $libParam)) : [];
        $names = is_string($query['gsm'] ?? null) && $query['gsm'] !== '' ? array_map(fn ($n) => mb_strtolower(trim($n)), explode(',', $query['gsm'])) : [];
        $wanted = is_string($query['id'] ?? null) ? $query['id'] : '';
        $visible = $this->folders !== null && $libs === [] && $names === [] ? array_flip($this->folders->visibleIds()) : null;
        $out = [];
        foreach ($this->objects->list() as $o) {
            if ($o['id'] !== $wanted) {
                // explicitly named objects are shown even if not placeable (e.g. selfGDL macro examples)
                // live preview (development): macros are listed too
                if ((!$o['placeable'] && $names === [] && $this->dev === null) || ($libs !== [] && !in_array($o['library'], $libs, true))
                    || ($names !== [] && !in_array(mb_strtolower($o['name']), $names, true))
                    || ($visible !== null && $o['library'] !== null && !isset($visible[$o['library']]))) {
                    continue;
                }
            }
            unset($o['placeable']);
            // packages of Archicad 28+: the name in the language of the viewer (name stays the GSM name for ?gsm=)
            $label = $o['library'] !== null ? (\GdlWeb\Storage\ObjectTexts::forLibraries([$o['library']])['files'][$o['name']] ?? null) : null;
            if ($label !== null && $label !== $o['name']) {
                $o['label'] = $label;
            }
            $out[] = $o;
        }

        return $out;
    }

    /** Collections a visitor may choose (folder choice of the object selection): id, title, number of objects. */
    private function folderList(array $query): array
    {
        if ($this->folders === null) {
            return [];
        }
        $only = is_string($query['ordner'] ?? null) && $query['ordner'] !== '' ? array_map('trim', explode(',', $query['ordner'])) : null;
        $out = [];
        foreach ($this->folders->list() as $f) {
            if (($only === null ? $f['visible'] : in_array($f['id'], $only, true)) && $f['objects'] > 0) {
                $out[] = ['id' => $f['id'], 'title' => $f['title'], 'objects' => $f['objects']];
            }
        }

        return $out;
    }

    /**
     * Reading of the collections in progress (desktop app: bin/sync-sources.php --ordner writes
     * <storage>/cache/sync-progress.json): running, n of total, title of the collection; "available" only where such
     * a reading happens at all. A running state older than 10 minutes counts as ended (process killed).
     *
     * @return array<string, mixed>
     */
    private static function syncStatus(): array
    {
        $s = json_decode((string) @file_get_contents(\GdlWeb\Settings::storage() . '/cache/sync-progress.json'), true);
        if (!is_array($s)) {
            return ['available' => false, 'running' => false];
        }
        $running = ($s['running'] ?? false) === true && time() - (int) ($s['at'] ?? 0) < 600;

        return ['available' => true, 'running' => $running, 'n' => (int) ($s['n'] ?? 0), 'total' => (int) ($s['total'] ?? 0),
            'title' => (string) ($s['title'] ?? ''), 'changed' => (int) ($s['changed'] ?? 0), 'at' => (int) ($s['at'] ?? 0)];
    }

    private static function uploadEnabled(): bool
    {
        return \GdlWeb\Settings::upload();
    }

    /** UI picture of an object: returns the file to stream (never anything outside the object's image list). */
    private function image(array $query): array
    {
        $id = is_string($query['id'] ?? null) ? $query['id'] : '';
        $name = is_string($query['name'] ?? null) ? $query['name'] : '';
        // "@preview": the picture of the object choice (embedded index 0, else a made one)
        $img = $name === '@preview' ? $this->objects->previewImage($id) : $this->objects->image($id, $name);
        if ($img === null) {
            return [404, ['ok' => false, 'error' => 'Bild nicht gefunden']];
        }

        return [200, ['__file' => $img[0], '__mime' => $img[1]]];
    }

    /** @param array<string, mixed> $body decoded JSON body (POST) */
    private function parameters(array $query, array $body, bool $withModel = false): array
    {
        $id = is_string($query['id'] ?? null) ? $query['id'] : '';
        if (!$this->objects->has($id)) {
            return [404, ['ok' => false, 'error' => 'Objekt nicht gefunden']];
        }
        $values = is_array($body['values'] ?? null) ? $body['values'] : [];
        $changed = is_string($body['changed'] ?? null) ? $body['changed'] : '';
        $button = is_numeric($body['button'] ?? null) ? (float) $body['button'] : 0.0;
        $newValue = $body['value'] ?? null;
        $views = is_array($body['views'] ?? null) ? array_values(array_intersect($body['views'], ['3d', '2d', 'ui'])) : ['3d', 'ui'];
        // wall build-up around doors/windows: only a known favourite (WallPresets), else the context default
        $wall = is_string($body['wall'] ?? null) && \GdlWeb\Service\WallPresets::find($body['wall']) !== null ? $body['wall'] : '';
        // position of a door/window in the wall: three switches, nothing else
        $place = ModelService::placement(is_array($body['place'] ?? null) ? $body['place'] : []);

        $detailed = $this->detailedErrors || $this->objects->isOpenSource($id);
        // same object, values, trigger and views → same answer (ResultCache)
        $key = $this->cache?->key($this->objects->fingerprint(), [
            'action' => $withModel ? 'model' : 'parameters', 'id' => $id, 'values' => $values, 'changed' => $changed,
            'button' => $button, 'value' => $newValue, 'views' => $views, 'detailed' => $detailed, 'wall' => $wall,
            'place' => $place, 'lang' => \GdlWeb\Storage\ObjectTexts::$language,
        ]);
        $hit = $key !== null ? $this->cache?->get($key) : null;
        if ($hit !== null) {
            return [200, $hit];
        }
        $payload = $withModel
            ? (new ModelService($this->objects, detailedErrors: $detailed))->build($id, $values, $changed, $button, $newValue, $views, $wall, $place)
            : (new ParameterService($this->objects, detailedErrors: $detailed))->evaluate($id, $values, $changed, $button, $newValue);
        if ($key !== null) {
            $this->cache?->put($key, $payload);
        }

        return [200, $payload];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>} HTTP status and JSON payload
     */
    public function handle(string $method, array $query, array $body = []): array
    {
        $action = is_string($query['action'] ?? null) ? $query['action'] : 'health';

        return match ($action) {
            'health'  => [200, [
                'ok'      => true,
                'name'    => Version::NAME,
                'version' => Version::VERSION,
                'features' => ['upload' => self::uploadEnabled()],
            ]],
            'objects' => [200, ['ok' => true, 'objects' => $this->objectList($query)]],
            'folders' => [200, ['ok' => true, 'folders' => $this->folderList($query)]],
            'sync-status' => [200, ['ok' => true] + self::syncStatus()],
            'parameters' => $this->parameters($query, $body),
            'model' => $this->parameters($query, $body, true),
            'attributes' => [200, ['ok' => true] + (new \GdlWeb\Gdl\Engine())->attributes->catalogue()],
            'image' => $this->image($query),
            'dev' => $this->dev === null ? [404, ['ok' => false, 'error' => 'Live-Vorschau nicht aktiv']] : [200, ['ok' => true] + $this->dev],
            default   => [404, ['ok' => false, 'error' => 'Unbekannte Aktion']],
        };
    }
}
