<?php
/**
 * OpenCode Provider Setup — form lokal untuk menulis provider ke opencode.json
 *
 * Taruh folder ini di D:\laragon\www\opencode-setup lalu buka
 * http://localhost/opencode-setup/
 *
 * Hanya untuk localhost. Jangan diekspos ke jaringan.
 */

declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '1');

/*
 * Tolak akses dari luar mesin ini.
 * Halaman ini menulis API key ke disk, jadi jangan sampai bisa dibuka
 * dari laptop lain di jaringan sekolah.
 */
$remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$remote = strtolower($remote);
if (str_starts_with($remote, '::ffff:')) {
    $remote = substr($remote, 7);
}
$isLocal = $remote === ''
    || in_array($remote, ['127.0.0.1', '::1', 'localhost'], true);
if (!$isLocal) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 — halaman ini hanya bisa dibuka dari localhost.\n";
    exit;
}

const PACKAGE_OPENAI_COMPATIBLE = '@opencode/ai/providers/openai-compatible';
const DEFAULT_BASE_URL = 'https://100milionseek.top/v1';
const DEFAULT_MODEL    = 'deepseek-v4.1-flash-free';

/* ------------------------------------------------------------------ *
 * Helper
 * ------------------------------------------------------------------ */

function h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Semua kandidat folder home yang masuk akal di mesin ini.
 *
 * Kenapa tidak pakai USERPROFILE saja: kalau Laragon/Apache dijalankan
 * sebagai Windows service, variabel lingkungan user bisa kosong atau
 * menunjuk ke profil SYSTEM. Hasilnya path config jadi kosong dan form
 * gagal dengan pesan "Path config harus berakhir .json".
 *
 * @return array<int,string> folder home yang benar-benar ada
 */
function candidateHomes(): array
{
    $raw = [];
    $push = static function ($v) use (&$raw): void {
        if (is_string($v)) {
            $v = trim($v);
            if ($v !== '') {
                $raw[] = rtrim($v, "\\/");
            }
        }
    };

    foreach (['USERPROFILE', 'HOME'] as $k) {
        $push(getenv($k));
        $push(isset($_SERVER[$k]) ? (string) $_SERVER[$k] : null);
    }

    $drive = getenv('HOMEDRIVE');
    $hpath = getenv('HOMEPATH');
    if (is_string($drive) && is_string($hpath) && $drive !== '' && $hpath !== '') {
        $push($drive . $hpath);
    }

    // APPDATA = <home>\AppData\Roaming  →  naik dua level = <home>
    foreach (['APPDATA', 'LOCALAPPDATA'] as $k) {
        $v = getenv($k);
        if (is_string($v) && $v !== '') {
            $push(dirname(dirname($v)));
        }
    }

    // akun yang menjalankan proses PHP
    $cu = get_current_user();
    if (is_string($cu) && $cu !== '') {
        $push('C:\\Users\\' . $cu);
    }

    // scan C:\Users\*  — paling andal saat deploy ke banyak laptop
    if (PHP_OS_FAMILY === 'Windows') {
        $skip = ['public', 'default', 'default user', 'defaultuser0', 'all users', 'wsiaccount'];
        foreach (glob('C:\\Users\\*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (in_array(strtolower(basename($dir)), $skip, true)) {
                continue;
            }
            $push($dir);
        }
    }

    $seen = [];
    foreach ($raw as $home) {
        if ($home === '' || !is_dir($home)) {
            continue;
        }
        $seen[strtolower($home)] = $home;
    }

    return array_values($seen);
}

function configPathFor(string $home): string
{
    return rtrim($home, "\\/") . DIRECTORY_SEPARATOR . '.config'
        . DIRECTORY_SEPARATOR . 'opencode'
        . DIRECTORY_SEPARATOR . 'opencode.json';
}

function defaultConfigPath(): string
{
    $homes = candidateHomes();
    return $homes ? configPathFor($homes[0]) : '';
}

