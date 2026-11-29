<?php
require_once __DIR__ . '/auth.php';
admin_require_login();

header('Content-Type: application/json; charset=utf-8');

try {
    // 1. Sinkronisasi tabel sistem & log
    ensure_admin_logs_table($conn);
    ensure_visitor_logs_table($conn);
    ensure_login_attempts_table($conn);

    // 2. Sinkronisasi tabel komentar, newsletter, section & migrasi kolom
    ensure_komentar_table($conn);
    ensure_newsletter_table($conn);
    ensure_portal_extras($conn);
    ensure_sections_table($conn);
    seed_default_sections($conn);

    // 3. Pastikan kolom-kolom settings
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

    // 4. Pastikan kolom di menus
    $checkMenuCol = $conn->query("SHOW COLUMNS FROM menus LIKE 'kategori_id'");
    if ($checkMenuCol && $checkMenuCol->num_rows === 0) {
        $conn->query("ALTER TABLE menus ADD COLUMN kategori_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER menu_type");
    }

    // 5. Pastikan kolom layout_style di berita
    $checkBeritaCol = $conn->query("SHOW COLUMNS FROM berita LIKE 'layout_style'");
    if ($checkBeritaCol && $checkBeritaCol->num_rows === 0) {
        $conn->query("ALTER TABLE berita ADD COLUMN layout_style ENUM('default','wide','boxed') NOT NULL DEFAULT 'default' AFTER show_gambar_detail");
    }

    // 6. Pastikan folder uploads & backups tersedia
    $uploadDir = __DIR__ . '/../uploads';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }
    $backupDir = __DIR__ . '/../backups';
    if (!is_dir($backupDir)) {
        @mkdir($backupDir, 0755, true);
    }

    // 7. Catat aktivitas update ke admin log
    admin_log($conn, 'system_update', 'Pembaruan sistem dan sinkronisasi basis data berhasil dijalankan');

    echo json_encode([
        'status' => 'success',
        'message' => 'Sistem, struktur database, dan dependensi portal berhasil diperbarui ke versi terbaru!'
    ]);
} catch (Throwable $e) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Gagal memperbarui sistem: ' . $e->getMessage()
    ]);
}
exit;
