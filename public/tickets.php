<?php
require __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_login();

$me = current_user(true);
if (!$me) { header('Location:/login.php?next=/tickets.php'); exit; }

$db = pdo();
function safe($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// İngilizce bilet durumlarını Türkçeye çevir
function tr_status($status) {
  switch ($status) {
    case 'purchased': return 'Satın Alındı';
    case 'refunded':  return 'İptal / İade Edildi';
    case 'cancelled': return 'İptal Edildi';
    default:          return ucfirst($status); // bilinmiyorsa olduğu gibi
  }
}

if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }

$flash = $_GET['msg'] ?? null;

   // İPTAL (>= 1 saat kuralı)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_ticket'])) {
  if (!hash_equals($_SESSION['csrf'], $_POST['_csrf'] ?? '')) {
    $flash = 'Güvenlik doğrulaması başarısız.';
  } else {
    $ticketId = $_POST['ticket_id'] ?? '';
    try {
      // diff_sec: kalkışa kaç saniye var? (yerel saate göre)
      $st = $db->prepare("
        SELECT tk.*, t.departure_time,
               CAST(strftime('%s', t.departure_time) - strftime('%s','now','localtime') AS INTEGER) AS diff_sec
        FROM tickets tk
        JOIN trips t ON t.id = tk.trip_id
        WHERE tk.id = :id AND tk.user_id = :uid
      ");
      $st->execute([':id'=>$ticketId, ':uid'=>$me['id']]);
      $tk = $st->fetch(PDO::FETCH_ASSOC);
      if (!$tk) throw new RuntimeException('Bilet bulunamadı.');
      if ($tk['status'] !== 'purchased') throw new RuntimeException('Bu bilet iptal edilemez.');

      if ((int)$tk['diff_sec'] < 3600) {
        throw new RuntimeException('Kalkışa 1 saatten az kaldığı için iptal edilemez.');
      }

      $db->beginTransaction();

      // Koltukları boşalt
      $del = $db->prepare("DELETE FROM booked_seats WHERE ticket_id = :tid");
      $del->execute([':tid'=>$ticketId]);

      // Bilet durumunu güncelle
      $upTk = $db->prepare("UPDATE tickets SET status = 'refunded' WHERE id = :id");
      $upTk->execute([':id'=>$ticketId]);

      // Ücreti iade
      $upUser = $db->prepare("UPDATE user SET balance = balance + :p WHERE id = :uid");
      $upUser->execute([':p'=>$tk['total_price'], ':uid'=>$me['id']]);

      $db->commit();
      header('Location: /tickets.php?msg=' . urlencode('Bilet iptal edildi ve ücret iade edildi.'));
      exit;

    } catch (Throwable $e) {
      if ($db->inTransaction()) $db->rollBack();
      $flash = $e->getMessage();
    }
  }
}

/*  BİLETLERİ LİSTELE                diff_sec: butonu sakla/göster */

$st = $db->prepare("
  SELECT tk.*, 
         t.departure_city, t.destination_city, t.departure_time, t.arrival_time, t.price,
         bc.name AS company_name,
         CAST(strftime('%s', t.departure_time) - strftime('%s','now','localtime') AS INTEGER) AS diff_sec
  FROM tickets tk
  JOIN trips t    ON t.id = tk.trip_id
  LEFT JOIN bus_company bc ON bc.id = t.company_id
  WHERE tk.user_id = :uid
  ORDER BY tk.created_at DESC
");
$st->execute([':uid'=>$me['id']]);
$tickets = $st->fetchAll(PDO::FETCH_ASSOC);

// Bilet -> koltuklar
$seatsByTicket = [];
if ($tickets) {
  $ids = array_column($tickets, 'id');
  $in = implode(',', array_fill(0, count($ids), '?'));
  $st2 = $db->prepare("SELECT ticket_id, seat_number FROM booked_seats WHERE ticket_id IN ($in) ORDER BY seat_number ASC");
  $st2->execute($ids);
  foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $seatsByTicket[$r['ticket_id']][] = $r['seat_number'];
  }
}

// Güncel bakiye
$stb = $db->prepare("SELECT balance FROM user WHERE id = :id");
$stb->execute([':id'=>$me['id']]);
$balance = (int)$stb->fetchColumn();
?>
<!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <title>Biletlerim</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="stylesheet" href="/assets/css/theme.css">
</head>
<body>
  <div class="topbar">
    <div class="container nav">
      <div class="brand"><span class="dot"></span> BiletSim</div>
      <div style="display:flex; gap:10px">
        <a class="btn" href="/index.php">Ana Sayfa</a>
        <a class="btn btn-ghost" href="/logout.php">Çıkış</a>
      </div>
    </div>
  </div>

  <div class="container" style="padding:24px 20px 40px">
    <?php if ($flash): ?><div class="alert"><?= safe($flash) ?></div><?php endif; ?>

    <div class="card" style="margin-bottom:16px">
      <h1>Hesabım</h1>
      <p class="muted">Güncel bakiye: <strong><?= number_format($balance, 0, ',', '.') ?> ₺</strong></p>
    </div>

    <div class="card">
      <h2>Biletlerim</h2>
      <?php if (!$tickets): ?>
        <p class="muted">Henüz biletiniz yok.</p>
      <?php else: ?>
        <div style="display:grid; gap:12px">
          <?php foreach ($tickets as $tk): 
            $seats = $seatsByTicket[$tk['id']] ?? [];
            $canCancel = ($tk['status']==='purchased') && ((int)$tk['diff_sec'] >= 3600);
          ?>
            <div class="card" style="padding:14px">
              <div style="display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap">
                <div>
                  <div style="font-weight:700">
                    <?= safe($tk['departure_city']) ?> → <?= safe($tk['destination_city']) ?>
                    (<?= safe($tk['company_name'] ?? '—') ?>)
                  </div>
                  <div class="muted">
                    Kalkış: <?= date('d.m.Y H:i', strtotime($tk['departure_time'])) ?>
                    <?php if (!empty($tk['arrival_time'])): ?> · Varış: <?= date('d.m.Y H:i', strtotime($tk['arrival_time'])) ?><?php endif; ?>
                    · Koltuk(lar): <?= $seats ? implode(', ',$seats) : '—' ?>
                    · Durum: <strong><?= tr_status($tk['status']) ?></strong>
                  </div>
                </div>
                    <div style="text-align:right">
                      <div style="font-weight:800"><?= number_format((float)$tk['total_price'], 2, ',', '.') ?> ₺</div>
                                        
                      <!-- PDF indir butonu -->
                      <a class="btn" href="/ticket_print.php?id=<?= urlencode($tk['id']) ?>" target="_blank">PDF İndir</a>
                                        
                      <?php if ($canCancel): ?>
                        <form method="post" style="display:inline" onsubmit="return confirm('Bu bileti iptal etmek istediğinize emin misiniz?');">
                          <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
                          <input type="hidden" name="ticket_id" value="<?= safe($tk['id']) ?>">
                          <button class="btn" name="cancel_ticket" value="1">Bileti İptal Et</button>
                        </form>
                      <?php endif; ?>
                    </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</body>
</html>
