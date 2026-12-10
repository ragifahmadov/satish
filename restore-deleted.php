<?php
// Silinmiş qeydin bərpası (yalnız admin; QAYDALAR 48): satıcı, təhsilatçı, kurator səhvən silinibsə — Dəyişiklik logundakı DELETE
// yazısından EYNİ ID ilə yenidən yaradılır. Müqavilələr, təyinat tarixçəsi, ödənişlər, hesabatlar, istifadəçi bağlantıları ID ilə
// saxlandığı üçün öz-özünə yenidən bağlanır. Eyni ID artıq varsa bərpa olunmur. Bərpa loga RESTORE kimi yazılır (eyni tranzaksiya).
require_once __DIR__ . '/auth.php';
require_admin(false);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
header('Content-Type: text/html; charset=utf-8');

$pdo = get_pdo();
$h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
const RD_TABLES = ['salespeople' => 'Satıcı', 'collectors' => 'Təhsilatçı', 'curators' => 'Kurator'];

// İstinadlar (bərpadan sonra yenidən bağlanacaqlar)
function rd_refs($pdo, $t, $id) {
    $q = function ($sql, $p) use ($pdo) { try { $st = $pdo->prepare($sql); $st->execute($p); return (int) $st->fetchColumn(); } catch (Throwable $e) { return 0; } };
    $like = '%' . $id . '%';
    if ($t === 'collectors') return array_filter([
        'müqavilə (hazırkı və ya keçmiş təyinat)' => $q("SELECT COUNT(*) FROM contracts WHERE currentCollectorId = ? OR tehsilatciTeyinatlari LIKE ?", [$id, $like]),
        'ödəniş' => $q("SELECT COUNT(*) FROM payments WHERE collectorId = ?", [$id]),
        'təhsilatçı hesabatı' => $q("SELECT COUNT(*) FROM collector_reports WHERE collectorId = ?", [$id]),
        'istifadəçi (bağlı təhsilatçı)' => $q("SELECT COUNT(*) FROM users WHERE collectorId = ?", [$id])]);
    if ($t === 'salespeople') return array_filter([
        'müqavilə' => $q("SELECT COUNT(*) FROM contracts WHERE salespersonId = ?", [$id]),
        'sahə satışı' => $q("SELECT COUNT(*) FROM field_sales WHERE salespersonId = ?", [$id]),
        'istifadəçi (bağlı satıcı)' => $q("SELECT COUNT(*) FROM users WHERE salespersonId = ?", [$id])]);
    return array_filter(['müqavilə (hazırkı və ya keçmiş təyinat)' => $q("SELECT COUNT(*) FROM contracts WHERE currentCuratorId = ? OR kuratorTeyinatlari LIKE ?", [$id, $like])]);
}
// Silinmiş və hələ bərpa olunmamış qeydlər (hər ID üçün son DELETE yazısı)
function rd_candidates($pdo) {
    $st = $pdo->query("SELECT id, createdAt, username, entity, entityId, entityLabel, changes FROM audit_log
        WHERE action = 'DELETE' AND entity IN ('salespeople', 'collectors', 'curators') AND entityId IS NOT NULL ORDER BY id DESC LIMIT 500");
    $out = []; $seen = [];
    foreach ($st->fetchAll() as $r) {
        $k = $r['entity'] . ':' . $r['entityId'];
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $ex = $pdo->prepare("SELECT 1 FROM `{$r['entity']}` WHERE id = ?"); $ex->execute([$r['entityId']]);
        if ($ex->fetchColumn()) continue;   // artıq var (bərpa olunub və ya heç silinməyib)
        $out[] = $r;
    }
    return $out;
}
function rd_fields($changes) {
    $f = [];
    foreach ((array) json_decode((string) $changes, true) as $c) { if (is_array($c) && isset($c['f'])) $f[(string) $c['f']] = (string) ($c['o'] ?? ''); }
    return $f;
}

$msg = ''; $err = '';
if (($_POST['action'] ?? '') === 'restore') {
    $lid = (int) ($_POST['logId'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM audit_log WHERE id = ? AND action = 'DELETE'"); $st->execute([$lid]);
    $log = $st->fetch();
    if (!$log || !isset(RD_TABLES[$log['entity']]) || !preg_match('/^[0-9a-fA-F-]{36}$/', (string) $log['entityId'])) { $err = 'Log yazısı tapılmadı və ya bərpa olunan növ deyil.'; }
    else {
        $t = $log['entity']; $id = (string) $log['entityId'];
        $ex = $pdo->prepare("SELECT 1 FROM `$t` WHERE id = ?"); $ex->execute([$id]);
        if ($ex->fetchColumn()) { $err = 'Bu ID ilə qeyd artıq var — bərpa lazım deyil.'; }
        else {
            $f = rd_fields($log['changes']);
            $cr = $pdo->prepare("SELECT createdAt FROM audit_log WHERE action = 'CREATE' AND entity = ? AND entityId = ? ORDER BY id ASC LIMIT 1"); $cr->execute([$t, $id]);
            $created = $cr->fetchColumn();
            $row = ['id' => $id, 'createdAt' => $created ? (string) $created : date('Y-m-d H:i:s')];
            foreach ($SCHEMA[$t] as [$name, $type]) $row[$name] = cast_in($f[$name] ?? '', $type);
            $pdo->beginTransaction();
            try {
                $cols = array_keys($row);
                $pdo->prepare("INSERT INTO `$t` (" . implode(', ', array_map(function ($c) { return "`$c`"; }, $cols)) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")
                    ->execute(array_values($row));
                $sel = $pdo->prepare("SELECT * FROM `$t` WHERE id = ?"); $sel->execute([$id]);
                $out = row_out($sel->fetch(), $SCHEMA[$t]);
                $refs = rd_refs($pdo, $t, $id);
                $refTxt = $refs ? implode(', ', array_map(function ($k, $v) { return $v . ' ' . $k; }, array_keys($refs), $refs)) : 'istinad yoxdur';
                audit_insert($pdo, ['action' => 'RESTORE', 'entity' => $t, 'entityId' => $id, 'entityLabel' => audit_full_name($out),
                    'summary' => RD_TABLES[$t] . ' bərpa olundu (logdan, eyni ID): ' . audit_full_name($out) . ' — ' . $refTxt,
                    'changes' => array_merge(audit_snapshot($pdo, $t, $SCHEMA[$t], $out, true), [['l' => 'Silinmə logu', 'n' => '#' . $lid . ', ' . $log['createdAt'] . ' UTC, ' . $log['username']]])]);
                $pdo->commit();
                $msg = RD_TABLES[$t] . ' «' . audit_full_name($out) . '» bərpa olundu. Yenidən bağlananlar: ' . $refTxt . '. Əsas səhifəni yeniləyin (F5).';
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $err = 'Bərpa olunmadı: ' . $e->getMessage(); }
        }
    }
}
$cands = rd_candidates($pdo);
$baku = function ($u) { try { return (new DateTime($u, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Baku'))->format('d.m.Y H:i'); } catch (Throwable $e) { return (string) $u; } };
?><!DOCTYPE html>
<html lang="az"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Silinmiş qeydin bərpası</title>
<style>
body{font-family:system-ui,Arial,sans-serif;background:#F5F2EA;margin:0;padding:28px;color:#241F17;}
h2{margin:0 0 6px;} .muted{color:#7A7263;font-size:13px;} a{color:#B8863B;}
table{border-collapse:collapse;background:#fff;border-radius:8px;overflow:hidden;width:100%;max-width:1200px;margin-top:16px;}
th,td{padding:9px 12px;border-bottom:1px solid #E3DDCB;font-size:13.5px;text-align:left;vertical-align:top;} th{background:#FBF8F1;font-size:12px;color:#7A7263;}
.ok{background:#E4EEE7;color:#3E7856;padding:12px 14px;border-radius:8px;margin:14px 0;max-width:1170px;}
.err{background:#F5E4DF;color:#A9402F;padding:12px 14px;border-radius:8px;margin:14px 0;max-width:1170px;}
button{background:#B8863B;color:#2A1D08;border:none;border-radius:8px;padding:8px 14px;font-weight:700;cursor:pointer;font-family:inherit;}
</style></head><body>
<p><a href="index.php">← Proqrama qayıt</a></p>
<h2>Silinmiş qeydin bərpası</h2>
<div class="muted">Səhvən silinmiş satıcı, təhsilatçı və kurator Dəyişiklik logundan <b>eyni ID ilə</b> bərpa olunur — müqavilələr, ödənişlər, hesabatlar və istifadəçi bağlantıları öz-özünə yenidən bağlanır. Bərpa loga yazılır.</div>
<?php if ($msg): ?><div class="ok" id="rd-msg"><?= $h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="err" id="rd-err"><?= $h($err) ?></div><?php endif; ?>
<table id="rd-table"><thead><tr><th>Növ</th><th>Ad</th><th>Silinib</th><th>Silən</th><th>Bərpadan sonra yenidən bağlanacaq</th><th></th></tr></thead><tbody>
<?php if (!$cands): ?><tr><td colspan="6" class="muted" style="padding:24px;">Bərpa olunacaq silinmiş qeyd yoxdur.</td></tr><?php endif; ?>
<?php foreach ($cands as $c): $f = rd_fields($c['changes']); $refs = rd_refs($pdo, $c['entity'], $c['entityId']); ?>
<tr data-log="<?= (int) $c['id'] ?>"><td><?= $h(RD_TABLES[$c['entity']]) ?></td>
  <td><b><?= $h(trim(($f['soyad'] ?? '') . ' ' . ($f['ad'] ?? '') . ' ' . ($f['ataAdi'] ?? '')) ?: $c['entityLabel']) ?></b><?= ($f['kod'] ?? '') !== '' ? ' <span class="muted">(' . $h($f['kod']) . ')</span>' : '' ?>
    <div class="muted"><?= $h(implode(' · ', array_filter([$f['elaqeNomre1'] ?? '', $f['finKod'] ?? '']))) ?></div></td>
  <td><?= $h($baku($c['createdAt'])) ?></td><td><?= $h($c['username']) ?></td>
  <td><?= $refs ? $h(implode(', ', array_map(function ($k, $v) { return $v . ' ' . $k; }, array_keys($refs), $refs))) : '<span class="muted">istinad yoxdur</span>' ?></td>
  <td><form method="post" onsubmit="return confirm('Bərpa olunsun?');"><input type="hidden" name="action" value="restore"><input type="hidden" name="logId" value="<?= (int) $c['id'] ?>"><button type="submit">Bərpa et</button></form></td></tr>
<?php endforeach; ?>
</tbody></table>
</body></html>
