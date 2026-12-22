<?php
$t0 = microtime(true);
header('Content-Type: application/json; charset=utf-8');

// PHP-nin öz HTML xəbərdarlıqlarının JSON cavabına qarışmasının qarşısını al —
// hər bir xəta (warning, notice, fatal) təmiz JSON şəklində qayıtsın.
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(function ($num, $str, $file, $line) {
    throw new ErrorException($str, 0, $num, $file, $line);
});
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(['error' => function_exists('sec_public_error') ? sec_public_error($e) : 'Server xətası.']);   // detal yalnız server loguna/admin-ə (QAYDALAR 57)
    exit;
});

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_login(true);
$ctx = current_user();   // rol, hüquqlar və müqavilə əhatəsi (permissions.php)
$tAuth = microtime(true);

$col = isset($_GET['col']) ? $_GET['col'] : '';
$id  = isset($_GET['id']) ? $_GET['id'] : null;
$method = $_SERVER['REQUEST_METHOD'];

if (!isset($SCHEMA[$col])) {
    fail(404, 'Naməlum bölmə: ' . $col);
}
$schema = $SCHEMA[$col];
if (strpos($col, 'stock_') === 0) {   // anbar sənədləri yalnız stock-api.php ilə (sətirlər + təsdiq bir əməliyyatdır) — QAYDALAR 66
    fail(403, 'Anbar sənədləri yalnız «Anbar: Sənədlər» ekranından.');
}

try {
    $pdo = get_pdo();
} catch (Throwable $e) {
    fail(500, 'Verilənlər bazasına qoşulma xətası. ' . sec_public_error($e));
}
$tDb = microtime(true);

// Cavabı göndərir və Server-Timing başlığını əlavə edir (brauzerdə F12 → Network → Timing):
//   auth  — giriş, hüquq və əhatənin oxunması,  db — bazaya qoşulma (və ilk dəfə struktur yoxlaması),
//   op    — əsas iş (log daxil),                audit — onun içindəki log hazırlama/yazma hissəsi.
function json_out($data) {
    global $t0, $tAuth, $tDb;
    $now = microtime(true);
    header('Server-Timing: '
        . 'auth;dur=' . round(($tAuth - $t0) * 1000, 1) . ', '
        . 'db;dur=' . round(($tDb - $tAuth) * 1000, 1) . ', '
        . 'op;dur=' . round(($now - $tDb) * 1000, 1) . ', '
        . 'audit;dur=' . round(audit_timer() * 1000, 1) . ', '
        . 'total;dur=' . round(($now - $t0) * 1000, 1));
    echo json_encode($data);
}

// İcazə verilmədi: cəhd loga yazılır (təhlükəsizlik izi), istifadəçiyə 403 qaytarılır
function api_deny($msg) {
    global $pdo, $col, $method;
    audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: ' . $method . ' — ' . audit_entity_name($col) . ' — ' . $msg, ['entity' => $col]);
    fail(403, $msg);
}

// Status avtomatik dəyişəndə brauzerə müqavilənin yeni halı (istifadəçinin oxuma səviyyəsinə görə kəsilmiş)
function api_contract_for_client($row) {
    global $ctx, $SCHEMA;
    $tier = authz_read_tier($ctx, 'contracts');
    return $tier === null ? null : authz_project($row, 'contracts', $tier, $SCHEMA['contracts']);
}

$scoped = authz_scoped($ctx);
[$cSql, $cParams] = authz_contract_scope($ctx, 'c', 'sc');   // "görünən müqavilələr" şərti (məhdudiyyətsizdə 1=1)
// Ödənişlər üçün əhatə şərti (məhdudiyyətsiz istifadəçidə əlavə sorğu YOXDUR — sürət dəyişmir)
$payFilter = $scoped ? " AND p.contractId IN (SELECT c.id FROM contracts c WHERE $cSql)" : '';

