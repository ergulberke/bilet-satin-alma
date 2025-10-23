<?php
// ticket_print.php — Bilet PDF/Çıktı görünümü (tarayıcıdan PDF'ye yazdır)
require __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_login();

$me = current_user(true);
if (!$me) { header('Location:/login.php?next=' . urlencode($_SERVER['REQUEST_URI'])); exit; }

function safe($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// İngilizce bilet durumlarını Türkçeye çevir
function tr_status($status) {
  switch ($status) {
    case 'purchased': return 'Satın Alındı';
    case 'refunded':  return 'İptal / İade Edildi';
    case 'cancelled': return 'İptal Edildi';
    default:          return ucfirst($status);
  }
}


$ticketId = $_GET['id'] ?? '';
if ($ticketId === '') { http_response_code(404); echo 'Bilet bulunamadı.'; exit; }

$db = pdo();

// Bilet + sefer + firma + koltuklar + kullanıcı bilgileri
$st = $db->prepare("
  SELECT tk.*, 
         t.departure_city, t.destination_city, t.departure_time, t.arrival_time, t.price, t.company_id,
         bc.name AS company_name,
         u.full_name, u.email
  FROM tickets tk
  JOIN trips t       ON t.id = tk.trip_id
  LEFT JOIN bus_company bc ON bc.id = t.company_id
  JOIN user u        ON u.id = tk.user_id
  WHERE tk.id = :id AND tk.user_id = :uid
");
$st->execute([':id'=>$ticketId, ':uid'=>$me['id']]);
$tk = $st->fetch(PDO::FETCH_ASSOC);
if (!$tk) { http_response_code(404); echo 'Bilet bulunamadı.'; exit; }

// koltuklar
$st2 = $db->prepare("SELECT seat_number FROM booked_seats WHERE ticket_id = :tid ORDER BY seat_number ASC");
$st2->execute([':tid'=>$ticketId]);
$seats = array_column($st2->fetchAll(PDO::FETCH_ASSOC), 'seat_number');

?>
<!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<title>Bilet #<?= safe($ticketId) ?> — Çıktı</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/assets/css/theme.css">
<style>
  /* Yazdırma düzeni */
  .sheet { max-width: 820px; margin: 24px auto; background: #fff; border:1px solid var(--border); border-radius:12px; padding:24px }
  .header { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; }
  .brand { font-weight:800; font-size:20px }
  .meta  { color: var(--muted); font-size: 13px }
  .grid2 { display:grid; grid-template-columns:1fr 1fr; gap:12px }
  .section { margin-top:16px }
  .label { font-size:12px; color:var(--muted); margin-bottom:3px }
  .value { font-weight:600 }
  .muted  { color: var(--muted) }
  .badge  { display:inline-block; padding:4px 8px; border:1px solid var(--border); border-radius:8px }
  .actions{ display:flex; gap:10px; margin:10px 0 0 }
  @media print {
    .no-print{ display:none !important; }
    .sheet   { border:none; border-radius:0; margin:0; }
    body { background:#fff; }
  }
</style>
<script>
  // Sayfa açıldığında otomatik yazdır
  window.addEventListener('load', function(){
    setTimeout(function(){ window.print(); }, 200);
  });
</script>
</head>
<body>
  <div class="sheet">
    <div class="header">
      <div>
        <div class="brand"><span class="dot"></span> BiletSim</div>
        <div class="meta">Bilet No: <strong><?= safe($tk['id']) ?></strong></div>
        <div class="meta">Durum: <strong><?= tr_status($tk['status']) ?></strong></div>
      </div>
      <div class="no-print actions">
        <a class="btn" href="/tickets.php">Biletlerime Dön</a>
        <button class="btn btn-primary" onclick="window.print()">PDF İndir</button>
      </div>
    </div>

    <div class="section">
      <h2>Sefer Bilgileri</h2>
      <div class="grid2">
        <div>
          <div class="label">Kalkış</div>
          <div class="value"><?= safe($tk['departure_city']) ?></div>
          <div class="muted"><?= date('d.m.Y H:i', strtotime($tk['departure_time'])) ?></div>
        </div>
        <div>
          <div class="label">Varış</div>
          <div class="value"><?= safe($tk['destination_city']) ?></div>
          <div class="muted"><?= !empty($tk['arrival_time']) ? date('d.m.Y H:i', strtotime($tk['arrival_time'])) : '—' ?></div>
        </div>
      </div>
      <div style="margin-top:8px" class="muted">
        Firma: <strong><?= safe($tk['company_name'] ?? '—') ?></strong>
      </div>
    </div>

    <div class="section">
      <h2>Yolcu / Hesap</h2>
      <div class="grid2">
        <div>
          <div class="label">Ad Soyad</div>
          <div class="value"><?= safe($tk['full_name'] ?? '') ?></div>
        </div>
        <div>
          <div class="label">E-posta</div>
          <div class="value"><?= safe($tk['email'] ?? '') ?></div>
        </div>
      </div>
    </div>

    <div class="section">
      <h2>Bilet Özeti</h2>
      <div class="grid2">
        <div>
          <div class="label">Satın Alma Tarihi</div>
          <div class="value"><?= date('d.m.Y H:i', strtotime($tk['created_at'])) ?></div>
        </div>
        <div>
          <div class="label">Koltuk(lar)</div>
          <div class="value"><?= $seats ? implode(', ', $seats) : '—' ?></div>
        </div>
        <div>
          <div class="label">Birim Fiyat</div>
          <div class="value"><?= number_format((float)$tk['price'], 2, ',', '.') ?> ₺</div>
        </div>
        <div>
          <div class="label">Ödenen Toplam</div>
          <div class="value"><?= number_format((float)$tk['total_price'], 2, ',', '.') ?> ₺</div>
        </div>
        <div>
          <div class="label">İptal Durumu</div>
          <div class="value">
            <?php if ($tk['status']==='refunded'): ?>
              <span class="badge">İPTAL / İADE EDİLDİ</span>
            <?php else: ?>
              <span class="badge">AKTİF</span>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <p class="muted" style="margin-top:10px">Not: İptal işlemi kalkışa 1 saatten az kala yapılamaz.</p>
    </div>

    <div class="section no-print" style="text-align:right">
      <button class="btn btn-primary" onclick="window.print()">PDF İndir</button>
    </div>
  </div>
</body>
</html>
