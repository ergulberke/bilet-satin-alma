<?php
require __DIR__ . '/config.php';

if (session_status() === PHP_SESSION_NONE) { session_start(); }

$db = pdo();
$id = $_GET['id'] ?? '';
if ($id === '') { http_response_code(404); echo "Sefer bulunamadı."; exit; }

//Sefer bilgisi
$st = $db->prepare("SELECT t.*, bc.name AS company_name
                    FROM trips t
                    LEFT JOIN bus_company bc ON bc.id = t.company_id
                    WHERE t.id = :id");
$st->execute([':id'=>$id]);
$trip = $st->fetch(PDO::FETCH_ASSOC);
if (!$trip) { http_response_code(404); echo "Sefer bulunamadı."; exit; }

// Dolu koltuklar
$st2 = $db->prepare("SELECT seat_number FROM booked_seats WHERE trip_id = :id");
$st2->execute([':id'=>$id]);
$booked = array_column($st2->fetchAll(PDO::FETCH_ASSOC), 'seat_number');

$capacity = (int)$trip['capacity'];
if ($capacity <= 0) $capacity = 40; // güvenlik

// CSRF
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }
function safe($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Satın alma mesajları
$flash = $_GET['msg'] ?? null;
?>
<!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <title>Sefer Detayı</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="stylesheet" href="/assets/css/theme.css">
  <style>
    .seat-grid{display:grid;grid-template-columns:repeat(4,60px);gap:10px}
    .seat{display:inline-block;padding:10px 0;border:1px solid var(--border);text-align:center;border-radius:8px;cursor:pointer}
    .seat input{display:none}
    .seat.disabled{opacity:.4;cursor:not-allowed;background:rgba(0,0,0,.03)}
    .seat.selected{outline:2px solid}
  </style>
  <script>
    // checkbox seçilince görsel vurgu
    document.addEventListener('change', e=>{
      if(e.target.matches('.seat input[type=checkbox]')){
        e.target.parentElement.classList.toggle('selected', e.target.checked);
      }
    });
  </script>
</head>
<body>
  <div class="topbar">
    <div class="container nav">
      <div class="brand"><span class="dot"></span> BiletSim</div>
      <div style="display:flex; gap:10px; align-items:center">
        <a class="btn" href="/index.php">Ana Sayfa</a>
        <?php if (is_logged_in()): ?>
          <a class="btn" href="/tickets.php">Biletlerim</a>
          <a class="btn btn-ghost" href="/logout.php">Çıkış</a>
        <?php else: ?>
          <a class="btn btn-primary" href="/login.php?next=<?= urlencode($_SERVER['REQUEST_URI']) ?>">Giriş Yap</a>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="container" style="padding:24px 20px 40px">
    <?php if ($flash): ?>
      <div class="alert"><?= safe($flash) ?></div>
    <?php endif; ?>

    <div class="card">
      <h1><?= safe($trip['departure_city']) ?> → <?= safe($trip['destination_city']) ?></h1>
      <p class="muted">
        Firma: <?= safe($trip['company_name'] ?? '—') ?> ·
        Kalkış: <?= date('d.m.Y H:i', strtotime($trip['departure_time'])) ?> ·
        Varış: <?= date('d.m.Y H:i', strtotime($trip['arrival_time'])) ?> ·
        Fiyat: <strong><?= (int)$trip['price'] ?> ₺</strong> (koltuk başı)
      </p>
    </div>

    <div class="card">
      <h2>Koltuk Seçimi</h2>
      <p class="muted">Dolu koltuklar pasif gösterilir.</p>

      <form method="post" action="/buy.php">
        <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
        <input type="hidden" name="trip_id" value="<?= safe($trip['id']) ?>">

        <div class="seat-grid">
          <?php for ($i=1; $i<=$capacity; $i++): 
            $taken = in_array($i, $booked, true);
          ?>
            <label class="seat <?= $taken ? 'disabled' : '' ?>">
              <input type="checkbox" name="seats[]" value="<?= $i ?>" <?= $taken ? 'disabled' : '' ?>>
              <?= $i ?>
            </label>
          <?php endfor; ?>
        </div>

        <div style="margin-top:12px; display:flex; gap:10px; align-items:center">
          <?php if (!is_logged_in()): ?>
            <!-- Ziyaretçi: satın almaya tıklarsa login'e yönlendir -->
            <a class="btn btn-primary" href="/login.php?next=<?= urlencode('/trip_detail.php?id='.$trip['id']) ?>">Bilet Al</a>
            <span class="muted">Satın almak için giriş yapmalısınız.</span>
          <?php else: ?>
            <label for="coupon_code">Kupon Kodu (opsiyonel)</label>
<input type="text" id="coupon_code" name="coupon_code" placeholder="ORNEK15" autocomplete="off">

            <button class="btn btn-primary" type="submit">Bilet Al</button>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>
</body>
</html>
