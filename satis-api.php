<?php
// «Satış (mobil)» ekranının API-si (satis.php; QAYDALAR 44; qaydalar field_sales.php-də).
//   GET  satis-api.php?op=lookup&fin=…&phone=…   — FİN üzrə xəbərdarlıq: bazadakı müştərinin adı, gecikmiş borcu, nömrə fərqi (Baxış)
//   POST satis-api.php?op=otp-send {clientId, fin, phone, satis, xidmet} — müştəriyə OTP (təsdiq kodu) göndər / yenidən göndər (Dəyişiklik; QAYDALAR 47)
//   POST satis-api.php?op=save {clientId, fin, phone, satis, xidmet, photo (data URL), products ([data URL] 1–3), lat, lng, acc,
//        otpCode | (otpSkip: true, otpSkipReason)} — satışı yaz (Dəyişiklik). OTP məcburidir; SMS gəlməsə — səbəb ilə OTP-siz.
//   Satış SMS-i artıq göndərilmir (OTP SMS-i onu əvəz edir).
// Yazmaq üçün istifadəçi satıcıya bağlı olmalıdır (satıcı brauzerdən gəlmir — kontekstdən). Yazı və log EYNİ tranzaksiyada (audit_insert).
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
fs_ensure($pdo);

$op = (string) ($_GET['op'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
function fa_out($d) { echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function fa_need($pdo, $ctx, $level, $what) {
    if (!authz_can($ctx, 'sales-mobile', $level)) {
        audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: Satış (mobil) — ' . $what, ['entity' => 'field_sales']);
        fail(403, $level >= 2 ? 'Satışı yazmaq üçün «Satış (mobil)» ekranında «Dəyişiklik» hüququ lazımdır.' : 'Bu ekrana girişiniz yoxdur.');
    }
}

if ($method === 'GET' && $op === 'lookup') {
    fa_need($pdo, $ctx, 1, 'FİN yoxlaması');
    $fin = fs_norm_fin($_GET['fin'] ?? '');
    if (!fs_valid_fin($fin)) fail(400, 'FİN 7 simvol olmalıdır (latın hərfləri və rəqəmlər).');
    fa_out(fs_lookup($pdo, $fin, (string) ($_GET['phone'] ?? '')));
}

if ($method !== 'POST' || !in_array($op, ['save', 'otp-send'], true)) fail(400, 'Naməlum əməliyyat');
fa_need($pdo, $ctx, 2, $op === 'save' ? 'satışı yazmaq' : 'OTP göndərmək');
$sp = (string) ($ctx['salespersonId'] ?? '');
if ($sp === '') fail(403, 'İstifadəçiniz satıcıya bağlı deyil — admin «Səlahiyyətlər» ekranında «Bağlı satıcı» seçməlidir.');
$chk = $pdo->prepare("SELECT soyad, ad, ataAdi FROM salespeople WHERE id = ?"); $chk->execute([$sp]);
if (!$chk->fetch()) fail(403, 'Bağlı satıcı tapılmadı.');

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) fail(400, 'Sorğu düzgün deyil.');
$clientId = strtolower((string) ($body['clientId'] ?? ''));
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $clientId)) fail(400, 'clientId düzgün deyil.');

// Təkrar sorğu (şəbəkə kəsildi, yenidən göndərildi): yeni sətir yazılmır, əvvəlkinin nəticəsi qaytarılır
$ex = $pdo->prepare("SELECT * FROM field_sales WHERE clientId = ?"); $ex->execute([$clientId]);
if ($old = $ex->fetch()) {
    if ((string) $old['salespersonId'] !== $sp) fail(409, 'Bu sorğu artıq başqa satıcı üçün işlənib.');
    if ($op === 'otp-send') fail(409, 'Bu satış artıq yazılıb.');
    fa_out(fs_out_row($pdo, $old) + ['duplicate' => true]);
}

if ($op === 'otp-send') {
    [$err, $b] = fs_validate_basic($body);
    if ($err !== '') fail(400, $err);
    fs_block_or_fail($pdo, $b['fin'], 'OTP göndərilməzdən əvvəl');   // qadağa — SMS göndərilmir (QAYDALAR 58)
    fa_out(fs_otp_send($pdo, $ctx, $clientId, $sp, $b));
}

[$err, $v] = fs_validate($body);
if ($err !== '') fail(400, $err);
fs_block_or_fail($pdo, $v['fin'], 'yazılarkən');   // qadağa yazı anında yenidən yoxlanır (QAYDALAR 58)
// OTP: kod və ya səbəb ilə OTP-siz (QAYDALAR 47)
$skip = !empty($body['otpSkip']);
$skipReason = mb_substr(trim((string) ($body['otpSkipReason'] ?? '')), 0, 250);
if ($skip && $skipReason === '') fail(400, 'OTP-siz yazmaq üçün səbəbi yazın (məs. «SMS gəlmədi»).');
$otp = $skip ? fs_otp_get($pdo, $clientId) : fs_otp_check($pdo, $clientId, $sp, $v, $body['otpCode'] ?? '');
$cu = fs_customer_by_fin($pdo, $v['fin']);
$od = $cu ? fs_customer_overdue($pdo, $cu['id'])[0] : null;
$id = make_uuid(); $now = gmdate('Y-m-d H:i:s'); $today = baku_today();
[$mime, $b64, $size, $w, $h] = $v['photo'];
$row = ['id' => $id, 'clientId' => $clientId, 'createdAt' => $now, 'tarix' => $today, 'salespersonId' => $sp, 'userId' => (string) ($ctx['id'] ?? ''),
    'username' => (string) ($ctx['username'] ?? ''), 'fin' => $v['fin'], 'phone' => $v['phone'], 'satis' => $v['satis'], 'xidmet' => $v['xidmet'],
    'lat' => $v['lat'], 'lng' => $v['lng'], 'accuracy' => $v['acc'], 'customerId' => $cu ? $cu['id'] : null, 'overdue' => $od, 'status' => 'new',
    'otpStatus' => $skip ? 'skipped' : 'verified', 'otpId' => $otp ? $otp['id'] : null, 'otpVerifiedAt' => $skip ? null : $now, 'otpSkipReason' => $skip ? $skipReason : null];
