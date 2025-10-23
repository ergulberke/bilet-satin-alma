<?php
// coupons.php -- Firma Admini ve Admin için kupon yönetimi
require __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }
$db = pdo();

function safe($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Oturum kontrolü
if (!function_exists('is_logged_in') || !is_logged_in()) {
    header('Location: /login.php?next=' . urlencode($_SERVER['REQUEST_URI']));
    exit;
}

$user = current_user();
if (!$user) {
    header('Location: /login.php?next=' . urlencode($_SERVER['REQUEST_URI']) . '&msg=' . urlencode('Oturum süresi doldu. Yeniden giriş yapın.'));
    exit;
}

// Eksik alan varsa DB'den tamamla
if (!isset($user['role']) || !array_key_exists('company_id', $user)) {
    $st = $db->prepare('SELECT id, email, full_name, role, company_id FROM "user" WHERE id = ?');
    $st->execute([$user['id']]);
    if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        $user = $row;
    }
}

$role            = $user['role'] ?? null;
$companyId       = $user['company_id'] ?? null;
$isAdmin         = ($role === 'admin');
$isCompanyAdmin  = ($role === 'company_admin');

// Firma adını çek
$companyName = null;
if ($isCompanyAdmin && $companyId) {
    $cst = $db->prepare('SELECT name FROM bus_company WHERE id = ?');
    $cst->execute([$companyId]);
    $companyName = $cst->fetchColumn() ?: $companyId; // bulunamazsa fallback id
}

if (!$isAdmin && !$isCompanyAdmin) {
    header('Location: /index.php?msg=' . urlencode('Yetkisiz erişim.'));
    exit;
}

// CSRF
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }
$csrf = $_SESSION['csrf'];

$msg = $_GET['msg'] ?? '';
$err = '';

// Yardımcı: datetime-local → "YYYY-MM-DD HH:MM:SS"
function normalize_datetime_for_sqlite(string $raw): string {
    $raw = trim($raw);
    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $raw)) {
        $out = str_replace('T', ' ', $raw);
        if (strlen($out) === 16) $out .= ':00';
        return $out;
    }
    // Eski formatta gelirse dokunma
    return $raw;
}

// CREATE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create'])) {
    if (!hash_equals($_SESSION['csrf'], $_POST['_csrf'] ?? '')) {
        header('Location: /coupons.php?msg=' . urlencode('Oturum doğrulaması başarısız.')); exit;
    }

    $code   = strtoupper(trim($_POST['code'] ?? ''));
    $disc   = (float)($_POST['discount'] ?? 0);
    $limit  = (int)($_POST['usage_limit'] ?? -1);
    $expire = normalize_datetime_for_sqlite((string)($_POST['expire_date'] ?? ''));

    // Hangi firmaya?
    if ($isAdmin) {
        $companyForCoupon = ($_POST['company_id'] ?? '') !== '' ? $_POST['company_id'] : null; // admin global de yapabilir
    } else {
        $companyForCoupon = $companyId; // firma admini: sadece kendi firması
    }

    if ($code === '' || $disc <= 0 || $disc > 100 || $limit < 0 || $expire === '') {
        $err = 'Alanları kontrol edin. İndirim %1–100, limit ≥ 0, tarih zorunlu.';
    } else {
        try {
            $id = bin2hex(random_bytes(16));
            $ins = $db->prepare('INSERT INTO coupons (id, company_id, code, discount, usage_limit, expire_date) VALUES (?, ?, ?, ?, ?, ?)');
            $ins->execute([$id, $companyForCoupon, $code, $disc, $limit, $expire]);
            header('Location: /coupons.php?msg=' . urlencode('Kupon oluşturuldu.')); exit;
        } catch (PDOException $e) {
            $err = 'Oluşturulamadı: ' . safe($e->getMessage());
        }
    }
}

// DELETE
if (isset($_GET['delete'], $_GET['_csrf'])) {
    if (!hash_equals($_SESSION['csrf'], $_GET['_csrf'])) {
        header('Location: /coupons.php?msg=' . urlencode('Oturum doğrulaması başarısız.')); exit;
    }
    $delId = $_GET['delete'];
    try {
        if ($isAdmin) {
            $del = $db->prepare('DELETE FROM coupons WHERE id = ?');
            $del->execute([$delId]);
        } else {
            $del = $db->prepare('DELETE FROM coupons WHERE id = ? AND company_id = ?');
            $del->execute([$delId, $companyId]);
        }
        header('Location: /coupons.php?msg=' . urlencode('Kupon silindi.')); exit;
    } catch (PDOException $e) {
        $err = 'Silinemedi: ' . safe($e->getMessage());
    }
}

