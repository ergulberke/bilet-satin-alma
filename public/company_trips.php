<?php
// company_trips.php - Firma Admini için Sefer Yönetimi (CRUD)
require_once __DIR__ . '/config.php';

// ---- Yetki kontrolü ----
require_login();
$me = current_user(true);
if (!$me || ($me['role'] ?? null) !== 'company_admin') {
  http_response_code(403);
  echo "<!doctype html><meta charset='utf-8'><link rel='stylesheet' href='/assets/css/theme.css'>
        <div class='container' style='padding:24px'><div class='card'><h1>Erişim Reddedildi</h1>
        <p class='muted'>Bu sayfa yalnızca <strong>Firma Admini</strong> için erişilebilir.</p>
        <p><a class='btn' href='/index.php'>Ana sayfa</a></p></div></div>";
  exit;
}

$companyId = $me['company_id'] ?? null;
if (!$companyId) {
  http_response_code(400);
  echo "<!doctype html><meta charset='utf-8'><link rel='stylesheet' href='/assets/css/theme.css'>
        <div class='container' style='padding:24px'><div class='card'><h1>Firma Ataması Yok</h1>
        <p class='muted'>Hesabınız bir firmaya atanmamış görünüyor. Lütfen sistem yöneticisi ile iletişime geçin.</p>
        <p><a class='btn' href='/index.php'>Ana sayfa</a></p></div></div>";
  exit;
}

// ---- CSRF ----
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
function csrf_ok_local(): bool { return isset($_POST['_csrf']) && hash_equals($_SESSION['csrf'], $_POST['_csrf']); }

