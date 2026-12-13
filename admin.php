<?php
require_once __DIR__ . '/auth.php';
require_admin(false);
$pdo = get_pdo();
ensure_users_table($pdo);
sec_throttle_ensure($pdo);
$me0 = current_user();

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $role = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
        if ($username === '' || $password === '') {
            $message = 'İstifadəçi adı və şifrə boş ola bilməz.';
        } elseif (mb_strlen($password) < 6) {
            $message = 'Şifrə ən azı 6 simvol olmalıdır.';
        } else {
            $check = $pdo->prepare("SELECT id FROM users WHERE username=?");
            $check->execute([$username]);
            if ($check->fetch()) {
                $message = 'Bu istifadəçi adı artıq mövcuddur.';
            } else {
                $pdo->prepare("INSERT INTO users (id,username,passwordHash,role,blocked,createdAt) VALUES (?,?,?,?,0,?)")
                    ->execute([make_uuid(), $username, password_hash($password, PASSWORD_DEFAULT), $role, date('Y-m-d H:i:s')]);
                $message = 'İstifadəçi yaradıldı: ' . $username . '. Yeni istifadəçinin heç bir ekrana girişi yoxdur — "Səlahiyyətlər" ekranında hüquq və əhatəni təyin edin.';
                audit_event($pdo, 'USER_CREATE', 'İstifadəçi yaradıldı: ' . $username . ' (' . ($role === 'admin' ? 'admin' : 'istifadəçi') . ')',
                    ['entity' => 'users', 'entityLabel' => $username]);
            }
        }
    } elseif ($action === 'toggle_block') {
        $id = $_POST['id'] ?? '';
        $upd = $pdo->prepare("UPDATE users SET blocked = 1-blocked WHERE id=? AND username<>'admin'");
        $upd->execute([$id]);
        $message = 'Status yeniləndi.';
        if ($upd->rowCount() > 0) {
            $tu = $pdo->prepare("SELECT username, blocked FROM users WHERE id=?");
            $tu->execute([$id]);
            $trow = $tu->fetch();
            if ($trow) {
                $isBlocked = ((int) $trow['blocked'] === 1);
                audit_event($pdo, $isBlocked ? 'USER_BLOCK' : 'USER_UNBLOCK',
                    ($isBlocked ? 'İstifadəçi bloklandı: ' : 'İstifadəçi blokdan çıxarıldı: ') . $trow['username'],
                    ['entity' => 'users', 'entityId' => $id, 'entityLabel' => $trow['username']]);
            }
        }
    } elseif ($action === 'change_password') {
        $id = $_POST['id'] ?? '';
        $newPass = $_POST['new_password'] ?? '';
        if ($newPass === '') {
            $message = 'Yeni şifrə boş ola bilməz.';
        } elseif (mb_strlen($newPass) < 6) {
            $message = 'Şifrə ən azı 6 simvol olmalıdır.';
        } else {
            // sessVer+1: həmin istifadəçinin bütün açıq sessiyaları bitir (QAYDALAR 57)
            $pdo->prepare("UPDATE users SET passwordHash=?, sessVer=sessVer+1 WHERE id=?")->execute([password_hash($newPass, PASSWORD_DEFAULT), $id]);
            $message = 'Şifrə yeniləndi (istifadəçinin açıq sessiyaları bağlandı).';
            if ($id === ($me0['id'] ?? '')) {   // admin öz şifrəsini dəyişdi — bu sessiya qalsın
                $vs = $pdo->prepare("SELECT sessVer FROM users WHERE id=?"); $vs->execute([$id]);
                start_session_safe();
                if (session_status() === PHP_SESSION_ACTIVE) { @session_regenerate_id(true); $_SESSION['user']['sv'] = (int) $vs->fetchColumn(); session_write_close(); }
            }
            // Şifrənin özü və ya hash-i loga YAZILMIR, yalnız dəyişmə faktı
            $tu = $pdo->prepare("SELECT username FROM users WHERE id=?");
            $tu->execute([$id]);
            $tname = $tu->fetchColumn();
            if ($tname !== false) {
                audit_event($pdo, 'USER_PASSWORD', 'Şifrə dəyişdirildi: ' . $tname,
                    ['entity' => 'users', 'entityId' => $id, 'entityLabel' => $tname]);
            }
        }
    } elseif ($action === 'unlock_login') {   // giriş cəhdi limiti: bloku vaxtından əvvəl aç (QAYDALAR 57)
        $tu = $pdo->prepare("SELECT username FROM users WHERE id=?");
        $tu->execute([$_POST['id'] ?? '']);
        $tname = $tu->fetchColumn();
        if ($tname !== false) {
            sec_throttle_ensure($pdo);
            sec_throttle_clear($pdo, $tname);
            $message = 'Giriş bloku açıldı: ' . $tname . ' (IP üzrə blok varsa, o, vaxtı bitəndə açılır).';
            audit_event($pdo, 'USER_UNBLOCK', 'Giriş cəhdi bloku açıldı: ' . $tname, ['entity' => 'users', 'entityId' => $_POST['id'], 'entityLabel' => $tname]);
        }
    } elseif ($action === 'delete') {
        $id = $_POST['id'] ?? '';
        $tu = $pdo->prepare("SELECT username, role FROM users WHERE id=? AND username<>'admin'");
        $tu->execute([$id]);
        $trow = $tu->fetch();
        $pdo->prepare("DELETE FROM users WHERE id=? AND username<>'admin'")->execute([$id]);
        $message = 'İstifadəçi silindi.';
        if ($trow) {
            audit_event($pdo, 'USER_DELETE', 'İstifadəçi silindi: ' . $trow['username'] . ' (' . ($trow['role'] === 'admin' ? 'admin' : 'istifadəçi') . ')',
                ['entity' => 'users', 'entityId' => $id, 'entityLabel' => $trow['username']]);
        }
    }
}

