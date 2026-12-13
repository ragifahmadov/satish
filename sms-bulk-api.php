<?php
// «Toplu SMS» (SMS 2-ci mərhələ; QAYDALAR 43; qaydalar sms.php → sms_bulk_*).
//   GET  sms-bulk-api.php?op=templates                    — aktiv Gecikmə / Reklam şablonları (ekran «Toplu SMS» → Baxış)
//   GET  sms-bulk-api.php?op=search&tpl=&<filtrlər>        — namizədlər (Baxış; əhatə daxilində), hər biri: mətn, SMS sayı, qadağa, nömrə, son N gün
//   POST sms-bulk-api.php?op=send {tpl, ids[], opId, total} — hissə (≤ 50) göndər (Dəyişiklik). Server hər alıcını YENİDƏN yoxlayır
//        (əhatə, qadağa, nömrə, mətn); eyni opId daxilində eyni alıcıya ikinci SMS yoxdur (hissə təkrar göndərilsə də). Hər hissə loga
//        bir xülasə (SMS_BULK, eyni opId — logda bir əməliyyat); hər SMS sms_log-da (opId ilə).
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
set_time_limit(300);

$op = (string) ($_GET['op'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
function sb_out($d) { echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function sb_need($pdo, $ctx, $level, $what) {
    if (!empty($ctx['collectorId']) || !authz_can($ctx, 'sms-bulk', $level)) {
        audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: Toplu SMS — ' . $what, ['entity' => 'sms']);
        fail(403, $level >= 2 ? 'Göndərmək üçün «Toplu SMS» ekranında «Dəyişiklik» hüququ lazımdır.' : 'Bu ekrana icazəniz yoxdur.');
    }
}

if ($method === 'GET' && $op === 'templates') {
    sb_need($pdo, $ctx, 1, 'şablonlar');
    $rows = $pdo->query("SELECT id, nov, ad, metn FROM sms_templates WHERE aktiv = 1 AND nov IN ('overdue', 'ads') ORDER BY nov, ad")->fetchAll();
    sb_out(['rows' => $rows, 'configured' => sms_config()['ok']]);
}
if ($method === 'GET' && $op === 'search') {
    sb_need($pdo, $ctx, 1, 'axtarış');
    $tpl = sms_bulk_template($pdo, $_GET['tpl'] ?? '');
    $f = sms_bulk_filters($_GET);
    $rows = array_values(sms_bulk_candidates($pdo, $ctx, $tpl, $f));
    sb_out(['rows' => $rows, 'nov' => $tpl['nov'], 'template' => ['id' => $tpl['id'], 'ad' => $tpl['ad'], 'metn' => $tpl['metn']], 'configured' => sms_config()['ok']]);
}

if ($method !== 'POST' || $op !== 'send') fail(400, 'Naməlum əməliyyat');
sb_need($pdo, $ctx, 2, 'göndərmə');
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) $body = [];
$tpl = sms_bulk_template($pdo, $body['tpl'] ?? '');
$opId = strtolower((string) ($body['opId'] ?? ''));
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $opId)) fail(400, 'opId düzgün deyil');
$ids = array_values(array_unique(array_filter(array_map('strval', (array) ($body['ids'] ?? [])), function ($v) { return preg_match('/^[0-9a-fA-F-]{36}$/', $v); })));
if (!$ids) fail(400, 'Alıcı seçilməyib.');
if (count($ids) > SMS_BULK_MAX_CHUNK) fail(400, 'Bir sorğuda ən çox ' . SMS_BULK_MAX_CHUNK . ' alıcı.');
$nov = $tpl['nov'];
$cand = sms_bulk_candidates($pdo, $ctx, $tpl, sms_bulk_filters([]), $ids);
// bu əməliyyatda artıq cəhd edilmiş alıcılar (hissə təkrar göndərilibsə)
$dn = $pdo->prepare("SELECT " . ($nov === 'ads' ? 'customerId' : 'contractId') . " FROM sms_log WHERE opId = ?");
$dn->execute([$opId]);
$done = array_fill_keys(array_map('strval', $dn->fetchAll(PDO::FETCH_COLUMN)), true);
$res = []; $cnt = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'dup' => 0, 'parts' => 0];
foreach ($ids as $id) {
    if (isset($done[$id])) { $res[$id] = ['status' => 'dup', 'text' => 'Bu əməliyyatda artıq göndərilib']; $cnt['dup']++; continue; }
    $r = $cand[$id] ?? null;
    if (!$r) { $res[$id] = ['status' => 'skipped', 'text' => 'Tapılmadı və ya əhatənizdə deyil']; $cnt['skipped']++; continue; }
    $e = ['nov' => $nov, 'contractId' => $r['contract'], 'customerId' => $r['customer'], 'msisdn' => $r['msisdn'] ?: null, 'metn' => $r['text'], 'parts' => 0, 'opId' => $opId,
        'collectorId' => $r['col'] ?: null];   // göndəriləndə müqavilənin hazırkı təhsilatçısı (sonradan dəyişmir)
    $why = $r['ban'] !== '' ? $r['ban'] : ($r['msisdn'] === '' ? 'Müştərinin «Əlaqə nömrəsi 1» mobil nömrə deyil və ya boşdur' : (($r['text'] === '' || $r['tooLong']) ? 'Mətn boşdur və ya çox uzundur' : ''));
    if ($why !== '') {
        $e['status'] = 'skipped'; $e['errorText'] = $why; sms_log_write($pdo, $ctx, $e, false);
        $res[$id] = ['status' => 'skipped', 'text' => $why]; $cnt['skipped']++; continue;
    }
    $e['parts'] = $r['parts'];
    [$ok, $prov, $code, $err] = sms_http_send($r['msisdn'], $r['text']);
    $e['status'] = $ok ? 'sent' : 'failed'; $e['providerId'] = $prov; $e['errorCode'] = $code; $e['errorText'] = $err;
    sms_log_write($pdo, $ctx, $e, false);
    $res[$id] = ['status' => $e['status'], 'text' => $ok ? 'Göndərildi' : $err];
    $cnt[$e['status']]++;
    if ($ok) $cnt['parts'] += $r['parts'];
    if (!$ok && in_array($code, ['NOCONF', '0004', '0015', '0036'], true)) {   // hamıya aid xəta — qalanlarına cəhd etmə
        foreach ($ids as $rest) { if (!isset($res[$rest])) { $res[$rest] = ['status' => 'stopped', 'text' => 'Dayandırıldı: ' . $err]; } }
        $cnt['stopped'] = count(array_filter($res, function ($x) { return $x['status'] === 'stopped'; }));
        break;
    }
}
audit_insert($pdo, ['action' => 'SMS_BULK', 'entity' => 'sms_log', 'entityLabel' => SMS_TYPES[$nov] . ': ' . $tpl['ad'], 'opId' => $opId, 'opLabel' => 'Toplu SMS (' . SMS_TYPES[$nov] . ')',
    'summary' => 'Toplu SMS (' . SMS_TYPES[$nov] . ', «' . $tpl['ad'] . '»): hissə ' . count($ids) . ' alıcı — göndərildi ' . $cnt['sent'] . ' (' . $cnt['parts'] . ' SMS), göndərilmədi '
        . $cnt['failed'] . ', keçildi ' . $cnt['skipped'] . ($cnt['dup'] ? ', təkrar ' . $cnt['dup'] : '') . (!empty($cnt['stopped']) ? ', dayandırıldı ' . $cnt['stopped'] : ''),
    'changes' => [['l' => 'Göndərildi', 'n' => $cnt['sent']], ['l' => 'SMS sayı', 'n' => $cnt['parts']], ['l' => 'Göndərilmədi', 'n' => $cnt['failed']], ['l' => 'Keçildi', 'n' => $cnt['skipped']]]]);
sb_out(['results' => $res, 'counts' => $cnt]);