try {
    switch ($method) {

        case 'GET':
            // Ödənişlər üçün yığcam (aqreqat) cavablar — tam sətirləri yükləməyə ehtiyac qalmasın.
            // "Geri qaytarma" əməliyyatları (mal qaytarılması) ödəniş sayılmır, ayrıca cəmlənir.
            if ($col === 'payments' && isset($_GET['agg'])) {
                $agg = (string) $_GET['agg'];
                $flags = ['sum' => '@sums', 'last' => '@last', 'month' => '@month', 'ret' => '@month'];   // ret — İdarə paneli
                if (!isset($flags[$agg])) { fail(400, 'Naməlum aqreqat'); }
                if (!authz_has_flag($ctx, $flags[$agg])) { api_deny('Bu məlumata baxmaq üçün icazəniz yoxdur.'); }

                if ($agg === 'sum') {
                    // müqavilə -> [borcu azaldan cəm (ödəniş + endirim), geri qaytarılan məbləğ (müsbət), o cümlədən endirim]
                    $stmt = $pdo->prepare("SELECT p.contractId,
                            SUM(CASE WHEN p.emeliyyatNovu = 'Geri qaytarma' THEN 0 ELSE p.meblag END) AS paid,
                            SUM(CASE WHEN p.emeliyyatNovu = 'Geri qaytarma' THEN -p.meblag ELSE 0 END) AS ret,
                            SUM(CASE WHEN p.emeliyyatNovu = 'Endirim' THEN p.meblag ELSE 0 END) AS disc
                        FROM payments p WHERE 1=1 $payFilter GROUP BY p.contractId");
                    $stmt->execute($cParams);
                    $out = [];
                    foreach ($stmt->fetchAll() as $row) { $out[$row['contractId']] = [(float) $row['paid'], (float) $row['ret'], (float) $row['disc']]; }
                    json_out($out);
                    break;
                }
                if ($agg === 'last') {
                    // müqavilə -> ən son (real, müsbət) ödəniş tarixi
                    $stmt = $pdo->prepare("SELECT p.contractId, MAX(p.odemeTarixi) AS lastDate FROM payments p
                        WHERE p.meblag > 0 AND (p.emeliyyatNovu IS NULL OR p.emeliyyatNovu NOT IN ('Geri qaytarma', 'Endirim')) $payFilter   -- endirim ödəniş deyil (son ödəniş tarixinə təsir etmir)
                        GROUP BY p.contractId");
                    $stmt->execute($cParams);
                    $out = [];
                    foreach ($stmt->fetchAll() as $row) { if ($row['lastDate']) { $out[$row['contractId']] = $row['lastDate']; } }
                    json_out($out);
                    break;
                }
                // Dövr: from + to (YYYY-MM-DD, to daxil DEYİL) — İdarə panelinin hesabat dövrü; yoxdursa ym (YYYY-MM) ayı
                $period = function () {
                    $f = (string) ($_GET['from'] ?? ''); $t = (string) ($_GET['to'] ?? '');
                    if ($f !== '' || $t !== '') {
                        foreach ([$f, $t] as $d) {
                            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) { fail(400, 'from/to YYYY-MM-DD formatında olmalıdır'); }
                        }
                        if ($f >= $t) { fail(400, 'from to-dan kiçik olmalıdır'); }
                        return [$f, $t];
                    }
                    $ym = isset($_GET['ym']) ? $_GET['ym'] : date('Y-m');
                    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) { fail(400, 'ym parametri YYYY-MM formatında olmalıdır'); }
                    return [$ym . '-01', date('Y-m-d', strtotime($ym . '-01 +1 month'))];
                };
                if ($agg === 'ret') {
                    // Geri qaytarmalar (İdarə paneli): ümumi say və cəm (müsbət) + verilən ayda (YYYY-MM). Bütün görünən müqavilələr (bağlılar da).
                    [$start, $end] = $period();
                    // + Endirimlər (eyni dövr): disc* sahələri
                    $q = function ($nov, $sign) use ($pdo, $start, $end, $payFilter, $cParams) {
                        $stmt = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM($sign p.meblag), 0) AS total,
                                COALESCE(SUM(CASE WHEN p.odemeTarixi >= :s AND p.odemeTarixi < :e THEN 1 ELSE 0 END), 0) AS mn,
                                COALESCE(SUM(CASE WHEN p.odemeTarixi >= :s2 AND p.odemeTarixi < :e2 THEN $sign p.meblag ELSE 0 END), 0) AS mt
                            FROM payments p WHERE p.emeliyyatNovu = :nov $payFilter");
                        $stmt->execute(array_merge([':s' => $start, ':e' => $end, ':s2' => $start, ':e2' => $end, ':nov' => $nov], $cParams));
                        return $stmt->fetch();
                    };
                    $r = $q('Geri qaytarma', '-'); $d = $q('Endirim', '');
                    json_out(['count' => (int) $r['n'], 'total' => round((float) $r['total'], 2), 'monthCount' => (int) $r['mn'], 'monthTotal' => round((float) $r['mt'], 2),
                        'discCount' => (int) $d['n'], 'discTotal' => round((float) $d['total'], 2), 'discMonthCount' => (int) $d['mn'], 'discMonthTotal' => round((float) $d['mt'], 2)]);
                    break;
                }
                // $agg === 'month': dövrdə (from–to və ya ym ayı) toplanan ödənişlərin cəmi
                [$start, $end] = $period();
                $stmt = $pdo->prepare("SELECT COALESCE(SUM(p.meblag), 0) FROM payments p
                    WHERE p.odemeTarixi >= :s AND p.odemeTarixi < :e AND (p.emeliyyatNovu IS NULL OR p.emeliyyatNovu NOT IN ('Geri qaytarma', 'Endirim')) $payFilter");   // endirim pul deyil
                $stmt->execute(array_merge([':s' => $start, ':e' => $end], $cParams));
                json_out(['total' => (float) $stmt->fetchColumn()]);
                break;
            }

            // Ödənişlər üçün: yalnız bir müqaviləyə aid sətirlər (tam cədvəl yox).
            if ($col === 'payments' && !empty($_GET['contractId'])) {
                if (!authz_has_flag($ctx, '@cpay')) { api_deny('Bu məlumata baxmaq üçün icazəniz yoxdur.'); }
                if (!authz_contract_visible($pdo, $ctx, $_GET['contractId'])) { api_deny('Bu müqavilə sizin əhatənizdə deyil.'); }
                $stmt = $pdo->prepare("SELECT * FROM `payments` WHERE contractId = :cid ORDER BY createdAt ASC");
                $stmt->execute([':cid' => $_GET['contractId']]);
                $out = [];
                foreach ($stmt->fetchAll() as $row) { $out[] = row_out($row, $schema); }
                json_out($out);
                break;
            }

            // Ümumi siyahı: oxuma səviyyəsi (full/ref_addr/ref) və əhatə
            $tier = authz_read_tier($ctx, $col);
            if ($tier === null) { api_deny('Bu bölməyə baxmaq üçün icazəniz yoxdur.'); }

            if ($col === 'contracts') {
                $stmt = $pdo->prepare("SELECT * FROM contracts c WHERE $cSql ORDER BY c.createdAt ASC");
                $stmt->execute($cParams);
            } elseif ($col === 'payments') {
                $stmt = $pdo->prepare("SELECT * FROM payments p WHERE 1=1 $payFilter ORDER BY p.createdAt ASC");
                $stmt->execute($cParams);
            } elseif ($col === 'customers' && $scoped) {
                // əhatəli istifadəçi: görünən müqaviləsi olan müştərilər + özünün yaratdıqları
                $stmt = $pdo->prepare("SELECT * FROM customers WHERE (
                        EXISTS (SELECT 1 FROM contracts c WHERE c.customerId = customers.id AND $cSql)
                        OR customers.createdBy = :uid) ORDER BY createdAt ASC");
                $stmt->execute(array_merge($cParams, [':uid' => (string) ($ctx['id'] ?? '')]));
            } else {
                $stmt = $pdo->prepare("SELECT * FROM `$col` ORDER BY createdAt ASC");   // satıcı/təhsilatçı/kurator və əhatəsiz müştəri
                $stmt->execute();
            }

            $isPeople = in_array($col, ['salespeople', 'collectors', 'curators'], true);
            $out = [];
            foreach ($stmt->fetchAll() as $row) {
                $r = row_out($row, $schema);
                $rowTier = $tier;
                // Əhatəli istifadəçi satıcı/təhsilatçı/kurator sətrini YALNIZ öz əhatəsindəkilər üçün tam alır, qalanları yığcam (ad)
                if ($isPeople && $scoped && !in_array($r['id'], $ctx['scope'][$col] ?? [], true)) { $rowTier = 'ref'; }
                $p = authz_project($r, $col, $rowTier, $schema);
                if (($col === 'contracts' || $col === 'customers') && !empty($row['fieldSaleId'])) { $p['_fs'] = 1; }   // sahə satışından (Yarımçıq nişanı)
                $out[] = $p;
            }
            json_out($out);
            break;

        case 'POST':
            $body = json_decode(file_get_contents('php://input'), true);
            if (!is_array($body)) { $body = []; }
            if ($col === 'contracts') {
                // Status: hüququ olmayan (və ya seçməyən) üçün defolt; tarixi server yazır
                unset($body['statusTarix']);
                $sid = (string) ($body['statusId'] ?? '');
                if ($sid === '' || !authz_extra($ctx, 'contract-status')) { $sid = (string) contract_status_default_id($pdo); }
                elseif (!contract_status_valid($pdo, $sid, true)) { fail(400, 'Status düzgün deyil.'); }
                $body['statusId'] = $sid !== '' ? $sid : null;
                $body['statusTarix'] = $sid !== '' ? baku_today() : null;
            }
            $why = authz_write_denied($ctx, $col, 'POST', $col === 'contracts' ? array_diff_key($body, ['statusId' => 1, 'statusTarix' => 1]) : $body);
            if ($why === '') { $why = authz_scope_write_denied($pdo, $ctx, $col, 'POST', null, $body); }
            if ($why !== '') { api_deny($why); }
            $why = period_write_check($pdo, $ctx, $col, 'POST', null, $body);   // bağlanmış hesabat ayı (QAYDALAR 40)
            if ($why !== '') { fail(409, $why); }

            // Ödənişin təhsilatçısı: müqavilənin HAZIRKI təhsilatçısı (server özü yazır, brauzerin göndərdiyi nəzərə alınmır).
            // Təhsilatçı təyin olunmayıbsa ödəniş də, geri qaytarma da qəbul edilmir.
            // İstifadəçi ödəniş ekranında başqa təhsilatçı seçibsə (reassignCollectorId): müqavilənin təhsilatçısı
            // "Təhsilatçı dəyişikliyi" qaydası ilə dəyişdirilir (cari təyinat bu günlə bağlanır, seçilən bu gündən təyin olunur)
            // və ödəniş yeni təhsilatçıya yazılır — hamısı BİR əməliyyatda. Hüquq: "Təhsilatçı dəyişikliyi" → Dəyişiklik.
            $reassignTo = null;
            $clientId = '';
            $viaMobile = ($col === 'payments' && !empty($body['viaMobile']));   // Təhsilat (mobil) ekranından — ödəniş SMS-i (QAYDALAR 42)
            unset($body['viaMobile']);
            if ($col === 'payments') {
                // Təhsilatçıya bağlı istifadəçi: yalnız bu günün tarixi, yalnız adi ödəniş, təhsilatçı dəyişikliyi yox
                $why = authz_collector_payment_denied($ctx, $body);
                if ($why !== '') { api_deny($why); }
                // Təkrar göndərməyə qarşı (mobil internet): brauzer hər cəhdə unikal clientId verir; eyni id ikinci dəfə yazılmır
                $clientId = (string) ($body['clientId'] ?? '');
                if ($clientId !== '') {
                    if (!preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $clientId)) { fail(400, 'clientId düzgün deyil'); }
                    $ex = $pdo->prepare("SELECT * FROM payments WHERE id = ?");
                    $ex->execute([$clientId]);
                    $exRow = $ex->fetch();
                    if ($exRow) {
                        if ((string) $exRow['contractId'] !== (string) ($body['contractId'] ?? '')) { fail(409, 'Bu ödəniş nömrəsi artıq istifadə olunub.'); }
                        $out = row_out($exRow, $schema); $out['_duplicate'] = true;
                        if ($viaMobile) { $smsSt = sms_payment_status($pdo, $exRow['id']); if ($smsSt !== null) { $out['_sms'] = $smsSt; } }   // təkrar sorğu — SMS yenidən getmir
                        json_out($out);   // artıq yazılıb — ikinci dəfə yazılmır, eyni cavab qaytarılır
                        exit;
                    }
                }
                $cid = (string) ($body['contractId'] ?? '');
                if (contract_is_closed($pdo, $cid)) { fail(409, CONTRACT_CLOSED_MSG); }
                if ((string) ($body['emeliyyatNovu'] ?? '') === 'Endirim') {
                    // Endirim / borcun silinməsi: pul deyil — təhsilatçı yazılmır; səbəb məcburi; məbləğ > 0 və qalıq borcdan çox olmamalı
                    $why = discount_prepare($pdo, $cid, $body, null);
                    if ($why !== '') { fail(400, $why); }
                    $body['collectorId'] = null;
                    unset($body['reassignCollectorId']);
                } else {
                    $pc = payment_collector_for_contract($pdo, $cid);
                    $want = (string) ($body['reassignCollectorId'] ?? '');
                    if ($want !== '' && $want !== $pc) {
                        $why = authz_write_denied($ctx, 'contracts', 'PUT', ['tehsilatciTeyinatlari' => []]);
                        if ($why === '') { $why = authz_scope_write_denied($pdo, $ctx, 'contracts', 'PUT', $cid, ['tehsilatciTeyinatlari' => []]); }
                        if ($why !== '') { api_deny($why); }
                        $chk = $pdo->prepare("SELECT 1 FROM collectors WHERE id = ?");
                        $chk->execute([$want]);
                        if (!$chk->fetchColumn()) { fail(400, 'Seçilən təhsilatçı tapılmadı.'); }
                        $reassignTo = $want;
                        $pc = $want;
                        if (audit_op_context()[0] === null) {   // logda müqavilə dəyişikliyi və ödəniş bir əməliyyat kimi qruplaşsın
                            $_SERVER['HTTP_X_OP_ID'] = make_uuid();
                            $_SERVER['HTTP_X_OP_LABEL'] = rawurlencode('Ödəniş + təhsilatçı dəyişikliyi');
                        }
                    }
                    if ($pc === null) { fail(400, PAYMENT_NO_COLLECTOR_MSG); }
                    $body['collectorId'] = $pc;
                }
            }

            if ($col === 'collector_reports') {
                [$err, $body] = collector_report_prepare($pdo, $body, null, null);
                if ($err !== '') { fail(400, $err); }
            }
            if (isset(PERSON_COLS[$col])) {   // işə qəbul / işdən çıxma tarixi (QAYDALAR 55)
                [$err, $body] = person_dates_prepare($body, null);
                if ($err !== '') { fail(400, $err); }
            }
            if ($col === 'contracts') {   // satıcı müqavilə tarixində, təhsilatçı/kurator təyinatın başlanğıcında işləməlidir
                $why = person_contract_check($pdo, $body, null);
                if ($why !== '') { fail(400, $why); }
            }
            if ($reassignTo !== null) {
                $why = person_left_msg($pdo, 'collectors', $reassignTo, baku_today(), 'təyinat tarixi');
                if ($why !== '') { fail(400, $why); }
            }
            if ($col === 'lookup_types' || $col === 'lookup_values') {
                [$err, $body] = lookup_prepare($pdo, $col, $body, null);
                if ($err !== '') { fail(400, $err); }
            }
            if ($col === 'company_debts' || $col === 'company_debt_ops') {
                [$err, $body] = cd_prepare($pdo, $col, $body, null);
                if ($err !== '') { fail(400, $err); }
            }
            if (isset(INV_COLS[$col])) {   // anbar kitabçaları (QAYDALAR 65)
                [$err, $body] = inv_prepare($pdo, $col, $body, null);
                if ($err !== '') { fail(400, $err); }
            }
            if ($col === 'contract_calls') {   // zəng: bağlı müqaviləyə yazılmır; vaxt, əməkdaş və vəziyyət serverdən
                if (contract_is_closed($pdo, (string) ($body['contractId'] ?? ''))) { fail(409, CONTRACT_CLOSED_MSG); }
                [$err, $body] = call_prepare($pdo, $ctx, $body, null);
                if ($err !== '') { fail(400, $err); }
            }

            $newId = ($clientId !== '') ? strtolower($clientId) : make_uuid();
            $now = date('Y-m-d H:i:s');
            $cols = ['id', 'createdAt'];
            $placeholders = [':id', ':createdAt'];
            $params = [':id' => $newId, ':createdAt' => $now];
            foreach ($schema as [$name, $type]) {
                $cols[] = "`$name`";
                $placeholders[] = ":$name";
                $params[":$name"] = cast_in($body[$name] ?? null, $type);
            }
            // Serverin özünün yazdığı sütunlar (müştəri bunları göndərə BİLMƏZ)
            if ($col === 'contracts') {
                $cols[] = '`currentCollectorId`'; $placeholders[] = ':__cc';
                $params[':__cc'] = derive_current_assignee($body['tehsilatciTeyinatlari'] ?? [], 'collectorId');
                $cols[] = '`currentCuratorId`'; $placeholders[] = ':__ck';
                $params[':__ck'] = derive_current_assignee($body['kuratorTeyinatlari'] ?? [], 'curatorId');
            }
            if ($col === 'customers') {
                $cols[] = '`createdBy`'; $placeholders[] = ':__cb';
                $params[':__cb'] = (string) ($ctx['id'] ?? '');
            }
            $sql = "INSERT INTO `$col` (" . implode(',', $cols) . ") VALUES (" . implode(',', $placeholders) . ")";

            // Əlavə və onun logu eyni əməliyyatda: log yazılmasa əlavə də olmur
            $pdo->beginTransaction();
            try {
                if ($reassignTo !== null) {
                    $cs = $SCHEMA['contracts'];
                    $cSel = $pdo->prepare("SELECT * FROM contracts WHERE id = :id FOR UPDATE");
                    $cSel->execute([':id' => $body['contractId']]);
                    $cOld = row_out($cSel->fetch(), $cs);
                    $newList = collector_reassign_list($cOld['tehsilatciTeyinatlari'], $reassignTo, baku_today());
                    $pdo->prepare("UPDATE contracts SET tehsilatciTeyinatlari = :t, currentCollectorId = :cc WHERE id = :id")
                        ->execute([':t' => cast_in($newList, 'json'), ':cc' => derive_current_assignee($newList, 'collectorId'), ':id' => $body['contractId']]);
                    $cSel2 = $pdo->prepare("SELECT * FROM contracts WHERE id = :id");
                    $cSel2->execute([':id' => $body['contractId']]);
                    audit_log_update($pdo, 'contracts', $cs, $cOld, row_out($cSel2->fetch(), $cs));
                }
                $pdo->prepare($sql)->execute($params);
                $sel = $pdo->prepare("SELECT * FROM `$col` WHERE id = :id");
                $sel->execute([':id' => $newId]);
                $rowOut = row_out($sel->fetch(), $schema);
                audit_log_create($pdo, $col, $schema, $rowOut);
                if ($col === 'payments' && ($plk = period_closed_label($pdo, $rowOut['odemeTarixi'] ?? '')) !== '') {   // bağlanmış aya yeni ödəniş (QAYDALAR 46)
                    audit_insert($pdo, ['action' => 'PERIOD_WRITE', 'entity' => 'payments', 'entityId' => $rowOut['id'], 'contractId' => $rowOut['contractId'] ?? null,
                        'entityLabel' => 'Ödəniş ' . number_format((float) $rowOut['meblag'], 2, '.', '') . ' ₼, ' . period_fmt((string) $rowOut['odemeTarixi']),
                        'summary' => 'Bağlanmış aya yazı: ödəniş ' . number_format((float) $rowOut['meblag'], 2, '.', '') . ' ₼, tarix ' . period_fmt((string) $rowOut['odemeTarixi']) . ' (' . $plk . ')',
                        'changes' => [['l' => 'Hesabat ayı', 'n' => $plk]]]);
                }
                if ($col === 'contracts' && ($plk = period_closed_label($pdo, $rowOut['tarix'] ?? '')) !== '') {   // bağlanmış aya yeni müqavilə (QAYDALAR 46)
                    audit_insert($pdo, ['action' => 'PERIOD_WRITE', 'entity' => 'contracts', 'entityId' => $rowOut['id'], 'contractId' => $rowOut['id'],
                        'entityLabel' => 'Müqavilə ' . $rowOut['nomre'] . ', ' . period_fmt((string) $rowOut['tarix']),
                        'summary' => 'Bağlanmış aya yazı: müqavilə ' . $rowOut['nomre'] . ', tarix ' . period_fmt((string) $rowOut['tarix']) . ' (' . $plk . ')',
                        'changes' => [['l' => 'Hesabat ayı', 'n' => $plk]]]);
                }
                if ($col === 'contracts' && count((array) ($rowOut['mehkemeQeydleri'] ?? [])) > 0) {   // məhkəmə qeydi ilə yaradılan müqavilə
                    $courtRow = contract_status_court($pdo, $newId);
                    if ($courtRow !== null) { $rowOut = $courtRow; }
                }
                if ($col === 'lookup_values') { lookup_after_write($pdo, $rowOut); }
                if ($col === 'company_debt_ops') { cd_recalc_state($pdo, $rowOut['debtId']); }
                // Ödənişdən sonra müqavilə statusu (Gecikmə→Normal, →Bağlı, Bağlı→geri) — eyni əməliyyatda, loga "Avtomatik"
                $stChanged = ($col === 'payments') ? contract_status_auto($pdo, $rowOut['contractId'] ?? '', 'ödəniş') : null;
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                // eyni clientId ilə paralel ikinci sorğu: birincisi artıq yazıb — onun nəticəsini qaytar
                if ($clientId !== '' && $e instanceof PDOException && (string) $e->getCode() === '23000') {
                    $ex = $pdo->prepare("SELECT * FROM payments WHERE id = ?");
                    $ex->execute([$newId]);
                    $exRow = $ex->fetch();
                    if ($exRow) { $out = row_out($exRow, $schema); $out['_duplicate'] = true; json_out($out); exit; }
                }
                throw $e;
            }
            if ($reassignTo !== null || $stChanged !== null) {
                // brauzer müqavilənin yeni təyinatlarını / statusunu yeniləsin (istifadəçinin oxuma səviyyəsinə görə kəsilmiş)
                $cSel3 = $pdo->prepare("SELECT * FROM contracts WHERE id = :id");
                $cSel3->execute([':id' => $rowOut['contractId']]);
                $tier = authz_read_tier($ctx, 'contracts');
                if ($tier !== null) { $rowOut['_contract'] = authz_project(row_out($cSel3->fetch(), $SCHEMA['contracts']), 'contracts', $tier, $SCHEMA['contracts']); }
            }
            // Ödəniş SMS-i: YALNIZ mobil ekrandan («Təhsilat (mobil)» → Dəyişiklik), adi ödəniş; ödəniş artıq yazılıb — SMS xətası ona təsir etmir
            if ($viaMobile && authz_can($ctx, 'collector-mobile', 2) && (string) ($rowOut['emeliyyatNovu'] ?? '') === 'Ödəniş' && (float) ($rowOut['meblag'] ?? 0) > 0) {
                try { $rowOut['_sms'] = sms_after_payment($pdo, $ctx, $rowOut); }
                catch (Throwable $e) { error_log('sms_after_payment: ' . $e->getMessage()); $rowOut['_sms'] = ['status' => 'failed', 'text' => 'SMS göndərilmədi: server xətası']; }
            }
            json_out($rowOut);
            break;

        case 'PUT':
            if (!$id) { fail(400, 'id parametri lazımdır'); }
            $body = json_decode(file_get_contents('php://input'), true);
            if (!is_array($body)) { $body = []; }
            $statusDate = null;
            if ($col === 'contracts') {
                unset($body['statusTarix']);   // statusun tarixini yalnız server yazır
                if (array_key_exists('statusId', $body)) {
                    $cs = $pdo->prepare("SELECT statusId FROM contracts WHERE id = ?");
                    $cs->execute([(string) $id]);
                    $curSid = (string) $cs->fetchColumn();
                    $sid = (string) ($body['statusId'] ?? '');
                    if ($sid === $curSid) { unset($body['statusId']); }   // dəyişməyibsə status hüququ tələb olunmur
                    elseif ($sid === '' || !contract_status_valid($pdo, $sid, true)) { fail(400, 'Status düzgün deyil.'); }
                    else { $statusDate = baku_today(); }
                }
            }
            $why = authz_write_denied($ctx, $col, 'PUT', $body);
            if ($why === '') { $why = authz_scope_write_denied($pdo, $ctx, $col, 'PUT', $id, $body); }
            if ($why !== '') { api_deny($why); }
            // Bağlı müqavilə: yalnız statusun özü dəyişdirilə bilər (başqa sahə ilə birlikdə yox)
            if ($col === 'contracts' && contract_is_closed($pdo, $id) && array_keys($body) !== ['statusId']) { fail(409, CONTRACT_CLOSED_MSG); }
            $why = period_write_check($pdo, $ctx, $col, 'PUT', $id, $body);   // bağlanmış hesabat ayı (QAYDALAR 40)
            if ($why !== '') { fail(409, $why); }
            if ($col === 'payments') {
                $why = authz_payment_row_denied($pdo, $ctx, $id);   // "Geri qaytarma" sətri → "Mal qaytarılması" hüququ
                if ($why !== '') { api_deny($why); }
                $pc0 = $pdo->prepare("SELECT contractId FROM payments WHERE id = ?");
                $pc0->execute([(string) $id]);
                if (contract_is_closed($pdo, (string) $pc0->fetchColumn())) { fail(409, CONTRACT_CLOSED_MSG); }
                // Ödənişin təhsilatçısı və müqaviləsi redaktədə dəyişmir (yalnız məbləğ, tarix, qeyd)
                unset($body['collectorId'], $body['contractId'], $body['reassignCollectorId']);
                $pn = $pdo->prepare("SELECT * FROM payments WHERE id = ?");
                $pn->execute([(string) $id]);
                $pRow = $pn->fetch();
                if ($pRow && ((string) $pRow['emeliyyatNovu'] === 'Endirim' || (string) ($body['emeliyyatNovu'] ?? '') === 'Endirim')) {
                    // endirimin növü dəyişmir (nə ödənişə, nə ödənişdən endirimə); məbləğ/tarix/səbəb yoxlanır
                    if ((string) $pRow['emeliyyatNovu'] !== 'Endirim' || (array_key_exists('emeliyyatNovu', $body) && (string) $body['emeliyyatNovu'] !== 'Endirim')) { fail(400, 'Endirimin növü dəyişdirilə bilməz.'); }
                    $why = discount_prepare($pdo, (string) $pRow['contractId'], array_merge(row_out($pRow, $schema), $body), row_out($pRow, $schema));
                    if ($why !== '') { fail(400, $why); }
                }
                if (array_key_exists('meblag', $body)) {
                    $st = $pdo->prepare("SELECT emeliyyatNovu FROM payments WHERE id = ?");
                    $st->execute([(string) $id]);
                    $isRet = (($body['emeliyyatNovu'] ?? $st->fetchColumn()) === 'Geri qaytarma');
                    $m = (float) $body['meblag'];
                    if ($m == 0 || ($isRet && $m > 0) || (!$isRet && $m < 0)) {
                        fail(400, 'Məbləğ düzgün deyil' . ($isRet ? ' (geri qaytarma mənfi yazılır).' : ' (müsbət olmalıdır).'));
                    }
                }
            }

            if ($col === 'collector_reports') {
                $o = $pdo->prepare("SELECT * FROM collector_reports WHERE id = ?");
                $o->execute([$id]);
                $oRow = $o->fetch();
                if (!$oRow) { fail(404, 'Qeyd tapılmadı'); }
                [$err, $body] = collector_report_prepare($pdo, $body, row_out($oRow, $schema), $id);
                if ($err !== '') { fail(400, $err); }
            }
            if ($col === 'lookup_types' || $col === 'lookup_values') {
                $o = $pdo->prepare("SELECT * FROM `$col` WHERE id = ?");
                $o->execute([$id]);
                $oRow = $o->fetch();
                if (!$oRow) { fail(404, 'Qeyd tapılmadı'); }
                [$err, $body] = lookup_prepare($pdo, $col, $body, row_out($oRow, $schema));
                if ($err !== '') { fail(400, $err); }
            }
            if ($col === 'company_debts' || $col === 'company_debt_ops') {
                $o = $pdo->prepare("SELECT * FROM `$col` WHERE id = ?");
                $o->execute([$id]);
                $oRow = $o->fetch();
                if (!$oRow) { fail(404, 'Qeyd tapılmadı'); }
                [$err, $body] = cd_prepare($pdo, $col, $body, row_out($oRow, $schema));
                if ($err !== '') { fail(400, $err); }
            }
            if (isset(INV_COLS[$col])) {   // anbar kitabçaları (QAYDALAR 65)
                $o = $pdo->prepare("SELECT * FROM `$col` WHERE id = ?");
                $o->execute([$id]);
                $oRow = $o->fetch();
                if (!$oRow) { fail(404, 'Qeyd tapılmadı'); }
                [$err, $body] = inv_prepare($pdo, $col, $body, row_out($oRow, $schema));
                if ($err !== '') { fail(400, $err); }
            }
            if ($col === 'contract_calls') {   // yalnız yazan əməkdaş və yalnız həmin gün (admin — həmişə); bağlı müqavilədə — yox
                $o = $pdo->prepare("SELECT * FROM contract_calls WHERE id = ?");
                $o->execute([$id]);
                $oRow = $o->fetch();
                if (!$oRow) { fail(404, 'Qeyd tapılmadı'); }
                if (contract_is_closed($pdo, (string) $oRow['contractId'])) { fail(409, CONTRACT_CLOSED_MSG); }
                $why = call_edit_denied($ctx, $oRow);
                if ($why !== '') { api_deny($why); }
                [$err, $body] = call_prepare($pdo, $ctx, $body, row_out($oRow, $schema));
                if ($err !== '') { fail(400, $err); }
            }

            $sets = [];
            $params = [':id' => $id];
            foreach ($schema as [$name, $type]) {
                if (array_key_exists($name, $body)) {
                    $sets[] = "`$name` = :$name";
                    $params[":$name"] = cast_in($body[$name], $type);
                }
            }
            // Hazırkı təhsilatçı/kurator tarixçədən YENİDƏN hesablanır (əhatə sütunları həmişə tarixçəyə uyğun qalır)
            if ($col === 'contracts') {
                if (array_key_exists('tehsilatciTeyinatlari', $body)) {
                    $sets[] = '`currentCollectorId` = :__cc';
                    $params[':__cc'] = derive_current_assignee($body['tehsilatciTeyinatlari'], 'collectorId');
                }
                if (array_key_exists('kuratorTeyinatlari', $body)) {
                    $sets[] = '`currentCuratorId` = :__ck';
                    $params[':__ck'] = derive_current_assignee($body['kuratorTeyinatlari'], 'curatorId');
                }
                if ($statusDate !== null) { $sets[] = '`statusTarix` = :__st'; $params[':__st'] = $statusDate; }
            }

            $pdo->beginTransaction();
            try {
                // Köhnə vəziyyəti oxuyuruq (log üçün "köhnə → yeni"); eyni qeydin paralel dəyişməsi növbəyə düşür
                $sel = $pdo->prepare("SELECT * FROM `$col` WHERE id = :id FOR UPDATE");
                $sel->execute([':id' => $id]);
                $oldRow = $sel->fetch();
                if (!$oldRow) {
                    $pdo->rollBack();
                    fail(404, 'Qeyd tapılmadı');
                }
                $oldOut = row_out($oldRow, $schema);
                // işə qəbul / işdən çıxma (QAYDALAR 55): köhnə vəziyyət FOR UPDATE ilə oxunandan sonra yoxlanır
                if (isset(PERSON_COLS[$col])) {
                    [$err, $_b] = person_dates_prepare($body, $oldOut);
                    if ($err !== '') { $pdo->rollBack(); fail(400, $err); }
                    foreach (['iseQebulTarixi', 'isdenCixmaTarixi'] as $_f) { if (array_key_exists($_f, $_b)) $params[":$_f"] = cast_in($_b[$_f], 'date'); }
                }
                if ($col === 'contracts') {
                    $why = person_contract_check($pdo, array_merge($oldOut, $body), $oldOut);
                    if ($why !== '') { $pdo->rollBack(); fail(400, $why); }
                }

                if (!empty($sets)) {
                    $pdo->prepare("UPDATE `$col` SET " . implode(',', $sets) . " WHERE id = :id")->execute($params);
                }

                $sel2 = $pdo->prepare("SELECT * FROM `$col` WHERE id = :id");
                $sel2->execute([':id' => $id]);
                $newOut = row_out($sel2->fetch(), $schema);
                audit_log_update($pdo, $col, $schema, $oldOut, $newOut);  // dəyişiklik yoxdursa heç nə yazmır
                // Məhkəmə qeydi əlavə olunubsa (say artıb) → status «Məhkəmə» (lookups.php → contract_status_court)
                if ($col === 'contracts' && array_key_exists('mehkemeQeydleri', $body)
                    && count((array) ($newOut['mehkemeQeydleri'] ?? [])) > count((array) ($oldOut['mehkemeQeydleri'] ?? []))) {
                    $courtRow = contract_status_court($pdo, $id);
                    if ($courtRow !== null) { $newOut = $courtRow; }
                }
                if ($col === 'lookup_values') { lookup_after_write($pdo, $newOut); }
                if ($col === 'company_debt_ops') { cd_recalc_state($pdo, $newOut['debtId']); }
                if ($col === 'company_debts') { cd_recalc_state($pdo, $newOut['id']); }
                $stChanged = ($col === 'payments') ? contract_status_auto($pdo, $newOut['contractId'] ?? '', 'ödəniş dəyişdirildi') : null;
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
            if ($stChanged !== null) { $newOut['_contract'] = api_contract_for_client($stChanged); }
            if (($col === 'contracts' || $col === 'customers') && !empty($oldRow['fieldSaleId'])) { $newOut['_fs'] = 1; }
            // işdən çıxma tarixi yazılıb/dəyişib: təhsilatçının/kuratorun açıq müqavilələri — brauzer xəbərdarlıq göstərir (yazı dayanmır)
            if (($col === 'collectors' || $col === 'curators') && !empty($newOut['isdenCixmaTarixi']) && ($newOut['isdenCixmaTarixi'] ?? null) !== ($oldOut['isdenCixmaTarixi'] ?? null)) {
                $newOut['_openContracts'] = person_open_contracts($pdo, $col, $id);
            }
            json_out($newOut);
            break;

        case 'DELETE':
            if (!$id) { fail(400, 'id parametri lazımdır'); }
            $why = authz_write_denied($ctx, $col, 'DELETE', []);
            if ($why === '') { $why = authz_scope_write_denied($pdo, $ctx, $col, 'DELETE', $id, []); }
            if ($why === '' && $col === 'payments') { $why = authz_payment_row_denied($pdo, $ctx, $id); }
            if ($why !== '') { api_deny($why); }
            $why = period_write_check($pdo, $ctx, $col, 'DELETE', $id, []);   // bağlanmış hesabat ayı (QAYDALAR 40)
            if ($why !== '') { fail(409, $why); }
            if ($col === 'lookup_types' || $col === 'lookup_values') {
                $why = lookup_delete_denied($pdo, $col, $id);
                if ($why !== '') { fail(400, $why); }
            }
            if ($col === 'contracts' && contract_is_closed($pdo, $id)) { fail(409, CONTRACT_CLOSED_MSG); }
            if (isset(PERSON_COLS[$col])) {   // istifadə olunan satıcı/təhsilatçı/kurator silinmir — işdən çıxma tarixi yazılır (QAYDALAR 55)
                $why = person_delete_denied($pdo, $col, $id);
                if ($why !== '') { fail(409, $why); }
            }
            if ($col === 'company_debts' || $col === 'company_debt_ops') {
                $why = cd_delete_denied($pdo, $col, $id);
                if ($why !== '') { fail(400, $why); }
            }
            if (isset(INV_COLS[$col])) {
                $why = inv_delete_denied($pdo, $col, $id);
                if ($why !== '') { fail(409, $why); }
            }
            if ($col === 'salespeople') {   // anbarı olan satıcı silinmir (QAYDALAR 65)
                $why = inv_salesperson_delete_denied($pdo, $id);
                if ($why !== '') { fail(409, $why); }
            }
            if ($col === 'payments' || $col === 'contract_calls') {
                $pc0 = $pdo->prepare("SELECT contractId FROM `$col` WHERE id = ?");
                $pc0->execute([(string) $id]);
                if (contract_is_closed($pdo, (string) $pc0->fetchColumn())) { fail(409, CONTRACT_CLOSED_MSG); }
            }
            $stChanged = null;

            $pdo->beginTransaction();
            try {
                $sel = $pdo->prepare("SELECT * FROM `$col` WHERE id = :id FOR UPDATE");
                $sel->execute([':id' => $id]);
                $oldRow = $sel->fetch();
                if ($oldRow) {
                    $oldOut = row_out($oldRow, $schema);
                    $pdo->prepare("DELETE FROM `$col` WHERE id = :id")->execute([':id' => $id]);
                    audit_log_delete($pdo, $col, $schema, $oldOut);
                    if ($col === 'payments') { $stChanged = contract_status_auto($pdo, $oldOut['contractId'] ?? '', 'ödəniş silindi'); }
                    if ($col === 'company_debt_ops') { cd_recalc_state($pdo, $oldOut['debtId'] ?? ''); }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
            json_out($stChanged !== null ? ['ok' => true, '_contract' => api_contract_for_client($stChanged)] : ['ok' => true]);
            break;

        default:
            fail(405, 'Bu metod dəstəklənmir');
    }
} catch (Throwable $e) {
    fail(500, 'Verilənlər bazası xətası. ' . sec_public_error($e));
}