/**
 * Rapikan path yang diketik user supaya tidak lagi gagal karena
 * "tidak berakhiran .json":
 *
 *   C:\Users\budi\.config\opencode      → ...\opencode\opencode.json
 *   C:\Users\budi\.config\opencode\     → ...\opencode\opencode.json
 *   C:\Users\budi\.config\opencode\a    → ...\opencode\a.json
 *   C:\Users\budi\.config\opencode\a.json → tidak diubah
 */
function normalizeConfigPath(string $p): string
{
    $p = trim($p);
    if ($p === '') {
        return '';
    }
    $p = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $p);
    $p = rtrim($p, DIRECTORY_SEPARATOR);
    if ($p === '') {
        return '';
    }
    if (preg_match('/\.json$/i', $p)) {
        return $p;
    }

    $base = basename($p);
    // segmen terakhir tanpa titik = dianggap folder, bukan nama file
    if (!str_contains($base, '.')) {
        return $p . DIRECTORY_SEPARATOR . 'opencode.json';
    }

    return $p;
}

/** @return array{0:string,1:int,2:string,3:int} body, status, error, ms */
function httpJson(string $method, string $url, string $apiKey, ?array $payload = null): array
{
    $start = (int) round(microtime(true) * 1000);
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($apiKey !== '') {
        $headers[] = 'Authorization: Bearer ' . $apiKey;
    }
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $ms = (int) round(microtime(true) * 1000) - $start;

    return [is_string($body) ? $body : '', $status, $err, $ms];
}

function prettyJson($data): string
{
    return (string) json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS
    );
}

function slugify(string $host): string
{
    $host = preg_replace('/^www\./', '', strtolower($host)) ?? '';
    $first = explode('.', $host)[0] ?? '';
    $slug = preg_replace('/[^a-z0-9]+/', '', $first) ?? '';
    return $slug !== '' ? $slug : 'custom';
}

function normalizeBaseUrl(string $url): string
{
    $url = trim($url);
    $url = rtrim($url, '/');
    return $url;
}

function loadConfig(string $path, array &$warnings): array
{
    if (!is_file($path)) {
        $warnings[] = 'File belum ada — akan dibuat baru.';
        return ['$schema' => 'https://opencode.ai/config.json'];
    }
    $raw = (string) file_get_contents($path);
    if (trim($raw) === '') {
        $warnings[] = 'File ada tapi kosong — akan diisi.';
        return ['$schema' => 'https://opencode.ai/config.json'];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new RuntimeException(
            'opencode.json yang sudah ada BUKAN JSON valid (' . json_last_error_msg() . '). '
            . 'Perbaiki/backup dulu file itu, jangan ditimpa.'
        );
    }
    return $decoded;
}

/* ------------------------------------------------------------------ *
 * State
 * ------------------------------------------------------------------ */

$cfgPath   = defaultConfigPath();
$warnings  = [];
$errors    = [];
$steps     = [];
$before    = null;
$after     = null;
$savedPath = null;
$backupPath = null;
$probeModels = null;

$form = [
    'base_url'    => DEFAULT_BASE_URL,
    'api_key'     => '',
    'model'       => DEFAULT_MODEL,
    'provider_id' => '',
    'config_path' => $cfgPath,
    'set_default' => '1',
    'tools'       => '1',
    'verify'      => '1',
];

// prefill dari POST
foreach ($form as $k => $v) {
    if (isset($_POST[$k])) {
        $form[$k] = is_string($_POST[$k]) ? trim($_POST[$k]) : $v;
    }
}
// checkbox yang tidak terkirim = 0
foreach (['set_default', 'tools', 'verify'] as $cb) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST[$cb])) {
        $form[$cb] = '0';
    }
}

