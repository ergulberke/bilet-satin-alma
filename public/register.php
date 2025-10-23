<?php
require __DIR__ . '/config.php';
require_guest();

$errors = [];
$values = ['full_name' => '', 'email' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $values['full_name'] = trim($_POST['full_name'] ?? '');
    $values['email']     = trim($_POST['email'] ?? '');
    $password            = $_POST['password'] ?? '';
    $password2           = $_POST['password2'] ?? '';

    if ($values['full_name'] === '') $errors[] = 'Ad Soyad zorunlu.';
    if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Geçerli bir e-posta girin.';
    if (strlen($password) < 6) $errors[] = 'Şifre en az 6 karakter olmalı.';
    if ($password !== $password2) $errors[] = 'Şifreler eşleşmiyor.';

    if (!$errors) {
        $db = pdo();
        try {
            $db->beginTransaction();

            $sql = "INSERT INTO user (id, full_name, email, role, password, company_id)
                    VALUES (:id, :full_name, :email, 'user', :password, NULL)";
            $stmt = $db->prepare($sql);
            $stmt->execute([
                ':id'        => uuidv4(),
                ':full_name' => $values['full_name'],
                ':email'     => strtolower($values['email']),
                ':password'  => password_hash($password, PASSWORD_DEFAULT),
            ]);

            $sel = $db->prepare("SELECT id, full_name, email, role, balance, company_id FROM user WHERE email = :email");
            $sel->execute([':email' => strtolower($values['email'])]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);

            $db->commit();

            $_SESSION['user'] = $row;
            session_regenerate_id(true);

            header('Location: /index.php');
            exit;
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($e->getCode() === '23000') {
                $errors[] = 'Bu e-posta ile zaten bir hesap var.';
            } else {
                $errors[] = 'Kayıt sırasında bir hata oluştu: '.$e->getMessage();
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $errors[] = 'Beklenmeyen hata: '.$e->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <title>Kayıt Ol</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="stylesheet" href="/assets/css/theme.css">
</head>
<body>
  <div class="topbar">
    <div class="container nav">
      <div class="brand"><span class="dot"></span> BiletSim <small>otobüs bileti & kiralama</small></div>
      <div><a class="btn btn-ghost" href="/login.php">Giriş Yap</a></div>
    </div>
  </div>

  <div class="container" style="max-width:820px">
    <section class="hero" style="grid-template-columns:1fr 1fr">
      <div>
        <h1>Dakikalar içinde hesap oluştur.</h1>
        <p>Hızlı kayıt, güvenli şifreleme ve kampanyalara anında erişim.</p>
      </div>
      <div class="card">
        <h1>Kayıt Ol</h1>
        <p class="muted">Bilgilerini gir ve aramaya başla.</p>

        <?php if ($errors): ?>
          <div class="alert">
            <ul style="margin:0; padding-left:18px">
              <?php foreach ($errors as $e) echo "<li>".htmlspecialchars($e)."</li>"; ?>
            </ul>
          </div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
          <div>
            <label>Ad Soyad</label>
            <div class="input"><input name="full_name" value="<?=htmlspecialchars($values['full_name'])?>" required></div>
          </div>

          <div>
            <label>E-posta</label>
            <div class="input"><input name="email" type="email" value="<?=htmlspecialchars($values['email'])?>" required placeholder="ornek@site.com"></div>
          </div>

          <div>
            <label>Şifre</label>
            <div class="input">
              <input id="p1" name="password" type="password" required minlength="6" placeholder="en az 6 karakter">
              <span class="eye" onclick="toggle('p1')">👁️</span>
            </div>
          </div>

          <div>
            <label>Şifre (Tekrar)</label>
            <div class="input">
              <input id="p2" name="password2" type="password" required minlength="6" placeholder="tekrar">
              <span class="eye" onclick="toggle('p2')">👁️</span>
            </div>
          </div>

          <button class="btn btn-primary" type="submit">Kayıt Ol</button>
          <div class="switch">Zaten hesabın var mı? <a class="link" href="/login.php">Giriş Yap</a></div>
        </form>
      </div>
    </section>
  </div>

  <script>
    function toggle(id){ const el=document.getElementById(id); el.type = el.type === 'password' ? 'text' : 'password'; }
  </script>
</body>
</html>
