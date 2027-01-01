<?php
header("Access-Control-Allow-Origin: *");
header("Cache-Control: no-store, no-cache, must-revalidate");
set_time_limit(0);

$debug  = isset($_GET["debug"]);
$ytDlp  = "yt-dlp";
$scheme = (!empty($_SERVER["HTTP_X_FORWARDED_PROTO"])) ? $_SERVER["HTTP_X_FORWARDED_PROTO"] : "https";
$self   = $scheme . "://" . $_SERVER["HTTP_HOST"] . $_SERVER["SCRIPT_NAME"];

function enc($u) {
    return rtrim(strtr(base64_encode($u), '+/', '-_'), '=');
}
function dec($u) {
    $u = strtr($u, '-_', '+/');
    return base64_decode($u . str_repeat('=', (4 - strlen($u) % 4) % 4));
}
function clearOutputBuffers() {
    while (ob_get_level() > 0) ob_end_flush();
}

function proxy($url) {
    global $self;
    clearOutputBuffers();

    $isM3u8 = !str_contains($url, "seg.ts") && (
        str_contains($url, "manifest") ||
        str_contains($url, ".m3u8") ||
        str_contains($url, "hls_playlist")
    );

    if ($isM3u8) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => ['User-Agent: Mozilla/5.0'],
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $data = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code !== 200 || !$data) {
            http_response_code(502);
            exit("MANIFEST HATASI HTTP $code");
        }
        $data = preg_replace_callback('~https://[^\s"\']+~', function ($m) use ($self) {
            return $self . "?u=" . enc($m[0]);
        }, $data);

        header("Content-Type: application/vnd.apple.mpegurl");
        echo $data;
        exit;
    }

    if (str_contains($url, "videoplayback")) {
        $range  = $_SERVER['HTTP_RANGE'] ?? "";
        $remote = "curl -sS -L -D - --max-time 300 -A " . escapeshellarg("Mozilla/5.0");
        if ($range !== "") $remote .= " -H " . escapeshellarg("Range: " . $range);
        $remote .= " " . escapeshellarg($url);

        $proc = popen($remote, "rb");
        if (!$proc) { http_response_code(502); exit("Akis acilamadi"); }

        $headerLines = [];
        $statusCode  = 200;
        while (!feof($proc)) {
            $line = fgets($proc, 8192);
            if ($line === false) break;
            $trimmed = trim($line);
            if ($trimmed === "") {
                if ($statusCode >= 300 && $statusCode < 400) {
                    $headerLines = []; $statusCode = 200; continue;
                }
                break;
            }
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $trimmed, $m)) {
                $statusCode = intval($m[1]); continue;
            }
            $headerLines[] = $trimmed;
        }

        if ($statusCode >= 400) {
            pclose($proc);
            http_response_code($statusCode);
            exit("Upstream hatasi: HTTP $statusCode");
        }

        http_response_code($statusCode);
        $hasContentType = false; $hasAcceptRange = false;
        foreach ($headerLines as $hLine) {
            $pos = strpos($hLine, ':');
            if ($pos === false) continue;
            $name = strtolower(trim(substr($hLine, 0, $pos)));
            if (in_array($name, ['content-type','content-length','content-range','accept-ranges'], true)) {
                if ($name === 'content-type')  $hasContentType = true;
                if ($name === 'accept-ranges') $hasAcceptRange = true;
                header($hLine, false);
            }
        }
        if (!$hasContentType) header("Content-Type: video/mp4");
        if (!$hasAcceptRange) header("Accept-Ranges: bytes");

        while (!feof($proc)) {
            $chunk = fread($proc, 65536);
            if ($chunk === false || $chunk === "") {
                if (feof($proc)) break;
                continue;
            }
            echo $chunk;
            flush();
            if (connection_aborted()) break;
        }
        pclose($proc);
        exit;
    }

    $ch = curl_init($url);
    $h  = ['User-Agent: Mozilla/5.0'];
    if (!empty($_SERVER['HTTP_RANGE'])) $h[] = 'Range: ' . $_SERVER['HTTP_RANGE'];

    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => $h,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) {
            $p = stripos($line, ':');
            if ($p !== false && in_array(
                strtolower(trim(substr($line, 0, $p))),
                ['content-type','content-length','content-range','accept-ranges'], true
            )) header(trim($line), false);
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => function ($ch, $d) {
            echo $d; flush(); return strlen($d);
        },
    ]);
    curl_exec($ch);
    curl_close($ch);
    exit;
}

