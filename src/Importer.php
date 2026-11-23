<?php
namespace App;

/**
 * Drop-in import. Put a folder (or a .zip) of font files into data/import/ and it becomes a font in the library:
 * weights, italics, variable axes, languages, designer, copyright and WOFF2 are read from the files themselves,
 * exactly like an upload in the admin portal. Optional extras inside the folder:
 *   meta.json    category, designer, license, license_url, source_url, copyright, description, tags, subsets,
 *                featured, published, family (every key is optional)
 *   OFL.txt / LICENSE.txt   shown on the font page and shipped in the ZIP; the license type is detected from it
 *
 * Runs from bin/import.php (the container calls it every 30 seconds). Source folders are never modified or deleted.
 */
final class Importer
{
    /** A folder must be unchanged for this many seconds before it is picked up (so half-copied folders are skipped). */
    public const SETTLE = 15;

    private const FONT_EXT = ['ttf', 'otf', 'woff', 'woff2'];
    private const PARTIAL = ['.part', '.tmp', '.crdownload', '.download', '.filepart', '.swp'];
    private const MAX_FILES = 400;

    public static function inbox(): string { return Store::path('import'); }

    public static function ensureInbox(): void
    {
        $d = self::inbox();
        if (!is_dir($d)) { @mkdir($d, 0777, true); }
        @chmod($d, 0777);
        $readme = $d . '/_README.txt';
        if (!is_file($readme)) {
            @file_put_contents($readme, implode("\n", [
                'TZL Fonts - drop-in folder',
                '==========================',
                '',
                'Copy a font folder (or a .zip) in here and it is added automatically within about 30 seconds.',
                '',
                '  Inter/',
                '    Inter-Regular.ttf        any mix of TTF / OTF / WOFF / WOFF2, subfolders are fine',
                '    Inter-Bold.ttf           weight, italic, variable axes, languages: detected from the files',
                '    OFL.txt                  optional: license text (the license type is detected from it)',
                '    meta.json                optional: details the font files cannot tell us (see below)',
                '',
                'meta.json (every key optional):',
                '  {',
                '    "family": "Inter",',
                '    "category": "sans-serif",        sans-serif | serif | display | handwriting | monospace',
                '    "designer": "Rasmus Andersson",',
                '    "license": "OFL-1.1",            OFL-1.1 | Apache-2.0 | UFL-1.0 | MIT | CC0-1.0 | CC-BY-4.0 | Other',
                '    "license_url": "https://openfontlicense.org",',
                '    "source_url": "https://github.com/rsms/inter",',
                '    "copyright": "Copyright ...",',
                '    "description": "One or two sentences about the font.",',
                '    "tags": ["ui", "neutral"],',
                '    "featured": false,',
                '    "published": true',
                '  }',
                '',
                'Notes:',
                '  - If the license cannot be determined (no license in meta.json, no OFL.txt / LICENSE.txt), the font is',
                '    added UNPUBLISHED. Open it in the admin portal, check the license, then publish it.',
                '  - Dropping the same family again adds or replaces styles; it never creates a duplicate.',
                '  - Your source folders are left untouched. Delete them whenever you like.',
                '  - Folders whose name starts with "_" or "." are ignored.',
                '  - The result of every import is listed in _results.txt (and in Admin > Activity).',
                '',
            ]) . "\n");
            @chmod($readme, 0644);
        }
    }

    /**
     * Scan the inbox once.
     * @return string[] human-readable log lines (empty when there was nothing to do)
     */
    public static function run(bool $force = false): array
    {
        $log = [];
        self::ensureInbox();
        $inbox = self::inbox();

        $lock = @fopen(Store::path('import.lock'), 'c');
        if (!$lock) { return ['import: cannot create lock file in the data folder']; }
        if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return []; }

