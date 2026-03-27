<?php
/*
 * ╔═══════════════════════════════════════════════════════════╗
 * ║        PRIVATE CLOUD — Advanced Single-File Manager       ║
 * ║   Drop alongside an "uploads" folder on any PHP 8+ host.  ║
 * ║   No database. No dependencies. Just PHP.                  ║
 * ╚═══════════════════════════════════════════════════════════╝
 */

// ─── CONFIG ──────────────────────────────────────────────────
$PASSWORD   = '123';                        // ← set your password
$ROOT_DIR   = __DIR__ . '/uploads';         // physical root
$MAX_UPLOAD = 1024 * 1024 * 1024;           // 1 GB per file
$APP_NAME   = 'Private Cloud';
$SHARE_FILE = __DIR__ . '/shares.json';     // share token store (auto-created)
// ─────────────────────────────────────────────────────────────

session_start();

// ─── SHARE ENGINE ─────────────────────────────────────────────

function shares_load(string $f): array {
    if (!file_exists($f)) return [];
    $d = @json_decode(file_get_contents($f), true);
    return is_array($d) ? $d : [];
}

function shares_save(string $f, array $data): void {
    file_put_contents($f, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function shares_purge_expired(array &$shares): void {
    $now = time();
    foreach ($shares as $tok => $s) {
        if (isset($s['expires']) && $s['expires'] !== null && $s['expires'] < $now) {
            unset($shares[$tok]);
        }
    }
}

function share_generate_token(): string {
    return bin2hex(random_bytes(16)); // 32-char hex token
}

// ── Handle public share access (before auth check) ────────────
// This must run before the auth wall so unauthenticated users can download.
if (isset($_GET['share'])) {
    global $SHARE_FILE, $ROOT_DIR;
    $token  = preg_replace('/[^a-f0-9]/', '', (string)$_GET['share']);
    $shares = shares_load($SHARE_FILE);
    shares_purge_expired($shares);

    if (!isset($shares[$token])) {
        http_response_code(404);
        echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Link not found</title>
        <style>body{font-family:sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#f5f5f4}
        .box{text-align:center;padding:40px;background:#fff;border-radius:8px;border:1px solid #ddd;max-width:360px}
        h1{font-size:20px;margin-bottom:8px}p{color:#666;font-size:14px}</style></head>
        <body><div class="box"><div style="font-size:48px;margin-bottom:16px">🔗</div>
        <h1>Link not found</h1><p>This share link is invalid or has expired.</p></div></body></html>';
        exit;
    }

    $share   = $shares[$token];
    $rel     = $share['rel'];
    $abs     = safe_path($ROOT_DIR, $rel);

    if (!$abs || !is_file($abs)) {
        unset($shares[$token]);
        shares_save($SHARE_FILE, $shares);
        http_response_code(404);
        echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>File not found</title>
        <style>body{font-family:sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#f5f5f4}
        .box{text-align:center;padding:40px;background:#fff;border-radius:8px;border:1px solid #ddd;max-width:360px}
        h1{font-size:20px;margin-bottom:8px}p{color:#666;font-size:14px}</style></head>
        <body><div class="box"><div style="font-size:48px;margin-bottom:16px">📁</div>
        <h1>File removed</h1><p>The file this link pointed to no longer exists.</p></div></body></html>';
        exit;
    }

    // Single-use: burn after reading
    if (!empty($share['single_use'])) {
        unset($shares[$token]);
        shares_save($SHARE_FILE, $shares);
    }

    // Serve the file
    $ext  = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
    $mime = pick_mime($ext);
    $size = filesize($abs);
    $name = basename($abs);

    header("Content-Type: $mime");
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Accept-Ranges: bytes');

    if (isset($_SERVER['HTTP_RANGE'])) {
        [$_, $range_val] = explode('=', $_SERVER['HTTP_RANGE'], 2);
        $parts  = explode('-', trim($range_val));
        $start  = (int)$parts[0];
        $end    = isset($parts[1]) && is_numeric($parts[1]) ? (int)$parts[1] : $size - 1;
        $end    = min($end, $size - 1);
        $length = $end - $start + 1;
        header('HTTP/1.1 206 Partial Content');
        header("Content-Range: bytes $start-$end/$size");
        header("Content-Length: $length");
        $fp = fopen($abs, 'rb');
        fseek($fp, $start);
        $buf = 8192;
        while (!feof($fp) && ($p = ftell($fp)) <= $end) {
            if ($p + $buf > $end) $buf = $end - $p + 1;
            set_time_limit(0); echo fread($fp, $buf); flush();
        }
        fclose($fp);
    } else {
        header("Content-Length: $size");
        readfile($abs);
    }
    exit;
}

if (!is_dir($ROOT_DIR)) mkdir($ROOT_DIR, 0755, true);

// ─── HELPERS ─────────────────────────────────────────────────

function safe_path(string $root, string $relative): string|false {
    $relative = str_replace("\0", '', $relative);
    $candidate = realpath($root . '/' . ltrim($relative, '/'));
    if ($candidate === false) {
        // For new files that don't exist yet, check parent
        $parent = realpath(dirname($root . '/' . ltrim($relative, '/')));
        if ($parent === false) return false;
        if (str_starts_with($parent . '/', realpath($root) . '/') || $parent === realpath($root)) {
            return $parent . '/' . basename($relative);
        }
        return false;
    }
    $r = realpath($root);
    if ($r === false) return false;
    if ($candidate !== $r && !str_starts_with($candidate, $r . DIRECTORY_SEPARATOR)) return false;
    return $candidate;
}

function human_size(int $bytes): string {
    $u = ['B','KB','MB','GB','TB'];
    $i = 0;
    while ($bytes >= 1024 && $i < 4) { $bytes /= 1024; $i++; }
    return round($bytes, 1) . ' ' . $u[$i];
}

function delete_recursive(string $path): bool {
    if (is_file($path) || is_link($path)) return unlink($path);
    foreach (scandir($path) as $item) {
        if ($item === '.' || $item === '..') continue;
        delete_recursive($path . '/' . $item);
    }
    return rmdir($path);
}

function get_all_folders(string $base_abs, string $base_rel = ''): array {
    $folders = [];
    if (!is_dir($base_abs)) return $folders;
    foreach (scandir($base_abs) as $item) {
        if ($item === '.' || $item === '..') continue;
        $full = $base_abs . '/' . $item;
        $rel  = $base_rel !== '' ? $base_rel . '/' . $item : $item;
        if (is_dir($full)) {
            $folders[] = $rel;
            $folders = array_merge($folders, get_all_folders($full, $rel));
        }
    }
    return $folders;
}

function dir_size(string $path): int {
    $size = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $f) {
        $size += $f->getSize();
    }
    return $size;
}

function flash(string $msg, string $type = 'ok'): void {
    $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
}

function get_flash(): ?array {
    if (!isset($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

function is_note_ext(string $ext): bool {
    return in_array($ext, ['md', 'txt'], true);
}

function is_text_ext(string $ext): bool {
    return in_array($ext, ['md', 'txt', 'log', 'csv', 'json', 'xml', 'yaml', 'yml', 'ini', 'conf', 'sh', 'py', 'js', 'css', 'html', 'php'], true);
}

function pick_mime(string $ext): string {
    return match ($ext) {
        'jpg','jpeg' => 'image/jpeg',
        'png'        => 'image/png',
        'gif'        => 'image/gif',
        'webp'       => 'image/webp',
        'svg'        => 'image/svg+xml',
        'avif'       => 'image/avif',
        'mp4'        => 'video/mp4',
        'webm'       => 'video/webm',
        'ogg'        => 'video/ogg',
        'mov'        => 'video/quicktime',
        'mp3'        => 'audio/mpeg',
        'wav'        => 'audio/wav',
        'flac'       => 'audio/flac',
        'pdf'        => 'application/pdf',
        'txt','md','log','csv','json','xml','yaml','yml','ini','conf','sh' => 'text/plain; charset=utf-8',
        default      => 'application/octet-stream',
    };
}

function sanitize_filename(string $name): string {
    $name = trim($name);
    $name = preg_replace('/[^\w.\- ]/u', '_', $name);
    $name = preg_replace('/\s+/', ' ', $name);
    return trim($name, " .\t\n\r\0\x0B");
}

function normalize_newlines(string $s): string {
    return str_replace(["\r\n", "\r"], "\n", $s);
}

function wrap_text_preserve_paragraphs(string $text, int $width = 100): string {
    $text  = normalize_newlines($text);
    $lines = preg_split("/\n/", $text);
    $out   = [];
    foreach ($lines as $line) {
        if (trim($line) === '') { $out[] = ''; continue; }
        preg_match('/^(\s*)/', $line, $m);
        $indent = $m[1] ?? '';
        $body   = ltrim($line);
        if (strlen($indent) >= 4) { $out[] = $line; continue; }
        $wrapped = wordwrap($body, $width, "\n", false);
        foreach (explode("\n", $wrapped) as $wl) $out[] = $indent . $wl;
    }
    return implode("\n", $out);
}

function get_file_icon_class(array $item): string {
    if ($item['is_dir'])  return 'icon-dir';
    if ($item['is_img'])  return 'icon-img';
    if ($item['is_vid'])  return 'icon-vid';
    if ($item['is_aud'])  return 'icon-aud';
    if ($item['is_pdf'])  return 'icon-pdf';
    if ($item['is_note']) return 'icon-note';
    if ($item['is_text']) return 'icon-text';
    return 'icon-file';
}

// ─── AUTH ─────────────────────────────────────────────────────

if (isset($_POST['logout'])) {
    session_destroy();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

if (isset($_POST['password'])) {
    if ($_POST['password'] === $PASSWORD) {
        $_SESSION['authed'] = true;
        header('Location: ' . $_SERVER['REQUEST_URI']);
        exit;
    }
    $login_error = true;
}

$authed = !empty($_SESSION['authed']);

// ─── CURRENT DIR ──────────────────────────────────────────────

$current_rel = trim($_GET['dir'] ?? '', '/');
$current_abs = safe_path($ROOT_DIR, $current_rel);
if ($current_abs === false || !is_dir($current_abs)) {
    $current_rel = '';
    $current_abs = realpath($ROOT_DIR);
}

// ─── FILE OPERATIONS (authed only) ────────────────────────────

if ($authed && $_SERVER['REQUEST_METHOD'] === 'POST') {

    // ── Move
    if (isset($_POST['move_item'], $_POST['move_target'])) {
        $src_rel = (string)$_POST['move_item'];
        $tgt_rel = (string)$_POST['move_target'];
        $src_abs = safe_path($ROOT_DIR, $src_rel);
        $tgt_abs = ($tgt_rel === '') ? realpath($ROOT_DIR) : safe_path($ROOT_DIR, $tgt_rel);
        if ($src_abs && $tgt_abs && is_dir($tgt_abs)) {
            $fname = basename($src_abs);
            $dest  = $tgt_abs . '/' . $fname;
            if ($src_abs === $dest)                               flash('Item is already in this folder.', 'err');
            elseif (str_starts_with($dest, $src_abs . '/'))      flash('Cannot move a folder into itself.', 'err');
            elseif (file_exists($dest))                          flash("\"$fname\" already exists in destination.", 'err');
            else   rename($src_abs, $dest) ? flash("Moved \"$fname\".") : flash("Failed to move \"$fname\".", 'err');
        } else {
            flash('Invalid move parameters.', 'err');
        }
        header('Location: ' . $_SERVER['REQUEST_URI']); exit;
    }

    // ── Rename
    if (isset($_POST['rename_item'], $_POST['rename_to'])) {
        $old_rel  = (string)$_POST['rename_item'];
        $new_name = sanitize_filename((string)$_POST['rename_to']);
        $old_abs  = safe_path($ROOT_DIR, $old_rel);
        if ($old_abs && $new_name !== '') {
            $new_abs = dirname($old_abs) . '/' . $new_name;
            if (file_exists($new_abs)) flash("\"$new_name\" already exists.", 'err');
            else rename($old_abs, $new_abs) ? flash("Renamed to \"$new_name\".") : flash('Rename failed.', 'err');
        } else {
            flash('Invalid rename parameters.', 'err');
        }
        header('Location: ' . $_SERVER['REQUEST_URI']); exit;
    }

    // ── Create note
    if (isset($_POST['create_note_name'])) {
        $name     = sanitize_filename((string)$_POST['create_note_name']);
        $template = (string)($_POST['create_note_template'] ?? 'blank');
        if ($name === '') { flash('Note name required.', 'err'); header('Location: '.$_SERVER['REQUEST_URI']); exit; }
        if (!preg_match('/\.(md|txt)$/i', $name)) $name .= '.md';
        $target = $current_abs . '/' . $name;
        if (file_exists($target)) { flash('File already exists.', 'err'); header('Location: '.$_SERVER['REQUEST_URI']); exit; }
        $content = match($template) {
            'engineering' => "# Title\n\n## Context\n- Course:\n- Topic:\n- Date: " . date('Y-m-d') . "\n\n## Key Points\n- \n\n## Formulas\n$$\n\n$$\n\n## Tasks\n- [ ] \n\n## References\n- \n",
            'lecture'     => "# Lecture: \n**Date:** " . date('Y-m-d') . "\n\n## Summary\n\n## Notes\n- \n\n## Questions\n- \n",
            'daily'       => "# " . date('l, F j Y') . "\n\n## Today's Goals\n- [ ] \n\n## Notes\n\n## End-of-Day\n",
            default       => '',
        };
        file_put_contents($target, $content, LOCK_EX);
        flash("Created \"$name\".");
        header('Location: ' . strtok($_SERVER['REQUEST_URI'],'?') . '?dir=' . urlencode($current_rel)); exit;
    }

    // ── Save note/text file
    if (isset($_POST['save_note_rel'])) {
        $rel = (string)$_POST['save_note_rel'];
        $abs = safe_path($ROOT_DIR, $rel);
        if (!$abs || !is_file($abs)) { flash('File not found.', 'err'); header('Location: '.$_SERVER['REQUEST_URI']); exit; }
        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        if (!is_text_ext($ext)) { flash('Extension not editable.', 'err'); header('Location: '.$_SERVER['REQUEST_URI']); exit; }
        $content = normalize_newlines((string)($_POST['save_note_content'] ?? ''));
        if (!empty($_POST['save_note_wrap'])) $content = wrap_text_preserve_paragraphs($content, 100);
        file_put_contents($abs, $content, LOCK_EX);
        flash('Saved successfully.');
        header('Location: ' . strtok($_SERVER['REQUEST_URI'],'?') . '?dir=' . urlencode($current_rel) . '&note_edit=' . urlencode($rel)); exit;
    }

    // ── Upload
    if (!empty($_FILES['files'])) {
        $count = 0; $errors = 0;
        foreach ($_FILES['files']['tmp_name'] as $i => $tmp) {
            if ($_FILES['files']['error'][$i] !== UPLOAD_ERR_OK) { $errors++; continue; }
            if ($_FILES['files']['size'][$i] > $MAX_UPLOAD)      { $errors++; continue; }
            $name = preg_replace('/[^\w.\-]/', '_', basename($_FILES['files']['name'][$i]));
            if ($name === '') { $errors++; continue; }
            move_uploaded_file($tmp, $current_abs . '/' . $name) ? $count++ : $errors++;
        }
        $msg = "Uploaded $count file(s).";
        if ($errors) $msg .= " $errors file(s) failed.";
        flash($msg, $errors && !$count ? 'err' : 'ok');
        header('Location: ' . $_SERVER['REQUEST_URI']); exit;
    }

    // ── New folder
    if (isset($_POST['new_folder'])) {
        $name = trim(preg_replace('/[^\w.\- ]/', '_', (string)$_POST['new_folder']));
        if ($name !== '' && !file_exists($current_abs . '/' . $name)) {
            mkdir($current_abs . '/' . $name, 0755);
            flash("Folder \"$name\" created.");
        } else {
            flash('Folder name empty or already exists.', 'err');
        }
        header('Location: ' . $_SERVER['REQUEST_URI']); exit;
    }

    // ── Delete
    if (isset($_POST['delete'])) {
        $target = safe_path($ROOT_DIR, (string)$_POST['delete']);
        if ($target && $target !== realpath($ROOT_DIR)) {
            $n = basename($target);
            delete_recursive($target) ? flash("Deleted \"$n\".") : flash("Failed to delete \"$n\".", 'err');
        }
        header('Location: ' . strtok($_SERVER['REQUEST_URI'],'?') . '?dir=' . urlencode($current_rel)); exit;
    }

    // ── Share: create token
    if (isset($_POST['share_create_rel'])) {
        $rel = (string)$_POST['share_create_rel'];
        $abs = safe_path($ROOT_DIR, $rel);
        if ($abs && is_file($abs)) {
            $expiry_opt  = (string)($_POST['share_expiry'] ?? '24h');
            $single_use  = !empty($_POST['share_single_use']);
            $expires     = null;
            if ($expiry_opt === '5m')   $expires = time() + 5 * 60;
            if ($expiry_opt === '15m')  $expires = time() + 15 * 60;
            if ($expiry_opt === '60m')  $expires = time() + 60 * 60;
            if ($expiry_opt === '24h')  $expires = time() + 86400;
            if ($expiry_opt === '7d')   $expires = time() + 7 * 86400;
            if ($expiry_opt === '30d')  $expires = time() + 30 * 86400;
            // 'never' → null

            $shares = shares_load($SHARE_FILE);
            shares_purge_expired($shares);
            $token = share_generate_token();
            $shares[$token] = [
                'rel'         => $rel,
                'name'        => basename($abs),
                'created'     => time(),
                'expires'     => $expires,
                'single_use'  => $single_use,
            ];
            shares_save($SHARE_FILE, $shares);
            // Pass new token back via session so the modal can show it
            $_SESSION['new_share_token'] = $token;
            $_SESSION['new_share_rel']   = $rel;
        }
        header('Location: ' . strtok($_SERVER['REQUEST_URI'],'?') . '?dir=' . urlencode($current_rel) . '&show_share=' . urlencode($rel)); exit;
    }

    // ── Share: revoke token
    if (isset($_POST['share_revoke_token'])) {
        $tok    = preg_replace('/[^a-f0-9]/', '', (string)$_POST['share_revoke_token']);
        $shares = shares_load($SHARE_FILE);
        unset($shares[$tok]);
        shares_save($SHARE_FILE, $shares);
        flash('Share link revoked.');
        header('Location: ' . strtok($_SERVER['REQUEST_URI'],'?') . '?dir=' . urlencode($current_rel)); exit;
    }
}

// ─── BINARY SERVING ───────────────────────────────────────────

// Download
if ($authed && isset($_GET['download'])) {
    $dl = safe_path($ROOT_DIR, $_GET['download']);
    if ($dl && is_file($dl)) {
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($dl) . '"');
        header('Content-Length: ' . filesize($dl));
        readfile($dl); exit;
    }
}

// Inline (PDF / text)
if ($authed && isset($_GET['inline'])) {
    $inl = safe_path($ROOT_DIR, $_GET['inline']);
    if ($inl && is_file($inl)) {
        $ext = strtolower(pathinfo($inl, PATHINFO_EXTENSION));
        header('Content-Type: ' . pick_mime($ext));
        header('Content-Disposition: inline; filename="' . basename($inl) . '"');
        header('Content-Length: ' . filesize($inl));
        readfile($inl); exit;
    }
}

// Stream (images, video, audio) — HTTP 206 partial content
if ($authed && isset($_GET['view'])) {
    $view = safe_path($ROOT_DIR, $_GET['view']);
    if ($view && is_file($view)) {
        $ext    = strtolower(pathinfo($view, PATHINFO_EXTENSION));
        $mime   = pick_mime($ext);
        $size   = filesize($view);
        $start  = 0;
        $end    = $size - 1;
        $length = $size;

        header("Content-Type: $mime");
        header('Accept-Ranges: bytes');

        if (isset($_SERVER['HTTP_RANGE'])) {
            [, $range] = explode('=', $_SERVER['HTTP_RANGE'], 2);
            if (str_contains($range, ',')) {
                header('HTTP/1.1 416 Requested Range Not Satisfiable');
                header("Content-Range: bytes $start-$end/$size"); exit;
            }
            $parts   = explode('-', trim($range));
            $start   = (int)$parts[0];
            $end     = isset($parts[1]) && is_numeric($parts[1]) ? (int)$parts[1] : $end;
            $end     = min($end, $size - 1);
            $length  = $end - $start + 1;
            header('HTTP/1.1 206 Partial Content');
            header("Content-Range: bytes $start-$end/$size");
        } else {
            header('HTTP/1.1 200 OK');
        }

        header("Content-Length: $length");
        $fp = fopen($view, 'rb');
        fseek($fp, $start);
        $buf = 8192;
        while (!feof($fp) && ($p = ftell($fp)) <= $end) {
            if ($p + $buf > $end) $buf = $end - $p + 1;
            set_time_limit(0);
            echo fread($fp, $buf);
            flush();
        }
        fclose($fp); exit;
    }
}

// ─── BUILD LISTING ────────────────────────────────────────────

$note_view_rel = $authed ? trim((string)($_GET['note_view'] ?? ''), '/') : '';
$note_edit_rel = $authed ? trim((string)($_GET['note_edit'] ?? ''), '/') : '';
$note_view_abs = $note_view_rel !== '' ? safe_path($ROOT_DIR, $note_view_rel) : false;
$note_edit_abs = $note_edit_rel !== '' ? safe_path($ROOT_DIR, $note_edit_rel) : false;

$items = [];
if ($authed) {
    $sort_by  = $_GET['sort'] ?? 'name';
    $sort_dir = $_GET['order'] ?? 'asc';
    foreach (scandir($current_abs) as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $full = $current_abs . '/' . $entry;
        $rel  = $current_rel ? $current_rel . '/' . $entry : $entry;
        $ext  = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        $items[] = [
            'name'    => $entry,
            'rel'     => $rel,
            'is_dir'  => is_dir($full),
            'size'    => is_file($full) ? filesize($full) : 0,
            'mtime'   => filemtime($full),
            'ext'     => $ext,
            'is_img'  => in_array($ext, ['jpg','jpeg','png','gif','webp','svg','avif']),
            'is_vid'  => in_array($ext, ['mp4','webm','ogg','mov']),
            'is_aud'  => in_array($ext, ['mp3','wav','flac','aac','m4a']),
            'is_pdf'  => ($ext === 'pdf'),
            'is_note' => is_note_ext($ext),
            'is_text' => is_text_ext($ext),
        ];
    }
    usort($items, function($a, $b) use ($sort_by, $sort_dir) {
        if ($a['is_dir'] !== $b['is_dir']) return $b['is_dir'] - $a['is_dir'];
        $cmp = match($sort_by) {
            'size'  => $a['size'] <=> $b['size'],
            'mtime' => $a['mtime'] <=> $b['mtime'],
            default => strnatcasecmp($a['name'], $b['name']),
        };
        return $sort_dir === 'desc' ? -$cmp : $cmp;
    });
}

// Breadcrumbs
$crumbs = [['name' => 'Home', 'path' => '']];
if ($current_rel !== '') {
    $parts = explode('/', $current_rel); $acc = '';
    foreach ($parts as $p) {
        $acc      .= ($acc ? '/' : '') . $p;
        $crumbs[] = ['name' => $p, 'path' => $acc];
    }
}

$all_folders = $authed ? get_all_folders($ROOT_DIR) : [];
$flash       = $authed ? get_flash() : null;

// Search
$search_q = $authed ? trim((string)($_GET['q'] ?? '')) : '';
$search_results = [];
if ($search_q !== '') {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT_DIR, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (stripos($f->getFilename(), $search_q) !== false) {
            $abs = (string)$f;
            $rel = ltrim(str_replace($ROOT_DIR, '', $abs), '/\\');
            $ext = strtolower($f->getExtension());
            $search_results[] = [
                'name'    => $f->getFilename(),
                'rel'     => $rel,
                'is_dir'  => $f->isDir(),
                'size'    => $f->isFile() ? $f->getSize() : 0,
                'mtime'   => $f->getMTime(),
                'ext'     => $ext,
                'is_img'  => in_array($ext, ['jpg','jpeg','png','gif','webp','svg','avif']),
                'is_vid'  => in_array($ext, ['mp4','webm','ogg','mov']),
                'is_aud'  => in_array($ext, ['mp3','wav','flac','aac','m4a']),
                'is_pdf'  => ($ext === 'pdf'),
                'is_note' => is_note_ext($ext),
                'is_text' => is_text_ext($ext),
            ];
            if (count($search_results) >= 200) break;
        }
    }
}

// Stats
$total_files = 0; $total_size = 0;
if ($authed) {
    $it2 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT_DIR, FilesystemIterator::SKIP_DOTS));
    foreach ($it2 as $f) { if ($f->isFile()) { $total_files++; $total_size += $f->getSize(); } }
}

// Share data for current view
$new_share_token = null;
$new_share_rel   = null;
$shares_json     = [];
$show_share_rel  = $authed ? trim((string)($_GET['show_share'] ?? ''), '/') : '';
if ($authed && isset($_SESSION['new_share_token'])) {
    $new_share_token = $_SESSION['new_share_token'];
    $new_share_rel   = $_SESSION['new_share_rel'];
    unset($_SESSION['new_share_token'], $_SESSION['new_share_rel']);
}

// Load all shares for rendering badges/modals
$all_shares = [];
if ($authed) {
    $raw_shares = shares_load($SHARE_FILE);
    shares_purge_expired($raw_shares);
    $all_shares = $raw_shares;
}

// Build a lookup: rel -> [tokens...]
$shares_by_rel = [];
foreach ($all_shares as $tok => $s) {
    $shares_by_rel[$s['rel']][] = array_merge($s, ['token' => $tok]);
}

?><!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($APP_NAME) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
/* ═══════════════════════════════════════════════
   TOKENS
═══════════════════════════════════════════════ */
:root {
  --bg:       #f8f7f4;
  --bg2:      #ffffff;
  --bg3:      #f0ede8;
  --fg:       #1a1814;
  --fg2:      #6b6560;
  --fg3:      #9e9894;
  --border:   #dbd7d0;
  --border2:  #e8e4de;
  --accent:   #1a56db;
  --accent2:  #1e40af;
  --accent-bg:#eff6ff;
  --danger:   #c8362a;
  --danger-bg:#fef2f2;
  --ok:       #15803d;
  --ok-bg:    #f0fdf4;
  --warn-bg:  #fefce8;
  --warn:     #854d0e;
  --radius:   4px;
  --radius2:  8px;
  --shadow:   0 1px 3px rgba(0,0,0,.07), 0 1px 2px rgba(0,0,0,.05);
  --shadow2:  0 4px 16px rgba(0,0,0,.10), 0 2px 4px rgba(0,0,0,.06);
  --font:     'IBM Plex Sans', -apple-system, sans-serif;
  --mono:     'IBM Plex Mono', 'Courier New', monospace;
  --transition: 140ms ease;
}
[data-theme="dark"] {
  --bg:       #0f0e0c;
  --bg2:      #1a1916;
  --bg3:      #242220;
  --fg:       #ece9e3;
  --fg2:      #9e9894;
  --fg3:      #6b6560;
  --border:   #332f2b;
  --border2:  #2a2724;
  --accent:   #4d7cff;
  --accent2:  #6b97ff;
  --accent-bg:#1e1f3a;
  --danger:   #f05046;
  --danger-bg:#2a1414;
  --ok:       #4ade80;
  --ok-bg:    #0f2a1a;
  --warn-bg:  #2a2010;
  --warn:     #fbbf24;
  --shadow:   0 1px 3px rgba(0,0,0,.3), 0 1px 2px rgba(0,0,0,.2);
  --shadow2:  0 4px 16px rgba(0,0,0,.5), 0 2px 4px rgba(0,0,0,.3);
}

/* ═══════════════════════════════════════════════
   RESET + BASE
═══════════════════════════════════════════════ */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { scroll-behavior: smooth; }
body {
  font-family: var(--font);
  background: var(--bg);
  color: var(--fg);
  line-height: 1.55;
  min-height: 100vh;
  font-size: 14px;
  -webkit-font-smoothing: antialiased;
}
a { color: var(--accent); text-decoration: none; }
a:hover { text-decoration: underline; }
button, input, select, textarea { font-family: var(--font); }

/* ═══════════════════════════════════════════════
   SCROLLBAR
═══════════════════════════════════════════════ */
::-webkit-scrollbar { width: 6px; height: 6px; }
::-webkit-scrollbar-track { background: var(--bg3); }
::-webkit-scrollbar-thumb { background: var(--border); border-radius: 3px; }
::-webkit-scrollbar-thumb:hover { background: var(--fg3); }

/* ═══════════════════════════════════════════════
   LAYOUT SHELL
═══════════════════════════════════════════════ */
.shell {
  display: flex;
  min-height: 100vh;
}
.sidebar {
  width: 220px;
  flex-shrink: 0;
  background: var(--bg2);
  border-right: 1px solid var(--border);
  display: flex;
  flex-direction: column;
  position: sticky;
  top: 0;
  height: 100vh;
  overflow-y: auto;
}
.main {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}
.topbar {
  background: var(--bg2);
  border-bottom: 1px solid var(--border);
  padding: 0 20px;
  height: 52px;
  display: flex;
  align-items: center;
  gap: 12px;
  position: sticky;
  top: 0;
  z-index: 10;
}
.content {
  padding: 24px 24px 48px;
  flex: 1;
}

/* ═══════════════════════════════════════════════
   SIDEBAR
═══════════════════════════════════════════════ */
.brand {
  padding: 16px 16px 12px;
  border-bottom: 1px solid var(--border2);
}
.brand-name {
  font-size: 13px;
  font-weight: 600;
  letter-spacing: .5px;
  text-transform: uppercase;
  color: var(--fg);
  display: flex;
  align-items: center;
  gap: 7px;
}
.brand-icon {
  width: 22px;
  height: 22px;
  background: var(--accent);
  border-radius: 5px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: #fff;
  font-size: 11px;
  flex-shrink: 0;
}
.sidebar-stats {
  padding: 12px 16px;
  border-bottom: 1px solid var(--border2);
}
.stat-row {
  display: flex;
  justify-content: space-between;
  font-size: 11px;
  color: var(--fg3);
  padding: 2px 0;
}
.stat-val { color: var(--fg2); font-variant-numeric: tabular-nums; }
.sidebar-nav {
  padding: 8px 0;
  flex: 1;
}
.sidebar-section {
  padding: 6px 16px 4px;
  font-size: 10px;
  font-weight: 600;
  letter-spacing: 1px;
  text-transform: uppercase;
  color: var(--fg3);
}
.nav-item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 7px 16px;
  color: var(--fg2);
  font-size: 13px;
  cursor: pointer;
  border: none;
  background: none;
  width: 100%;
  text-align: left;
  transition: background var(--transition), color var(--transition);
  text-decoration: none;
}
.nav-item:hover, .nav-item.active {
  background: var(--bg3);
  color: var(--fg);
  text-decoration: none;
}
.nav-item.active { font-weight: 500; }
.nav-item-icon { font-size: 14px; width: 18px; text-align: center; flex-shrink: 0; }
.sidebar-foot {
  padding: 12px 16px;
  border-top: 1px solid var(--border2);
  display: flex;
  flex-direction: column;
  gap: 6px;
}

/* ═══════════════════════════════════════════════
   TOPBAR
═══════════════════════════════════════════════ */
.topbar-search {
  flex: 1;
  max-width: 380px;
}
.search-form {
  display: flex;
  align-items: center;
  background: var(--bg3);
  border: 1px solid var(--border);
  border-radius: var(--radius2);
  overflow: hidden;
  transition: border-color var(--transition);
}
.search-form:focus-within { border-color: var(--accent); }
.search-icon { padding: 0 10px; color: var(--fg3); font-size: 13px; }
.search-input {
  background: none;
  border: none;
  outline: none;
  padding: 7px 10px 7px 0;
  font-size: 13px;
  color: var(--fg);
  width: 100%;
}
.search-input::placeholder { color: var(--fg3); }
.topbar-actions { margin-left: auto; display: flex; align-items: center; gap: 8px; }
.topbar-btn {
  padding: 5px 12px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  background: var(--bg2);
  color: var(--fg2);
  font-size: 12px;
  cursor: pointer;
  transition: all var(--transition);
  display: inline-flex; align-items: center; gap: 5px;
}
.topbar-btn:hover { border-color: var(--fg3); color: var(--fg); }
.view-toggle { display: flex; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
.view-toggle button {
  padding: 5px 9px;
  border: none;
  background: var(--bg2);
  color: var(--fg3);
  cursor: pointer;
  font-size: 13px;
  transition: all var(--transition);
}
.view-toggle button.active, .view-toggle button:hover { background: var(--bg3); color: var(--fg); }

/* ═══════════════════════════════════════════════
   FLASH
═══════════════════════════════════════════════ */
.flash {
  padding: 10px 14px;
  border-radius: var(--radius);
  font-size: 13px;
  margin-bottom: 16px;
  display: flex;
  align-items: center;
  gap: 8px;
  animation: slideIn .2s ease;
}
.flash-ok  { background: var(--ok-bg);    color: var(--ok);    border: 1px solid color-mix(in srgb, var(--ok) 30%, transparent); }
.flash-err { background: var(--danger-bg);color: var(--danger);border: 1px solid color-mix(in srgb, var(--danger) 30%, transparent); }
@keyframes slideIn { from { opacity: 0; transform: translateY(-6px); } to { opacity: 1; transform: none; } }

/* ═══════════════════════════════════════════════
   BREADCRUMBS
═══════════════════════════════════════════════ */
.crumbs {
  font-size: 12px;
  color: var(--fg3);
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 2px;
  margin-bottom: 18px;
  font-family: var(--mono);
}
.crumbs a { color: var(--fg2); }
.crumbs a:hover { color: var(--fg); }
.crumb-sep { margin: 0 3px; color: var(--border); }
.crumbs span:last-child a { color: var(--fg); font-weight: 500; pointer-events: none; }

/* ═══════════════════════════════════════════════
   TOOLBAR
═══════════════════════════════════════════════ */
.toolbar {
  display: flex;
  gap: 8px;
  margin-bottom: 20px;
  flex-wrap: wrap;
  align-items: center;
}
.toolbar-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 7px 14px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  background: var(--bg2);
  color: var(--fg);
  font-size: 13px;
  cursor: pointer;
  transition: all var(--transition);
  white-space: nowrap;
  font-family: var(--font);
}
.toolbar-btn:hover { border-color: var(--fg3); background: var(--bg3); text-decoration: none; }
.toolbar-btn.primary {
  background: var(--accent);
  border-color: var(--accent);
  color: #fff;
}
.toolbar-btn.primary:hover { background: var(--accent2); border-color: var(--accent2); }
.toolbar-btn input[type=file] { display: none; }
.toolbar-sep { width: 1px; height: 24px; background: var(--border); margin: 0 2px; }

/* ═══════════════════════════════════════════════
   FILE TABLE
═══════════════════════════════════════════════ */
.file-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}
.file-table th {
  text-align: left;
  padding: 8px 12px;
  border-bottom: 2px solid var(--border);
  font-size: 11px;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: .6px;
  color: var(--fg3);
  white-space: nowrap;
}
.file-table th a { color: var(--fg3); display: flex; align-items: center; gap: 4px; }
.file-table th a:hover { color: var(--fg2); text-decoration: none; }
.file-table td {
  padding: 8px 12px;
  border-bottom: 1px solid var(--border2);
  vertical-align: middle;
}
.file-table tr:last-child td { border-bottom: none; }
.file-table tbody tr { transition: background var(--transition); }
.file-table tbody tr:hover { background: var(--bg3); }

.name-cell { display: flex; align-items: center; gap: 8px; min-width: 0; }
.name-cell a, .name-cell span { 
  overflow: hidden; 
  text-overflow: ellipsis; 
  white-space: nowrap;
  min-width: 0;
}
.file-icon {
  width: 28px;
  height: 28px;
  border-radius: 5px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 13px;
  flex-shrink: 0;
}
.icon-dir  { background: #fef3c7; color: #b45309; }
.icon-img  { background: #fce7f3; color: #be185d; }
.icon-vid  { background: #f3e8ff; color: #7c3aed; }
.icon-aud  { background: #e0f2fe; color: #0369a1; }
.icon-pdf  { background: #fee2e2; color: #b91c1c; }
.icon-note { background: #dcfce7; color: #166534; }
.icon-text { background: #f1f5f9; color: #475569; }
.icon-file { background: var(--bg3); color: var(--fg3); }
[data-theme="dark"] .icon-dir  { background: #292013; color: #fbbf24; }
[data-theme="dark"] .icon-img  { background: #2d1230; color: #f472b6; }
[data-theme="dark"] .icon-vid  { background: #1e103a; color: #a78bfa; }
[data-theme="dark"] .icon-aud  { background: #0c2030; color: #38bdf8; }
[data-theme="dark"] .icon-pdf  { background: #2a0e0e; color: #f87171; }
[data-theme="dark"] .icon-note { background: #0a2010; color: #4ade80; }
[data-theme="dark"] .icon-text { background: #1e2530; color: #94a3b8; }
[data-theme="dark"] .icon-file { background: var(--bg3); color: var(--fg3); }

.meta { color: var(--fg3); font-size: 12px; white-space: nowrap; font-family: var(--mono); }
.actions { display: flex; gap: 4px; justify-content: flex-end; align-items: center; }
.actions form { display: inline-flex; }

/* Action Buttons */
.btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 4px 9px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  background: var(--bg2);
  color: var(--fg2);
  font-size: 11px;
  cursor: pointer;
  transition: all var(--transition);
  text-decoration: none;
  white-space: nowrap;
  font-family: var(--font);
  line-height: 1.4;
}
.btn:hover { border-color: var(--fg3); color: var(--fg); text-decoration: none; background: var(--bg3); }
.btn-danger { color: var(--danger); border-color: color-mix(in srgb, var(--danger) 40%, transparent); }
.btn-danger:hover { background: var(--danger); color: #fff; border-color: var(--danger); }
.btn-primary { background: var(--accent); color: #fff; border-color: var(--accent); }
.btn-primary:hover { background: var(--accent2); border-color: var(--accent2); }
.btn-ghost { border-color: transparent; background: transparent; }
.btn-ghost:hover { background: var(--bg3); border-color: var(--border); }

.empty {
  text-align: center;
  padding: 60px 0;
  color: var(--fg3);
}
.empty-icon { font-size: 36px; margin-bottom: 12px; }
.empty p { font-size: 14px; }

/* ═══════════════════════════════════════════════
   GRID VIEW
═══════════════════════════════════════════════ */
.file-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
  gap: 12px;
}
.grid-item {
  background: var(--bg2);
  border: 1px solid var(--border2);
  border-radius: var(--radius2);
  padding: 14px 12px;
  text-align: center;
  transition: all var(--transition);
  cursor: pointer;
  position: relative;
}
.grid-item:hover { border-color: var(--border); box-shadow: var(--shadow2); transform: translateY(-1px); }
.grid-icon { font-size: 32px; margin-bottom: 8px; }
.grid-name {
  font-size: 12px;
  color: var(--fg);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: 500;
}
.grid-meta { font-size: 10px; color: var(--fg3); margin-top: 2px; }
.grid-actions {
  position: absolute;
  top: 6px; right: 6px;
  display: none;
  gap: 3px;
}
.grid-item:hover .grid-actions { display: flex; }
.grid-thumb {
  width: 100%;
  height: 80px;
  object-fit: cover;
  border-radius: 4px;
  margin-bottom: 8px;
}

/* ═══════════════════════════════════════════════
   MODALS
═══════════════════════════════════════════════ */
.modal-backdrop {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(0,0,0,.5);
  z-index: 200;
  justify-content: center;
  align-items: center;
  backdrop-filter: blur(3px);
  animation: fadeIn .15s ease;
}
.modal-backdrop.open { display: flex; }
@keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
.modal {
  background: var(--bg2);
  border: 1px solid var(--border);
  border-radius: var(--radius2);
  padding: 24px;
  width: min(360px, calc(100vw - 32px));
  box-shadow: var(--shadow2);
  animation: slideUp .2s ease;
}
.modal-lg { width: min(520px, calc(100vw - 32px)); }
@keyframes slideUp { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }
.modal-title {
  font-size: 15px;
  font-weight: 600;
  margin-bottom: 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.modal-close {
  background: none;
  border: none;
  cursor: pointer;
  color: var(--fg3);
  font-size: 18px;
  padding: 2px 4px;
  line-height: 1;
  transition: color var(--transition);
}
.modal-close:hover { color: var(--fg); }
.form-group { margin-bottom: 14px; }
.form-label {
  display: block;
  font-size: 12px;
  font-weight: 500;
  color: var(--fg2);
  margin-bottom: 5px;
  text-transform: uppercase;
  letter-spacing: .4px;
}
.form-input {
  width: 100%;
  padding: 8px 10px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  background: var(--bg);
  color: var(--fg);
  font-size: 13px;
  transition: border-color var(--transition);
  outline: none;
}
.form-input:focus { border-color: var(--accent); }
.form-select {
  width: 100%;
  padding: 8px 10px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  background: var(--bg);
  color: var(--fg);
  font-size: 13px;
  outline: none;
  cursor: pointer;
}
.form-select:focus { border-color: var(--accent); }
.modal-footer {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
  margin-top: 16px;
}

/* ═══════════════════════════════════════════════
   LIGHTBOX
═══════════════════════════════════════════════ */
#lightbox {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(0,0,0,.93);
  z-index: 500;
  flex-direction: column;
}
#lightbox.open { display: flex; }
.lb-topbar {
  display: flex;
  align-items: center;
  padding: 12px 20px;
  background: rgba(0,0,0,.4);
  gap: 12px;
  flex-shrink: 0;
}
.lb-title { color: #fff; font-size: 13px; font-weight: 500; flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lb-close {
  background: rgba(255,255,255,.12);
  border: 1px solid rgba(255,255,255,.2);
  border-radius: var(--radius);
  color: #fff;
  padding: 5px 12px;
  cursor: pointer;
  font-size: 12px;
  transition: background var(--transition);
}
.lb-close:hover { background: rgba(255,255,255,.22); }
.lb-body {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  padding: 16px;
}
#lb-media-wrap {
  max-width: 100%;
  max-height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
}
#lb-media-wrap img {
  max-width: 100%;
  max-height: calc(100vh - 110px);
  border-radius: 4px;
  object-fit: contain;
  box-shadow: 0 8px 40px rgba(0,0,0,.6);
}
#lb-media-wrap video {
  max-width: 100%;
  max-height: calc(100vh - 110px);
  border-radius: 4px;
  box-shadow: 0 8px 40px rgba(0,0,0,.6);
}
#lb-media-wrap audio {
  width: 360px;
  max-width: 100%;
}
.lb-nav {
  position: absolute;
  top: 50%;
  transform: translateY(-50%);
  background: rgba(255,255,255,.12);
  border: 1px solid rgba(255,255,255,.2);
  border-radius: 50%;
  width: 40px; height: 40px;
  cursor: pointer;
  color: #fff;
  font-size: 18px;
  display: flex; align-items: center; justify-content: center;
  transition: background var(--transition);
}
.lb-nav:hover { background: rgba(255,255,255,.25); }
.lb-prev { left: 16px; }
.lb-next { right: 16px; }
.lb-counter { color: rgba(255,255,255,.5); font-size: 12px; font-family: var(--mono); }

/* ═══════════════════════════════════════════════
   EDITOR
═══════════════════════════════════════════════ */
.editor-wrap {
  display: flex;
  flex-direction: column;
  height: calc(100vh - 52px);
  overflow: hidden;
}
.editor-topbar {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 12px 20px;
  background: var(--bg2);
  border-bottom: 1px solid var(--border);
  flex-shrink: 0;
  flex-wrap: wrap;
}
.editor-filename {
  font-family: var(--mono);
  font-size: 13px;
  font-weight: 600;
  color: var(--fg);
}
.editor-spacer { flex: 1; }
.editor-body {
  flex: 1;
  display: flex;
  overflow: hidden;
}
.editor-pane {
  flex: 1;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border-right: 1px solid var(--border);
}
.editor-pane:last-child { border-right: none; }
.pane-label {
  padding: 5px 14px;
  font-size: 10px;
  font-weight: 600;
  letter-spacing: 1px;
  text-transform: uppercase;
  color: var(--fg3);
  background: var(--bg3);
  border-bottom: 1px solid var(--border);
  flex-shrink: 0;
}
#noteEditor {
  flex: 1;
  resize: none;
  border: none;
  outline: none;
  padding: 18px 20px;
  background: var(--bg);
  color: var(--fg);
  font-family: var(--mono);
  font-size: 13px;
  line-height: 1.7;
  tab-size: 2;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  overflow-y: auto;
}
#mdPreview {
  flex: 1;
  padding: 18px 20px;
  background: var(--bg);
  overflow-y: auto;
  font-size: 14px;
  line-height: 1.7;
  display: none;
}
/* Markdown preview styles */
#mdPreview h1,#mdPreview h2,#mdPreview h3,#mdPreview h4 {
  margin: 1.2em 0 .5em;
  line-height: 1.3;
  font-weight: 600;
}
#mdPreview h1 { font-size: 1.6em; border-bottom: 2px solid var(--border); padding-bottom: .3em; }
#mdPreview h2 { font-size: 1.3em; border-bottom: 1px solid var(--border2); padding-bottom: .2em; }
#mdPreview p { margin: .8em 0; }
#mdPreview code { font-family: var(--mono); background: var(--bg3); padding: 2px 5px; border-radius: 3px; font-size: .9em; }
#mdPreview pre { background: var(--bg3); border: 1px solid var(--border); border-radius: var(--radius); padding: 14px; overflow-x: auto; margin: 1em 0; }
#mdPreview pre code { background: none; padding: 0; }
#mdPreview blockquote { border-left: 3px solid var(--accent); padding-left: 14px; color: var(--fg2); margin: 1em 0; }
#mdPreview ul,#mdPreview ol { padding-left: 24px; margin: .6em 0; }
#mdPreview li { margin: .25em 0; }
#mdPreview a { color: var(--accent); }
#mdPreview table { border-collapse: collapse; width: 100%; margin: 1em 0; }
#mdPreview th,#mdPreview td { border: 1px solid var(--border); padding: 6px 10px; font-size: 13px; }
#mdPreview th { background: var(--bg3); font-weight: 600; }
#mdPreview img { max-width: 100%; }
#mdPreview hr { border: none; border-top: 1px solid var(--border); margin: 1.5em 0; }
.editor-status { font-size: 11px; color: var(--fg3); font-family: var(--mono); white-space: nowrap; }
.save-indicator { display: none; color: var(--ok); font-size: 11px; }
.save-indicator.show { display: inline; }

/* ═══════════════════════════════════════════════
   NOTE VIEWER
═══════════════════════════════════════════════ */
.note-viewer {
  max-width: 720px;
  margin: 0 auto;
}
.note-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 20px;
  flex-wrap: wrap;
}
.note-title-text {
  font-family: var(--mono);
  font-size: 15px;
  font-weight: 600;
}
.note-body {
  background: var(--bg2);
  border: 1px solid var(--border);
  border-radius: var(--radius2);
  padding: 20px 24px;
  line-height: 1.7;
}
.note-raw {
  font-family: var(--mono);
  font-size: 13px;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

/* ═══════════════════════════════════════════════
   LOGIN
═══════════════════════════════════════════════ */
.login-wrap {
  min-height: 100vh;
  display: flex;
  align-items: center;
  justify-content: center;
  background: var(--bg);
}
.login-box {
  background: var(--bg2);
  border: 1px solid var(--border);
  border-radius: var(--radius2);
  padding: 36px 32px;
  width: min(340px, calc(100vw - 32px));
  box-shadow: var(--shadow2);
}
.login-brand {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 24px;
}
.login-brand-icon {
  width: 36px; height: 36px;
  background: var(--accent);
  border-radius: 8px;
  display: flex; align-items: center; justify-content: center;
  color: #fff; font-size: 18px;
}
.login-brand-name { font-size: 18px; font-weight: 700; }
.login-subtitle { font-size: 13px; color: var(--fg3); margin-bottom: 20px; }
.login-error { background: var(--danger-bg); color: var(--danger); border: 1px solid color-mix(in srgb, var(--danger) 25%, transparent); border-radius: var(--radius); padding: 8px 12px; font-size: 13px; margin-bottom: 14px; }
.login-field {
  display: flex;
  align-items: center;
  gap: 8px;
  background: var(--bg3);
  border: 1px solid var(--border);
  border-radius: var(--radius);
  padding: 2px 12px;
  margin-bottom: 12px;
  transition: border-color var(--transition);
}
.login-field:focus-within { border-color: var(--accent); }
.login-field-icon { color: var(--fg3); font-size: 14px; }
.login-field input {
  flex: 1;
  background: none;
  border: none;
  outline: none;
  padding: 9px 0;
  font-size: 14px;
  color: var(--fg);
}
.login-submit {
  width: 100%;
  padding: 10px;
  background: var(--accent);
  border: none;
  border-radius: var(--radius);
  color: #fff;
  font-size: 14px;
  font-weight: 500;
  cursor: pointer;
  transition: background var(--transition);
}
.login-submit:hover { background: var(--accent2); }

/* ═══════════════════════════════════════════════
   SEARCH RESULTS
═══════════════════════════════════════════════ */
.search-header {
  margin-bottom: 16px;
  display: flex;
  align-items: center;
  gap: 10px;
}
.search-badge {
  background: var(--accent-bg);
  color: var(--accent);
  border-radius: 20px;
  padding: 2px 10px;
  font-size: 11px;
  font-weight: 600;
}
.result-path {
  font-size: 11px;
  color: var(--fg3);
  font-family: var(--mono);
  margin-top: 1px;
}

/* ═══════════════════════════════════════════════
   DROP ZONE
═══════════════════════════════════════════════ */
.drop-zone {
  border: 2px dashed var(--border);
  border-radius: var(--radius2);
  padding: 32px;
  text-align: center;
  color: var(--fg3);
  font-size: 13px;
  transition: all var(--transition);
  margin-bottom: 20px;
  cursor: pointer;
}
.drop-zone.drag-over {
  border-color: var(--accent);
  background: var(--accent-bg);
  color: var(--accent);
}
.drop-icon { font-size: 28px; margin-bottom: 8px; }

/* ═══════════════════════════════════════════════
   PROGRESS BAR
═══════════════════════════════════════════════ */
#uploadProgress {
  display: none;
  margin-bottom: 16px;
}
#uploadProgress.show { display: block; }
.progress-bar {
  height: 4px;
  background: var(--bg3);
  border-radius: 2px;
  overflow: hidden;
}
.progress-fill {
  height: 100%;
  background: var(--accent);
  border-radius: 2px;
  transition: width .2s ease;
  width: 0%;
}
.progress-label { font-size: 11px; color: var(--fg3); margin-top: 4px; text-align: right; }

/* ═══════════════════════════════════════════════
   SHARE
═══════════════════════════════════════════════ */
.share-link-box {
  display: flex;
  align-items: center;
  gap: 8px;
  background: var(--bg3);
  border: 1px solid var(--border);
  border-radius: var(--radius);
  padding: 8px 10px;
  margin: 10px 0;
}
.share-link-input {
  flex: 1;
  background: none;
  border: none;
  outline: none;
  font-family: var(--mono);
  font-size: 12px;
  color: var(--fg);
  min-width: 0;
}
.share-copy-btn {
  flex-shrink: 0;
  padding: 4px 10px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  background: var(--bg2);
  color: var(--fg2);
  font-size: 11px;
  cursor: pointer;
  transition: all var(--transition);
}
.share-copy-btn:hover { background: var(--accent); color: #fff; border-color: var(--accent); }
.share-copy-btn.copied { background: var(--ok); color: #fff; border-color: var(--ok); }
.share-token-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border: 1px solid var(--border2);
  border-radius: var(--radius);
  margin-bottom: 6px;
  font-size: 12px;
  background: var(--bg3);
}
.share-token-info { flex: 1; min-width: 0; }
.share-token-name { font-weight: 500; font-family: var(--mono); font-size: 11px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.share-token-meta { color: var(--fg3); font-size: 10px; margin-top: 2px; }
.share-active-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 1px 7px;
  border-radius: 20px;
  font-size: 10px;
  font-weight: 600;
  background: var(--ok-bg);
  color: var(--ok);
  border: 1px solid color-mix(in srgb, var(--ok) 25%, transparent);
  flex-shrink: 0;
}
.share-active-badge.burn {
  background: var(--warn-bg);
  color: var(--warn);
  border-color: color-mix(in srgb, var(--warn) 25%, transparent);
}
.share-indicator {
  display: inline-block;
  width: 6px; height: 6px;
  border-radius: 50%;
  background: var(--ok);
  animation: pulse 2s infinite;
}
@keyframes pulse {
  0%, 100% { opacity: 1; }
  50%       { opacity: .4; }
}
.btn-share { color: #0369a1; border-color: color-mix(in srgb, #0369a1 40%, transparent); }
[data-theme="dark"] .btn-share { color: #38bdf8; border-color: color-mix(in srgb, #38bdf8 30%, transparent); }
.btn-share:hover { background: #0369a1; color: #fff; border-color: #0369a1; }
[data-theme="dark"] .btn-share:hover { background: #0284c7; color: #fff; border-color: #0284c7; }
.has-shares { position: relative; }
.share-count-dot {
  position: absolute;
  top: -3px; right: -3px;
  width: 14px; height: 14px;
  border-radius: 50%;
  background: var(--ok);
  color: #fff;
  font-size: 8px;
  font-weight: 700;
  display: flex; align-items: center; justify-content: center;
  border: 2px solid var(--bg2);
}
.expiry-option {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  cursor: pointer;
  transition: all var(--transition);
  margin-bottom: 6px;
}
.expiry-option:hover { border-color: var(--accent); background: var(--accent-bg); }
.expiry-option input[type=radio] { accent-color: var(--accent); }
.expiry-option-label { font-size: 13px; font-weight: 500; }
.expiry-option-desc { font-size: 11px; color: var(--fg3); margin-top: 1px; }
.burn-option {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 10px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  cursor: pointer;
  transition: all var(--transition);
  margin-top: 8px;
}
.burn-option:hover { border-color: var(--warn); }
.burn-option input[type=checkbox] { accent-color: var(--warn); }
.burn-label { font-size: 13px; font-weight: 500; }
.burn-desc { font-size: 11px; color: var(--fg3); margin-top: 1px; }
.modal-divider { border: none; border-top: 1px solid var(--border2); margin: 14px 0; }

/* ═══════════════════════════════════════════════
   RESPONSIVE
═══════════════════════════════════════════════ */
@media (max-width: 768px) {
  .sidebar { display: none; }
  .topbar { padding: 0 14px; }
  .content { padding: 16px; }
  .file-table .col-size, .file-table .col-date { display: none; }
  .file-table .col-size th, .file-table .col-date th { display: none; }
}
</style>
</head>
<body>

<?php /* ═══════════════════ LOGIN ═══════════════════ */ ?>
<?php if (!$authed): ?>
<div class="login-wrap">
  <div class="login-box">
    <div class="login-brand">
      <div class="login-brand-icon">☁</div>
      <div class="login-brand-name"><?= htmlspecialchars($APP_NAME) ?></div>
    </div>
    <p class="login-subtitle">Enter your password to access your files.</p>
    <?php if (!empty($login_error)): ?>
      <div class="login-error">⚠ Incorrect password. Please try again.</div>
    <?php endif; ?>
    <form method="post">
      <div class="login-field">
        <span class="login-field-icon">🔒</span>
        <input type="password" name="password" placeholder="Password" autofocus autocomplete="current-password">
      </div>
      <button class="login-submit" type="submit">Sign In</button>
    </form>
  </div>
</div>

<?php /* ═══════════════════ AUTHED APP ═══════════════════ */ ?>
<?php else: ?>

<?php /* ═══ NOTE/TEXT EDITOR ═══ */ ?>
<?php if ($note_edit_rel !== '' && $note_edit_abs && is_file($note_edit_abs) && is_text_ext(strtolower(pathinfo($note_edit_abs, PATHINFO_EXTENSION)))): ?>
<?php $raw_edit = file_get_contents($note_edit_abs); $edit_ext = strtolower(pathinfo($note_edit_abs, PATHINFO_EXTENSION)); $is_md_edit = ($edit_ext === 'md'); ?>
<div class="editor-wrap">
  <div class="editor-topbar">
    <a href="?dir=<?= urlencode($current_rel) ?>" class="btn">← Back</a>
    <span class="editor-filename"><?= htmlspecialchars(basename($note_edit_abs)) ?></span>
    <?php if ($is_md_edit): ?>
      <button class="btn" onclick="toggleEditorSplit()" id="previewToggle">⊞ Preview</button>
    <?php endif; ?>
    <label class="btn" style="gap:6px; cursor:pointer">
      <input type="checkbox" id="wrapToggle" checked style="accent-color:var(--accent)"> Wrap on save
    </label>
    <button class="btn" onclick="formatWrap()">¶ Format</button>
    <div class="editor-spacer"></div>
    <span class="editor-status" id="editorStatus">0 chars · 0 lines</span>
    <span class="save-indicator" id="saveIndicator">✓ Saved</span>
    <form method="post" id="editorForm">
      <input type="hidden" name="save_note_rel" value="<?= htmlspecialchars($note_edit_rel) ?>">
      <input type="hidden" name="save_note_wrap" id="saveWrapHidden" value="1">
      <input type="hidden" name="save_note_content" id="saveContentHidden">
      <button type="submit" class="btn btn-primary" onclick="prepareEditorSave()">💾 Save</button>
    </form>
  </div>
  <?php if ($flash): ?>
    <div style="padding:8px 20px"><div class="flash flash-<?= $flash['type'] ?>"><?= htmlspecialchars($flash['msg']) ?></div></div>
  <?php endif; ?>
  <div class="editor-body">
    <div class="editor-pane" id="editorPane">
      <div class="pane-label">Editor</div>
      <textarea id="noteEditor" spellcheck="false" wrap="soft"><?= htmlspecialchars($raw_edit, ENT_NOQUOTES) ?></textarea>
    </div>
    <?php if ($is_md_edit): ?>
    <div class="editor-pane" id="previewPane" style="display:none">
      <div class="pane-label">Preview (Markdown)</div>
      <div id="mdPreview"></div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php if ($is_md_edit): ?>
  <script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
<?php endif; ?>
<script>
const editorEl = document.getElementById('noteEditor');
const isMd = <?= $is_md_edit ? 'true' : 'false' ?>;
let previewOpen = false;

function updateStatus() {
  const v = editorEl.value;
  document.getElementById('editorStatus').textContent =
    v.length.toLocaleString() + ' chars · ' + (v.split('\n').length).toLocaleString() + ' lines';
}
editorEl.addEventListener('input', () => {
  updateStatus();
  if (isMd && previewOpen) renderPreview();
});
updateStatus();

// Ctrl+S save
document.addEventListener('keydown', e => {
  if ((e.ctrlKey || e.metaKey) && e.key === 's') {
    e.preventDefault();
    prepareEditorSave();
    document.getElementById('editorForm').submit();
  }
});

function prepareEditorSave() {
  document.getElementById('saveContentHidden').value = editorEl.value;
  document.getElementById('saveWrapHidden').value = document.getElementById('wrapToggle').checked ? '1' : '';
}

function wrapParagraph(text, width) {
  text = text.replace(/\r\n/g,'\n').replace(/\r/g,'\n');
  const lines = text.split('\n'), out = [];
  for (const line of lines) {
    if (!line.trim()) { out.push(''); continue; }
    const indent = (line.match(/^\s*/)||[''])[0];
    const body = line.slice(indent.length);
    if (indent.length >= 4) { out.push(line); continue; }
    const words = body.split(/\s+/);
    let cur = '';
    for (const w of words) {
      if (!w) continue;
      if ((cur.length ? cur.length+1 : 0)+w.length > width) { if (cur) out.push(indent+cur); cur=w; }
      else cur = cur ? cur+' '+w : w;
    }
    if (cur) out.push(indent+cur);
  }
  return out.join('\n');
}

function formatWrap() {
  const sel = editorEl.selectionStart, sel2 = editorEl.selectionEnd;
  editorEl.value = wrapParagraph(editorEl.value, 100);
  editorEl.setSelectionRange(sel, sel2);
  updateStatus();
}

function renderPreview() {
  if (typeof marked === 'undefined') return;
  document.getElementById('mdPreview').innerHTML = marked.parse(editorEl.value);
}

function toggleEditorSplit() {
  previewOpen = !previewOpen;
  const pp = document.getElementById('previewPane');
  pp.style.display = previewOpen ? 'flex' : 'none';
  document.getElementById('previewToggle').textContent = previewOpen ? '✕ Preview' : '⊞ Preview';
  if (previewOpen) renderPreview();
}

// Tab key in editor
editorEl.addEventListener('keydown', e => {
  if (e.key === 'Tab') {
    e.preventDefault();
    const s = editorEl.selectionStart, end = editorEl.selectionEnd;
    editorEl.value = editorEl.value.substring(0, s) + '  ' + editorEl.value.substring(end);
    editorEl.selectionStart = editorEl.selectionEnd = s + 2;
  }
});
</script>

<?php /* ═══ NOTE VIEWER ═══ */ ?>
<?php elseif ($note_view_rel !== '' && $note_view_abs && is_file($note_view_abs)): ?>
<?php $raw_view = file_get_contents($note_view_abs); $view_ext = strtolower(pathinfo($note_view_abs, PATHINFO_EXTENSION)); $is_md_view = is_note_ext($view_ext); ?>
<div class="shell">
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-name"><span class="brand-icon">☁</span><?= htmlspecialchars($APP_NAME) ?></div>
    </div>
    <div class="sidebar-stats">
      <div class="stat-row"><span>Files</span><span class="stat-val"><?= number_format($total_files) ?></span></div>
      <div class="stat-row"><span>Total</span><span class="stat-val"><?= human_size($total_size) ?></span></div>
    </div>
    <nav class="sidebar-nav">
      <a href="?dir=" class="nav-item"><span class="nav-item-icon">🏠</span> Home</a>
      <a href="?dir=<?= urlencode($current_rel) ?>" class="nav-item active"><span class="nav-item-icon">📁</span> Files</a>
    </nav>
    <div class="sidebar-foot">
      <button class="topbar-btn" onclick="toggleTheme()">◑ Theme</button>
      <form method="post"><button class="topbar-btn" name="logout" value="1" style="width:100%;justify-content:center">↩ Log out</button></form>
    </div>
  </aside>
  <div class="main">
    <div class="topbar">
      <div style="flex:1"></div>
      <div class="topbar-actions">
        <button class="topbar-btn" onclick="toggleTheme()">◑ Theme</button>
        <form method="post" style="display:inline"><button class="topbar-btn" name="logout" value="1">↩ Log out</button></form>
      </div>
    </div>
    <div class="content">
      <?php if ($flash): ?><div class="flash flash-<?= $flash['type'] ?>"><?= htmlspecialchars($flash['msg']) ?></div><?php endif; ?>
      <div class="note-viewer">
        <div class="note-header">
          <div>
            <div class="note-title-text"><?= htmlspecialchars(basename($note_view_abs)) ?></div>
            <div style="font-size:11px;color:var(--fg3);margin-top:2px;"><?= human_size(filesize($note_view_abs)) ?> · <?= date('Y-m-d H:i', filemtime($note_view_abs)) ?></div>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a href="?dir=<?= urlencode($current_rel) ?>" class="btn">← Back</a>
            <?php if ($is_md_view): ?>
              <a href="?dir=<?= urlencode($current_rel) ?>&amp;note_edit=<?= urlencode($note_view_rel) ?>" class="btn">✎ Edit</a>
              <button class="btn" onclick="toggleMdView()" id="mdToggleBtn">⊞ Toggle Raw</button>
            <?php endif; ?>
            <a href="?download=<?= urlencode($note_view_rel) ?>" class="btn">↓ Download</a>
          </div>
        </div>
        <?php if ($is_md_view): ?>
          <div class="note-body" id="mdRendered"></div>
          <div class="note-body note-raw" id="rawContent" style="display:none"><?= htmlspecialchars($raw_view) ?></div>
          <script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
          <script>
            const raw = <?= json_encode($raw_view, JSON_UNESCAPED_UNICODE) ?>;
            document.getElementById('mdRendered').innerHTML = marked.parse(raw);
            function toggleMdView() {
              const md = document.getElementById('mdRendered');
              const rv = document.getElementById('rawContent');
              const isMd = md.style.display !== 'none';
              md.style.display = isMd ? 'none' : '';
              rv.style.display = isMd ? '' : 'none';
              document.getElementById('mdToggleBtn').textContent = isMd ? '⊞ Toggle Markdown' : '⊞ Toggle Raw';
            }
          </script>
        <?php else: ?>
          <div class="note-body note-raw"><?= htmlspecialchars($raw_view) ?></div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php /* ═══ MAIN FILE MANAGER ═══ */ ?>
<?php else: ?>
<div class="shell">
  <!-- Sidebar -->
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-name"><span class="brand-icon">☁</span><?= htmlspecialchars($APP_NAME) ?></div>
    </div>
    <div class="sidebar-stats">
      <div class="stat-row"><span>Files</span><span class="stat-val"><?= number_format($total_files) ?></span></div>
      <div class="stat-row"><span>Total size</span><span class="stat-val"><?= human_size($total_size) ?></span></div>
    </div>
    <nav class="sidebar-nav">
      <div class="sidebar-section">Navigate</div>
      <a href="?dir=" class="nav-item <?= $current_rel === '' && $search_q === '' ? 'active' : '' ?>"><span class="nav-item-icon">🏠</span> Root</a>
      <?php
        $folder_tree = get_all_folders($ROOT_DIR);
        foreach (array_slice($folder_tree, 0, 30) as $f):
          $depth = substr_count($f, '/');
          $indent = str_repeat('&nbsp;&nbsp;', $depth);
      ?>
        <a href="?dir=<?= urlencode($f) ?>" class="nav-item <?= $current_rel === $f ? 'active' : '' ?>" style="padding-left:<?= 16 + $depth * 12 ?>px; font-size:<?= max(11, 13 - $depth) ?>px">
          <span class="nav-item-icon">📁</span> <?= htmlspecialchars(basename($f)) ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot">
      <button class="topbar-btn" onclick="toggleTheme()" style="width:100%;justify-content:center">◑ Theme</button>
      <form method="post"><button class="topbar-btn" name="logout" value="1" style="width:100%;justify-content:center">↩ Log out</button></form>
    </div>
  </aside>

  <!-- Main Area -->
  <div class="main">
    <!-- Topbar -->
    <div class="topbar">
      <div class="topbar-search">
        <form class="search-form" method="get" action="">
          <span class="search-icon">🔍</span>
          <input class="search-input" type="search" name="q" placeholder="Search files…" value="<?= htmlspecialchars($search_q) ?>" autocomplete="off">
        </form>
      </div>
      <div class="topbar-actions">
        <div class="view-toggle">
          <button id="btnList" class="active" onclick="setView('list')" title="List view">☰</button>
          <button id="btnGrid" onclick="setView('grid')" title="Grid view">⊞</button>
        </div>
        <button class="topbar-btn" onclick="toggleTheme()">◑ Theme</button>
        <form method="post" style="display:inline"><button class="topbar-btn" name="logout" value="1">↩ Log out</button></form>
      </div>
    </div>

    <!-- Content -->
    <div class="content">
      <?php if ($flash): ?>
        <div class="flash flash-<?= $flash['type'] ?>">
          <?= $flash['type'] === 'ok' ? '✓' : '⚠' ?> <?= htmlspecialchars($flash['msg']) ?>
        </div>
      <?php endif; ?>

      <?php if ($search_q !== ''): ?>
        <!-- Search Results -->
        <div class="search-header">
          <h2 style="font-size:16px;font-weight:600">Search results</h2>
          <span class="search-badge"><?= count($search_results) ?> found</span>
          <a href="?dir=<?= urlencode($current_rel) ?>" class="btn btn-ghost" style="margin-left:auto">✕ Clear</a>
        </div>
        <?php if (empty($search_results)): ?>
          <div class="empty"><div class="empty-icon">🔍</div><p>No files matching "<?= htmlspecialchars($search_q) ?>"</p></div>
        <?php else: ?>
          <table class="file-table">
            <thead><tr><th>Name</th><th class="col-date">Modified</th><th class="col-size">Size</th><th style="text-align:right">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($search_results as $item): ?>
              <?php $icon_class = get_file_icon_class($item); ?>
              <tr>
                <td>
                  <div class="name-cell">
                    <div class="file-icon <?= $icon_class ?>"><?= get_icon_emoji($item) ?></div>
                    <div style="min-width:0">
                      <?= render_item_link($item, $current_rel) ?>
                      <div class="result-path">/<?= htmlspecialchars(dirname($item['rel'])) ?></div>
                    </div>
                  </div>
                </td>
                <td class="meta col-date"><?= date('Y-m-d H:i', $item['mtime']) ?></td>
                <td class="meta col-size"><?= $item['is_dir'] ? '—' : human_size($item['size']) ?></td>
                <td><?= render_item_actions($item, $current_rel) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>

      <?php else: ?>
        <!-- Breadcrumbs -->
        <div class="crumbs">
          <?php foreach ($crumbs as $i => $c): ?>
            <?php if ($i > 0): ?><span class="crumb-sep">/</span><?php endif; ?>
            <span><a href="?dir=<?= urlencode($c['path']) ?>"><?= htmlspecialchars($c['name']) ?></a></span>
          <?php endforeach; ?>
        </div>

        <!-- Drop Zone + Toolbar -->
        <div id="dropZone" class="drop-zone" onclick="document.getElementById('fileInput').click()">
          <div class="drop-icon">⬆</div>
          <div>Drop files here or click to upload</div>
          <div style="font-size:11px;margin-top:4px;color:var(--fg3)">Max <?= human_size($MAX_UPLOAD) ?> per file</div>
        </div>
        <div id="uploadProgress">
          <div class="progress-bar"><div class="progress-fill" id="progressFill"></div></div>
          <div class="progress-label" id="progressLabel">Uploading…</div>
        </div>

        <form method="post" enctype="multipart/form-data" id="uploadForm">
          <input type="hidden" name="dir" value="<?= htmlspecialchars($current_rel) ?>">
          <input type="file" name="files[]" multiple id="fileInput" style="display:none" onchange="submitUploadForm()">
        </form>

        <div class="toolbar">
          <button class="toolbar-btn primary" onclick="document.getElementById('fileInput').click()">⬆ Upload</button>
          <button class="toolbar-btn" onclick="openModal('folderModal')">📁 New Folder</button>
          <button class="toolbar-btn" onclick="openModal('noteModal')">📝 New Note</button>
          <span class="toolbar-sep"></span>
          <span style="font-size:12px;color:var(--fg3)"><?= count($items) ?> item<?= count($items) !== 1 ? 's' : '' ?></span>
        </div>

        <!-- File List -->
        <?php if (empty($items)): ?>
          <div class="empty">
            <div class="empty-icon">📂</div>
            <p>This folder is empty</p>
            <p style="margin-top:6px;font-size:12px">Upload files or create a new folder to get started.</p>
          </div>
        <?php else: ?>

          <!-- Table view -->
          <div id="viewList">
            <table class="file-table">
              <thead>
                <tr>
                  <th>
                    <?php $ns = $sort_by === 'name' ? ($sort_dir === 'asc' ? 'desc' : 'asc') : 'asc'; ?>
                    <a href="?dir=<?= urlencode($current_rel) ?>&sort=name&order=<?= $ns ?>">
                      Name <?= $sort_by === 'name' ? ($sort_dir === 'asc' ? '↑' : '↓') : '' ?>
                    </a>
                  </th>
                  <th class="col-date">
                    <?php $ms = $sort_by === 'mtime' ? ($sort_dir === 'asc' ? 'desc' : 'asc') : 'desc'; ?>
                    <a href="?dir=<?= urlencode($current_rel) ?>&sort=mtime&order=<?= $ms ?>">
                      Modified <?= $sort_by === 'mtime' ? ($sort_dir === 'asc' ? '↑' : '↓') : '' ?>
                    </a>
                  </th>
                  <th class="col-size" style="text-align:right">
                    <?php $ss = $sort_by === 'size' ? ($sort_dir === 'asc' ? 'desc' : 'asc') : 'desc'; ?>
                    <a href="?dir=<?= urlencode($current_rel) ?>&sort=size&order=<?= $ss ?>">
                      Size <?= $sort_by === 'size' ? ($sort_dir === 'asc' ? '↑' : '↓') : '' ?>
                    </a>
                  </th>
                  <th style="text-align:right">Actions</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($items as $item): ?>
                <?php $icon_class = get_file_icon_class($item); ?>
                <tr>
                  <td>
                    <div class="name-cell">
                      <div class="file-icon <?= $icon_class ?>"><?= get_icon_emoji($item) ?></div>
                      <?= render_item_link($item, $current_rel) ?>
                    </div>
                  </td>
                  <td class="meta col-date"><?= date('Y-m-d H:i', $item['mtime']) ?></td>
                  <td class="meta col-size" style="text-align:right"><?= $item['is_dir'] ? '—' : human_size($item['size']) ?></td>
                  <td><?= render_item_actions($item, $current_rel) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <!-- Grid view -->
          <div id="viewGrid" style="display:none" class="file-grid">
            <?php foreach ($items as $item): ?>
              <?php $icon_class = get_file_icon_class($item); ?>
              <div class="grid-item" ondblclick="<?= grid_dblclick($item, $current_rel) ?>">
                <div class="grid-actions">
                  <?= render_item_actions($item, $current_rel, true) ?>
                </div>
                <?php if ($item['is_img']): ?>
                  <img class="grid-thumb" src="?view=<?= urlencode($item['rel']) ?>" alt="" loading="lazy">
                <?php else: ?>
                  <div class="grid-icon"><?= get_icon_emoji($item) ?></div>
                <?php endif; ?>
                <div class="grid-name" title="<?= htmlspecialchars($item['name']) ?>"><?= htmlspecialchars($item['name']) ?></div>
                <div class="grid-meta"><?= $item['is_dir'] ? 'Folder' : human_size($item['size']) ?></div>
              </div>
            <?php endforeach; ?>
          </div>

        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php /* ═══ MODALS ═══ */ ?>

<!-- New Folder Modal -->
<div class="modal-backdrop" id="folderModal" onclick="if(event.target===this)closeModal('folderModal')">
  <div class="modal">
    <div class="modal-title">
      New Folder
      <button class="modal-close" onclick="closeModal('folderModal')">✕</button>
    </div>
    <form method="post">
      <div class="form-group">
        <label class="form-label">Folder Name</label>
        <input class="form-input" type="text" name="new_folder" placeholder="e.g. Photos 2024" autofocus required>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn" onclick="closeModal('folderModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Create</button>
      </div>
    </form>
  </div>
</div>

<!-- New Note Modal -->
<div class="modal-backdrop" id="noteModal" onclick="if(event.target===this)closeModal('noteModal')">
  <div class="modal">
    <div class="modal-title">
      New Note
      <button class="modal-close" onclick="closeModal('noteModal')">✕</button>
    </div>
    <form method="post">
      <div class="form-group">
        <label class="form-label">File Name</label>
        <input class="form-input" type="text" name="create_note_name" placeholder="e.g. notes.md" required>
      </div>
      <div class="form-group">
        <label class="form-label">Template</label>
        <select class="form-select" name="create_note_template">
          <option value="blank">Blank</option>
          <option value="lecture">Lecture Notes</option>
          <option value="engineering">Engineering Template</option>
          <option value="daily">Daily Log</option>
        </select>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn" onclick="closeModal('noteModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Create</button>
      </div>
    </form>
  </div>
</div>

<!-- Move Modal -->
<div class="modal-backdrop" id="moveModal" onclick="if(event.target===this)closeModal('moveModal')">
  <div class="modal">
    <div class="modal-title">
      Move: <span id="moveItemName" style="color:var(--accent);font-family:var(--mono);font-weight:400;font-size:13px"></span>
      <button class="modal-close" onclick="closeModal('moveModal')">✕</button>
    </div>
    <form method="post">
      <input type="hidden" name="move_item" id="moveItemPath">
      <div class="form-group">
        <label class="form-label">Destination</label>
        <select class="form-select" name="move_target">
          <option value="">[ Root Directory ]</option>
          <?php foreach ($all_folders as $f): ?>
            <option value="<?= htmlspecialchars($f) ?>">/<?= htmlspecialchars($f) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn" onclick="closeModal('moveModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Move Here</button>
      </div>
    </form>
  </div>
</div>

<!-- Rename Modal -->
<div class="modal-backdrop" id="renameModal" onclick="if(event.target===this)closeModal('renameModal')">
  <div class="modal">
    <div class="modal-title">
      Rename
      <button class="modal-close" onclick="closeModal('renameModal')">✕</button>
    </div>
    <form method="post">
      <input type="hidden" name="rename_item" id="renameItemPath">
      <div class="form-group">
        <label class="form-label">New Name</label>
        <input class="form-input" type="text" name="rename_to" id="renameInput" required>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn" onclick="closeModal('renameModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Rename</button>
      </div>
    </form>
  </div>
</div>
<!-- Share Modal -->
<div class="modal-backdrop" id="shareModal" onclick="if(event.target===this)closeModal('shareModal')">
  <div class="modal modal-lg">
    <div class="modal-title">
      <span>⤴ Share File</span>
      <button class="modal-close" onclick="closeModal('shareModal')">✕</button>
    </div>

    <!-- File name display -->
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:14px;padding:8px 10px;background:var(--bg3);border-radius:var(--radius);border:1px solid var(--border2)">
      <span style="font-size:16px">📎</span>
      <span id="shareFileName" style="font-family:var(--mono);font-size:12px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"></span>
    </div>

    <!-- Generated link (shown after creation) -->
    <div id="shareNewLinkWrap" style="display:none;margin-bottom:14px">
      <div style="font-size:11px;font-weight:600;color:var(--ok);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px">✓ Link created</div>
      <div class="share-link-box">
        <input type="text" class="share-link-input" id="shareNewLinkInput" readonly>
        <button class="share-copy-btn" id="shareNewCopyBtn" onclick="copyShareLink()">Copy</button>
      </div>
    </div>

    <!-- Create new share form -->
    <form method="post" id="shareCreateForm">
      <input type="hidden" name="share_create_rel" id="shareCreateRel">
      <div class="form-label" style="margin-bottom:8px">Expiry</div>
      <label class="expiry-option">
        <input type="radio" name="share_expiry" value="5m">
        <div>
          <div class="expiry-option-label">5 Minutes</div>
          <div class="expiry-option-desc">Quick one-time handoff</div>
        </div>
      </label>
      <label class="expiry-option">
        <input type="radio" name="share_expiry" value="15m">
        <div>
          <div class="expiry-option-label">15 Minutes</div>
          <div class="expiry-option-desc">Short window for immediate use</div>
        </div>
      </label>
      <label class="expiry-option">
        <input type="radio" name="share_expiry" value="60m">
        <div>
          <div class="expiry-option-label">1 Hour</div>
          <div class="expiry-option-desc">Expires within the hour</div>
        </div>
      </label>
      <label class="expiry-option">
        <input type="radio" name="share_expiry" value="24h" checked>
        <div>
          <div class="expiry-option-label">24 Hours</div>
          <div class="expiry-option-desc">Link expires tomorrow</div>
        </div>
      </label>
      <label class="expiry-option">
        <input type="radio" name="share_expiry" value="7d">
        <div>
          <div class="expiry-option-label">7 Days</div>
          <div class="expiry-option-desc">Link expires in one week</div>
        </div>
      </label>
      <label class="expiry-option">
        <input type="radio" name="share_expiry" value="30d">
        <div>
          <div class="expiry-option-label">30 Days</div>
          <div class="expiry-option-desc">Link expires in one month</div>
        </div>
      </label>
      <label class="expiry-option">
        <input type="radio" name="share_expiry" value="never">
        <div>
          <div class="expiry-option-label">Never</div>
          <div class="expiry-option-desc">Link stays active until manually revoked</div>
        </div>
      </label>
      <label class="burn-option" id="burnOption">
        <input type="checkbox" name="share_single_use" value="1" id="burnCheck">
        <div>
          <div class="burn-label">🔥 Burn after reading</div>
          <div class="burn-desc">Single-use: link is destroyed the moment it's accessed</div>
        </div>
      </label>
      <div class="modal-footer" style="margin-top:14px">
        <button type="button" class="btn" onclick="closeModal('shareModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Generate Link</button>
      </div>
    </form>

    <!-- Active shares for this file -->
    <div id="shareActiveList"></div>
  </div>
</div>

<?php
// Prepare share data as JSON for JS
$shares_json = [];
foreach ($shares_by_rel as $rel => $tokens) {
    foreach ($tokens as $s) {
        $shares_json[$rel][] = [
            'token'       => $s['token'],
            'expires'     => $s['expires'],
            'single_use'  => !empty($s['single_use']),
            'created'     => $s['created'],
        ];
    }
}
?>

<?php endif; /* end main file manager block */ ?>
<?php endif; /* end authed */ ?>

<!-- Lightbox -->
<div id="lightbox">
  <div class="lb-topbar">
    <span class="lb-counter" id="lbCounter"></span>
    <span class="lb-title" id="lbTitle"></span>
    <a id="lbDownload" href="#" class="lb-close" download>↓ Download</a>
    <button class="lb-close" onclick="closeLightbox()">✕ Close</button>
  </div>
  <div class="lb-body" style="position:relative">
    <button class="lb-nav lb-prev" onclick="lbNavigate(-1)" id="lbPrev">‹</button>
    <div id="lb-media-wrap"></div>
    <button class="lb-nav lb-next" onclick="lbNavigate(1)" id="lbNext">›</button>
  </div>
</div>

<?php /* ════════════════════════ PHP HELPER FUNCTIONS FOR HTML ════════════════════════ */ ?>
<?php
function get_icon_emoji(array $item): string {
    if ($item['is_dir'])  return '📁';
    if ($item['is_img'])  return '🖼';
    if ($item['is_vid'])  return '🎬';
    if ($item['is_aud'])  return '🎵';
    if ($item['is_pdf'])  return '📄';
    if ($item['is_note']) return '📝';
    if ($item['is_text']) return '📋';
    return '📎';
}

function render_item_link(array $item, string $current_rel): string {
    $name = htmlspecialchars($item['name']);
    $rel  = htmlspecialchars($item['rel']);
    $url_rel = urlencode($item['rel']);
    $url_dir = urlencode($current_rel);
    $js_rel  = htmlspecialchars(addslashes($item['rel']));
    $js_name = htmlspecialchars(addslashes($item['name']));

    if ($item['is_dir']) {
        return "<a href=\"?dir={$url_rel}\">{$name}</a>";
    }
    if ($item['is_img'] || $item['is_vid'] || $item['is_aud']) {
        $type = $item['is_img'] ? 'img' : ($item['is_vid'] ? 'vid' : 'aud');
        return "<a href=\"javascript:void(0)\" onclick=\"openLightbox('{$js_rel}','{$type}','{$js_name}')\">{$name}</a>";
    }
    if ($item['is_note'] || $item['is_text']) {
        return "<a href=\"?dir={$url_dir}&amp;note_view={$url_rel}\">{$name}</a>";
    }
    if ($item['is_pdf']) {
        return "<a href=\"?inline={$url_rel}\" target=\"_blank\" rel=\"noopener\">{$name}</a>";
    }
    return "<span>{$name}</span>";
}

function render_item_actions(array $item, string $current_rel, bool $compact = false): string {
    global $shares_by_rel;
    $rel  = htmlspecialchars($item['rel']);
    $url_rel = urlencode($item['rel']);
    $url_dir = urlencode($current_rel);
    $js_rel  = htmlspecialchars(addslashes($item['rel']));
    $js_name = htmlspecialchars(addslashes($item['name']));
    $confirm = "Delete \\\"" . addslashes($item['name']) . "\\\"? This cannot be undone.";
    $out = '<div class="actions">';

    if (!$compact) {
        // Move
        $out .= "<button class=\"btn btn-ghost\" title=\"Move\" onclick=\"openMoveModal('{$js_rel}','{$js_name}')\">→ Move</button>";
        // Rename
        $out .= "<button class=\"btn btn-ghost\" title=\"Rename\" onclick=\"openRenameModal('{$js_rel}','{$js_name}')\">✎ Rename</button>";
    }

    if (!$item['is_dir']) {
        // Share
        $share_count = count($shares_by_rel[$item['rel']] ?? []);
        $out .= "<span class=\"has-shares\" style=\"position:relative;display:inline-flex\">";
        $out .= "<button class=\"btn btn-share\" title=\"Share\" onclick=\"openShareModal('{$js_rel}','{$js_name}')\">⤴ Share</button>";
        if ($share_count > 0) {
            $out .= "<span class=\"share-count-dot\">{$share_count}</span>";
        }
        $out .= "</span>";

        // Download
        $out .= "<a class=\"btn btn-ghost\" href=\"?download={$url_rel}\" title=\"Download\">↓</a>";
        // Edit for text
        if ($item['is_note'] || $item['is_text']) {
            $out .= "<a class=\"btn btn-ghost\" href=\"?dir={$url_dir}&amp;note_edit={$url_rel}\" title=\"Edit\">✎</a>";
        }
        // Inline for pdf
        if ($item['is_pdf']) {
            $out .= "<a class=\"btn btn-ghost\" href=\"?inline={$url_rel}\" target=\"_blank\" rel=\"noopener\" title=\"Open\">👁</a>";
        }
    }

    // Delete
    $out .= "<form method=\"post\" style=\"display:inline\" onsubmit=\"return confirm('{$confirm}')\">";
    $out .= "<input type=\"hidden\" name=\"delete\" value=\"{$rel}\">";
    $out .= "<button class=\"btn btn-danger\" type=\"submit\" title=\"Delete\">✕</button>";
    $out .= "</form>";
    $out .= '</div>';
    return $out;
}

function grid_dblclick(array $item, string $current_rel): string {
    $url_rel = urlencode($item['rel']);
    $url_dir = urlencode($current_rel);
    $js_rel  = htmlspecialchars(addslashes($item['rel']));
    $js_name = htmlspecialchars(addslashes($item['name']));

    if ($item['is_dir']) return "location.href='?dir={$url_rel}'";
    if ($item['is_img'] || $item['is_vid'] || $item['is_aud']) {
        $type = $item['is_img'] ? 'img' : ($item['is_vid'] ? 'vid' : 'aud');
        return "openLightbox('{$js_rel}','{$type}','{$js_name}')";
    }
    if ($item['is_note'] || $item['is_text']) return "location.href='?dir={$url_dir}&note_view={$url_rel}'";
    if ($item['is_pdf']) return "window.open('?inline={$url_rel}','_blank')";
    return "location.href='?download={$url_rel}'";
}
?>

<script>
/* ═══════════════════════════════════════════════
   THEME
═══════════════════════════════════════════════ */
function toggleTheme() {
  const root = document.documentElement;
  const dark = root.getAttribute('data-theme') === 'dark';
  root.setAttribute('data-theme', dark ? 'light' : 'dark');
  localStorage.setItem('theme', dark ? 'light' : 'dark');
}
(function() {
  const saved = localStorage.getItem('theme');
  const prefersDark = matchMedia('(prefers-color-scheme: dark)').matches;
  if (saved === 'dark' || (!saved && prefersDark)) {
    document.documentElement.setAttribute('data-theme', 'dark');
  }
})();

/* ═══════════════════════════════════════════════
   MODALS
═══════════════════════════════════════════════ */
function openModal(id) { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }

document.addEventListener('keydown', e => {
  if (e.key === 'Escape') {
    document.querySelectorAll('.modal-backdrop.open').forEach(m => m.classList.remove('open'));
    if (document.getElementById('lightbox').classList.contains('open')) closeLightbox();
  }
});

function openMoveModal(relPath, name) {
  document.getElementById('moveItemPath').value = relPath;
  document.getElementById('moveItemName').textContent = name;
  openModal('moveModal');
}

function openRenameModal(relPath, name) {
  document.getElementById('renameItemPath').value = relPath;
  document.getElementById('renameInput').value = name;
  openModal('renameModal');
  setTimeout(() => {
    const inp = document.getElementById('renameInput');
    inp.focus();
    // Select name without extension
    const dot = name.lastIndexOf('.');
    if (dot > 0) inp.setSelectionRange(0, dot);
    else inp.select();
  }, 100);
}

/* ═══════════════════════════════════════════════
   LIGHTBOX
═══════════════════════════════════════════════ */
let lbItems = [];
let lbIndex = 0;

// Build lightbox media list from current page items
(function() {
  // Gather all previewable items from links with onclick=openLightbox
  const links = document.querySelectorAll('[onclick*="openLightbox"]');
  links.forEach(el => {
    const m = el.getAttribute('onclick').match(/openLightbox\('([^']+)','([^']+)','([^']+)'\)/);
    if (m) lbItems.push({ rel: m[1], type: m[2], name: decodeURIComponent(m[3].replace(/\\\'/g,"'")) });
  });
})();

function openLightbox(rel, type, name) {
  const idx = lbItems.findIndex(i => i.rel === rel);
  lbIndex = idx >= 0 ? idx : 0;
  if (idx < 0) lbItems = [{ rel, type, name }];
  renderLightbox();
  document.getElementById('lightbox').classList.add('open');
  document.body.style.overflow = 'hidden';
}

function renderLightbox() {
  const item = lbItems[lbIndex];
  document.getElementById('lbTitle').textContent = item.name;
  document.getElementById('lbCounter').textContent = lbItems.length > 1 ? `${lbIndex + 1} / ${lbItems.length}` : '';
  document.getElementById('lbDownload').href = '?download=' + encodeURIComponent(item.rel);
  document.getElementById('lbPrev').style.display = lbIndex > 0 ? 'flex' : 'none';
  document.getElementById('lbNext').style.display = lbIndex < lbItems.length - 1 ? 'flex' : 'none';

  const wrap = document.getElementById('lb-media-wrap');
  wrap.innerHTML = '';
  const url = '?view=' + encodeURIComponent(item.rel);

  if (item.type === 'img') {
    const img = document.createElement('img');
    img.src = url;
    img.alt = item.name;
    wrap.appendChild(img);
  } else if (item.type === 'vid') {
    const vid = document.createElement('video');
    vid.src = url;
    vid.controls = true;
    vid.autoplay = true;
    vid.playsInline = true;
    wrap.appendChild(vid);
  } else if (item.type === 'aud') {
    const aud = document.createElement('audio');
    aud.src = url;
    aud.controls = true;
    aud.autoplay = true;
    const lblWrap = document.createElement('div');
    lblWrap.style.cssText = 'text-align:center;color:#fff;';
    const lbl = document.createElement('div');
    lbl.style.cssText = 'font-size:48px;margin-bottom:20px';
    lbl.textContent = '🎵';
    const nameLbl = document.createElement('div');
    nameLbl.style.cssText = 'font-size:14px;margin-bottom:16px;color:rgba(255,255,255,.7)';
    nameLbl.textContent = item.name;
    lblWrap.appendChild(lbl);
    lblWrap.appendChild(nameLbl);
    lblWrap.appendChild(aud);
    wrap.appendChild(lblWrap);
  }
}

function closeLightbox() {
  document.getElementById('lightbox').classList.remove('open');
  document.getElementById('lb-media-wrap').innerHTML = '';
  document.body.style.overflow = '';
}

function lbNavigate(dir) {
  lbIndex = Math.max(0, Math.min(lbItems.length - 1, lbIndex + dir));
  renderLightbox();
}

document.addEventListener('keydown', e => {
  if (!document.getElementById('lightbox').classList.contains('open')) return;
  if (e.key === 'ArrowLeft')  lbNavigate(-1);
  if (e.key === 'ArrowRight') lbNavigate(1);
});

/* ═══════════════════════════════════════════════
   VIEW TOGGLE (list / grid)
═══════════════════════════════════════════════ */
function setView(v) {
  const isList = v === 'list';
  const listEl = document.getElementById('viewList');
  const gridEl = document.getElementById('viewGrid');
  if (listEl) listEl.style.display = isList ? '' : 'none';
  if (gridEl) gridEl.style.display = isList ? 'none' : '';
  document.getElementById('btnList').classList.toggle('active', isList);
  document.getElementById('btnGrid').classList.toggle('active', !isList);
  localStorage.setItem('fileView', v);
}
(function() {
  const saved = localStorage.getItem('fileView');
  if (saved === 'grid') setView('grid');
})();

/* ═══════════════════════════════════════════════
   DRAG & DROP UPLOAD
═══════════════════════════════════════════════ */
const dropZone = document.getElementById('dropZone');
const fileInput = document.getElementById('fileInput');

if (dropZone) {
  ['dragenter','dragover'].forEach(ev => {
    dropZone.addEventListener(ev, e => { e.preventDefault(); dropZone.classList.add('drag-over'); });
  });
  ['dragleave','drop'].forEach(ev => {
    dropZone.addEventListener(ev, e => { e.preventDefault(); dropZone.classList.remove('drag-over'); });
  });
  dropZone.addEventListener('drop', e => {
    e.preventDefault();
    const files = e.dataTransfer.files;
    if (!files.length) return;
    const dt = new DataTransfer();
    for (const f of files) dt.items.add(f);
    fileInput.files = dt.files;
    submitUploadForm();
  });

  // Full-page drag detection
  document.addEventListener('dragover', e => e.preventDefault());
  document.addEventListener('drop', e => {
    e.preventDefault();
    if (e.target === dropZone || dropZone.contains(e.target)) return;
    const files = e.dataTransfer.files;
    if (!files.length) return;
    const dt = new DataTransfer();
    for (const f of files) dt.items.add(f);
    fileInput.files = dt.files;
    submitUploadForm();
  });
}

function submitUploadForm() {
  const form = document.getElementById('uploadForm');
  if (!form) return;
  const files = fileInput.files;
  if (!files.length) return;

  // Show progress bar
  const prog = document.getElementById('uploadProgress');
  const fill = document.getElementById('progressFill');
  const label = document.getElementById('progressLabel');
  if (prog) prog.classList.add('show');

  const data = new FormData(form);
  const xhr = new XMLHttpRequest();
  xhr.open('POST', window.location.href);
  xhr.upload.onprogress = e => {
    if (e.lengthComputable && fill && label) {
      const pct = Math.round(e.loaded / e.total * 100);
      fill.style.width = pct + '%';
      label.textContent = `Uploading… ${pct}%`;
    }
  };
  xhr.onload = () => { window.location.reload(); };
  xhr.onerror = () => { if (label) label.textContent = 'Upload failed.'; };
  xhr.send(data);
}

/* ═══════════════════════════════════════════════
   AUTO-DISMISS FLASH
═══════════════════════════════════════════════ */
(function() {
  const flash = document.querySelector('.flash');
  if (flash) setTimeout(() => { flash.style.transition = 'opacity .4s'; flash.style.opacity = '0'; setTimeout(() => flash.remove(), 400); }, 4000);
})();

/* ═══════════════════════════════════════════════
   SHARE SYSTEM
═══════════════════════════════════════════════ */
const sharesData = <?php echo json_encode($shares_json, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
const baseUrl    = <?php echo json_encode(
    (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') .
    '://' . $_SERVER['HTTP_HOST'] .
    strtok($_SERVER['REQUEST_URI'], '?')
); ?>;

let currentShareRel  = '';
let currentShareName = '';

<?php
// If a new token was just generated, output it for the JS to auto-show
$js_new_token = $new_share_token ? json_encode($new_share_token) : 'null';
$js_show_rel  = $show_share_rel  ? json_encode($show_share_rel)  : 'null';
?>
const newShareToken = <?= $js_new_token ?>;
const showShareRel  = <?= $js_show_rel ?>;

function openShareModal(rel, name) {
  currentShareRel  = rel;
  currentShareName = name;
  document.getElementById('shareFileName').textContent = name;
  document.getElementById('shareCreateRel').value = rel;

  // Hide the "link created" banner by default
  const newWrap = document.getElementById('shareNewLinkWrap');
  newWrap.style.display = 'none';

  // If PHP redirected back here with a new token for this file, show it
  if (newShareToken && showShareRel === rel) {
    const link = baseUrl + '?share=' + newShareToken;
    document.getElementById('shareNewLinkInput').value = link;
    newWrap.style.display = '';
  }

  renderActiveShares(rel);
  openModal('shareModal');
}

function renderActiveShares(rel) {
  const container = document.getElementById('shareActiveList');
  const tokens    = sharesData[rel] || [];
  if (!tokens.length) { container.innerHTML = ''; return; }

  const now = Math.floor(Date.now() / 1000);
  let html = '<hr class="modal-divider"><div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.5px;color:var(--fg3);margin-bottom:8px">Active Links (' + tokens.length + ')</div>';

  tokens.forEach(s => {
    const link       = baseUrl + '?share=' + s.token;
    const shortToken = s.token.slice(0, 8) + '…';
    const isBurn     = s.single_use;
    const expires    = s.expires;
    let metaParts    = [];

    if (isBurn) metaParts.push('🔥 Burns on access');
    if (expires === null) {
      metaParts.push('Never expires');
    } else {
      const diff = expires - now;
      if (diff <= 0) {
        metaParts.push('Expired');
      } else if (diff < 3600) {
        metaParts.push('Expires in ' + Math.ceil(diff / 60) + ' min');
      } else if (diff < 86400) {
        metaParts.push('Expires in ' + Math.ceil(diff / 3600) + ' hr');
      } else {
        metaParts.push('Expires in ' + Math.ceil(diff / 86400) + ' day(s)');
      }
    }

    const created  = new Date(s.created * 1000).toLocaleDateString();
    const badgeClass = isBurn ? 'share-active-badge burn' : 'share-active-badge';
    const badgeText  = isBurn ? '🔥 Single-Use' : '● Active';

    html += `
      <div class="share-token-row" id="row-${s.token}">
        <div class="share-token-info">
          <div class="share-token-name">${escHtml(shortToken)}</div>
          <div class="share-token-meta">${metaParts.join(' · ')} · Created ${created}</div>
        </div>
        <span class="${badgeClass}">${badgeText}</span>
        <button class="share-copy-btn" id="copy-${s.token}" onclick="copyShareLinkInline('${escHtml(link)}','${s.token}')">Copy</button>
        <form method="post" style="display:inline" onsubmit="return confirm('Revoke this share link? Anyone with it will lose access.')">
          <input type="hidden" name="share_revoke_token" value="${s.token}">
          <button type="submit" class="btn btn-danger" style="padding:3px 7px;font-size:11px" title="Revoke">✕</button>
        </form>
      </div>`;
  });

  html += '</div>';
  container.innerHTML = html;
}

function copyShareLink() {
  const input = document.getElementById('shareNewLinkInput');
  const btn   = document.getElementById('shareNewCopyBtn');
  navigator.clipboard.writeText(input.value).then(() => {
    btn.textContent = '✓ Copied!';
    btn.classList.add('copied');
    setTimeout(() => { btn.textContent = 'Copy'; btn.classList.remove('copied'); }, 2000);
  }).catch(() => {
    input.select();
    document.execCommand('copy');
    btn.textContent = '✓ Copied!';
    btn.classList.add('copied');
    setTimeout(() => { btn.textContent = 'Copy'; btn.classList.remove('copied'); }, 2000);
  });
}

function copyShareLinkInline(link, token) {
  const btn = document.getElementById('copy-' + token);
  navigator.clipboard.writeText(link).then(() => {
    btn.textContent = '✓ Copied!';
    btn.classList.add('copied');
    setTimeout(() => { btn.textContent = 'Copy'; btn.classList.remove('copied'); }, 2000);
  }).catch(() => {
    const tmp = document.createElement('input');
    tmp.value = link;
    document.body.appendChild(tmp);
    tmp.select();
    document.execCommand('copy');
    document.body.removeChild(tmp);
    btn.textContent = '✓ Copied!';
    btn.classList.add('copied');
    setTimeout(() => { btn.textContent = 'Copy'; btn.classList.remove('copied'); }, 2000);
  });
}

function escHtml(str) {
  return str.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// Auto-open share modal if redirected back after creating a link
(function() {
  if (newShareToken && showShareRel) {
    // Find the file name from the DOM
    const rows = document.querySelectorAll('[onclick*="openShareModal"]');
    for (const el of rows) {
      const m = el.getAttribute('onclick').match(/openShareModal\('([^']+)','([^']+)'\)/);
      if (m && m[1] === showShareRel) {
        openShareModal(m[1], m[2]);
        return;
      }
    }
    // Fallback: open with just the path
    openShareModal(showShareRel, showShareRel.split('/').pop());
  }
})();
</script>
</body>
</html>