// ---- DB & yardımcılar ----
$db = pdo();
function post($k,$d=null){ return isset($_POST[$k]) ? trim($_POST[$k]) : $d; }
function safe($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$flash = null;

// crud
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_ok_local()) {
    $flash = ['type'=>'err','text'=>'Güvenlik hatası. Lütfen sayfayı yenileyip tekrar deneyin.'];
  } else {
    $action = $_POST['do'] ?? '';
    try {
      if ($action === 'create') {
        $id = uuidv4();
        $departure_city   = post('departure_city','');
        $destination_city = post('destination_city','');
        $departure_time   = post('departure_time','');
        $arrival_time     = post('arrival_time','');
        $price            = (int)post('price','0');
        $capacity         = (int)post('capacity','0');

        if ($departure_city==='' || $destination_city==='' || $departure_time==='' || $arrival_time==='') {
          throw new RuntimeException('Zorunlu alanları doldurunuz.');
        }
        if (strtotime($arrival_time) <= strtotime($departure_time)) {
          throw new RuntimeException('Varış zamanı, kalkıştan sonra olmalıdır.');
        }
        if ($price < 0 || $capacity <= 0) {
          throw new RuntimeException('Fiyat veya kapasite geçersiz.');
        }

        $st = $db->prepare("INSERT INTO trips (id, company_id, departure_city, destination_city, departure_time, arrival_time, price, capacity)
                            VALUES (:id, :company_id, :departure_city, :destination_city, :departure_time, :arrival_time, :price, :capacity)");
        $st->execute([
          ':id'=>$id, ':company_id'=>$companyId, ':departure_city'=>$departure_city, ':destination_city'=>$destination_city,
          ':departure_time'=>$departure_time, ':arrival_time'=>$arrival_time, ':price'=>$price, ':capacity'=>$capacity
        ]);
        $flash = ['type'=>'ok','text'=>'Sefer eklendi.'];

      } elseif ($action === 'update') {
        $id = post('id','');
        if ($id==='') throw new RuntimeException('Sefer bulunamadı.');

        // Yetki: sadece kendi firmasının seferini güncelleyebilir
        $st = $db->prepare("SELECT id FROM trips WHERE id = :id AND company_id = :cid");
        $st->execute([':id'=>$id, ':cid'=>$companyId]);
        if (!$st->fetch()) throw new RuntimeException('Sefer yetkiniz dışında.');

        $departure_city   = post('departure_city','');
        $destination_city = post('destination_city','');
        $departure_time   = post('departure_time','');
        $arrival_time     = post('arrival_time','');
        $price            = (int)post('price','0');
        $capacity         = (int)post('capacity','0');

        if ($departure_city==='' || $destination_city==='' || $departure_time==='' || $arrival_time==='') {
          throw new RuntimeException('Zorunlu alanları doldurunuz.');
        }
        if (strtotime($arrival_time) <= strtotime($departure_time)) {
          throw new RuntimeException('Varış zamanı, kalkıştan sonra olmalıdır.');
        }
        if ($price < 0 || $capacity <= 0) {
          throw new RuntimeException('Fiyat veya kapasite geçersiz.');
        }

        $st = $db->prepare("UPDATE trips
                              SET departure_city=:departure_city,
                                  destination_city=:destination_city,
                                  departure_time=:departure_time,
                                  arrival_time=:arrival_time,
                                  price=:price,
                                  capacity=:capacity
                            WHERE id=:id AND company_id=:cid");
        $st->execute([
          ':departure_city'=>$departure_city, ':destination_city'=>$destination_city,
          ':departure_time'=>$departure_time, ':arrival_time'=>$arrival_time, ':price'=>$price, ':capacity'=>$capacity,
          ':id'=>$id, ':cid'=>$companyId
        ]);
        $flash = ['type'=>'ok','text'=>'Sefer güncellendi.'];

      } elseif ($action === 'delete') {
        $id = post('id','');
        if ($id==='') throw new RuntimeException('Sefer bulunamadı.');
        $st = $db->prepare("DELETE FROM trips WHERE id = :id AND company_id = :cid");
        $st->execute([':id'=>$id, ':cid'=>$companyId]);
        $flash = ['type'=>'ok','text'=>'Sefer silindi.'];
      }
    } catch (Throwable $e) {
      $flash = ['type'=>'err','text'=>$e->getMessage()];
    }
  }
}

//Düzenlenecek kayıt
$edit = null;
if (isset($_GET['edit']) && $_GET['edit'] !== '') {
  $st = $db->prepare("SELECT * FROM trips WHERE id = :id AND company_id = :cid");
  $st->execute([':id'=>$_GET['edit'], ':cid'=>$companyId]);
  $edit = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ---- Liste ----
$st = $db->prepare("SELECT * FROM trips WHERE company_id = :cid ORDER BY datetime(departure_time) ASC");
$st->execute([':cid'=>$companyId]);
$trips = $st->fetchAll(PDO::FETCH_ASSOC);

?><!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Firma Sefer Yönetimi</title>
  <link rel="stylesheet" href="/assets/css/theme.css">
  <style>
    .grid{display:grid; grid-template-columns:1.2fr .8fr; gap:18px}
    @media (max-width: 920px){ .grid{grid-template-columns:1fr} }
    table{width:100%; border-collapse:collapse}
    th,td{padding:10px 8px; border-bottom:1px solid var(--border); text-align:left}
    th{font-size:13px; color:var(--muted); font-weight:600}
    .actions{display:flex; gap:8px}
    .inline{display:inline}
    .ok{background:rgba(34,197,94,.08); border:1px solid rgba(34,197,94,.35); color:#065f46; padding:10px 12px; border-radius:10px}
    .err{background:rgba(248,113,113,.08); border:1px solid rgba(248,113,113,.35); color:#7f1d1d; padding:10px 12px; border-radius:10px}
  </style>
</head>
<body>
  <div class="topbar">
    <div class="container nav">
      <div class="brand"><span class="dot"></span> BiletSim <small>Firma Paneli</small></div>
      <div style="display:flex; gap:10px; align-items:center">
        <a class="btn" href="/index.php">Ana Sayfa</a>
        <a class="btn" href="/coupons.php">Kupon Yönetimi</a>

        <a class="btn" href="/logout.php">Çıkış</a>
      </div>
    </div>
  </div>

  <div class="container" style="padding:24px 20px 40px">
    <?php if ($flash): ?>
      <div class="<?= $flash['type']==='ok' ? 'ok' : 'err' ?>" style="margin-bottom:14px"><?= safe($flash['text']) ?></div>
    <?php endif; ?>

    <div class="grid">
      <!-- SOL: Liste -->
      <div class="card">
        <h1>Seferlerim</h1>
        <p class="muted">Sadece kendi firmanıza ait seferleri görebilir ve yönetebilirsiniz.</p>

        <?php if (!$trips): ?>
          <p class="muted">Kayıt bulunamadı.</p>
        <?php else: ?>
          <div style="overflow:auto">
            <table>
              <thead>
                <tr>
                  <th>Kalkış</th>
                  <th>Varış</th>
                  <th>Kalkış Zamanı</th>
                  <th>Varış Zamanı</th>
                  <th>Fiyat</th>
                  <th>Kapasite</th>
                  <th>İşlem</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($trips as $t): ?>
                <tr>
                  <td><?= safe($t['departure_city']) ?></td>
                  <td><?= safe($t['destination_city']) ?></td>
                  <td><?= safe($t['departure_time']) ?></td>
                  <td><?= safe($t['arrival_time']) ?></td>
                  <td><?= safe($t['price']) ?> ₺</td>
                  <td><?= safe($t['capacity']) ?></td>
                  <td class="actions">
                    <a class="btn" href="/company_trips.php?edit=<?= safe($t['id']) ?>">Düzenle</a>
                    <form method="post" class="inline" onsubmit="return confirm('Sefer silinsin mi?');">
                      <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
                      <input type="hidden" name="do" value="delete">
                      <input type="hidden" name="id" value="<?= safe($t['id']) ?>">
                      <button class="btn">Sil</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <!-- Ekle/Düzenle formu -->
      <div class="card">
        <h1><?= $edit ? 'Seferi Düzenle' : 'Yeni Sefer Ekle' ?></h1>
        <form method="post">
          <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
          <input type="hidden" name="do" value="<?= $edit ? 'update' : 'create' ?>">
          <?php if ($edit): ?>
            <input type="hidden" name="id" value="<?= safe($edit['id']) ?>">
          <?php endif; ?>

          <label>Kalkış Şehri</label>
          <div class="input"><input name="departure_city" value="<?= safe($edit['departure_city'] ?? '') ?>" required></div>

          <label>Varış Şehri</label>
          <div class="input"><input name="destination_city" value="<?= safe($edit['destination_city'] ?? '') ?>" required></div>

          <label>Kalkış Tarih-Saat</label>
          <div class="input"><input type="datetime-local" name="departure_time" value="<?= $edit ? safe(date('Y-m-d\TH:i', strtotime($edit['departure_time']))) : '' ?>" required></div>

          <label>Varış Tarih-Saat</label>
          <div class="input"><input type="datetime-local" name="arrival_time" value="<?= $edit ? safe(date('Y-m-d\TH:i', strtotime($edit['arrival_time']))) : '' ?>" required></div>

          <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px">
            <div>
              <label>Fiyat (₺)</label>
              <div class="input"><input type="number" name="price" min="0" value="<?= safe($edit['price'] ?? '') ?>" required></div>
            </div>
            <div>
              <label>Kapasite</label>
              <div class="input"><input type="number" name="capacity" min="1" value="<?= safe($edit['capacity'] ?? '') ?>" required></div>
            </div>
          </div>

          <button class="btn btn-primary" style="margin-top:6px"><?= $edit ? 'Kaydı Güncelle' : 'Seferi Kaydet' ?></button>
          <?php if ($edit): ?>
            <a class="btn" href="/company_trips.php" style="margin-left:8px">Yeni Kayıt</a>
          <?php endif; ?>
        </form>
      </div>
    </div>
  </div>
</body>
</html>