        try {
            $state = Store::read('import-state.json', []);
            if (!is_array($state)) { $state = []; }
            $seen = [];
            $changed = false;

            $names = scandir($inbox) ?: [];
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($names as $name) {
                if ($name === '.' || $name === '..' || $name[0] === '.' || $name[0] === '_') { continue; }
                $path = $inbox . '/' . $name;
                $isZip = is_file($path) && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'zip';
                if (!is_dir($path) && !$isZip) { continue; }
                if (is_link($path)) { continue; }
                $seen[$name] = true;

                $sig = self::signature($path);
                if ($sig === null) { continue; }              // empty, or still being copied
                if (!$force && isset($state[$name]['sig']) && $state[$name]['sig'] === $sig['hash']) { continue; }

                $label = $isZip ? (string)preg_replace('/\.zip$/i', '', $name) : $name;
                $res = self::importOne($path, $label, $isZip);
                $state[$name] = ['sig' => $sig['hash'], 'at' => App::now(), 'ok' => $res['ok'], 'family' => $res['family'], 'message' => $res['message']];
                $changed = true;

                $log[] = ($res['ok'] ? '[ok]    ' : '[error] ') . $name . ': ' . $res['message'];
                foreach ($res['notes'] as $n) { $log[] = '        ' . $n; }
                Store::log(($res['ok'] ? 'Auto-imported ' : 'Auto-import failed for ') . $name . ': ' . $res['message']);
            }

            foreach (array_keys($state) as $k) {
                if (!isset($seen[$k])) { unset($state[$k]); $changed = true; }
            }
            if ($changed) {
                Store::write('import-state.json', $state);
                self::writeResults($state);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $log;
    }

    private static function writeResults(array $state): void
    {
        $l = ['TZL Fonts - latest import results (updated ' . App::now() . ')', ''];
        foreach ($state as $name => $s) {
            $l[] = ($s['ok'] ? 'OK     ' : 'FAILED ') . $name . '  [' . ($s['at'] ?? '') . ']';
            $l[] = '       ' . ($s['message'] ?? '');
        }
        $f = self::inbox() . '/_results.txt';
        @file_put_contents($f, implode("\n", $l) . "\n");
        @chmod($f, 0644);
    }

    /**
     * Fingerprint of a folder or zip. Returns null when there is nothing to import yet or the folder is still changing.
     * @return array{hash:string}|null
     */
    private static function signature(string $path): ?array
    {
        $rows = [];
        $newest = 0;
        if (is_file($path)) {
            $rows[] = basename($path) . '|' . filesize($path) . '|' . filemtime($path);
            $newest = (int)filemtime($path);
        } else {
            try {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if (!$f->isFile()) { continue; }
                    $b = $f->getFilename();
                    foreach (self::PARTIAL as $suf) {
                        if (substr(strtolower($b), -strlen($suf)) === $suf) { return null; }
                    }
                    $rows[] = substr($f->getPathname(), strlen($path)) . '|' . $f->getSize() . '|' . $f->getMTime();
                    $newest = max($newest, (int)$f->getMTime());
                    if (count($rows) > 5000) { break; }
                }
            } catch (\Throwable $e) {
                return null;
            }
        }
        if (!$rows) { return null; }
        if (time() - $newest < self::SETTLE) { return null; }
        sort($rows);
        return ['hash' => sha1(implode("\n", $rows))];
    }

    /** @return array{ok:bool,family:string,message:string,notes:string[]} */
    private static function importOne(string $path, string $label, bool $isZip): array
    {
        $tmp = null;
        try {
            $dir = $path;
            if ($isZip) {
                $tmp = sys_get_temp_dir() . '/tzlimp' . bin2hex(random_bytes(4));
                @mkdir($tmp, 0700, true);
                if (!self::extractZip($path, $tmp)) {
                    return self::fail('could not read the zip, or it contains no font files.');
                }
                $dir = $tmp;
            }
            return self::importDir($dir, $label);
        } catch (\Throwable $e) {
            return self::fail('unexpected error: ' . $e->getMessage());
        } finally {
            if ($tmp !== null) { App::rrmdir($tmp); }
        }
    }

