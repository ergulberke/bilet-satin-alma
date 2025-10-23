<?php
require __DIR__ . '/config.php';
require_guest();

$errors = [];
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Geçerli bir e-posta girin.';
    if ($password === '') $errors[] = 'Şifre zorunlu.';

    if (!$errors) {
        $stmt = pdo()->prepare("SELECT id, full_name, email, role, balance, company_id, password AS hash FROM user WHERE email = :email");
        $stmt->execute([':email' => strtolower($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $genericError = 'Kullanıcı adı veya parola hatalı.';

        if ($row && password_verify($password, $row['hash'])) {
            if (password_needs_rehash($row['hash'], PASSWORD_DEFAULT)) {
                $up = pdo()->prepare("UPDATE user SET password = :h WHERE id = :id");
                $up->execute([':h' => password_hash($password, PASSWORD_DEFAULT), ':id' => $row['id']]);
            }
            unset($row['hash']);
            $_SESSION['user'] = $row;
            session_regenerate_id(true);

            // Rol bazlı yönlendirme
            if ($row['role'] === 'admin') {
                header('Location: /admin.php');
                exit;
            } elseif ($row['role'] === 'company_admin') {
                header('Location: /company_trips.php');
                exit;
            } else {
                $next = $_GET['next'] ?? '/index.php';
                header('Location: ' . $next);
                exit;
            }
            

            $next = $_GET['next'] ?? '/index.php';
            header('Location: ' . $next);
            exit;
        } else {
            $errors[] = $genericError;
        }
    }
}
?>
<!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <title>Giriş Yap</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="stylesheet" href="/assets/css/theme.css">
</head>
<body>
  <div class="topbar">
    <div class="container nav">
      <div class="brand"><span class="dot"></span> BiletSim <small>otobüs bileti & kiralama</small></div>
      <div><a class="btn btn-ghost" href="/register.php">Kayıt Ol</a></div>
    </div>
  </div>

  <div class="container" style="max-width:820px">
    <section class="hero" style="grid-template-columns:1fr 1fr">
      <div>
        <h1>Tek tıkla yolculuğa başla.</h1>
        <p>Hesabına giriş yap, seferleri karşılaştır ve en uygun biletini kap.</p>
      </div>
      <div class="card">
        <h1>Giriş Yap</h1>
        <p class="muted">E-posta ve parolanı gir.</p>

        <?php if ($errors): ?>
          <div class="alert">
            <ul style="margin:0; padding-left:18px">
              <?php foreach ($errors as $e) echo "<li>".htmlspecialchars($e)."</li>"; ?>
            </ul>
          </div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
          <div>
            <label>E-posta</label>
            <div class="input">
              <input name="email" type="email" value="<?=htmlspecialchars($email)?>" required placeholder="ornek@site.com">
            </div>
          </div>

          <div>
            <label>Parola</label>
            <div class="input">
              <input id="pwd" name="password" type="password" required placeholder="•••••••">
              <span class="eye" onclick="togglePwd()">👁️</span>
            </div>
          </div>

          <button class="btn btn-primary" type="submit">Giriş Yap</button>
          <div class="switch">Hesabın yok mu? <a class="link" href="/register.php">Kayıt Ol</a></div>
        </form>
      </div>
    </section>
  </div>

  <script>
    function togglePwd(){ const el=document.getElementById('pwd'); el.type = el.type === 'password' ? 'text' : 'password'; }
  </script>
</body>
</html>