$users = $pdo->query("SELECT * FROM users ORDER BY createdAt ASC")->fetchAll();
$me = current_user();
?>
<!DOCTYPE html>
<html lang="az">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin paneli</title>
<style>
  body{font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;background:#F5F2EA;margin:0;padding:28px;color:#241F17;}
  .topbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;max-width:800px;}
  .topbar a{color:#B8863B;text-decoration:none;font-size:13.5px;margin-right:14px;}
  h2{font-size:18px;margin:0 0 16px;}
  h3{font-size:14px;margin:0 0 14px;color:#7A7263;}
  .card{background:#fff;border-radius:10px;padding:20px 22px;margin-bottom:20px;max-width:800px;}
  table{width:100%;border-collapse:collapse;font-size:13.5px;}
  td,th{padding:9px 10px;border-bottom:1px solid #E3DDCB;text-align:left;}
  th{color:#7A7263;font-size:12px;font-weight:500;}
  input,select{padding:9px 10px;border:1px solid #E3DDCB;border-radius:7px;font-size:13.5px;box-sizing:border-box;}
  label{display:block;font-size:12px;color:#7A7263;margin-bottom:5px;}
  button{padding:9px 14px;background:#B8863B;color:#2A1D08;border:none;border-radius:7px;cursor:pointer;font-size:13px;font-weight:500;}
  button:hover{background:#8A6530;}
  .danger{background:transparent;color:#A9402F;border:1px solid #A9402F;}
  .danger:hover{background:#A9402F;color:#fff;}
  .ghost{background:transparent;color:#241F17;border:1px solid #E3DDCB;}
  .msg{background:#E4EEE7;color:#3E7856;padding:10px 12px;border-radius:7px;margin-bottom:18px;max-width:800px;font-size:13.5px;}
  .row-actions{display:flex;gap:6px;flex-wrap:wrap;align-items:center;}
  .pwform{display:flex;gap:6px;align-items:center;}
  .pwform input{width:120px;}
  .tag{padding:2px 9px;border-radius:12px;font-size:11.5px;}
  .tag-active{background:#E4EEE7;color:#3E7856;}
  .tag-blocked{background:#F5E4DF;color:#A9402F;}
</style>
</head>
<body>
  <div class="topbar">
    <div><a href="index.php">← Proqrama qayıt</a><a href="logout.php">Çıxış (<?= htmlspecialchars($me['username']) ?>)</a></div>
  </div>
  <h2>Admin paneli — İstifadəçilər</h2>
  <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>

  <div class="card">
    <h3>Yeni istifadəçi yarat</h3>
    <form method="post" style="display:flex;gap:12px;flex-wrap:wrap;align-items:end;">
      <input type="hidden" name="action" value="create">
      <div><label>İstifadəçi adı</label><input type="text" name="username" required></div>
      <div><label>Şifrə</label><input type="text" name="password" required></div>
      <div><label>Rol</label><select name="role"><option value="user">İstifadəçi</option><option value="admin">Admin</option></select></div>
      <button type="submit">Yarat</button>
    </form>
  </div>

  <div class="card">
    <table>
      <thead><tr><th>İstifadəçi adı</th><th>Rol</th><th>Status</th><th>Əməliyyat</th></tr></thead>
      <tbody>
      <?php foreach ($users as $u): ?>
        <tr>
          <td><?= htmlspecialchars($u['username']) ?></td>
          <td><?= $u['role'] === 'admin' ? 'Admin' : 'İstifadəçi' ?></td>
          <td><span class="tag <?= $u['blocked'] ? 'tag-blocked' : 'tag-active' ?>"><?= $u['blocked'] ? 'Bloklanıb' : 'Aktiv' ?></span>
            <?php $tw = sec_throttle_wait($pdo, $u['username'], ''); if ($tw > 0): ?>
              <div style="margin-top:4px;"><span class="tag tag-blocked" title="Çox sayda uğursuz giriş cəhdi">Giriş bloku: <?= (int) $tw ?> dəq.</span></div>
            <?php endif; ?></td>
          <td>
            <div class="row-actions">
              <?php if ($tw > 0): ?>
                <form method="post">
                  <input type="hidden" name="action" value="unlock_login">
                  <input type="hidden" name="id" value="<?= htmlspecialchars($u['id']) ?>">
                  <button type="submit" class="ghost">Giriş blokunu aç</button>
                </form>
              <?php endif; ?>
              <?php if ($u['username'] !== 'admin'): ?>
                <form method="post">
                  <input type="hidden" name="action" value="toggle_block">
                  <input type="hidden" name="id" value="<?= htmlspecialchars($u['id']) ?>">
                  <button type="submit" class="ghost"><?= $u['blocked'] ? 'Blokdan çıxar' : 'Blokla' ?></button>
                </form>
                <form method="post" onsubmit="return confirm('Bu istifadəçi silinsin?');">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= htmlspecialchars($u['id']) ?>">
                  <button type="submit" class="danger">Sil</button>
                </form>
              <?php endif; ?>
              <form method="post" class="pwform">
                <input type="hidden" name="action" value="change_password">
                <input type="hidden" name="id" value="<?= htmlspecialchars($u['id']) ?>">
                <input type="password" name="new_password" placeholder="yeni şifrə" autocomplete="new-password" minlength="6">
                <button type="submit" class="ghost">Şifrəni dəyiş</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<script>
document.querySelectorAll('form').forEach(f=>{
  f.addEventListener('submit', ()=>{
    const btn=f.querySelector('button[type="submit"]');
    if(btn){ btn.disabled=true; btn.dataset.orig=btn.textContent; btn.textContent='Gözləyin…'; }
  });
});
</script>
</body>
</html>
