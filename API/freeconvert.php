<?php
/**
 * freeconvert.php - API kompres video via FreeConvert
 *
 * ?action=compress&url=https://...mp4[&crf=28][&speed=veryfast][&wait=1]
 * ?action=status&job_id=xxxxxxxxxxxxxxxxxxxxxxxx
 * ?action=info&url=https://...mp4
 * Parameter bisa via GET, POST form, atau body JSON.
 */

declare(strict_types=1);

/* ===== KONFIGURASI ===== */
const API_SECRET      = 'vidshare';
const FC_API_KEY      = '';  // API key resmi FreeConvert (disarankan). Kosong = mode tamu
const FC_ACCESS_TOKEN = '';  // opsional (mode tamu): cookie access_token dari browser, berlaku 24 jam
const FC_API          = 'https://api.freeconvert.com/v1';
const FC_SITE         = 'https://www.freeconvert.com';
const WAIT_MAX        = 240; // detik, untuk wait=1
const POLL_EVERY      = 4;
const UA              = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36';

ini_set('memory_limit', '128M');
ini_set('display_errors', '0');
set_time_limit(WAIT_MAX + 60);

header('Content-Type: application/json; charset=utf-8');

function out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $code = 400, array $extra = []): void
{
    out(['success' => false, 'error' => $msg] + $extra, $code);
}

function cookieJar(): string
{
    return sys_get_temp_dir() . '/fc_' . md5(__FILE__) . '.cookie';
}

function http(string $method, string $url, ?array $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    $opt = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_USERAGENT      => UA,
        CURLOPT_ENCODING       => '',
        CURLOPT_COOKIEJAR      => cookieJar(),
        CURLOPT_COOKIEFILE     => cookieJar(),
        CURLOPT_HTTPHEADER     => $headers,
    ];
    if ($body !== null) {
        $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $opt);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        fail('cURL error: ' . $err, 502);
    }
    return [$code, json_decode($raw, true), $raw];
}

function fc(string $method, string $path, ?array $body = null): array
{
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
    ];

    if (FC_API_KEY !== '') {
        $headers[] = 'Authorization: Bearer ' . FC_API_KEY;
    } else {
        // Sama seperti request browser di halaman video-compressor
        $headers[] = 'Authorization: Bearer null';
        $headers[] = 'Origin: ' . FC_SITE;
        $headers[] = 'Referer: ' . FC_SITE . '/id/video-compressor';
        if (FC_ACCESS_TOKEN !== '') {
            $headers[] = 'Cookie: access_token=' . FC_ACCESS_TOKEN;
        }
    }

    [$code, $json, $raw] = http($method, FC_API . $path, $body, $headers);

    if ($code < 200 || $code >= 300 || !is_array($json)) {
        $limit = $code === 402 || $code === 429;
        fail($limit ? 'Limit harian FreeConvert habis' : 'FreeConvert menolak request', $limit ? 429 : 424, [
            'upstream_code' => $code,
            'upstream_body' => $json ?? substr($raw, 0, 500),
        ]);
    }
    return $json;
}

/** Mode tamu: kunjungi halaman dulu agar cookie sesi tersimpan. */
function primeSession(): void
{
    if (FC_API_KEY !== '' || FC_ACCESS_TOKEN !== '') {
        return;
    }
    $jar = cookieJar();
    if (is_file($jar) && filesize($jar) > 0 && time() - filemtime($jar) < 3600) {
        return;
    }
    http('GET', FC_SITE . '/id/video-compressor', null, ['Accept: text/html']);
}

function statusUrl(string $jobId): ?string
{
    if ($jobId === '') {
        return null;
    }
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ($_SERVER['SCRIPT_NAME'] ?? '/freeconvert.php')
        . '?' . http_build_query(['key' => API_SECRET, 'action' => 'status', 'job_id' => $jobId]);
}

function formatJob(array $job): array
{
    $tasks = [];
    $downloadUrl = null;
    $size = null;
    $error = null;

    foreach ($job['tasks'] ?? [] as $t) {
        $name = $t['name'] ?? '';
        $tasks[$name] = $t['status'] ?? null;

        if ($name === 'export-url' && ($t['status'] ?? '') === 'completed') {
            $downloadUrl = $t['result']['url'] ?? null;
            $size = $t['result']['size'] ?? null;
        }
        if (($t['status'] ?? '') === 'failed' && $error === null) {
            $error = $t['result']['msg'] ?? $t['result']['errorCode'] ?? ($name . ' gagal');
        }
    }

    $status = $job['status'] ?? 'unknown';

    return [
        'success'      => $status !== 'failed',
        'job_id'       => $job['id'] ?? null,
        'status'       => $status,
        'status_url'   => statusUrl((string) ($job['id'] ?? '')),
        'tasks'        => $tasks,
        'download_url' => $downloadUrl,
        'size'         => $size,
        'error'        => $error,
    ];
}

