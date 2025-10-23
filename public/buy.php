<?php
// buy.php — çoklu koltuk (seats[]) + kupon, sağlam kullanıcı çözümü
require __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }
$db = pdo();

// --- yardımcı: oturumdaki kullanıcıyı güvenle çöz ---
function resolve_current_user(PDO $db): array {
    // 1) muhtemel session anahtarları
    $candidates = [];
    if (isset($_SESSION['user_id']))              $candidates[] = ['id'=>$_SESSION['user_id']];
    if (isset($_SESSION['id']))                  $candidates[] = ['id'=>$_SESSION['id']];
    if (isset($_SESSION['user']['id']))          $candidates[] = ['id'=>$_SESSION['user']['id']];
    if (isset($_SESSION['email']))               $candidates[] = ['email'=>$_SESSION['email']];
    if (isset($_SESSION['user_email']))          $candidates[] = ['email'=>$_SESSION['user_email']];
    if (isset($_SESSION['user']['email']))       $candidates[] = ['email'=>$_SESSION['user']['email']];

    // 2) önce ID ile dene
    foreach ($candidates as $c) {
        if (!empty($c['id'])) {
            $st = $db->prepare('SELECT id, full_name, email, balance, role FROM "user" WHERE id = ?');
            $st->execute([$c['id']]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;
        }
    }
    // 3) sonra email ile dene
    foreach ($candidates as $c) {
        if (!empty($c['email'])) {
            $st = $db->prepare('SELECT id, full_name, email, balance, role FROM "user" WHERE email = ?');
            $st->execute([$c['email']]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                // gelecek işlemler için id’yi oturuma koy (uyum için)
                $_SESSION['user_id'] = $row['id'];
                return $row;
            }
        }
    }
    return []; // bulunamadı
}

// --- yalnız POST ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405); echo 'Yalnızca POST desteklenir.'; exit;
}

// --- login kontrolü ---
if (!function_exists('is_logged_in') || !is_logged_in()) {
    header('Location: /login.php?next=' . urlencode('/tickets.php')); exit;
}

// --- CSRF ---
$csrf = $_POST['_csrf'] ?? '';
if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
    header('Location: /index.php?msg=' . urlencode('Oturum doğrulaması başarısız.')); exit;
}

// --- giriş yapan kullanıcıyı çöz ---
$user = resolve_current_user($db);
if (!$user) {
    header('Location: /login.php?next=' . urlencode('/tickets.php') . '&msg=' . urlencode('Oturum süresi doldu. Tekrar giriş yapın.'));
    exit;
}
$userId = $user['id'];

// --- form alanları ---
$tripId     = $_POST['trip_id']   ?? '';
$seats      = $_POST['seats']     ?? [];
$couponCode = trim($_POST['coupon_code'] ?? '');

if ($tripId === '' || !is_array($seats) || count($seats) === 0) {
    header('Location: /trip_detail.php?id=' . urlencode($tripId) . '&msg=' . urlencode('Lütfen en az bir koltuk seçin.')); exit;
}
$seats = array_values(array_unique(array_map('intval', $seats)));
$seatCount = count($seats);