// LİSTE
if ($isAdmin) {
    $list = $db->query('
        SELECT c.*, b.name AS company_name
        FROM coupons c
        LEFT JOIN bus_company b ON b.id = c.company_id
        ORDER BY c.created_at DESC
    ')->fetchAll(PDO::FETCH_ASSOC);
} else {
    $st = $db->prepare('
        SELECT c.*, b.name AS company_name
        FROM coupons c
        LEFT JOIN bus_company b ON b.id = c.company_id
        WHERE c.company_id = ?
        ORDER BY c.created_at DESC
    ');
    $st->execute([$companyId]);
    $list = $st->fetchAll(PDO::FETCH_ASSOC);
}

// datetime-local input için min değeri (şimdi)
$minDatetimeLocal = date('Y-m-d\TH:i');
?>
<!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <title>Kupon Yönetimi</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="stylesheet" href="/assets/css/theme.css">
  <style>
    .container{padding:24px 20px 40px}
    table{width:100%;border-collapse:collapse}
    th,td{padding:8px;border-bottom:1px solid #eee;text-align:left}
    label{display:block;margin:8px 0 4px}
    input,select,button{padding:8px;font-size:14px}
    .row{display:flex;gap:16px;flex-wrap:wrap}
    .card{border:1px solid var(--border);border-radius:10px;padding:16px;margin:10px 0}
    .err{color:#b00020}
    .ok{color:#0a7a2f}
    .muted{color:#666}
  </style>
</head>
<body>
  <div class="topbar">
    <div class="container nav">
      <div class="brand"><span class="dot"></span> BiletSim</div>
      <div style="display:flex; gap:10px; align-items:center">
        <a class="btn" href="/index.php">Ana Sayfa</a>
        <?php
          $panelHref  = $isAdmin ? '/admin.php' : '/company_trips.php';
          $panelLabel = $isAdmin ? 'Yönetim Paneli' : 'Firma Paneli';
        ?>
        <a class="btn" href="<?= $panelHref ?>"><?= $panelLabel ?></a>
        <a class="btn" href="/tickets.php">Biletlerim</a>
        <a class="btn btn-ghost" href="/logout.php">Çıkış</a>
      </div>
    </div>
  </div>

  <div class="container">
    <?php if ($msg): ?><div class="alert ok"><?= safe($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="alert err"><?= safe($err) ?></div><?php endif; ?>

    <div class="card">
      <h2>Kupon Oluştur</h2>
      <form method="post" action="/coupons.php">
        <input type="hidden" name="_csrf" value="<?= safe($csrf) ?>">

        <label for="code">Kod</label>
        <input id="code" name="code" placeholder="ORNEK15" required>

        <label for="discount">İndirim (%)</label>
        <input id="discount" name="discount" type="number" step="0.01" min="1" max="100" required>
        <p class="muted">Yüzdelik indirim (REAL). Satın almada toplam INTEGER ücretten % olarak düşülür; indirim tamsayıya yuvarlanarak uygulanır.</p>

        <label for="usage_limit">Kullanım Limiti</label>
        <input id="usage_limit" name="usage_limit" type="number" min="0" value="100" required>

        <label for="expire_date">Son Kullanma</label>
        <!-- Takvim + saat seçici -->
        <input id="expire_date" name="expire_date" type="datetime-local" step="1" min="<?= safe($minDatetimeLocal) ?>" required>
        <p class="muted">Tarih/saat seçin. Sunucu otomatik olarak <code>YYYY-MM-DD HH:MM:SS</code> formatına çevirir.</p>

        <?php if ($isAdmin): ?>
          <label for="company_id">Firma (boş: tüm firmalar)</label>
          <select id="company_id" name="company_id">
            <option value="">(Tüm Firmalar)</option>
            <?php foreach ($db->query('SELECT id, name FROM bus_company ORDER BY name') as $c): ?>
              <option value="<?= safe($c['id']) ?>"><?= safe($c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        <?php else: ?>
          <p class="muted">
            Bu kupon sadece firmanız için geçerli olacaktır:
            <strong><?= safe($companyName ?? 'Firmanız') ?></strong>
          </p>
        <?php endif; ?>

        <div style="margin-top:12px">
          <button class="btn btn-primary" type="submit" name="create" value="1">Oluştur</button>
          <a class="btn" href="/company_trips.php">Geri</a>
        </div>
      </form>
    </div>

    <div class="card">
      <h2>Kuponlar</h2>
      <table>
        <tr>
          <th>Kod</th>
          <th>Firma</th>
          <th>İndirim %</th>
          <th>Kalan</th>
          <th>Son Kullanma</th>
          <th>Oluşturma</th>
          <th>İşlem</th>
        </tr>
        <?php foreach ($list as $c): ?>
          <tr>
            <td><?= safe($c['code']) ?></td>
            <td><?= safe($c['company_name'] ?? 'Tüm Firmalar') ?></td>
            <td><?= (float)$c['discount'] ?></td>
            <td><?= (int)$c['usage_limit'] ?></td>
            <td><?= safe($c['expire_date']) ?></td>
            <td><?= safe($c['created_at']) ?></td>
            <td>
              <a class="btn btn-ghost" href="/coupons.php?delete=<?= urlencode($c['id']) ?>&amp;_csrf=<?= safe($csrf) ?>"
                 onclick="return confirm('Silinsin mi?')">Sil</a>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
      <?php if (!$list): ?><p class="muted">Henüz kupon yok.</p><?php endif; ?>
    </div>
  </div>
</body>
</html>
