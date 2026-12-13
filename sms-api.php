<?php
// SMS şablonları, qadağalar və təkrar göndərmə (QAYDALAR.md 42; qaydalar sms.php-də).
//   GET  sms-api.php?op=status                     — provayder qurulubmu (dəyərlər göstərilmir) — şablon/qadağa/hesabat hüququ ilə
//   GET  sms-api.php?op=templates                  — şablonlar (ekran «SMS şablonları» → Baxış)
//   POST sms-api.php?op=template-save {id?, nov, ad, metn, aktiv}   — Dəyişiklik
//   POST sms-api.php?op=template-delete {id}                      — Silmə
//   GET  sms-api.php?op=bans                       — qadağalar (ekran «SMS qadağaları» → Baxış)
//   POST sms-api.php?op=ban-save {id?, scope, targetId, tPayment, tOverdue, tAds, tSale, qeyd} — Dəyişiklik
//   POST sms-api.php?op=ban-delete {id}                           — Dəyişiklik
//   POST sms-api.php?op=resend {id}                — uğursuz SMS-i yenidən göndər (hesabat «SMS-lər» → Baxış + «Uğursuz SMS-i yenidən göndərmək»)
// Hər yazı loga əsas işlə EYNİ tranzaksiyada (audit_insert).
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(function ($num, $str, $file, $line) { throw new ErrorException($str, 0, $num, $file, $line); });
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(['error' => function_exists('sec_public_error') ? sec_public_error($e) : 'Server xətası.']);   // detal yalnız server loguna/admin-ə (QAYDALAR 57)
    exit;
});

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_login(true);
$ctx = current_user();
$pdo = get_pdo();
sms_ensure($pdo);

