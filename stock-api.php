<?php
// ANBAR SƏNƏDLƏRİ — API (QAYDALAR 66). Hüquq: ekran `stock-docs` (Baxış / Dəyişiklik / Silmə) + əlavə `stock-unpost`.
//   GET  ?op=list&nov=&status=&from=&to=&warehouse=&q=     — siyahı (sətir sayı ilə)                       [Baxış]
//   GET  ?op=get&id=                                       — sənəd + sətirlər                               [Baxış]
//   GET  ?op=avail&warehouse=&date=                        — anbarın günün sonuna qalığı (mal → say)        [Baxış]
//   POST ?op=save   {id?, nov, tarix, ..., lines[]}        — qaralama yarat / dəyiş                         [Dəyişiklik]
//   POST ?op=post   {id}                                   — təsdiq (reyestr, maya, mənfi qalıq yoxlaması)  [Dəyişiklik]
//   POST ?op=unpost {id}                                   — təsdiqin ləğvi                                 [Baxış + «Anbar sənədinin təsdiqini ləğv etmək»]
//   POST ?op=delete {id}                                   — qaralamanı sil                                 [Silmə]
// Hər yazı bir tranzaksiyada log ilə. Əhatə: anbar müqaviləyə bağlı deyil.
header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(function ($num, $str, $file, $line) { throw new ErrorException($str, 0, $num, $file, $line); });
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(['error' => function_exists('sec_public_error') ? sec_public_error($e) : 'Server xətası.']);
    exit;
});
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_login(true);
$ctx = current_user();
$pdo = get_pdo();