$spName = audit_ref_label($pdo, 'salespeople', $sp);
$pdo->beginTransaction();
try {
    $cols = array_keys($row);
    $pdo->prepare("INSERT INTO field_sales (" . implode(', ', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")->execute(array_values($row));
    $pdo->prepare("INSERT INTO field_sale_photos (id, fieldSaleId, kind, mime, size, width, height, data, createdAt) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([make_uuid(), $id, 'front', $mime, $size, $w, $h, $b64, $now]);
    $phIns = $pdo->prepare("INSERT INTO field_sale_photos (id, fieldSaleId, kind, mime, size, width, height, data, createdAt) VALUES (?,?,?,?,?,?,?,?,?)");
    $prInfo = [];
    foreach ($v['products'] as $i => [$pm, $pb, $ps, $pw, $phh]) {   // malın şəkilləri: product1..3 (sıra ilə)
        $phIns->execute([make_uuid(), $id, 'product' . ($i + 1), $pm, $ps, $pw, $phh, $pb, $now]);
        $prInfo[] = $pw . '×' . $phh . ', ' . round($ps / 1024) . ' KB';
    }
    $m2 = function ($x) { return number_format((float) $x, 2, '.', ''); };
    audit_insert($pdo, ['action' => 'FIELD_SALE', 'entity' => 'field_sales', 'entityId' => $id,
        'entityLabel' => 'FİN ' . $v['fin'] . ' — ' . $m2($v['satis']) . ' ₼',
        'summary' => 'Sahə satışı (mobil): FİN ' . $v['fin'] . ', satış ' . $m2($v['satis']) . ' ₼, xidmət/çatdırılma ' . $m2($v['xidmet']) . ' ₼ — ' . $spName,
        'changes' => [['l' => 'Tarix', 'n' => $today], ['l' => 'Satıcı', 'n' => $spName], ['l' => 'FİN', 'n' => $v['fin']], ['l' => 'Mobil nömrə', 'n' => $v['phone']],
            ['l' => 'Satış məbləği', 'n' => $m2($v['satis'])], ['l' => 'Xidmət/çatdırılma', 'n' => $m2($v['xidmet'])],
            ['l' => 'Bazadakı müştəri', 'n' => $cu ? audit_full_name($cu) : 'yoxdur (yeni)'], ['l' => 'Gecikmiş borc (yazı anında)', 'n' => $od === null ? '' : $m2($od)],
            ['l' => 'Konum', 'n' => $v['lat'] . ', ' . $v['lng'] . ($v['acc'] !== null ? ' (±' . $v['acc'] . ' m)' : '')], ['l' => 'Vəsiqə şəkli', 'n' => $w . '×' . $h . ', ' . round($size / 1024) . ' KB'],
            ['l' => 'Malın şəkilləri', 'n' => count($prInfo) . ' şəkil: ' . implode('; ', $prInfo)],
            ['l' => 'OTP', 'n' => $skip ? 'OTP-SİZ — səbəb: ' . $skipReason . ($otp ? ' (kod ' . (int) $otp['sends'] . ' dəfə göndərilib)' : '')
                : 'təsdiqləndi (kod +' . sms_msisdn($v['phone']) . ' nömrəsinə, ' . (int) $otp['sends'] . ' göndərmə, provayder ID ' . ($otp['providerId'] ?: '—') . ', mətnin sha256: ' . $otp['metnSha256'] . ')']]]);
    if ($otp) {
        if (!$skip) $pdo->prepare("UPDATE field_sale_otps SET status = 'verified', verifiedAt = ?, fieldSaleId = ? WHERE id = ?")->execute([$now, $id, $otp['id']]);
        else $pdo->prepare("UPDATE field_sale_otps SET fieldSaleId = ? WHERE id = ?")->execute([$id, $otp['id']]);
        $pdo->prepare("UPDATE sms_log SET fieldSaleId = ? WHERE opId = ? AND nov = 'otp'")->execute([$id, $otp['id']]);   // SMS-lər hesabatında satışa bağlanır
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    // eyni clientId paralel yazılıbsa (UNIQUE) — əvvəlkinin nəticəsi
    $ex->execute([$clientId]);
    if ($old = $ex->fetch()) fa_out(fs_out_row($pdo, $old) + ['duplicate' => true]);
    throw $e;
}
fa_out(fs_out_row($pdo, $row));
