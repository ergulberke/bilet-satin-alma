<?php
// index.php
require_once __DIR__ . '/config.php';

if (session_status() === PHP_SESSION_NONE) {
  session_start();
}

$db = pdo();

//yardımcılar
function tr_norm($s){
  $s = trim((string)$s);
  $map = ['İ'=>'I','I'=>'I','ı'=>'i','Ş'=>'S','ş'=>'s','Ğ'=>'G','ğ'=>'g','Ü'=>'U','ü'=>'u','Ö'=>'O','ö'=>'o','Ç'=>'C','ç'=>'c'];
  $s = strtr($s, $map);
  if (function_exists('mb_strtolower')) return mb_strtolower($s, 'UTF-8');
  return strtolower($s);
}
function sql_tr_norm($col){
  $expr = $col;
  $pairs = [
    ["'İ'","'I'"], ["'I'","'I'"], ["'ı'","'i'"],
    ["'Ş'","'S'"], ["'ş'","'s'"],
    ["'Ğ'","'G'"], ["'ğ'","'g'"],
    ["'Ü'","'U'"], ["'ü'","'u'"],
    ["'Ö'","'O'"], ["'ö'","'o'"],
    ["'Ç'","'C'"], ["'ç'","'c'"]
  ];
  foreach ($pairs as $p) { $expr = "REPLACE($expr, {$p[0]}, {$p[1]})"; }
  return "LOWER($expr)";
}
function fuzzy_like($q){
  $q = preg_replace('/\s+/u', '', tr_norm($q));
  if ($q === '') return '%';
  $chars = preg_split('//u', $q, -1, PREG_SPLIT_NO_EMPTY);
  return '%' . implode('%', $chars) . '%';
}






// Sefer arama filtreleri 
$filters = [
  'origin'      => isset($_GET['origin']) ? trim($_GET['origin']) : '',
  'destination' => isset($_GET['destination']) ? trim($_GET['destination']) : '',
  'date'        => isset($_GET['date']) ? trim($_GET['date']) : '', // YYYY-MM-DD
];

$where = ["1=1"];
$params = [];

// Kalkış
if ($filters['origin'] !== '') {
  $where[] = "(" . sql_tr_norm("t.departure_city") . " LIKE :origin_norm
              OR " . sql_tr_norm("t.departure_city") . " LIKE :origin_fuzzy)";
  $params[':origin_norm']  = '%' . tr_norm($filters['origin']) . '%';
  $params[':origin_fuzzy'] = fuzzy_like($filters['origin']);
}

// Varış
if ($filters['destination'] !== '') {
  $where[] = "(" . sql_tr_norm("t.destination_city") . " LIKE :dest_norm
              OR " . sql_tr_norm("t.destination_city") . " LIKE :dest_fuzzy)";
  $params[':dest_norm']  = '%' . tr_norm($filters['destination']) . '%';
  $params[':dest_fuzzy'] = fuzzy_like($filters['destination']);
}

//Tarih (opsiyonel)
if ($filters['date'] !== '') {
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['date'])) {
    $where[] = "DATE(t.departure_time, 'localtime') = :d";
    $params[':d'] = $filters['date'];
  }
} else {
  // Tarih yoksa yaklaşan seferler
  $where[] = "t.departure_time >= datetime('now','localtime')";
}






// -Liste sorgusu
$sql = "
  SELECT
    t.id,
    t.departure_city,
    t.destination_city,
    t.departure_time,
    t.arrival_time,
    t.price,
    bc.name AS company_name
  FROM trips t
  LEFT JOIN bus_company bc ON bc.id = t.company_id
  WHERE " . implode(' AND ', $where) . "
  ORDER BY t.departure_time ASC
  LIMIT 50
";

$trips = [];
try {
  $stmt = $db->prepare($sql);
  $stmt->execute($params);
  $trips = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
  $searchError = "Seferler listelenirken bir sorun oluştu";
}

//Güncel bakiye
$currentBalance = null;
if (is_logged_in()) {
  $u = current_user(true);
  if ($u && !empty($u['id'])) {
    $stb = $db->prepare("SELECT balance FROM user WHERE id = :id");
    $stb->execute([':id'=>$u['id']]);
    $currentBalance = (int)$stb->fetchColumn();
  }
}
?>
<!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <title>Otobüs Bileti — Ana Sayfa</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="stylesheet" href="/assets/css/theme.css">
</head>
<body>

  <!-- Üst bar -->
   
  <div class="topbar">
    <div class="container" style="display:flex; justify-content:space-between; align-items:center">
      <a class="brand" href="/">BiletSim</a>
      <nav style="display:flex; gap:10px; align-items:center">
        <a class="btn btn-primary" href="/index.php#seferler">Seferler</a>

<?php if (is_logged_in()): ?>
  <?php
    $u    = function_exists('current_user') ? current_user() : null;
    $role = $u['role'] ?? ($_SESSION['role'] ?? null);
  ?>

  <a class="btn btn-primary" href="/tickets.php">Biletlerim</a>

  <?php if ($role === 'admin'): ?>
    <a class="btn btn-primary" href="/admin.php">Yönetim Paneli</a>
  <?php elseif ($role === 'company_admin'): ?>
    <a class="btn btn-primary" href="/company_trips.php">Firma Paneli</a>
  <?php endif; ?>

  <a class="btn btn-ghost" href="/logout.php">Çıkış</a>
