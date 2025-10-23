<?php
// admin.php
require_once __DIR__ . '/config.php';

//Yetki kontrolü 
require_login();
$me = current_user(true); // ROLÜ TAZELE
if (!$me || ($me['role'] ?? null) !== 'admin') {
  http_response_code(403);
  echo "<!doctype html><meta charset='utf-8'><link rel='stylesheet' href='/assets/css/theme.css'>
        <div class='container' style='padding:24px'><div class='card'><h1>Erişim Reddedildi</h1>
        <p class='muted'>Bu sayfa yalnızca <strong>Admin</strong> rolü için erişilebilir.</p>
        <p><a class='btn' href='/index.php'>Ana sayfa</a></p></div></div>";
  exit;
}

//CSRF
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
function csrf_ok(): bool { return isset($_POST['_csrf']) && hash_equals($_SESSION['csrf'], $_POST['_csrf']); }

//DB
$db = pdo();
function post($k, $d=null){ return isset($_POST[$k]) ? trim($_POST[$k]) : $d; }
function safe($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$tab = isset($_GET['tab']) && in_array($_GET['tab'], ['companies','company_admins'], true) ? $_GET['tab'] : 'companies';
$flash = null;

//POST İşlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!csrf_ok()) {
    $flash = ['type'=>'error','msg'=>'Geçersiz oturum anahtarı.'];
  } else {
    try {
      $db->beginTransaction();
      $do = post('do','');

      //FİRMALAR
      if ($do === 'company_create') {
        $id = uuidv4();
        $name = post('name');
        $logo = post('logo_path');
        if ($name === '') throw new Exception('Firma adı zorunlu.');
        $st = $db->prepare("INSERT INTO bus_company(id,name,logo_path) VALUES(?,?,?)");
        $st->execute([$id, $name, $logo ?: null]);
        $flash = ['type'=>'ok','msg'=>'Firma oluşturuldu.'];
        $tab = 'companies';

      } elseif ($do === 'company_update') {
        $id   = post('id');
        $name = post('name');
        $logo = post('logo_path');
        if ($id === '' || $name === '') throw new Exception('Firma ID/Adı zorunlu.');
        $st = $db->prepare("UPDATE bus_company SET name=?, logo_path=? WHERE id=?");
        $st->execute([$name, $logo ?: null, $id]);
        $flash = ['type'=>'ok','msg'=>'Firma güncellendi.'];
        $tab = 'companies';

      } elseif ($do === 'company_delete') {
        $id = post('id');
        if ($id === '') throw new Exception('Firma ID eksik.');
        $st = $db->prepare("DELETE FROM bus_company WHERE id=?");
        $st->execute([$id]);
        $flash = ['type'=>'ok','msg'=>'Firma silindi.'];
        $tab = 'companies';

      //FİRMA ADMİNLERİ
      } elseif ($do === 'admin_create') {
        $full  = post('full_name');
        $email = strtolower(post('email'));
        $pass  = post('password');
        $cid   = post('company_id') ?: null;
        if ($email === '' || $pass === '') throw new Exception('E-posta ve şifre zorunlu.');
        $id = uuidv4();
        $hash = password_hash($pass, PASSWORD_DEFAULT);
        $st = $db->prepare("INSERT INTO user(id, full_name, email, role, password, company_id) VALUES(?,?,?,?,?,?)");
        $st->execute([$id, $full ?: null, $email, 'company_admin', $hash, $cid]);
        $flash = ['type'=>'ok','msg'=>'Firma admini oluşturuldu.'];
        $tab = 'company_admins';

      } elseif ($do === 'admin_assign_company') {
        $uid = post('id');
        $cid = post('company_id') ?: null;
        if ($uid === '') throw new Exception('Kullanıcı ID eksik.');
        $st = $db->prepare("UPDATE user SET company_id=? WHERE id=? AND role='company_admin'");
        $st->execute([$cid, $uid]);
        // aktif oturumun kullanıcısıysa güncelle
        refresh_session_if_affected($uid);
        $flash = ['type'=>'ok','msg'=>'Atama güncellendi.'];
        $tab = 'company_admins';

      } elseif ($do === 'admin_promote_existing') {
        $uid = post('id');
        $cid = post('company_id') ?: null;
        if ($uid === '') throw new Exception('Kullanıcı ID eksik.');
        $st = $db->prepare("UPDATE user SET role='company_admin', company_id=? WHERE id=?");
        $st->execute([$cid, $uid]);
        refresh_session_if_affected($uid);
        $flash = ['type'=>'ok','msg'=>'Kullanıcı firma admini olarak atandı.'];
        $tab = 'company_admins';

      } elseif ($do === 'admin_delete') {
        $uid = post('id');
        if ($uid === '') throw new Exception('Kullanıcı ID eksik.');
        $st = $db->prepare("DELETE FROM user WHERE id=? AND role='company_admin'");
        $st->execute([$uid]);
        if (is_logged_in() && $_SESSION['user']['id'] === $uid) {
          // kendini sildiyse oturumu düşür
          unset($_SESSION['user']);
        }
        $flash = ['type'=>'ok','msg'=>'Firma admini silindi.'];
        $tab = 'company_admins';
      }

      $db->commit();
    } catch (Throwable $e) {
      if ($db->inTransaction()) $db->rollBack();
      $flash = ['type'=>'error','msg'=>'İşlem başarısız: '.safe($e->getMessage())];
    }
  }
}

