<?php
// «Sahə satışlarının yoxlanması» (Satış (mobil) — 2-ci mərhələ; QAYDALAR 45; qaydalar field_sales.php-də).
//   GET  field-sales-api.php?op=list&status=&from=&to=&satici=&otp=(verified|skipped|none)   — siyahı (Baxış; sahə satışı əhatəsi — satıcı)
//   GET  field-sales-api.php?op=get&id=                          — kart: satış, vəsiqə şəkli, konum, FİN üzrə xəbərdarlıqlar (Baxış)
//   GET  field-sales-api.php?op=similar&id=&soyad=&ad=&ata=      — oxşar müştərilər: telefon + soyad/ad/ata adı (Baxış; yalnız əhatədəkilər; QAYDALAR 59)
//   POST field-sales-api.php?op=link {id, customerId, fin?}      — «Bu müştəriyə bağla»: FİN müştəri kartına yazılır (Dəyişiklik; QAYDALAR 59)
//   POST field-sales-api.php?op=approve {id, fin?, override?}    — təsdiq: müştəri (mövcud / yarımçıq) + yarımçıq müqavilə (Dəyişiklik);
//        qadağa varsa — yalnız «Bloklu mobil satışı təsdiq» hüququ və səbəb (override) ilə
//   POST field-sales-api.php?op=reject {id, reason}              — rədd, səbəb məcburi (Dəyişiklik)
// Yazılar və log eyni tranzaksiyada (təsdiqdə bir opId). Şəklə baxış loga yazılmır (istifadəçi qərarı).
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
function fr_out($d) { echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
$uuid = function ($v) { return is_string($v) && preg_match('/^[0-9a-fA-F-]{36}$/', $v); };

if ($method === 'GET' && $op === 'list') {
    fs_review_need($pdo, $ctx, 1, 'siyahı');
    $f = ['status' => (string) ($_GET['status'] ?? ''), 'from' => (string) ($_GET['from'] ?? ''), 'to' => (string) ($_GET['to'] ?? ''), 'satici' => (string) ($_GET['satici'] ?? ''),
        'otp' => (string) ($_GET['otp'] ?? '')];
    if (!in_array($f['otp'], ['', 'verified', 'skipped', 'none'], true)) fail(400, 'OTP filtri düzgün deyil.');
    if ($f['status'] !== '' && !isset(FS_STATUS[$f['status']])) fail(400, 'Status düzgün deyil.');
    foreach (['from', 'to'] as $k) { if ($f[$k] !== '' && !period_valid_date($f[$k])) fail(400, 'Tarix düzgün deyil.'); }
    if ($f['from'] !== '' && $f['to'] !== '' && $f['from'] > $f['to']) fail(400, 'Başlanğıc tarixi son tarixdən böyük ola bilməz.');
    if ($f['satici'] !== '' && !$uuid($f['satici'])) fail(400, 'Satıcı düzgün deyil.');
    fr_out(['rows' => fs_review_list($pdo, $ctx, $f)]);
}
if ($method === 'GET' && $op === 'get') {
    fs_review_need($pdo, $ctx, 1, 'kart');
    $r = fs_review_get($pdo, $ctx, (string) ($_GET['id'] ?? ''));
    if (!$r) fail(404, 'Satış tapılmadı və ya əhatənizdə deyil.');
    $ph = $pdo->prepare("SELECT kind, mime, data, width, height FROM field_sale_photos WHERE fieldSaleId = ? ORDER BY kind ASC");
    $ph->execute([$r['id']]);
    $p = null; $products = [];
    foreach ($ph->fetchAll() as $x) {
        if ($x['kind'] === 'front') { if (!$p) $p = $x; }
        elseif (strpos($x['kind'], 'product') === 0) $products[] = ['src' => 'data:' . $x['mime'] . ';base64,' . $x['data'], 'size' => $x['width'] . '×' . $x['height']];
    }
    $otp = null;
    if (!empty($r['otpId'])) {
        $oq = $pdo->prepare("SELECT sends, attempts, providerId, metnMasked, metnSha256, lastSentAt, verifiedAt FROM field_sale_otps WHERE id = ?"); $oq->execute([$r['otpId']]);
        if ($x = $oq->fetch()) {
            $bk = function ($u) { return $u ? (new DateTime($u, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Baku'))->format('Y-m-d H:i:s') : ''; };
            $otp = ['sends' => (int) $x['sends'], 'attempts' => (int) $x['attempts'], 'providerId' => (string) ($x['providerId'] ?? ''), 'text' => (string) ($x['metnMasked'] ?? ''),
                'sha256' => (string) ($x['metnSha256'] ?? ''), 'sentAt' => $bk($x['lastSentAt']), 'verifiedAt' => $bk($x['verifiedAt'])];
        }
    }
    fr_out(['otp' => $otp, 'row' => fs_review_row($pdo, $r), 'look' => $r['status'] === 'new' ? fs_lookup($pdo, $r['fin'], $r['phone'], true) : null,
        'photo' => $p ? 'data:' . $p['mime'] . ';base64,' . $p['data'] : null, 'photoSize' => $p ? $p['width'] . '×' . $p['height'] : '', 'products' => $products]);
}

if ($method === 'GET' && $op === 'similar') {
    fs_review_need($pdo, $ctx, 1, 'oxşar müştərilər');
    $r = fs_review_get($pdo, $ctx, (string) ($_GET['id'] ?? ''));
    if (!$r) fail(404, 'Satış tapılmadı və ya əhatənizdə deyil.');
    $cut = function ($k) { return mb_substr(trim((string) ($_GET[$k] ?? '')), 0, 60); };
    fr_out(fs_similar($pdo, $ctx, $r, $cut('soyad'), $cut('ad'), $cut('ata')));
}

if ($method !== 'POST') fail(400, 'Naməlum əməliyyat');
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) fail(400, 'Sorğu düzgün deyil.');
if ($op === 'approve') {
    fs_review_need($pdo, $ctx, 2, 'təsdiq');
    fr_out(['row' => fs_approve($pdo, $ctx, (string) ($body['id'] ?? ''), isset($body['fin']) ? (string) $body['fin'] : null, isset($body['override']) ? mb_substr((string) $body['override'], 0, 300) : null)]);
}
if ($op === 'link') {
    fs_review_need($pdo, $ctx, 2, 'müştəriyə bağlama');
    fr_out(['row' => fs_link($pdo, $ctx, (string) ($body['id'] ?? ''), (string) ($body['customerId'] ?? ''), isset($body['fin']) ? (string) $body['fin'] : null)]);
}
if ($op === 'reject') {
    fs_review_need($pdo, $ctx, 2, 'rədd');
    fr_out(['row' => fs_reject($pdo, $ctx, (string) ($body['id'] ?? ''), $body['reason'] ?? '')]);
}
fail(400, 'Naməlum əməliyyat');
