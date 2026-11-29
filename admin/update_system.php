<?php
require_once __DIR__ . '/auth.php';
admin_require_login();

header('Content-Type: application/json; charset=utf-8');

$rootDir = dirname(__DIR__);
$updateLogs = [];
$codeUpdated = false;

try {
    // ==========================================
    // 1. TARIK KODE TERBARU DARI GITHUB
    // ==========================================
    $remoteBranch = 'master';
    $githubRepo = 'dewecorp/portal';

    // Opsi A: Jika server ada folder .git dan fungsi exec/shell_exec aktif
    if (is_dir($rootDir . '/.git')) {
        $canExec = function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))));
        if ($canExec) {
            $cmd = "cd " . escapeshellarg($rootDir) . " && git fetch origin $remoteBranch 2>&1 && git pull origin $remoteBranch 2>&1";
            $gitOut = @shell_exec($cmd);
            if ($gitOut) {
                $updateLogs[] = "Git: " . trim($gitOut);
                if (stripos($gitOut, 'Already up to date') !== false || stripos($gitOut, 'Updating') !== false || stripos($gitOut, 'Fast-forward') !== false) {
                    $codeUpdated = true;
                }
            }
        }
    }

    // Opsi B: Jika Opsi A tidak berjalan (tidak ada .git / exec dilarang cPanel),
    // download ZIP repo master langsung dari GitHub API/Release
    if (!$codeUpdated) {
        $zipUrl = "https://github.com/{$githubRepo}/archive/refs/heads/{$remoteBranch}.zip";
        $tempZip = sys_get_temp_dir() . '/portal_update_' . time() . '.zip';

        $zipData = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($zipUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            curl_setopt($ch, CURLOPT_USERAGENT, 'PortalBerita-Updater');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $zipData = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($httpCode !== 200) $zipData = false;
        }

        if (!$zipData && ini_get('allow_url_fopen')) {
            $ctx = stream_context_create([
                'http' => ['header' => "User-Agent: PortalBerita-Updater\r\n"],
                'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]
            ]);
            $zipData = @file_get_contents($zipUrl, false, $ctx);
        }

        if ($zipData && file_put_contents($tempZip, $zipData)) {
            $zip = new ZipArchive();
            if ($zip->open($tempZip) === true) {
                $prefix = "portal-{$remoteBranch}/";
                $exclude = [
                    'config.php',     // JANGAN TIMPA KONEKSI DATABASE HOSTING!
                    'uploads/',        // JANGAN TIMPA FILE GAMBAR!
                    'backups/',
                    'backup/',
                    '.git',
                    '.gitignore'
                ];

                $count = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = $zip->getNameIndex($i);
                    if (strpos($entry, $prefix) !== 0) continue;

                    $rel = substr($entry, strlen($prefix));
                    if ($rel === '' || substr($rel, -1) === '/') continue;

                    $skip = false;
                    foreach ($exclude as $ex) {
                        if (strpos($rel, $ex) === 0 || $rel === $ex) {
                            $skip = true;
                            break;
                        }
                    }
                    if ($skip) continue;

                    $dest = $rootDir . '/' . $rel;
                    $destDir = dirname($dest);
                    if (!is_dir($destDir)) {
                        @mkdir($destDir, 0755, true);
                    }

                    $stream = $zip->getStream($entry);
                    if ($stream) {
                        $contents = stream_get_contents($stream);
                        fclose($stream);
                        if ($contents !== false) {
                            @file_put_contents($dest, $contents);
                            $count++;
                        }
                    }
                }
                $zip->close();
                @unlink($tempZip);
                $codeUpdated = true;
                $updateLogs[] = "Tarik kode GitHub berhasil: $count file diperbarui.";
            } else {
                $updateLogs[] = "Gagal mengekstrak arsip zip pembaruan dari GitHub.";
            }
        } else {
            $updateLogs[] = "Gagal mengunduh berkas pembaruan dari GitHub ($zipUrl).";
        }
    }

    // ==========================================
    // 2. SINKRONISASI BASIS DATA & MIGRASI
    // ==========================================
    ensure_admin_logs_table($conn);
    ensure_visitor_logs_table($conn);
    ensure_login_attempts_table($conn);
    ensure_komentar_table($conn);
    ensure_newsletter_table($conn);
    ensure_portal_extras($conn);
    ensure_sections_table($conn);
    seed_default_sections($conn);

    $extraSettingsCols = [
        'latest_news_count INT NOT NULL DEFAULT 5',
        'footer_email VARCHAR(255) NULL',
        'footer_address TEXT NULL',
        'footer_phone VARCHAR(50) NULL',
        'footer_social_facebook VARCHAR(255) NULL',
        'footer_social_twitter VARCHAR(255) NULL',
        'footer_social_instagram VARCHAR(255) NULL',
        'footer_admin_link_url VARCHAR(255) NULL DEFAULT "/admin/login"',
        'footer_admin_link_title VARCHAR(255) NULL DEFAULT "Login Admin"',
        'footer_admin_link_show TINYINT(1) NOT NULL DEFAULT 1',
        'komentar_aktif TINYINT(1) NOT NULL DEFAULT 1',
        'komentar_moderasi TINYINT(1) NOT NULL DEFAULT 1',
        'komentar_captcha TINYINT(1) NOT NULL DEFAULT 1',
        'komentar_max_links TINYINT NOT NULL DEFAULT 2',
        'komentar_interval_detik INT NOT NULL DEFAULT 30',
        'komentar_kata_kasar TEXT NULL',
        "theme_id VARCHAR(50) NOT NULL DEFAULT 'indigo'",
        "theme_color_id VARCHAR(50) NOT NULL DEFAULT 'purple'",
        "brand_display VARCHAR(20) NOT NULL DEFAULT 'both'",
    ];
    foreach ($extraSettingsCols as $col) {
        $colName = explode(' ', $col)[0];
        $check = $conn->query("SHOW COLUMNS FROM settings LIKE '$colName'");
        if ($check && $check->num_rows === 0) {
            $conn->query("ALTER TABLE settings ADD COLUMN $col");
        }
    }

    $checkMenuCol = $conn->query("SHOW COLUMNS FROM menus LIKE 'kategori_id'");
    if ($checkMenuCol && $checkMenuCol->num_rows === 0) {
        $conn->query("ALTER TABLE menus ADD COLUMN kategori_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER menu_type");
    }

    $checkBeritaCol = $conn->query("SHOW COLUMNS FROM berita LIKE 'layout_style'");
    if ($checkBeritaCol && $checkBeritaCol->num_rows === 0) {
        $conn->query("ALTER TABLE berita ADD COLUMN layout_style ENUM('default','wide','boxed') NOT NULL DEFAULT 'default' AFTER show_gambar_detail");
    }

    $uploadDir = $rootDir . '/uploads';
    if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
    $backupDir = $rootDir . '/backups';
    if (!is_dir($backupDir)) @mkdir($backupDir, 0755, true);

    admin_log($conn, 'system_update', 'Pembaruan sistem: ' . implode(' | ', $updateLogs));

    echo json_encode([
        'status' => 'success',
        'code_updated' => $codeUpdated,
        'message' => $codeUpdated
            ? 'Kode portal berhasil ditarik dari GitHub & database berhasil disinkronkan!'
            : 'Sinkronisasi database berhasil. (' . implode('; ', $updateLogs) . ')'
    ]);
} catch (Throwable $e) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Gagal memperbarui sistem: ' . $e->getMessage()
    ]);
}
exit;