// dropdown preset path menang atas isi kotak teks
$preset = isset($_POST['config_preset']) ? trim((string) $_POST['config_preset']) : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $preset !== '' && $preset !== '__custom__') {
    $form['config_path'] = $preset;
}

// kalau masih kosong (autodetect gagal), coba lagi sekali
if ($form['config_path'] === '') {
    $form['config_path'] = defaultConfigPath();
}

/**
 * true kalau base URL menunjuk ke mesin sendiri (proxy lokal seperti 9router).
 * Provider lokal tidak dipakai sebagai sumber prefill, karena yang mau
 * dikonfigurasi di sini adalah provider remote langsung.
 */
function isLoopbackBaseUrl(string $url): bool
{
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return false;
    }
    $host = strtolower(trim($host, '[]'));
    if (in_array($host, ['localhost', '127.0.0.1', '0.0.0.0', '::1'], true)) {
        return true;
    }
    return (bool) preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $host);
}

// prefill dari config yang sudah ada (biar idempoten)
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $cfgPath !== '' && is_file($cfgPath)) {
    $tmpWarn = [];
    try {
        $existing = loadConfig($cfgPath, $tmpWarn);
        $providers = isset($existing['providers']) && is_array($existing['providers']) ? $existing['providers'] : [];

        $candidates = [];
        foreach ($providers as $pid => $p) {
            if (($p['package'] ?? '') !== PACKAGE_OPENAI_COMPATIBLE) {
                continue;
            }
            $url = (string) ($p['settings']['baseURL'] ?? '');
            if ($url === '') {
                continue;
            }
            $candidates[(string) $pid] = $p;
        }

        // 1) provider yang sedang dipakai sebagai default ("model": "pid/modelid"),
        //    tapi lewati kalau ternyata proxy lokal (9router dsb.)
        $chosenPid = null;
        $defaultModel = (string) ($existing['model'] ?? '');
        if ($defaultModel !== '' && str_contains($defaultModel, '/')) {
            [$maybePid, $maybeModel] = explode('/', $defaultModel, 2);
            if (isset($candidates[$maybePid])
                && !isLoopbackBaseUrl((string) $candidates[$maybePid]['settings']['baseURL'])) {
                $chosenPid = $maybePid;
                $form['model'] = $maybeModel;
            }
        }

        // 2) kalau tidak ada, ambil provider remote pertama (bukan proxy lokal)
        if ($chosenPid === null) {
            foreach ($candidates as $pid => $p) {
                if (!isLoopbackBaseUrl((string) $p['settings']['baseURL'])) {
                    $chosenPid = $pid;
                    break;
                }
            }
        }

        // 3) terakhir, apa pun yang ada
        if ($chosenPid === null && $candidates) {
            $chosenPid = (string) array_key_first($candidates);
        }

        if ($chosenPid !== null) {
            $p = $candidates[$chosenPid];
            $form['provider_id'] = $chosenPid;
            $form['base_url']    = (string) $p['settings']['baseURL'];
            $form['api_key']     = (string) ($p['settings']['apiKey'] ?? '');
            $models = isset($p['models']) && is_array($p['models']) ? array_keys($p['models']) : [];
            if ($models && $form['model'] === DEFAULT_MODEL) {
                $form['model'] = (string) $models[0];
            }
        }
    } catch (Throwable $e) {
        // diamkan, form tetap default
    }
}

if ($form['provider_id'] === '' && $form['base_url'] !== '') {
    $host = parse_url($form['base_url'], PHP_URL_HOST);
    $form['provider_id'] = slugify(is_string($host) ? $host : 'custom');
}

$action = isset($_POST['action']) ? (string) $_POST['action'] : '';

/* ------------------------------------------------------------------ *
 * Action: probe (ambil daftar model)
 * ------------------------------------------------------------------ */

