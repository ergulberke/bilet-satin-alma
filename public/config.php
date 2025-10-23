<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

// --- Session (same-site + secure uyumlu) ---
session_set_cookie_params([
  'lifetime' => 0,
  'path'     => '/',
  'httponly' => true,
  'samesite' => 'Lax',
  'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
]);
if (session_status() === PHP_SESSION_NONE) {
  session_start();
}

/**
 * Küçük yardımcılar
 */
function env_bool(string $key, bool $default = false): bool {
    $v = getenv($key);
    if ($v === false) return $default;
    $v = strtolower(trim($v));
    return in_array($v, ['1','true','yes','on'], true);
}
function db_path(): string {
    // ENV varsa onu kullan; yoksa public/sqlite/my_db.db
    $p = getenv('SQLITE_PATH');
    if (!$p || trim($p) === '') {
        $p = __DIR__ . '/sqlite/my_db.db';
    }
    return $p;
}

/**
 * PDO bağlantısı (SQLite)
 */
function pdo(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $path = db_path();
    $dir  = dirname($path);

    // Dizin yoksa oluştur (hata kırmasın)
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    // Dosya yoksa oluştur (boş DB oluştursun)
    if (!file_exists($path)) {
        @touch($path);
    }

    // Sahiplik/izin (Docker'da www-data yazabilsin)
    if (env_bool('RUNNING_IN_DOCKER', false)) {
        @chmod($dir, 0775);
        @chmod($path, 0664);
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 5, // lock bekleme
    ]);

    // PRAGMA'lar — hata verirse uygulamayı çökertmesin
    try { $pdo->exec('PRAGMA foreign_keys = ON'); } catch (Throwable $e) {}
    // Windows/NTFS + bind mount sorunları nedeniyle WAL yerine DELETE
    try { $pdo->exec('PRAGMA journal_mode = DELETE'); } catch (Throwable $e) {}
    try { $pdo->exec('PRAGMA synchronous = NORMAL'); } catch (Throwable $e) {}
    try { $pdo->exec('PRAGMA busy_timeout = 5000'); } catch (Throwable $e) {}
    try { $pdo->exec('PRAGMA temp_store = MEMORY'); } catch (Throwable $e) {}

    return $pdo;
}

/**
 * UUID v4
 */
function uuidv4(): string {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

/**
 * Oturum kontrolleri
 */
function is_logged_in(): bool {
    return isset($_SESSION['user']) && isset($_SESSION['user']['id']);
}

/**
 * Oturumdaki kullanıcıyı getirir.
 * $fresh=true verilirse veritabanından yeniden çekip oturumu günceller (rol/bakiye vs. anında yenilenir).
 */
function current_user(bool $fresh = false): ?array {
    if (!is_logged_in()) return null;

    if ($fresh) {
        $db = pdo();
        // "user" tablo adı tırnaklı (SQLite'ta anahtar kelime çakışmalarını önler)
        $st = $db->prepare('SELECT id, full_name, email, role, balance, company_id, created_at FROM "user" WHERE id = :id LIMIT 1');
        $st->execute([':id' => $_SESSION['user']['id']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $_SESSION['user'] = $row;
            return $row;
        } else {
            // kullanıcı DB'de yoksa oturumu sıfırla
            unset($_SESSION['user']);
            return null;
        }
    }

    // Oturumda saklanan kullanıcı bilgisi
    return $_SESSION['user'];
}

/**
 * Misafir zorunlu
 */
function require_guest(): void {
    if (is_logged_in()) {
        header('Location: /index.php');
        exit;
    }
}

/**
 * Giriş zorunlu
 */
function require_login(): void {
    if (!is_logged_in()) {
        $next = $_SERVER['REQUEST_URI'] ?? '/';
        header('Location: /login.php?next=' . urlencode($next));
        exit;
    }
    // rol/bakiye güncel tut
    current_user(true);
}

/**
 * Oturumdaki kullanıcı etkilendiyse bilgileri yenile
 */
function refresh_session_if_affected(string $userId): void {
    if (is_logged_in() && ($_SESSION['user']['id'] ?? null) === $userId) {
        current_user(true);
    }
}