// ---- Listeler ----
$companies = $db->query("
  SELECT bc.id, bc.name, bc.logo_path, bc.created_at,
         (SELECT COUNT(*) FROM user u WHERE u.role='company_admin' AND u.company_id=bc.id) AS admin_count
  FROM bus_company bc
  ORDER BY bc.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

$companyAdmins = $db->query("
  SELECT u.id, u.full_name, u.email, u.company_id, u.created_at, bc.name AS company_name
  FROM user u
  LEFT JOIN bus_company bc ON bc.id = u.company_id
  WHERE u.role='company_admin'
  ORDER BY u.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

$regularUsers = $db->query("
  SELECT id, full_name, email FROM user WHERE role='user' ORDER BY created_at DESC LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <title>Admin Paneli</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="stylesheet" href="/assets/css/theme.css">
  <style>
    .tabs { display:flex; gap:8px; margin-bottom:12px; flex-wrap:wrap }
    .tab { padding:8px 12px; border-radius:8px; text-decoration:none; border:1px solid var(--border,#e3e3e3) }
    .tab.active { background: var(--card-bg,#fff); box-shadow: var(--shadow,0 1px 2px rgba(0,0,0,.06)); }
    form.inline { display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap }
    .muted-sm { color:var(--muted); font-size:12px }
    .table { width:100%; border-collapse: collapse }
    .table th, .table td { padding:8px 10px; border-bottom:1px solid var(--border,#eee) }
  </style>
</head>
<body>
  <div class="container" style="padding:24px">
    <div class="card">
      <div style="display:flex; justify-content:space-between; align-items:center">
        <h1>Admin Paneli</h1>
        <div>
          <a class="btn btn-primary" href="/index.php">Ana Sayfa</a>
          <a class="btn btn-primary" href="/coupons.php">Kupon Yönetimi</a>
          <a class="btn" href="/logout.php">Çıkış</a>
        </div>
      </div>
      <p class="muted">Firmalar ve firma adminleri yönetimi.</p>
    </div>

    <?php if (!empty($flash)): ?>
      <div class="card" style="border-left:4px solid <?= $flash['type']==='ok' ? '#2ecc71' : '#e74c3c' ?>;">
        <strong><?= $flash['type']==='ok' ? 'Başarılı' : 'Hata' ?>:</strong> <?= safe($flash['msg']) ?>
      </div>
    <?php endif; ?>

    <div class="tabs">
      <a class="btn btn-primary <?= $tab==='companies'?'active':'' ?>" href="?tab=companies">Firmalar</a>
      <a class="btn btn-primary <?= $tab==='company_admins'?'active':'' ?>" href="?tab=company_admins">Firma Adminleri</a>
    </div>

    <?php if ($tab==='companies'): ?>
      <div class="card">
        <h1>Firmalar</h1>
        <?php if (!$companies): ?>
          <p class="muted">Henüz firma yok.</p>
        <?php else: ?>
          <div style="overflow:auto">
            <table class="table">
              <thead><tr><th>Ad</th><th>Logo</th><th>Admin Sayısı</th><th>Oluşturulma</th><th style="width:280px">İşlemler</th></tr></thead>
              <tbody>
              <?php foreach ($companies as $c): ?>
                <tr>
                  <td><strong><?= safe($c['name']) ?></strong><div class="muted-sm"><?= safe($c['id']) ?></div></td>
                  <td><?= $c['logo_path'] ? '<img src="'.safe($c['logo_path']).'" alt="" style="height:28px">' : '—' ?></td>
                  <td><?= (int)$c['admin_count'] ?></td>
                  <td class="muted-sm"><?= safe($c['created_at']) ?></td>
                  <td>
                    <form method="post" class="inline">
                      <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
                      <input type="hidden" name="do" value="company_update">
                      <input type="hidden" name="id" value="<?= safe($c['id']) ?>">
                      <div class="input"><input name="name" value="<?= safe($c['name']) ?>" placeholder="Firma adı"></div>
                      <div class="input"><input name="logo_path" value="<?= safe($c['logo_path']) ?>" placeholder="Logo path"></div>
                      <button class="btn">Güncelle</button>
                    </form>
                    <form method="post" class="inline" onsubmit="return confirm('Firmayı silmek istiyor musunuz?');">
                      <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
                      <input type="hidden" name="do" value="company_delete">
                      <input type="hidden" name="id" value="<?= safe($c['id']) ?>">
                      <button class="btn btn-ghost">Sil</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <div class="card" style="margin-top:12px">
        <h1>Yeni Firma Ekle</h1>
        <form method="post" style="max-width:640px">
          <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
          <input type="hidden" name="do" value="company_create">
          <label>Firma Adı *</label>
          <div class="input"><input name="name" placeholder="Örn. AyYıldız Turizm"></div>
          <label>Logo Yolu (opsiyonel)</label>
          <div class="input"><input name="logo_path" placeholder="/logos/ayyildiz.png"></div>
          <button class="btn btn-primary" type="submit">Ekle</button>
        </form>
      </div>

    <?php else: ?>
      <div class="card">
        <h1>Firma Adminleri</h1>
        <?php if (!$companyAdmins): ?>
          <p class="muted">Henüz firma admini yok.</p>
        <?php else: ?>
          <div style="overflow:auto">
            <table class="table">
              <thead><tr><th>Ad Soyad</th><th>E-posta</th><th>Firma</th><th>Oluşturulma</th><th style="width:380px">İşlemler</th></tr></thead>
              <tbody>
              <?php foreach ($companyAdmins as $u): ?>
                <tr>
                  <td><strong><?= safe($u['full_name'] ?: '—') ?></strong><div class="muted-sm"><?= safe($u['id']) ?></div></td>
                  <td><?= safe($u['email']) ?></td>
                  <td><?= safe($u['company_name'] ?: '—') ?></td>
                  <td class="muted-sm"><?= safe($u['created_at']) ?></td>
                  <td>
                    <form method="post" class="inline">
                      <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
                      <input type="hidden" name="do" value="admin_assign_company">
                      <input type="hidden" name="id" value="<?= safe($u['id']) ?>">
                      <div class="input">
                        <select name="company_id">
                          <option value="">— Firma Seç —</option>
                          <?php foreach ($companies as $c): ?>
                            <option value="<?= safe($c['id']) ?>" <?= $u['company_id']===$c['id']?'selected':'' ?>>
                              <?= safe($c['name']) ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <button class="btn">Kaydet</button>
                    </form>
                    <form method="post" class="inline" onsubmit="return confirm('Bu firma admini silinsin mi?');">
                      <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
                      <input type="hidden" name="do" value="admin_delete">
                      <input type="hidden" name="id" value="<?= safe($u['id']) ?>">
                      <button class="btn btn-ghost">Sil</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <div class="card" style="margin-top:12px">
        <h1>Yeni Firma Admini Oluştur</h1>
        <form method="post" style="max-width:720px">
          <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
          <input type="hidden" name="do" value="admin_create">
          <label>Ad Soyad</label>
          <div class="input"><input name="full_name" placeholder="Örn. Deniz Yılmaz"></div>
          <label>E-posta *</label>
          <div class="input"><input name="email" type="email" placeholder="ornek@firma.com" required></div>
          <label>Şifre *</label>
          <div class="input"><input name="password" type="password" placeholder="••••••••" required></div>
          <label>Firma (opsiyonel)</label>
          <div class="input">
            <select name="company_id">
              <option value="">— Firma Seç —</option>
              <?php foreach ($companies as $c): ?>
                <option value="<?= safe($c['id']) ?>"><?= safe($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <button class="btn btn-primary">Oluştur</button>
        </form>
      </div>

      <div class="card" style="margin-top:12px">
        <h1>Mevcut Kullanıcıyı Terfi Ettir</h1>
        <p class="muted">Var olan bir kullanıcıyı <strong>Firma Admini</strong> yapabilir ve firmaya atayabilirsiniz.</p>
        <form method="post" class="inline">
          <input type="hidden" name="_csrf" value="<?= safe($_SESSION['csrf']) ?>">
          <input type="hidden" name="do" value="admin_promote_existing">
          <div class="input">
            <select name="id" required>
              <option value="">— Kullanıcı Seç —</option>
              <?php foreach ($regularUsers as $ru): ?>
                <option value="<?= safe($ru['id']) ?>"><?= safe(($ru['full_name'] ?: '—').' — '.$ru['email']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="input">
            <select name="company_id">
              <option value="">— Firma Seç —</option>
              <?php foreach ($companies as $c): ?>
                <option value="<?= safe($c['id']) ?>"><?= safe($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <button class="btn">Terfi Ettir</button>
        </form>
      </div>
    <?php endif; ?>

  </div>
</body>
</html>