// --- sefer bilgisi ---
$st = $db->prepare('
    SELECT t.*, bc.name AS company_name
    FROM trips t
    LEFT JOIN bus_company bc ON bc.id = t.company_id
    WHERE t.id = :id
');
$st->execute([':id'=>$tripId]);
$trip = $st->fetch(PDO::FETCH_ASSOC);
if (!$trip) { header('Location: /index.php?msg=' . urlencode('Sefer bulunamadı.')); exit; }

$basePrice = max(0, (int)$trip['price']);

// --- koltuk doluluk kontrolü ---
$inQ  = implode(',', array_fill(0, $seatCount, '?'));
$args = array_merge([$tripId], $seats);
$chk  = $db->prepare("SELECT seat_number FROM booked_seats WHERE trip_id = ? AND seat_number IN ($inQ)");
$chk->execute($args);
$already = $chk->fetchAll(PDO::FETCH_COLUMN, 0);
if ($already) {
    $takenStr = implode(', ', $already);
    header('Location: /trip_detail.php?id=' . urlencode($tripId) . '&msg=' . urlencode("Şu koltuklar dolu: $takenStr")); exit;
}

// --- kupon (opsiyonel) ---
$discountAmount = 0; $appliedCouponId = null;
if ($couponCode !== '') {
    $c = $db->prepare("
        SELECT * FROM coupons
          WHERE code = :code COLLATE NOCASE
            AND datetime(expire_date) >= datetime('now')
            AND (company_id IS NULL OR company_id = :cid)
            AND usage_limit > 0
        LIMIT 1
    ");
    $c->execute([':code'=>$couponCode, ':cid'=>$trip['company_id']]);
    $coupon = $c->fetch(PDO::FETCH_ASSOC);
    if (!$coupon) {
        header('Location: /trip_detail.php?id=' . urlencode($tripId) . '&msg=' . urlencode('Kupon geçersiz / süresi dolmuş veya bu firma için geçerli değil.')); exit;
    }
    $rate = max(0, min(100, (float)$coupon['discount']));
    $totalBefore    = $basePrice * $seatCount;
    $discountAmount = (int) floor($totalBefore * ($rate / 100.0));
    $appliedCouponId = $coupon['id'];
}

// --- toplam tutar ---
$totalBefore = $basePrice * $seatCount;
$finalPrice  = max(0, $totalBefore - $discountAmount);

// --- bakiye ---
$balCol = $db->prepare('SELECT balance FROM "user" WHERE id = ?');
$balCol->execute([$userId]);
$balVal = $balCol->fetchColumn();
if ($balVal === false) {
    header('Location: /login.php?next=' . urlencode('/tickets.php') . '&msg=' . urlencode('Kullanıcı bulunamadı. Tekrar giriş yapın.')); exit;
}
$balance = (int)$balVal;

if ($balance < $finalPrice) {
    header('Location: /trip_detail.php?id=' . urlencode($tripId) . '&msg=' . urlencode('Bakiye yetersiz.')); exit;
}

// --- işlem ---
try {
    $db->beginTransaction();

    if ($appliedCouponId) {
        $u1 = $db->prepare("UPDATE coupons SET usage_limit = usage_limit - 1 WHERE id = ? AND usage_limit > 0");
        $u1->execute([$appliedCouponId]);
        if ($u1->rowCount() !== 1) { throw new Exception('Kupon kullanım limiti tükendi.'); }
    }

    $ticketId = bin2hex(random_bytes(16));
    $insT = $db->prepare("INSERT INTO tickets (id, trip_id, user_id, status, total_price) VALUES (?, ?, ?, 'purchased', ?)");
    $insT->execute([$ticketId, $tripId, $userId, $finalPrice]);

    $insB = $db->prepare("INSERT INTO booked_seats (id, ticket_id, trip_id, seat_number) VALUES (?, ?, ?, ?)");
    foreach ($seats as $s) {
        $insB->execute([bin2hex(random_bytes(16)), $ticketId, $tripId, (int)$s]);
    }

    $updBal = $db->prepare('UPDATE "user" SET balance = balance - ? WHERE id = ?');
    $updBal->execute([$finalPrice, $userId]);

    if ($appliedCouponId) {
        $uc = $db->prepare("INSERT INTO user_coupons (id, coupon_id, user_id, ticket_id) VALUES (?, ?, ?, ?)");
        $uc->execute([bin2hex(random_bytes(16)), $appliedCouponId, $userId, $ticketId]);
    }

    $db->commit();
    header('Location: /tickets.php?success=1'); exit;
} catch (Throwable $e) {
    $db->rollBack();
    header('Location: /trip_detail.php?id=' . urlencode($tripId) . '&msg=' . urlencode('Satın alma başarısız: ' . $e->getMessage())); exit;
}