if ($action === 'probe' && $form['base_url'] !== '') {
    $modelsUrl = normalizeBaseUrl($form['base_url']) . '/models';
    [$body, $status, $err, $ms] = httpJson('GET', $modelsUrl, $form['api_key']);
    if ($err !== '') {
        $errors[] = 'Gagal konek ke ' . $modelsUrl . ' — ' . $err;
    } elseif ($status !== 200) {
        $errors[] = 'GET /models balas HTTP ' . $status . ' — ' . substr($body, 0, 300);
    } else {
        $json = json_decode($body, true);
        $list = [];
        if (is_array($json)) {
            $arr = $json['data'] ?? $json['models'] ?? $json;
            if (is_array($arr)) {
                foreach ($arr as $item) {
                    if (is_array($item) && isset($item['id'])) {
                        $list[] = (string) $item['id'];
                    } elseif (is_string($item)) {
                        $list[] = $item;
                    }
                }
            }
        }
        $probeModels = $list;
        $steps[] = ['ok', 'GET ' . $modelsUrl . ' → HTTP 200, ' . count($list) . ' model (' . $ms . ' ms)'];
    }
}

/* ------------------------------------------------------------------ *
 * Action: save
 * ------------------------------------------------------------------ */

if ($action === 'save') {
    $baseUrl   = normalizeBaseUrl($form['base_url']);
    $apiKey    = $form['api_key'];
    $modelId   = $form['model'];
    $pid       = $form['provider_id'] !== '' ? $form['provider_id'] : slugify((string) parse_url($baseUrl, PHP_URL_HOST));
    $cfgTarget = normalizeConfigPath($form['config_path']);
    $form['config_path'] = $cfgTarget; // tampilkan hasil normalisasi di form

    if (!preg_match('#^https?://[^/\s]+#i', $baseUrl)) {
        $errors[] = 'Base URL harus diawali http:// atau https://';
    }
    if ($apiKey === '') {
        $errors[] = 'Token/API key masih kosong.';
    }
    if ($modelId === '' || preg_match('/\s/', $modelId)) {
        $errors[] = 'Nama model tidak boleh kosong atau mengandung spasi.';
    }
    if (!preg_match('/^[a-zA-Z0-9_.-]+$/', $pid)) {
        $errors[] = 'Nama provider hanya boleh huruf, angka, titik, minus, underscore.';
    }
    if ($cfgTarget === '') {
        $errors[] = 'Path config kosong dan folder home tidak terdeteksi. '
            . 'Isi manual, contoh: C:\\Users\\nama\\.config\\opencode\\opencode.json';
    } elseif (!preg_match('/\.json$/i', $cfgTarget)) {
        $errors[] = 'Path config harus berakhir .json (nilai sekarang: "' . $cfgTarget . '")';
    }

    $limits = null;

    if (!$errors && $form['verify'] === '1') {
        // 1) cek /models
        $modelsUrl = $baseUrl . '/models';
        [$body, $status, $err, $ms] = httpJson('GET', $modelsUrl, $apiKey);
        if ($err !== '') {
            $errors[] = 'Tes 1/2 gagal: tidak bisa konek ke ' . $modelsUrl . ' — ' . $err;
        } elseif ($status !== 200) {
            $errors[] = 'Tes 1/2 gagal: GET /models balas HTTP ' . $status . ' — ' . substr($body, 0, 300);
        } else {
            $steps[] = ['ok', 'Tes 1/2: GET /models → HTTP 200 (' . $ms . ' ms)'];
            $json = json_decode($body, true);
            if (is_array($json)) {
                $arr = $json['data'] ?? $json['models'] ?? [];
                if (is_array($arr)) {
                    $found = false;
                    foreach ($arr as $item) {
                        if (is_array($item) && (string) ($item['id'] ?? '') === $modelId) {
                            $found = true;
                            $ctx = (int) ($item['context_length'] ?? 0);
                            $out = (int) ($item['max_output_tokens'] ?? 0);
                            if ($ctx > 0) {
                                $limits = ['context' => $ctx];
                                if ($out > 0) {
                                    $limits['output'] = $out;
                                }
                                $steps[] = ['ok', 'Limit dari /models: context ' . $ctx . ', output ' . ($out ?: '-')];
                            }
                            break;
                        }
                    }
                    if (!$found) {
                        $steps[] = ['warn', 'Model "' . $modelId . '" tidak ada di daftar /models — tetap disimpan, tapi cek ejaannya.'];
                    }
                }
            }
        }

        // 2) cek chat completion
        if (!$errors) {
            [$body, $status, $err, $ms] = httpJson('POST', $baseUrl . '/chat/completions', $apiKey, [
                'model'      => $modelId,
                'max_tokens' => 16,
                'messages'   => [['role' => 'user', 'content' => 'Reply with exactly: OK']],
            ]);
            if ($err !== '') {
                $errors[] = 'Tes 2/2 gagal: ' . $err;
            } elseif ($status !== 200) {
                $errors[] = 'Tes 2/2 gagal: POST /chat/completions balas HTTP ' . $status . ' — ' . substr($body, 0, 300);
            } else {
                $j = json_decode($body, true);
                $answer = '';
                if (is_array($j)) {
                    $answer = (string) ($j['choices'][0]['message']['content'] ?? '');
                }
                $steps[] = ['ok', 'Tes 2/2: chat completion → HTTP 200 (' . $ms . ' ms), jawab: "' . trim($answer) . '"'];
            }
        }
    } elseif (!$errors) {
        $steps[] = ['warn', 'Tes koneksi dilewati (opsi "Tes dulu" tidak dicentang).'];
    }

    if (!$errors) {
        try {
            $cfg = loadConfig($cfgTarget, $warnings);

            $modelEntry = [
                'name'         => $modelId,
                'modelID'      => $modelId,
                'capabilities' => [
                    'tools'  => $form['tools'] === '1',
                    'input'  => ['text'],
                    'output' => ['text'],
                ],
            ];
            if ($limits !== null) {
                $modelEntry['limit'] = $limits;
            }

            $providerEntry = [
                'name'     => (string) (parse_url($baseUrl, PHP_URL_HOST) ?: $pid),
                'package'  => PACKAGE_OPENAI_COMPATIBLE,
                'settings' => [
                    'baseURL' => $baseUrl,
                    'apiKey'  => $apiKey,
                ],
                'models'   => [$modelId => $modelEntry],
            ];

            if (!isset($cfg['providers']) || !is_array($cfg['providers'])) {
                $cfg['providers'] = [];
            }

            $before = prettyJson($cfg);

            $cfg['providers'][$pid] = $providerEntry;
            if ($form['set_default'] === '1') {
                $cfg['model'] = $pid . '/' . $modelId;
            }

            // $schema tetap di depan
            if (!isset($cfg['$schema'])) {
                $cfg = ['$schema' => 'https://opencode.ai/config.json'] + $cfg;
            }

            $after = prettyJson($cfg) . "\n";

            $dir = dirname($cfgTarget);
            if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new RuntimeException('Tidak bisa membuat folder ' . $dir);
            }

            if (is_file($cfgTarget)) {
                $backupPath = $cfgTarget . '.bak-' . date('Ymd-His');
                if (!copy($cfgTarget, $backupPath)) {
                    throw new RuntimeException('Gagal membuat backup di ' . $backupPath);
                }
            }

            $bytes = file_put_contents($cfgTarget, $after, LOCK_EX);
            if ($bytes === false) {
                throw new RuntimeException('Gagal menulis ' . $cfgTarget . ' (izin akses?)');
            }

            // validasi ulang hasil tulis
            $check = json_decode((string) file_get_contents($cfgTarget), true);
            if (!is_array($check)) {
                throw new RuntimeException('Hasil tulis tidak bisa dibaca ulang sebagai JSON.');
            }

            $savedPath = $cfgTarget;
            $steps[] = ['ok', 'Tersimpan: ' . $cfgTarget . ' (' . $bytes . ' byte)'];
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }
}