$op = (string) ($_GET['op'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
function sa_out($d) { echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function sa_need($pdo, $ctx, $screen, $level, $what) {
    if (!authz_can($ctx, $screen, $level)) {
        audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: SMS — ' . $what, ['entity' => 'sms']);
        fail(403, 'Bu əməliyyat üçün icazəniz yoxdur.');
    }
}
function sa_bool($v) { return !empty($v) && $v !== '0' && $v !== 'false' ? 1 : 0; }
function sa_tpl_out($r) { return ['id' => $r['id'], 'nov' => $r['nov'], 'ad' => $r['ad'], 'metn' => $r['metn'], 'aktiv' => (int) $r['aktiv'] === 1, 'updatedAt' => (string) ($r['updatedAt'] ?? $r['createdAt'])]; }
function sa_ban_label($pdo, $b) {
    if ($b['scope'] === 'all') return 'Ümumi';
    $t = $b['scope'] === 'customer' ? 'customers' : 'collectors';
    $st = $pdo->prepare("SELECT soyad, ad, ataAdi FROM `$t` WHERE id = ?"); $st->execute([(string) $b['targetId']]);
    $r = $st->fetch();
    return ($b['scope'] === 'customer' ? 'Müştəri: ' : 'Təhsilatçı: ') . ($r ? audit_full_name($r) : '(silinib)');
}
function sa_types_text($b) {
    $o = [];
    foreach (['tPayment' => 'Ödəniş', 'tOverdue' => 'Gecikmə', 'tAds' => 'Reklam', 'tSale' => 'Satış'] as $k => $l) { if ((int) ($b[$k] ?? 0) === 1) $o[] = $l; }
    return implode(', ', $o);
}

if ($method === 'GET' && $op === 'status') {
    if (!authz_can($ctx, 'sms-templates', 1) && !authz_can($ctx, 'sms-bans', 1) && !authz_can($ctx, 'report-sms', 1)) sa_need($pdo, $ctx, 'sms-templates', 1, 'status');
    $c = sms_config();
    sa_out(['configured' => $c['ok'], 'types' => SMS_TYPES, 'vars' => SMS_VARS, 'saleVars' => SMS_SALE_VARS, 'otpVars' => SMS_OTP_VARS, 'maxLen' => SMS_MAX_LEN]);
}
if ($method === 'GET' && $op === 'templates') {
    sa_need($pdo, $ctx, 'sms-templates', 1, 'şablonlar');
    $rows = $pdo->query("SELECT * FROM sms_templates ORDER BY nov, ad")->fetchAll();
    sa_out(['rows' => array_map('sa_tpl_out', $rows), 'configured' => sms_config()['ok']]);
}
if ($method === 'GET' && $op === 'bans') {
    sa_need($pdo, $ctx, 'sms-bans', 1, 'qadağalar');
    $out = [];
    foreach ($pdo->query("SELECT * FROM sms_bans ORDER BY createdAt")->fetchAll() as $b) {
        $out[] = ['id' => $b['id'], 'scope' => $b['scope'], 'targetId' => (string) ($b['targetId'] ?? ''), 'label' => sa_ban_label($pdo, $b),
            'tPayment' => (int) $b['tPayment'] === 1, 'tOverdue' => (int) $b['tOverdue'] === 1, 'tAds' => (int) $b['tAds'] === 1, 'tSale' => (int) ($b['tSale'] ?? 0) === 1,
            'qeyd' => (string) ($b['qeyd'] ?? ''), 'createdBy' => (string) ($b['createdBy'] ?? ''), 'createdAt' => (string) $b['createdAt']];
    }
    sa_out(['rows' => $out]);
}

if ($method !== 'POST') fail(400, 'Naməlum əməliyyat');
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) $body = [];
$now = gmdate('Y-m-d H:i:s');

if ($op === 'template-save') {
    sa_need($pdo, $ctx, 'sms-templates', 2, 'şablon yazmaq');
    $nov = (string) ($body['nov'] ?? '');
    if (!isset(SMS_TYPES[$nov])) fail(400, 'Şablonun növü düzgün deyil.');
    $ad = trim((string) ($body['ad'] ?? ''));
    if ($ad === '' || mb_strlen($ad) > 100) fail(400, 'Şablonun adı boş ola bilməz (ən çox 100 simvol).');
    $metn = trim((string) ($body['metn'] ?? ''));
    if ($metn === '') fail(400, 'Mətn boş ola bilməz.');
    $unk = sms_unknown_vars($metn, $nov);
    if ($unk) fail(400, 'Naməlum dəyişən: {' . implode('}, {', $unk) . '}. İcazə verilənlər: {' . implode('}, {', sms_type_vars($nov)) . '}.');
    if ($nov === 'otp' && strpos($metn, '{kod}') === false) fail(400, 'OTP şablonunda {kod} dəyişəni MƏCBURİDİR.');
    if (strlen(sms_translit($metn)) > SMS_MAX_LEN) fail(400, 'Mətn çox uzundur (latın hərfləri ilə ' . strlen(sms_translit($metn)) . ' > ' . SMS_MAX_LEN . ' simvol).');
    $aktiv = sa_bool($body['aktiv'] ?? 1);
    $id = (string) ($body['id'] ?? '');
    $old = null;
    if ($id !== '') {
        $st = $pdo->prepare("SELECT * FROM sms_templates WHERE id = ?"); $st->execute([$id]); $old = $st->fetch();
        if (!$old) fail(404, 'Şablon tapılmadı.');
        if ($old['nov'] !== $nov) fail(400, 'Şablonun növü dəyişdirilə bilməz.');
    }
    $dup = $pdo->prepare("SELECT ad FROM sms_templates WHERE nov = ? AND id <> ?"); $dup->execute([$nov, $id]);   // böyük/kiçik hərf fərqsiz (Azərbaycan hərfləri də)
    foreach ($dup->fetchAll(PDO::FETCH_COLUMN) as $x) { if (mb_strtolower($x) === mb_strtolower($ad)) fail(400, '«' . $ad . '» adlı şablon artıq var.'); }
    $pdo->beginTransaction();
    try {
        $off = [];
        if (in_array($nov, ['payment', 'sale', 'otp'], true) && $aktiv) {   // ödəniş, satış və OTP üçün yalnız BİR aktiv şablon
            $o = $pdo->prepare("SELECT id, ad FROM sms_templates WHERE nov = ? AND aktiv = 1 AND id <> ?"); $o->execute([$nov, $id]); $off = $o->fetchAll();
            $pdo->prepare("UPDATE sms_templates SET aktiv = 0, updatedAt = ? WHERE nov = ? AND aktiv = 1 AND id <> ?")->execute([$now, $nov, $id]);
        }
        if ($old) {
            $pdo->prepare("UPDATE sms_templates SET ad = ?, metn = ?, aktiv = ?, updatedAt = ? WHERE id = ?")->execute([$ad, $metn, $aktiv, $now, $id]);
            $ch = [];
            if ($old['ad'] !== $ad) $ch[] = ['l' => 'Ad', 'o' => $old['ad'], 'n' => $ad];
            if ($old['metn'] !== $metn) $ch[] = ['l' => 'Mətn', 'o' => $old['metn'], 'n' => $metn];
            if ((int) $old['aktiv'] !== $aktiv) $ch[] = ['l' => 'Aktiv', 'o' => (int) $old['aktiv'] ? 'Bəli' : 'Xeyr', 'n' => $aktiv ? 'Bəli' : 'Xeyr'];
            audit_insert($pdo, ['action' => 'UPDATE', 'entity' => 'sms_templates', 'entityId' => $id, 'entityLabel' => $ad, 'summary' => 'SMS şablonu dəyişdi (' . SMS_TYPES[$nov] . '): ' . $ad, 'changes' => $ch]);
        } else {
            $id = make_uuid();
            $pdo->prepare("INSERT INTO sms_templates (id, nov, ad, metn, aktiv, createdAt, updatedAt) VALUES (?,?,?,?,?,?,?)")->execute([$id, $nov, $ad, $metn, $aktiv, $now, $now]);
            audit_insert($pdo, ['action' => 'CREATE', 'entity' => 'sms_templates', 'entityId' => $id, 'entityLabel' => $ad, 'summary' => 'Yeni SMS şablonu (' . SMS_TYPES[$nov] . '): ' . $ad,
                'changes' => [['l' => 'Mətn', 'n' => $metn], ['l' => 'Aktiv', 'n' => $aktiv ? 'Bəli' : 'Xeyr']]]);
        }
        foreach ($off as $x) {
            audit_insert($pdo, ['action' => 'UPDATE', 'entity' => 'sms_templates', 'entityId' => $x['id'], 'entityLabel' => $x['ad'],
                'summary' => 'SMS şablonu passiv oldu (' . mb_strtolower(SMS_TYPES[$nov]) . ' üçün yalnız bir aktiv şablon): ' . $x['ad'], 'changes' => [['l' => 'Aktiv', 'o' => 'Bəli', 'n' => 'Xeyr']]]);
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    sa_out(['ok' => true, 'id' => $id]);
}
if ($op === 'template-delete') {
    sa_need($pdo, $ctx, 'sms-templates', 3, 'şablon silmək');
    $st = $pdo->prepare("SELECT * FROM sms_templates WHERE id = ?"); $st->execute([(string) ($body['id'] ?? '')]); $old = $st->fetch();
    if (!$old) fail(404, 'Şablon tapılmadı.');
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM sms_templates WHERE id = ?")->execute([$old['id']]);
        audit_insert($pdo, ['action' => 'DELETE', 'entity' => 'sms_templates', 'entityId' => $old['id'], 'entityLabel' => $old['ad'],
            'summary' => 'SMS şablonu silindi (' . SMS_TYPES[$old['nov']] . '): ' . $old['ad'], 'changes' => [['l' => 'Mətn', 'o' => $old['metn']]]]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    sa_out(['ok' => true]);
}
if ($op === 'ban-save') {
    sa_need($pdo, $ctx, 'sms-bans', 2, 'qadağa yazmaq');
    $scope = (string) ($body['scope'] ?? '');
    if (!in_array($scope, ['all', 'customer', 'collector'], true)) fail(400, 'Qadağanın növü düzgün deyil.');
    $tid = $scope === 'all' ? null : (string) ($body['targetId'] ?? '');
    if ($scope !== 'all') {
        $t = $scope === 'customer' ? 'customers' : 'collectors';
        $chk = $pdo->prepare("SELECT 1 FROM `$t` WHERE id = ?"); $chk->execute([$tid]);
        if (!$chk->fetchColumn()) fail(400, ($scope === 'customer' ? 'Müştəri' : 'Təhsilatçı') . ' tapılmadı.');
    }
    $tp = sa_bool($body['tPayment'] ?? 0); $to = sa_bool($body['tOverdue'] ?? 0); $ta = sa_bool($body['tAds'] ?? 0); $ts = sa_bool($body['tSale'] ?? 0);
    if ($scope === 'collector') $ts = 0;   // təhsilatçı qadağası yalnız onun qəbul etdiyi ödənişlərə aiddir
    if (!$tp && !$to && !$ta && !$ts) fail(400, 'Ən azı bir SMS növünü işarələyin.');
    $qeyd = mb_substr(trim((string) ($body['qeyd'] ?? '')), 0, 250);
    $id = (string) ($body['id'] ?? '');
    if ($id === '') {   // eyni hədəfə ikinci qadağa — mövcudu yenilənir
        $f = $pdo->prepare("SELECT id FROM sms_bans WHERE scope = ? AND " . ($tid === null ? "targetId IS NULL" : "targetId = ?"));
        $f->execute($tid === null ? [$scope] : [$scope, $tid]);
        $id = (string) ($f->fetchColumn() ?: '');
    }
    $old = null;
    if ($id !== '') { $st = $pdo->prepare("SELECT * FROM sms_bans WHERE id = ?"); $st->execute([$id]); $old = $st->fetch(); if (!$old) fail(404, 'Qadağa tapılmadı.'); }
    $new = ['scope' => $scope, 'targetId' => $tid, 'tPayment' => $tp, 'tOverdue' => $to, 'tAds' => $ta, 'tSale' => $ts];
    $label = sa_ban_label($pdo, $new);
    $pdo->beginTransaction();
    try {
        if ($old) {
            if ($old['scope'] !== $scope || (string) $old['targetId'] !== (string) $tid) throw new RuntimeException('Qadağanın hədəfi dəyişdirilə bilməz.');
            $pdo->prepare("UPDATE sms_bans SET tPayment = ?, tOverdue = ?, tAds = ?, tSale = ?, qeyd = ? WHERE id = ?")->execute([$tp, $to, $ta, $ts, $qeyd, $id]);
            audit_insert($pdo, ['action' => 'UPDATE', 'entity' => 'sms_bans', 'entityId' => $id, 'entityLabel' => $label,
                'summary' => 'SMS qadağası dəyişdi — ' . $label . ': ' . sa_types_text($new),
                'changes' => [['l' => 'Növlər', 'o' => sa_types_text($old), 'n' => sa_types_text($new)], ['l' => 'Qeyd', 'o' => (string) $old['qeyd'], 'n' => $qeyd]]]);
        } else {
            $id = make_uuid();
            $pdo->prepare("INSERT INTO sms_bans (id, scope, targetId, tPayment, tOverdue, tAds, tSale, qeyd, createdBy, createdAt) VALUES (?,?,?,?,?,?,?,?,?,?)")
                ->execute([$id, $scope, $tid, $tp, $to, $ta, $ts, $qeyd, (string) ($ctx['username'] ?? ''), $now]);
            audit_insert($pdo, ['action' => 'CREATE', 'entity' => 'sms_bans', 'entityId' => $id, 'entityLabel' => $label,
                'summary' => 'SMS qadağası — ' . $label . ': ' . sa_types_text($new), 'changes' => [['l' => 'Növlər', 'n' => sa_types_text($new)], ['l' => 'Qeyd', 'n' => $qeyd]]]);
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); if ($e instanceof RuntimeException) fail(400, $e->getMessage()); throw $e; }
    sa_out(['ok' => true, 'id' => $id]);
}
if ($op === 'ban-delete') {
    sa_need($pdo, $ctx, 'sms-bans', 2, 'qadağanı silmək');
    $st = $pdo->prepare("SELECT * FROM sms_bans WHERE id = ?"); $st->execute([(string) ($body['id'] ?? '')]); $old = $st->fetch();
    if (!$old) fail(404, 'Qadağa tapılmadı.');
    $label = sa_ban_label($pdo, $old);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM sms_bans WHERE id = ?")->execute([$old['id']]);
        audit_insert($pdo, ['action' => 'DELETE', 'entity' => 'sms_bans', 'entityId' => $old['id'], 'entityLabel' => $label,
            'summary' => 'SMS qadağası götürüldü — ' . $label . ' (' . sa_types_text($old) . ')']);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    sa_out(['ok' => true]);
}
if ($op === 'resend') {
    sa_need($pdo, $ctx, 'report-sms', 1, 'yenidən göndərmək');
    if (!authz_extra($ctx, 'sms-resend')) {
        audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: SMS — yenidən göndərmək', ['entity' => 'sms']);
        fail(403, 'Bunun üçün «Uğursuz SMS-i yenidən göndərmək» hüququ lazımdır.');
    }
    $st = $pdo->prepare("SELECT * FROM sms_log WHERE id = ?"); $st->execute([(string) ($body['id'] ?? '')]); $l = $st->fetch();
    if (!$l) fail(404, 'SMS tapılmadı.');
    // əhatə: müqavilə (satış SMS-ində — sahə satışı) istifadəçinin əhatəsində olmalıdır
    if ((string) ($l['fieldSaleId'] ?? '') !== '' && (string) ($l['contractId'] ?? '') === '') {
        [$fSql, $fP] = authz_field_sale_scope($ctx, 'fs', 'rf');
        fs_ensure($pdo);
        $sc = $pdo->prepare("SELECT 1 FROM field_sales fs WHERE fs.id = :fid AND $fSql"); $sc->execute(array_merge($fP, [':fid' => (string) $l['fieldSaleId']]));
        if (!$sc->fetchColumn()) fail(403, 'Bu satış əhatənizdə deyil.');
    } else {
        [$cSql, $cP] = authz_contract_scope($ctx, 'c', 'rs');
        $sc = $pdo->prepare("SELECT 1 FROM contracts c WHERE c.id = :cid AND $cSql"); $sc->execute(array_merge($cP, [':cid' => (string) $l['contractId']]));
        if (!$sc->fetchColumn()) fail(403, 'Bu müqavilə əhatənizdə deyil.');
    }
    if ($l['status'] !== 'failed') fail(409, 'Yalnız «göndərilmədi» statuslu SMS yenidən göndərilə bilər.');
    if ($l['nov'] === 'otp') fail(409, 'OTP SMS-i yenidən göndərilmir — kodun müddəti bitib; satıcı yeni kod göndərməlidir.');
    $dn = $pdo->prepare("SELECT 1 FROM sms_log WHERE retryOf = ? AND status = 'sent'"); $dn->execute([$l['id']]);
    if ($dn->fetchColumn()) fail(409, 'Bu SMS artıq yenidən göndərilib.');
    $e = ['nov' => $l['nov'], 'contractId' => $l['contractId'], 'customerId' => $l['customerId'], 'paymentId' => $l['paymentId'], 'msisdn' => $l['msisdn'],
        'metn' => $l['metn'], 'parts' => (int) $l['parts'], 'retryOf' => $l['id'], 'fieldSaleId' => $l['fieldSaleId'] ?? null,
        'collectorId' => $l['collectorId'] ?? null];
    $c = $pdo->prepare("SELECT collectorId FROM payments WHERE id = ?"); $c->execute([(string) $l['paymentId']]);
    $why = sms_banned($pdo, $l['nov'], (string) $l['customerId'], (string) $c->fetchColumn());
    if ($why !== '') { $e['status'] = 'skipped'; $e['errorText'] = $why; $nid = sms_log_write($pdo, $ctx, $e); sa_out(['status' => 'skipped', 'text' => 'Göndərilmədi: ' . $why, 'id' => $nid]); }
    [$ok, $prov, $code, $err] = sms_http_send((string) $l['msisdn'], (string) $l['metn']);
    $e['status'] = $ok ? 'sent' : 'failed'; $e['providerId'] = $prov; $e['errorCode'] = $code; $e['errorText'] = $err;
    $nid = sms_log_write($pdo, $ctx, $e);
    sa_out(['status' => $e['status'], 'text' => $ok ? 'SMS göndərildi' : 'Göndərilmədi: ' . $err, 'id' => $nid]);
}
fail(400, 'Naməlum əməliyyat');