    private static function fail(string $msg, array $notes = []): array
    {
        return ['ok' => false, 'family' => '', 'message' => $msg, 'notes' => $notes];
    }

    private static function extractZip(string $zip, string $tmp): bool
    {
        if (!class_exists('\ZipArchive')) { return false; }
        $z = new \ZipArchive();
        if ($z->open($zip) !== true) { return false; }
        $n = 0;
        $limit = min((int)$z->numFiles, 2000);
        for ($i = 0; $i < $limit && $n < self::MAX_FILES; $i++) {
            $name = (string)$z->getNameIndex($i);
            if ($name === '' || substr($name, -1) === '/' || strpos($name, '__MACOSX/') !== false) { continue; }
            $base = basename(str_replace('\\', '/', $name));
            if ($base === '' || $base[0] === '.') { continue; }
            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            $keep = in_array($ext, self::FONT_EXT, true) || strtolower($base) === 'meta.json' || self::isLicenseFile($base);
            if (!$keep) { continue; }
            $st = $z->statIndex($i);
            if (is_array($st) && (int)$st['size'] > 80 * 1048576) { continue; }
            $in = $z->getStream($name);
            if (!$in) { continue; }
            $dest = $tmp . '/' . $base;
            if (file_exists($dest)) { $dest = $tmp . '/' . $i . '_' . $base; }
            $out = fopen($dest, 'wb');
            if ($out) { stream_copy_to_stream($in, $out); fclose($out); $n++; }
            fclose($in);
        }
        $z->close();
        return $n > 0;
    }

    public static function isLicenseFile(string $base): bool
    {
        $l = strtolower($base);
        if (strpos($l, 'faq') !== false) { return false; }
        $ext = pathinfo($l, PATHINFO_EXTENSION);
        if ($ext !== '' && $ext !== 'txt' && $ext !== 'md') { return false; }
        return (bool)preg_match('/^(ofl|licen[cs]e|copying|unlicense)/', $l);
    }