/* ------------------------------------------------------------------ *
 * Tampilan
 * ------------------------------------------------------------------ */

$modelRef = ($form['provider_id'] !== '' ? $form['provider_id'] : 'custom') . '/' . $form['model'];

// kandidat path config yang bisa dipilih (satu per akun Windows yang terdeteksi)
$homes   = candidateHomes();
$presets = [];
foreach ($homes as $hm) {
    $presets[] = configPathFor($hm);
}
$pathIsPreset = in_array($form['config_path'], $presets, true);
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>OpenCode Provider Setup</title>
<style>
  :root {
    --bg:#0f1115; --panel:#171a21; --panel2:#1e222b; --line:#2a2f3a;
    --ink:#e7eaf0; --muted:#9aa3b2; --acc:#6ee7b7; --acc2:#60a5fa;
    --err:#f87171; --warn:#fbbf24; --ok:#34d399;
  }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--bg); color:var(--ink);
         font:14px/1.55 ui-sans-serif,system-ui,"Segoe UI",Roboto,sans-serif; }
  .wrap { max-width:980px; margin:0 auto; padding:28px 20px 80px; }
  h1 { font-size:20px; margin:0 0 4px; }
  .sub { color:var(--muted); margin:0 0 24px; }
  .card { background:var(--panel); border:1px solid var(--line); border-radius:12px; padding:20px; margin-bottom:16px; }
  label { display:block; font-weight:600; margin:14px 0 6px; font-size:13px; }
  label:first-of-type { margin-top:0; }
  .hint { color:var(--muted); font-weight:400; font-size:12px; }
  input[type=text], input[type=password], select {
    width:100%; padding:10px 12px; border-radius:8px; border:1px solid var(--line);
    background:var(--panel2); color:var(--ink); font:13px ui-monospace,Consolas,monospace;
  }
  input:focus, select:focus { outline:none; border-color:var(--acc2); }
  .row { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
  .check { display:flex; gap:9px; align-items:flex-start; margin:12px 0; font-size:13px; }
  .check input { margin-top:3px; }
  .btn { display:inline-block; border:0; border-radius:9px; padding:11px 18px; font-weight:700;
         font-size:13px; cursor:pointer; }
  .btn-primary { background:var(--acc); color:#06231a; }
  .btn-ghost { background:transparent; color:var(--ink); border:1px solid var(--line); }
  .actions { display:flex; gap:10px; margin-top:22px; flex-wrap:wrap; }
  .steps { list-style:none; padding:0; margin:0; }
  .steps li { padding:9px 0; border-bottom:1px solid var(--line); font-size:13px; }
  .steps li:last-child { border-bottom:0; }
  .tag { display:inline-block; min-width:52px; font-weight:700; font-size:11px; letter-spacing:.04em; }
  .ok .tag { color:var(--ok); } .warn .tag { color:var(--warn); } .bad .tag { color:var(--err); }
  pre { background:var(--panel2); border:1px solid var(--line); border-radius:8px; padding:14px;
        overflow:auto; max-height:420px; font:12px/1.5 ui-monospace,Consolas,monospace; }
  .errbox { border-color:#5b2b2b; background:#241618; }
  .errbox li { color:#ffb4b4; }
  .grid2 { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
  .chips { display:flex; flex-wrap:wrap; gap:8px; margin-top:10px; }
  .chip { border:1px solid var(--line); background:var(--panel2); border-radius:999px;
          padding:6px 12px; font:12px ui-monospace,Consolas,monospace; cursor:pointer; color:var(--ink); }
  .chip:hover { border-color:var(--acc); color:var(--acc); }
  .kbd { background:var(--panel2); border:1px solid var(--line); border-radius:5px;
         padding:1px 6px; font:12px ui-monospace,Consolas,monospace; }
  .note { color:var(--muted); font-size:12px; margin-top:10px; }
  @media (max-width:720px){ .row,.grid2 { grid-template-columns:1fr; } }
</style>
</head>
<body>
<div class="wrap">
  <h1>OpenCode Provider Setup</h1>
  <p class="sub">Isi base URL, token, dan model — langsung ditulis ke <span class="kbd">opencode.json</span>. Provider lain tidak disentuh.</p>

  <?php if ($errors): ?>
  <div class="card errbox">
    <ul class="steps">
      <?php foreach ($errors as $e): ?>
        <li class="bad"><span class="tag">GAGAL</span><?= h($e) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>

  <?php if ($steps): ?>
  <div class="card">
    <ul class="steps">
      <?php foreach ($steps as $s): ?>
        <li class="<?= h($s[0]) ?>"><span class="tag"><?= strtoupper(h($s[0])) ?></span><?= h($s[1]) ?></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($backupPath): ?>
      <p class="note">Backup file lama: <span class="kbd"><?= h($backupPath) ?></span></p>
    <?php endif; ?>
    <?php if ($savedPath): ?>
      <p class="note">Selesai. Buka OpenCode lalu jalankan <span class="kbd">/models</span> dan pilih <span class="kbd"><?= h($modelRef) ?></span>.</p>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <form method="post" class="card" autocomplete="off">
    <label>Base URL
      <span class="hint">— harus sampai <span class="kbd">/v1</span>, contoh: <?= h(DEFAULT_BASE_URL) ?></span>
    </label>
    <input type="text" name="base_url" value="<?= h($form['base_url']) ?>" placeholder="<?= h(DEFAULT_BASE_URL) ?>" required>

    <label>Token / API Key
      <span class="hint">— biasanya diawali <span class="kbd">hms-</span> atau <span class="kbd">sk-</span></span>
    </label>
    <input type="password" name="api_key" value="<?= h($form['api_key']) ?>" placeholder="hms-..." required>

    <div class="row">
      <div>
        <label>Model</label>
        <?php if ($probeModels): ?>
          <select name="model">
            <?php foreach ($probeModels as $m): ?>
              <option value="<?= h($m) ?>"<?= $m === $form['model'] ? ' selected' : '' ?>><?= h($m) ?></option>
            <?php endforeach; ?>
          </select>
        <?php else: ?>
          <input type="text" name="model" value="<?= h($form['model']) ?>" placeholder="<?= h(DEFAULT_MODEL) ?>" required>
        <?php endif; ?>
      </div>
      <div>
        <label>Nama provider <span class="hint">— jadi prefix model</span></label>
        <input type="text" name="provider_id" value="<?= h($form['provider_id']) ?>" placeholder="100milionseek">
      </div>
    </div>

    <label>Path config OpenCode
      <span class="hint">— pilih akun yang benar, atau ketik manual</span>
    </label>
    <?php if ($presets): ?>
    <select name="config_preset">
      <option value="__custom__"<?= $pathIsPreset ? '' : ' selected' ?>>— ketik manual di bawah —</option>
      <?php foreach ($presets as $pp): ?>
        <option value="<?= h($pp) ?>"<?= $pp === $form['config_path'] ? ' selected' : '' ?>><?= h($pp) ?><?= is_file($pp) ? '  (sudah ada)' : '' ?></option>
      <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <input type="text" name="config_path" value="<?= h($form['config_path']) ?>" placeholder="C:\Users\nama\.config\opencode\opencode.json">
    <?php if (!$presets): ?>
      <p class="note" style="color:var(--warn)">Folder home tidak terdeteksi otomatis. Ketik path lengkap, contoh: <span class="kbd">C:\Users\nama\.config\opencode\opencode.json</span></p>
    <?php else: ?>
      <p class="note">Kalau path menunjuk folder (tanpa <span class="kbd">.json</span>), otomatis ditambah <span class="kbd">opencode.json</span>.</p>
    <?php endif; ?>

    <div class="check">
      <input type="checkbox" id="verify" name="verify" value="1"<?= $form['verify'] === '1' ? ' checked' : '' ?>>
      <label for="verify" style="margin:0;font-weight:400">Tes koneksi dulu (GET /models + 1 chat percobaan) sebelum menulis file</label>
    </div>
    <div class="check">
      <input type="checkbox" id="tools" name="tools" value="1"<?= $form['tools'] === '1' ? ' checked' : '' ?>>
      <label for="tools" style="margin:0;font-weight:400">Model mendukung tool calling (wajib untuk agent yang bisa baca/tulis file)</label>
    </div>
    <div class="check">
      <input type="checkbox" id="set_default" name="set_default" value="1"<?= $form['set_default'] === '1' ? ' checked' : '' ?>>
      <label for="set_default" style="margin:0;font-weight:400">Jadikan model default (<span class="kbd">"model"</span> di config)</label>
    </div>

    <div class="actions">
      <button type="submit" name="action" value="save" class="btn btn-primary">Tes &amp; Simpan</button>
      <button type="submit" name="action" value="probe" class="btn btn-ghost">Ambil daftar model</button>
    </div>
    <p class="note">Model akan muncul di OpenCode sebagai <span class="kbd"><?= h($modelRef) ?></span>. Config dibaca ulang otomatis — tidak perlu restart OpenCode.</p>
  </form>

  <details class="card">
    <summary style="cursor:pointer;font-weight:700;font-size:13px">Info lingkungan (kalau path config salah, buka ini)</summary>
    <div style="margin-top:14px">
      <table style="width:100%;border-collapse:collapse;font:12px ui-monospace,Consolas,monospace">
        <?php
        $envRows = [
            'USERPROFILE'      => getenv('USERPROFILE'),
            'APPDATA'          => getenv('APPDATA'),
            'USERNAME'         => getenv('USERNAME'),
            'Akun proses PHP'  => get_current_user(),
            'PHP SAPI'         => PHP_SAPI,
            'Path terpilih'    => $form['config_path'],
        ];
        foreach ($envRows as $k => $v): ?>
          <tr>
            <td style="padding:5px 10px 5px 0;color:var(--muted);white-space:nowrap;vertical-align:top"><?= h($k) ?></td>
            <td style="padding:5px 0;word-break:break-all"><?= h($v === false || $v === null || $v === '' ? '(kosong)' : (string) $v) ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <label style="margin-top:16px">Folder home yang terdeteksi</label>
      <?php if ($homes): ?>
        <ul style="margin:0;padding-left:18px;font:12px ui-monospace,Consolas,monospace">
          <?php foreach ($homes as $hm): ?>
            <li style="padding:3px 0"><?= h($hm) ?><?= is_file(configPathFor($hm)) ? ' <span style="color:var(--ok)">— opencode.json ada</span>' : '' ?></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="note" style="color:var(--warn)">Tidak ada folder home yang bisa dibaca PHP. Ketik path manual di atas.</p>
      <?php endif; ?>
    </div>
  </details>

  <?php if ($after !== null): ?>
  <div class="card">
    <div class="grid2">
      <div>
        <label>Sebelum</label>
        <pre><?= h($before) ?></pre>
      </div>
      <div>
        <label>Sesudah</label>
        <pre><?= h($after) ?></pre>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($probeModels): ?>
  <div class="card">
    <label>Model yang tersedia <span class="hint">— klik untuk mengisi kolom Model</span></label>
    <div class="chips">
      <?php foreach ($probeModels as $m): ?>
        <button type="button" class="chip" onclick="document.querySelector('[name=model]').value=<?= h(json_encode($m)) ?>;"><?= h($m) ?></button>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
</div>
</body>
</html>
