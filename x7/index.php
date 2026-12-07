<?php
// Temporary relay between two PCs. Plain text and opaque (encrypted) data only.
// Nothing is kept longer than a few minutes, apart from one small "owner" file per name.
//
//   GET  ./                                  caller's IP address
//   GET  ./?op=poll&ch=CH&hs=SECRET          Host: wait for the next request (204 = none yet)
//   POST ./?op=resp&ch=CH&id=ID&hs=SECRET    Host: answer a request
//   POST ./?op=req&ch=CH                     Client: send a request, returns its id
//   GET  ./?op=get&ch=CH&id=ID               Client: wait for the answer (204 = not yet)

header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');
@set_time_limit(90);
ignore_user_abort(false);

const WAIT     = 20;          // seconds a poll or get may wait
const TTL      = 300;         // seconds a request or answer is kept
const OWNER    = 86400;       // seconds a name stays reserved for its Host after it was last seen
const ALIVE    = 60;          // a Host counts as online if it polled within this many seconds
const MAX_REQ  = 65536;       // bytes
const MAX_RESP = 6291456;     // bytes
const MAX_FILES = 48;         // per name

$base = __DIR__ . '/d';

function out($code, $text) {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $text, "\n";
    exit;
}

function caller_ip() {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $h) {
        if (!empty($_SERVER[$h])) {
            $ip = trim(explode(',', $_SERVER[$h])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

function body($max) {
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len <= 0 || $len > $max) {
        out(413, 'SIZE');
    }
    $b = file_get_contents('php://input');
    if ($b === false || strlen($b) !== $len) {
        out(400, 'BODY');
    }
    return $b;
}

function cleanup($dir) {
    $now = time();
    foreach (glob($dir . '/[qwrgtp]_*') ?: [] as $f) {
        if ($now - @filemtime($f) > TTL) {
            @unlink($f);
        }
    }
}

$op = (string)($_GET['op'] ?? '');
if ($op === '') {
    out(200, caller_ip());
}

$ch = (string)($_GET['ch'] ?? '');
if (!preg_match('/^[0-9a-f]{32}$/', $ch)) {
    out(400, 'BAD');
}

if (!is_dir($base)) {
    @mkdir($base, 0700);
    @file_put_contents($base . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    @file_put_contents($base . '/index.html', '');
}
$dir = "$base/$ch";

// occasional removal of names whose Host has not been seen for a long time
if (mt_rand(1, 200) === 1) {
    foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        $seen = @filemtime("$d/alive") ?: @filemtime($d);
        if (time() - $seen > OWNER * 7) {
            array_map('unlink', glob("$d/*") ?: []);
            @rmdir($d);
        }
    }
}

// ---------------------------------------------------------------- Host side
if ($op === 'poll' || $op === 'resp') {
    $hs = (string)($_GET['hs'] ?? '');
    if (!preg_match('/^[0-9a-f]{32,64}$/', $hs)) {
        out(400, 'BAD');
    }
    if (!is_dir($dir)) {
        if (count(glob($base . '/*', GLOB_ONLYDIR) ?: []) > 500) {
            out(503, 'BUSY');
        }
        @mkdir($dir, 0700);
    }
    $sig = hash('sha256', $hs);
    $owner = @file_get_contents("$dir/owner");
    $seen = @filemtime("$dir/alive") ?: 0;
    if ($owner !== false && $owner !== $sig && time() - $seen < OWNER) {
        out(403, 'TAKEN');
    }
    if ($owner !== $sig) {
        file_put_contents("$dir/owner", $sig, LOCK_EX);
    }
    @touch("$dir/alive");
    cleanup($dir);

    if ($op === 'resp') {
        $id = (string)($_GET['id'] ?? '');
        if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
            out(400, 'BAD');
        }
        $b = body(MAX_RESP);
        file_put_contents("$dir/p_$id", $b);
        rename("$dir/p_$id", "$dir/r_$id");
        @unlink("$dir/w_$id");
        out(200, 'OK');
    }

    $wait = isset($_GET['w']) ? max(0, min(WAIT, (int)$_GET['w'])) : WAIT;
    $end = microtime(true) + $wait;
    do {
        foreach (glob("$dir/q_*") ?: [] as $q) {
            $id = substr(basename($q), 2);
            if (@rename($q, "$dir/w_$id")) {   // the rename claims it for this poll only
                $b = @file_get_contents("$dir/w_$id");
                if ($b === false) {
                    continue;
                }
                header('Content-Type: application/octet-stream');
                header('X-Id: ' . $id);
                echo $b;
                exit;
            }
        }
        @touch("$dir/alive");
        usleep(250000);
        clearstatcache();
    } while (microtime(true) < $end && !connection_aborted());
    http_response_code(204);
    exit;
}

// ---------------------------------------------------------------- Client side
if ($op === 'req') {
    $seen = is_dir($dir) ? (@filemtime("$dir/alive") ?: 0) : 0;
    if (time() - $seen > ALIVE) {
        // slow down anyone trying many names
        $rl = $base . '/rl_' . substr(hash('sha256', caller_ip()), 0, 16);
        $n = (is_file($rl) && time() - filemtime($rl) < 3600) ? (int)file_get_contents($rl) : 0;
        file_put_contents($rl, (string)($n + 1));
        if ($n > 60) {
            out(429, 'SLOW');
        }
        out(409, 'NOHOST');
    }
    if (count(glob("$dir/[qwr]_*") ?: []) >= MAX_FILES) {
        out(503, 'BUSY');
    }
    $b = body(MAX_REQ);
    $id = bin2hex(random_bytes(8));
    file_put_contents("$dir/t_$id", $b);
    rename("$dir/t_$id", "$dir/q_$id");
    out(200, $id);
}

if ($op === 'get') {
    $id = (string)($_GET['id'] ?? '');
    if (!preg_match('/^[0-9a-f]{16}$/', $id) || !is_dir($dir)) {
        out(400, 'BAD');
    }
    $r = "$dir/r_$id";
    $end = microtime(true) + WAIT;
    do {
        clearstatcache();
        if (is_file($r)) {
            $tmp = "$dir/g_$id";
            if (@rename($r, $tmp)) {
                header('Content-Type: application/octet-stream');
                header('Content-Length: ' . filesize($tmp));
                readfile($tmp);
                @unlink($tmp);
                exit;
            }
        }
        if (!is_file("$dir/q_$id") && !is_file("$dir/w_$id") && !is_file($r)) {
            out(410, 'GONE');
        }
        usleep(150000);
    } while (microtime(true) < $end && !connection_aborted());
    http_response_code(204);
    exit;
}

out(400, 'BAD');