if (!empty($_GET["u"])) {
    $u = dec($_GET["u"]);
    if (!preg_match('~^https://([a-z0-9-]+\.)*(googlevideo\.com|youtube\.com)/~', $u)) {
        http_response_code(403); exit("IZINSIZ");
    }
    proxy($u);
}

$id = $_GET["ID"] ?? $_GET["id"] ?? "";
if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
    http_response_code(400); exit("GECERSIZ ID - kullanim: ?id=VIDEO_ID");
}

function ytdlpGet($id, &$log) {
    global $ytDlp;
    $cache = sys_get_temp_dir() . "/izle_" . $id . ".txt";
    if (file_exists($cache) && (time() - filemtime($cache) < 120)) {
        $u = trim(file_get_contents($cache));
        if ($u !== "") { $log .= "[cache] ok\n"; return $u; }
    }

     $tries = [
        ["tv",         "96/95/94/93/best"],
        ["web_safari", "96/95/94/93/22/18/best"],
        ["mweb",       "96/95/94/93/18/best"],
    ];

    foreach ($tries as [$client, $format]) {
        $cmd = "timeout 30 " . escapeshellarg($ytDlp)
            . " --ignore-config --no-warnings --no-playlist --no-cache-dir --force-ipv4 --socket-timeout 15";
        if (file_exists("/app/cookies.txt")) {
            $cmd .= " --cookies /app/cookies.txt";
        }
        $cmd .= " --extractor-args " . escapeshellarg("youtube:player_client=" . $client . ";fetch_pot=always")
            . " --extractor-args " . escapeshellarg("youtubepot-bgutilhttp:base_url=http://127.0.0.1:4416")
            . " -g -f " . escapeshellarg($format)
            . " " . escapeshellarg("https://www.youtube.com/watch?v=" . $id);

        $out = []; $code = 0;
        exec($cmd . " 2>&1", $out, $code);
        $log .= "[$client] exit: $code\n" . implode("\n", $out) . "\n";

        foreach ($out as $line) {
            $line = trim($line);
            if (str_starts_with($line, "https://") &&
                (str_contains($line, "googlevideo.com") || str_contains($line, ".m3u8"))) {

                if (str_contains($line, "videoplayback")) {
                    $chk = [];
                    exec("curl -sL -o /dev/null -w %{http_code}:%{size_download} -r 0-999 " . escapeshellarg($line), $chk);
                    [$httpCode, $dlSize] = array_pad(explode(':', trim($chk[0] ?? '0:0')), 2, 0);
                    if (intval($httpCode) >= 400 || intval($dlSize) === 0) {
                        $log .= "[$client] link olu (HTTP $httpCode, size $dlSize), atlandi\n";
                        continue;
                    }
                }
                file_put_contents($cache, $line);
                return $line;
            }
        }
    }
    return null;
}

$log = "";
$url = ytdlpGet($id, $log);
if (!$url) {
    http_response_code(502);
    if ($debug) {
        header("Content-Type: text/plain; charset=utf-8");
        echo "YAYIN ALINAMADI\nID: $id\n\n" . $log;
        exit;
    }
    exit("Yayin adresi alinamadi");
}

if ($debug) {
    header("Content-Type: text/plain; charset=utf-8");
    echo "OK\n$url\n$log";
    exit;
}

proxy($url);