    /** @return array{fonts:string[],license:string,meta:?string,unreadable:string[]} */
    private static function collect(string $dir): array
    {
        $fonts = [];
        $unreadable = [];
        $lic = null;
        $meta = null;
        $depth = static fn(string $p): int => substr_count(substr($p, strlen($dir)), '/');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || $f->isLink()) { continue; }
            $p = $f->getPathname();
            $b = $f->getFilename();
            if ($b[0] === '.' || strpos($p, '/__MACOSX/') !== false) { continue; }
            $ext = strtolower($f->getExtension());
            if (in_array($ext, self::FONT_EXT, true)) {
                if (!is_readable($p)) { $unreadable[] = $b; continue; }
                if (count($fonts) < self::MAX_FILES) { $fonts[] = $p; }
            } elseif (strtolower($b) === 'meta.json') {
                if ($meta === null || $depth($p) < $depth($meta)) { $meta = $p; }
            } elseif (self::isLicenseFile($b) && is_readable($p)) {
                if ($lic === null || $depth($p) < $depth($lic)) { $lic = $p; }
            }
        }
        sort($fonts, SORT_NATURAL | SORT_FLAG_CASE);
        $text = '';
        if ($lic !== null) { $text = trim(str_replace("\r\n", "\n", (string)@file_get_contents($lic, false, null, 0, 60000))); }
        return ['fonts' => $fonts, 'license' => $text, 'meta' => $meta, 'unreadable' => $unreadable];
    }

    private static function importDir(string $dir, string $label): array
    {
        $c = self::collect($dir);
        $notes = [];
        foreach ($c['unreadable'] as $u) { $notes[] = $u . ': the server cannot read this file (run chmod a+r on it).'; }
        if (!$c['fonts']) { return self::fail('no TTF, OTF, WOFF or WOFF2 files found.', $notes); }

        $meta = [];
        if ($c['meta'] !== null) {
            $meta = json_decode((string)@file_get_contents($c['meta']), true);
            if (!is_array($meta)) { return self::fail('meta.json is not valid JSON. Fix it and the folder is retried automatically.', $notes); }
        }

        // family: meta.json, else the name stored inside the font, else the folder name
        $family = '';
        if (isset($meta['family']) && is_string($meta['family'])) { $family = self::clean($meta['family'], 80); }
        if ($family === '') {
            foreach ($c['fonts'] as $p) {
                $ext = FontKit::sniff($p);
                if ($ext === null) { continue; }
                $i = FontKit::info($p, $ext);
                if (!empty($i['family'])) { $family = self::clean((string)$i['family'], 80); }
                break;
            }
        }
        if ($family === '') { $family = self::clean(ucwords(trim((string)preg_replace('/[-_]+/', ' ', $label))), 80); }
        $slug = App::slugify($family);
        if ($slug === '') { return self::fail('could not work out a family name. Add "family" to meta.json.', $notes); }

        $existing = Store::font($slug);
        $isNew = $existing === null;
        $font = $existing ?? FontService::blank($family);
        $font['slug'] = $slug;
        if ($font['family'] === '') { $font['family'] = $family; }

        $explicit = self::applyMeta($font, $meta, $notes);

        $res = ['added' => 0, 'errors' => [], 'notes' => []];
        foreach ($c['fonts'] as $p) {
            FontService::importFile($font, $p, basename($p), $res, false);
        }
        foreach ($res['errors'] as $e) { $notes[] = $e; }
        foreach ($res['notes'] as $n) { $notes[] = $n; }

        if ($res['added'] === 0) {
            if ($isNew) { App::rrmdir(Store::fontDir($slug)); }
            return self::fail('none of the ' . count($c['fonts']) . ' font file(s) could be read.', $notes);
        }
        FontService::finalize($font);

        // license: meta.json wins, then the license text file, otherwise unknown
        $licenseKnown = !$isNew || $explicit['license'];
        if (!$explicit['license'] && $c['license'] !== '') {
            $k = self::detectLicense($c['license']);
            $font['license'] = $k !== '' ? $k : 'Other';
            $licenseKnown = true;
        }
        if ($c['license'] !== '') { FontService::saveLicenseText($slug, $c['license']); }
        if (($font['license'] ?? '') === 'Other' && trim((string)($font['license_url'] ?? '')) === '' && $c['license'] === '') {
            $licenseKnown = false;
        }
        if ($isNew && !$licenseKnown && !$explicit['published']) {
            $font['published'] = false;
            $notes[] = 'license not specified: added UNPUBLISHED. Add OFL.txt or "license" in meta.json, or review it in Admin > Fonts and publish it.';
        }

        Store::saveFont($font);
        $n = $res['added'];
        $msg = ($isNew ? 'added ' : 'updated ') . $font['family'] . ' (' . $n . ' file' . ($n === 1 ? '' : 's') . ', '
            . count($font['styles']) . ' style' . (count($font['styles']) === 1 ? '' : 's') . ')'
            . (!empty($font['published']) ? '' : ', unpublished');
        return ['ok' => true, 'family' => $font['family'], 'message' => $msg, 'notes' => $notes];
    }

    private static function clean(string $v, int $max): string
    {
        $v = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v));
        return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
    }

    private static function url(string $v): ?string
    {
        $v = self::clean($v, 300);
        if ($v === '') { return ''; }
        return preg_match('#^https?://[^\s<>"]+$#i', $v) ? $v : null;
    }

    private static function strList($v, int $max, int $len): array
    {
        if (is_string($v)) { $v = explode(',', $v); }
        $out = [];
        foreach ((array)$v as $x) {
            if (!is_string($x)) { continue; }
            $x = self::clean($x, $len);
            if ($x !== '' && count($out) < $max) { $out[] = $x; }
        }
        return array_values(array_unique($out));
    }

    /**
     * Copy the allowed keys of meta.json into the font record (same limits as the admin form).
     * @return array{license:bool,published:bool} which of those two were set explicitly
     */
    private static function applyMeta(array &$font, array $m, array &$notes): array
    {
        $explicit = ['license' => false, 'published' => false];
        foreach (['designer' => 160, 'copyright' => 300, 'description' => 600] as $k => $max) {
            if (isset($m[$k]) && is_string($m[$k]) && trim($m[$k]) !== '') { $font[$k] = self::clean($m[$k], $max); }
        }
        foreach (['license_url', 'source_url'] as $k) {
            if (!isset($m[$k]) || !is_string($m[$k])) { continue; }
            $u = self::url($m[$k]);
            if ($u === null) { $notes[] = $k . ' in meta.json must start with http:// or https:// (ignored).'; } elseif ($u !== '') { $font[$k] = $u; }
        }
        if (isset($m['category']) && is_string($m['category'])) {
            $c = strtolower(trim($m['category']));
            $alias = ['sans' => 'sans-serif', 'sans serif' => 'sans-serif', 'mono' => 'monospace', 'script' => 'handwriting', 'cursive' => 'handwriting'];
            $c = $alias[$c] ?? $c;
            if (isset(Store::CATEGORIES[$c])) { $font['category'] = $c; } else { $notes[] = 'category "' . self::clean($m['category'], 30) . '" is not one of ' . implode(', ', array_keys(Store::CATEGORIES)) . ' (ignored).'; }
        }
        if (isset($m['license']) && is_string($m['license']) && trim($m['license']) !== '') {
            $font['license'] = self::licenseKey($m['license']);
            $explicit['license'] = true;
        }
        if (isset($m['tags'])) { $font['tags'] = self::strList($m['tags'], 12, 30); }
        if (isset($m['subsets'])) {
            $sub = [];
            foreach (self::strList($m['subsets'], 20, 20) as $s) { if (in_array($s, Admin::SUBSETS, true)) { $sub[] = $s; } }
            $font['subsets'] = array_values(array_unique(array_merge((array)($font['subsets'] ?? []), $sub)));
        }
        if (array_key_exists('featured', $m)) { $font['featured'] = filter_var($m['featured'], FILTER_VALIDATE_BOOLEAN); }
        if (array_key_exists('published', $m)) {
            $font['published'] = filter_var($m['published'], FILTER_VALIDATE_BOOLEAN);
            $explicit['published'] = true;
        }
        return $explicit;
    }

    /** Map a free-form license name ("SIL OFL 1.1", "apache 2") onto one of Store::LICENSES. */
    public static function licenseKey(string $s): string
    {
        $t = strtolower(trim($s));
        foreach (Store::LICENSES as $k => $_) {
            if (strtolower($k) === $t) { return $k; }
        }
        if (preg_match('/\bofl\b|open font licen[sc]e/', $t)) { return 'OFL-1.1'; }
        if (strpos($t, 'apache') !== false) { return 'Apache-2.0'; }
        if (strpos($t, 'ubuntu') !== false) { return 'UFL-1.0'; }
        if (preg_match('/\bcc0\b|public domain/', $t)) { return 'CC0-1.0'; }
        if (preg_match('/cc[- ]?by/', $t)) { return 'CC-BY-4.0'; }
        if (preg_match('/\bmit\b/', $t)) { return 'MIT'; }
        return 'Other';
    }

    /** Recognise a license from its full text. Returns '' when it is not one of the known ones. */
    public static function detectLicense(string $text): string
    {
        $head = substr($text, 0, 6000);
        if (preg_match('/SIL OPEN FONT LICEN[SC]E/i', $head)) { return 'OFL-1.1'; }
        if (preg_match('/Apache License/i', $head)) { return 'Apache-2.0'; }
        if (preg_match('/Ubuntu Font Licen[sc]e/i', $head)) { return 'UFL-1.0'; }
        if (preg_match('/CC0 1\.0|Creative Commons Zero/i', $head)) { return 'CC0-1.0'; }
        if (preg_match('/Attribution 4\.0/i', $head)) { return 'CC-BY-4.0'; }
        if (preg_match('/Permission is hereby granted, free of charge/i', $head)) { return 'MIT'; }
        return '';
    }
}