<?php else: ?>
  <a class="btn btn-primary" href="/login.php?next=<?= urlencode($_SERVER['REQUEST_URI']) ?>">Giriş Yap</a>
<?php endif; ?>

      </nav>
    </div>
  </div>

  <div class="container" style="padding-top:32px; padding-bottom:40px">


    <?php if (!is_logged_in()): ?>
      <section class="hero">
        <div>
          <h1>En uygun fiyata otobüs biletini al.</h1>
          <p class="muted">Türkiye’nin dört bir yanına güvenli, hızlı ve şeffaf şekilde sefer bul. Kolay ödeme ve esnek iptal tek yerde.</p>
          <div class="cta" style="display:flex; gap:10px; margin-top:8px">
            <a class="btn btn-primary" href="#seferler">Sefer Ara</a>
            <a class="btn btn-ghost" href="/register.php">Kayıt Ol</a>
          </div>
          <p class="muted" style="margin-top:8px">Hesabın yoksa 1 dakikada oluşturabilirsin.</p>
        </div>
        <div class="card" aria-hidden="true">
          <h1 style="font-size:18px; margin-bottom:8px">Neden BiletSim?</h1>
          <ul style="margin:0; padding-left:18px; line-height:1.7; color:var(--muted)">
            <li>Şeffaf fiyat, gizli ücret yok</li>
            <li>Geniş firma ve sefer ağı</li>
            <li>Kupon ve kampanya desteği</li>
          </ul>
        </div>
      </section>
    <?php else: ?>
      <div class="card" style="margin-top:24px">
        <h1>Hoş geldin 👋</h1>
        <p class="muted">Sefer arama ve bilet işlemlerini buradan yönetebilirsin.</p>
        <div style="display:flex; gap:10px; margin-top:10px; align-items:center">
          <a class="btn btn-primary" href="#seferler">Sefer Ara</a>
          <a class="btn btn-ghost" href="/tickets.php">Biletlerim</a>
          <?php if ($currentBalance !== null): ?>
            <span class="badge">Cüzdan: <strong><?= number_format($currentBalance, 0, ',', '.') ?> ₺</strong></span>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <!-- Sefer Arama + Liste -->
    <section id="seferler" class="container" style="padding:0; margin-top:24px">
      <div class="hero" style="min-height:auto">
        <div>
          <h1>Sefer Ara</h1>
          <p class="muted">Kalkış/varış ve tarih girerek uygun seferleri listeleyin. Ziyaretçiler de detayları görebilir.</p>

          <form method="get" class="card" style="max-width:560px">
            <label>Kalkış</label>
            <div class="input"><input type="text" name="origin" placeholder="Örn. İstanbul" value="<?= htmlspecialchars($filters['origin']) ?>"></div>

            <label>Varış</label>
            <div class="input"><input type="text" name="destination" placeholder="Örn. Ankara" value="<?= htmlspecialchars($filters['destination']) ?>"></div>

            <label>Tarih</label>
            <div class="input"><input type="date" name="date" value="<?= htmlspecialchars($filters['date']) ?>"></div>

            <div style="display:flex; gap:10px; margin-top:6px">
              <button class="btn btn-primary" type="submit">Seferleri Listele</button>
              <a class="btn btn-ghost" href="/index.php#seferler">Sıfırla</a>
            </div>
          </form>
        </div>

        <div>
          <div class="card">
            <h1>Seferler</h1>

            <?php if (isset($searchError)): ?>
              <p class="muted"><?= $searchError ?></p>

            <?php elseif (!$trips): ?>
              <p class="muted">Seçtiğin filtrelerle sefer bulunamadı.</p>

            <?php else: ?>
              <div style="display:grid; gap:12px">
                <?php foreach ($trips as $t): ?>
                  <div class="card" style="padding:16px">
                    <div style="display:flex; justify-content:space-between; gap:12px; align-items:baseline; flex-wrap:wrap">
                      <div>
                        <div style="font-weight:700">
                          <?= htmlspecialchars($t['departure_city']) ?> → <?= htmlspecialchars($t['destination_city']) ?>
                        </div>
                        <div class="muted">
                          Firma: <?= htmlspecialchars($t['company_name'] ?? '—') ?> ·
                          Kalkış: <?= date('d.m.Y H:i', strtotime($t['departure_time'])) ?>
                          <?php if (!empty($t['arrival_time'])): ?> · Varış: <?= date('d.m.Y H:i', strtotime($t['arrival_time'])) ?><?php endif; ?>
                        </div>
                      </div>
                      <div style="text-align:right">
                        <div style="font-weight:800"><?= number_format((float)$t['price'], 2, ',', '.') ?> ₺</div>
                        <a class="btn btn-primary" href="/trip_detail.php?id=<?= urlencode($t['id']) ?>">Bilet Al</a>
                      </div>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>

          </div>
        </div>
      </div>
    </section>

  </div>
</body>
</html>