function validUrl(string $url): string
{
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
        fail('Parameter url tidak valid');
    }
    return $url;
}

/* ===== ROUTER ===== */
$in = array_merge($_GET, $_POST, (array) json_decode((string) file_get_contents('php://input'), true));
$param = static function (string $k, string $default = '') use ($in): string {
    return isset($in[$k]) && is_scalar($in[$k]) ? trim((string) $in[$k]) : $default;
};

$key = $_SERVER['HTTP_X_API_KEY'] ?? $param('key');
if (API_SECRET === 'GANTI_DENGAN_KUNCI_ANDA') {
    fail('API_SECRET belum diganti', 500);
}
if (!hash_equals(API_SECRET, (string) $key)) {
    fail('Unauthorized', 401);
}

primeSession();

switch ($param('action', 'compress')) {
    case 'info':
        $url = validUrl($param('url'));
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION)) ?: 'mp4';
        out(['success' => true, 'data' => fc('POST', '/query/url-info', ['url' => $url, 'ext' => $ext])]);

    case 'status':
        $id = $param('job_id');
        if (!preg_match('/^[a-f0-9]{24}$/', $id)) {
            fail('job_id tidak valid');
        }
        out(formatJob(fc('GET', '/process/jobs/' . $id)));

    case 'compress':
        $url  = validUrl($param('url'));
        $file = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'video.mp4';
        $ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($ext === '') {
            $ext = 'mp4';
            $file .= '.mp4';
        }
        if (!in_array($ext, ['mp4', 'mkv', 'mov', 'avi', 'webm', 'flv', 'wmv', 'm4v', '3gp'], true)) {
            fail('Format video tidak didukung: ' . $ext);
        }

        // CRF: makin besar = file makin kecil, kualitas makin turun
        $crf = max(18, min(40, (int) $param('crf', '28')));

        $speed = $param('speed', 'veryfast');
        if (!in_array($speed, ['ultrafast', 'superfast', 'veryfast', 'faster', 'fast', 'medium', 'slow'], true)) {
            $speed = 'veryfast';
        }

        // Refresh dengan parameter yang sama memakai job lama (1 jam). &new=1 untuk job baru.
        $cache = sys_get_temp_dir() . '/fc_job_' . md5(__FILE__ . "|$url|$crf|$speed");
        $job = null;
        if ($param('new') !== '1' && is_file($cache) && time() - filemtime($cache) < 3600) {
            $old = fc('GET', '/process/jobs/' . trim((string) file_get_contents($cache)));
            if (($old['status'] ?? '') !== 'failed') {
                $job = $old;
            }
        }

        $job = $job ?? fc('POST', '/process/jobs', ['tasks' => [
            'import' => [
                'operation' => 'import/url',
                'url'       => $url,
                'filename'  => $file,
            ],
            'compress' => [
                'operation'     => 'compress',
                'input'         => 'import',
                'input_format'  => $ext,
                'output_format' => 'mp4',
                'options'       => [
                    'video_codec_compress'    => 'libx264',
                    'compress_video'          => 'by_video_quality',
                    'video_compress_crf_x264' => $crf,
                    'video_compress_speed'    => $speed,
                ],
            ],
            'export-url' => [
                'operation' => 'export/url',
                'input'     => 'compress',
            ],
        ]]);

        $result = formatJob($job);
        if ($result['job_id'] && (!is_file($cache) || trim((string) file_get_contents($cache)) !== $result['job_id'])) {
            file_put_contents($cache, $result['job_id'], LOCK_EX);
        }

        if ($param('wait') === '1' && $result['job_id']) {
            $deadline = time() + WAIT_MAX;
            while (!in_array($result['status'], ['completed', 'failed'], true) && time() < $deadline) {
                sleep(POLL_EVERY);
                $result = formatJob(fc('GET', '/process/jobs/' . $result['job_id']));
            }
        }
        out($result);

    case 'download':
        $id = $param('job_id');
        if (!preg_match('/^[a-f0-9]{24}$/', $id)) {
            fail('job_id tidak valid');
        }
        $deadline = time() + WAIT_MAX;
        while (true) {
            $result = formatJob(fc('GET', '/process/jobs/' . $id));
            if ($result['download_url']) {
                out([
                    'success'      => true,
                    'status'       => 'completed',
                    'download_url' => $result['download_url'],
                    'size'         => $result['size'],
                ]);
            }
            if (in_array($result['status'], ['completed', 'failed'], true)) {
                fail($result['error'] ?? 'Hasil tidak tersedia', 502);
            }
            if (time() >= $deadline) {
                out($result, 202); // belum selesai, buka lagi URL ini
            }
            sleep(POLL_EVERY);
        }

    default:
        fail('action tidak dikenal (compress | status | download | info)');
}