function sa_out($d) { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function sa_deny($pdo, $msg) { audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: anbar sənədləri — ' . $msg, ['entity' => 'stock_docs']); fail(403, $msg); }

$op = (string) ($_GET['op'] ?? '');
$method = $_SERVER['REQUEST_METHOD'];
$need = ['list' => ['GET', 1], 'get' => ['GET', 1], 'avail' => ['GET', 1], 'save' => ['POST', 2], 'post' => ['POST', 2], 'unpost' => ['POST', 1], 'delete' => ['POST', 3]];
if (!isset($need[$op])) fail(400, 'Naməlum əməliyyat');
if ($method !== $need[$op][0]) fail(405, 'Metod düzgün deyil');
if (!empty($ctx['collectorId']) || !authz_can($ctx, 'stock-docs', $need[$op][1])) {
    sa_deny($pdo, 'İcazə yoxdur: «Anbar: Sənədlər» üzrə «' . (perm_level_labels()[$need[$op][1]] ?? '') . '» hüququ lazımdır.');
}
if ($op === 'unpost' && !authz_extra($ctx, 'stock-unpost')) sa_deny($pdo, 'İcazə yoxdur: «Anbar sənədinin təsdiqini ləğv etmək» hüququ lazımdır.');
$body = [];
if ($method === 'POST') { $body = json_decode(file_get_contents('php://input'), true); if (!is_array($body)) $body = []; }

/* ---------- oxuma ---------- */
if ($op === 'list') {
    $w = ['1=1']; $p = [];
    $nov = (string) ($_GET['nov'] ?? '');
    if ($nov !== '') { if (!isset(STOCK_TYPES[$nov])) fail(400, 'nov düzgün deyil'); $w[] = 'd.nov = ?'; $p[] = $nov; }
    $stt = (string) ($_GET['status'] ?? '');
    if ($stt !== '') { if (!isset(STOCK_STATUS[$stt])) fail(400, 'status düzgün deyil'); $w[] = 'd.status = ?'; $p[] = $stt; }
    foreach (['from' => '>=', 'to' => '<='] as $k => $opx) {
        $v = (string) ($_GET[$k] ?? '');
        if ($v === '') continue;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) fail(400, $k . ' düzgün deyil');
        $w[] = "d.tarix $opx ?"; $p[] = $v;
    }
    $wh = (string) ($_GET['warehouse'] ?? '');
    if ($wh !== '') { $w[] = '(d.warehouseId = ? OR d.fromWarehouseId = ?)'; $p[] = $wh; $p[] = $wh; }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') { $w[] = '(d.nomre LIKE ? OR d.supplierDocNo LIKE ? OR d.qeyd LIKE ?)'; $like = '%' . $q . '%'; array_push($p, $like, $like, $like); }
    $st = $pdo->prepare("SELECT d.*, (SELECT COUNT(*) FROM stock_doc_lines l WHERE l.docId = d.id) AS lineCount,
            (SELECT COALESCE(SUM(l.maya), 0) FROM stock_doc_lines l WHERE l.docId = d.id) AS mayaSum
        FROM stock_docs d WHERE " . implode(' AND ', $w) . " ORDER BY d.tarix DESC, d.nomre DESC LIMIT 3000");
    $st->execute($p);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $o = row_out($r, $SCHEMA['stock_docs']);
        $o['lineCount'] = (int) $r['lineCount'];
        $o['mayaSum'] = round((float) $r['mayaSum'], 2);
        $out[] = $o;
    }
    sa_out(['rows' => $out]);
}
if ($op === 'get') {
    $doc = stock_doc_get($pdo, (string) ($_GET['id'] ?? ''));
    if (!$doc) fail(404, 'Sənəd tapılmadı');
    sa_out($doc);
}
if ($op === 'avail') {
    $wh = (string) ($_GET['warehouse'] ?? '');
    $date = (string) ($_GET['date'] ?? baku_today());
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail(400, 'Tarix düzgün deyil');
    $st = $pdo->prepare("SELECT goodsId, SUM(say) AS s FROM stock_moves WHERE warehouseId = ? AND tarix <= ? GROUP BY goodsId");
    $st->execute([$wh, $date]);
    $out = [];
    foreach ($st->fetchAll() as $r) { if (abs((float) $r['s']) > STOCK_EPS) $out[$r['goodsId']] = round((float) $r['s'], 3); }
    sa_out(['warehouse' => $wh, 'date' => $date, 'qty' => (object) $out]);
}

/* ---------- yazı ---------- */
$id = (string) ($body['id'] ?? '');
$_SERVER['HTTP_X_OP_ID'] = make_uuid();

if ($op === 'save') {
    [$err, $head, $lines] = stock_validate($pdo, $body, false);
    if ($err !== '') fail(400, $err);
    $pdo->beginTransaction();
    try {
        $old = null;
        if ($id !== '') {
            $old = stock_doc_get($pdo, $id);
            if (!$old) { $pdo->rollBack(); fail(404, 'Sənəd tapılmadı'); }
            if ($old['status'] !== 'draft') { $pdo->rollBack(); fail(409, 'Təsdiqlənmiş sənəd dəyişmir — əvvəl təsdiqi ləğv edin.'); }
            if ($old['nov'] !== $head['nov']) { $pdo->rollBack(); fail(400, 'Sənədin növü dəyişmir.'); }
            $pdo->prepare("UPDATE stock_docs SET tarix = ?, warehouseId = ?, fromWarehouseId = ?, supplierId = ?, supplierDocNo = ?, qeyd = ?, cemSay = ?, cemMebleg = ? WHERE id = ?")
                ->execute([$head['tarix'], $head['warehouseId'], $head['fromWarehouseId'], $head['supplierId'], $head['supplierDocNo'], $head['qeyd'], $head['cemSay'], $head['cemMebleg'], $id]);
            $pdo->prepare("DELETE FROM stock_doc_lines WHERE docId = ?")->execute([$id]);
        } else {
            $id = make_uuid();
            $pdo->prepare("INSERT INTO stock_docs (id, createdAt, nov, nomre, tarix, warehouseId, fromWarehouseId, supplierId, supplierDocNo, status, postedAt, postedBy, cemSay, cemMebleg, qeyd, createdBy)
                VALUES (?,?,?,?,?,?,?,?,?,'draft',NULL,NULL,?,?,?,?)")
                ->execute([$id, date('Y-m-d H:i:s'), $head['nov'], stock_next_nomre($pdo, $head['nov']), $head['tarix'], $head['warehouseId'], $head['fromWarehouseId'],
                    $head['supplierId'], $head['supplierDocNo'], $head['cemSay'], $head['cemMebleg'], $head['qeyd'], (string) ($ctx['username'] ?? '')]);
        }
        $ins = $pdo->prepare("INSERT INTO stock_doc_lines (id, createdAt, docId, sira, goodsId, say, qiymet, mebleg, maya) VALUES (?,?,?,?,?,?,?,?,NULL)");
        foreach ($lines as $i => $l) { $ins->execute([make_uuid(), date('Y-m-d H:i:s'), $id, $i + 1, $l['goodsId'], $l['say'], $l['qiymet'], $l['mebleg']]); }
        $new = stock_doc_get($pdo, $id);
        $nt = stock_doc_text($pdo, $new);
        $changes = [];
        if ($old) {
            $ot = stock_doc_text($pdo, $old);
            foreach ($nt as $k => $v) { if (($ot[$k] ?? '') !== $v) $changes[] = ['f' => $k, 'l' => $k, 'o' => $ot[$k] ?? '', 'n' => $v]; }
        } else {
            foreach ($nt as $k => $v) { if ($v !== '') $changes[] = ['f' => $k, 'l' => $k, 'o' => '', 'n' => $v]; }
        }
        if (!$old || $changes) {
            audit_insert($pdo, ['action' => $old ? 'UPDATE' : 'CREATE', 'entity' => 'stock_docs', 'entityId' => $id, 'entityLabel' => audit_cut(stock_doc_label($new), 250),
                'summary' => audit_cut(($old ? 'Dəyişdirildi: ' : 'Yaradıldı (qaralama): ') . stock_doc_label($new) . ' — ' . count($new['lines']) . ' sətir', 500), 'changes' => $changes]);
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    sa_out($new);
}

if ($op === 'post' || $op === 'unpost' || $op === 'delete') {
    $pdo->beginTransaction();
    try {
        stock_lock($pdo, 'stock_docs', [$id]);
        $doc = stock_doc_get($pdo, $id);
        if (!$doc) { $pdo->rollBack(); fail(404, 'Sənəd tapılmadı'); }
        if ($op === 'delete') {
            if ($doc['status'] !== 'draft') { $pdo->rollBack(); fail(409, 'Təsdiqlənmiş sənəd silinmir — əvvəl təsdiqi ləğv edin.'); }
            $pdo->prepare("DELETE FROM stock_doc_lines WHERE docId = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM stock_docs WHERE id = ?")->execute([$id]);
            $changes = [];
            foreach (stock_doc_text($pdo, $doc) as $k => $v) { if ($v !== '') $changes[] = ['f' => $k, 'l' => $k, 'o' => $v, 'n' => '']; }
            audit_insert($pdo, ['action' => 'DELETE', 'entity' => 'stock_docs', 'entityId' => $id, 'entityLabel' => audit_cut(stock_doc_label($doc), 250),
                'summary' => 'Silindi (qaralama): ' . stock_doc_label($doc), 'changes' => $changes]);
        } elseif ($op === 'post') {
            if ($doc['status'] !== 'draft') { $pdo->rollBack(); fail(409, 'Sənəd artıq təsdiqlənib.'); }
            [$err, $code] = stock_post($pdo, $ctx, $doc);
            if ($err !== '') { $pdo->rollBack(); fail($code, $err); }
            $doc = stock_doc_get($pdo, $id);
            $maya = 0; foreach ($doc['lines'] as $l) $maya += (float) $l['maya'];
            audit_insert($pdo, ['action' => 'STOCK_POST', 'entity' => 'stock_docs', 'entityId' => $id, 'entityLabel' => audit_cut(stock_doc_label($doc), 250),
                'summary' => 'Təsdiqləndi: ' . stock_doc_label($doc) . ' — ' . count($doc['lines']) . ' sətir, say ' . stock_fmt_qty($doc['cemSay']) . ', maya ' . number_format($maya, 2, '.', '') . ' ₼',
                'changes' => [['f' => 'status', 'l' => 'Vəziyyət', 'o' => 'Qaralama', 'n' => 'Təsdiqlənib']]]);
        } else {
            if ($doc['status'] !== 'posted') { $pdo->rollBack(); fail(409, 'Sənəd təsdiqlənməyib.'); }
            [$err, $code] = stock_unpost($pdo, $ctx, $doc);
            if ($err !== '') { $pdo->rollBack(); fail($code, $err); }
            $doc = stock_doc_get($pdo, $id);
            audit_insert($pdo, ['action' => 'STOCK_UNPOST', 'entity' => 'stock_docs', 'entityId' => $id, 'entityLabel' => audit_cut(stock_doc_label($doc), 250),
                'summary' => 'Təsdiq ləğv edildi: ' . stock_doc_label($doc), 'changes' => [['f' => 'status', 'l' => 'Vəziyyət', 'o' => 'Təsdiqlənib', 'n' => 'Qaralama']]]);
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    sa_out($op === 'delete' ? ['ok' => true] : $doc);
}
