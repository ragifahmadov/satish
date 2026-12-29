<?php
// Server tərəfli hesabat məlumatı (yalnız lazım olan interval/sətirlər, tam cədvəl yüklənmir).
//   GET report-api.php?report=collections&from=YYYY-MM-DD&to=YYYY-MM-DD&collector=(boş | vergüllə siyahı: uuid və/və ya __none__)
//
// QAYDALAR (QAYDALAR.md):
//  * Hüquq serverdə yoxlanılır (perm_screens açarı); icazəsiz cəhd loga ACCESS_DENIED kimi düşür.
//  * Məlumat YALNIZ permissions.php-dəki əhatə funksiyalarından keçərək oxunur.
//  * Hesabata baxış loga yazılmır (digər hesabatlar kimi); Excel export export-log.php ilə yazılır.
header('Content-Type: application/json; charset=utf-8');
$t0 = microtime(true);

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
// Vaxt ölçüsü (Server-Timing, F12 → Network → Timing): boot = PHP faylları, db = MySQL qoşulması, auth = giriş/hüquq yoxlaması
$tm = ['boot' => (microtime(true) - $t0) * 1000];
$t1 = microtime(true); get_pdo(); $tm['db'] = (microtime(true) - $t1) * 1000;
$t1 = microtime(true);
require_login(true);
$ctx = current_user();
$pdo = get_pdo();
$tm['auth'] = (microtime(true) - $t1) * 1000;
function report_timing_header($t0, $tm) {
    $p = [];
    foreach ($tm as $k => $v) { $p[] = $k . ';dur=' . round($v, 1); }
    $p[] = 'total;dur=' . round((microtime(true) - $t0) * 1000, 1);
    header('Server-Timing: ' . implode(', ', $p));
}

// hesabat açarı => ona baxış üçün lazım olan ekran açarı (permissions.php → perm_screens)
$REPORT_SCREENS = [
    'collections' => 'report-collections',
    'contracts' => 'report-contracts',
    'debtor-sales' => 'report-debtor-sales',
    'monthly-plan' => 'report-monthly-plan',
    'debt-payments' => 'report-debt-payments',
    'calls' => 'report-calls',
    'closing' => 'report-closing',
    'discounts' => 'report-discounts',
    'sms' => 'report-sms',
    'risky-nofin' => 'report-risky-nofin',   // Hesabat: FİN-siz riskli müştərilər (QAYDALAR 59)
    'collector-plan' => 'report-collector-plan',   // Hesabat: Təhsilatçılar üzrə plan (əvvəl «Təhsilatçı hesabatları» ekranının tabı idi)
    'dashboard' => 'dashboard',
    'period-summary' => 'report-period-summary',
    'stock-balance' => 'report-stock',        // Hesabat: Anbar qalıqları (QAYDALAR 66) — müqaviləyə bağlı deyil, əhatə yoxdur
    'stock-moves' => 'report-stock-moves',    // Hesabat: Mal hərəkəti (QAYDALAR 66)
    'daily-payments' => 'report-daily-payments',   // Hesabat: Gündəlik ödənişlər (təhsilatçılar üzrə) — QAYDALAR 63   // Hesabat: Ayın yekunu + ayların müqayisəsi (QAYDALAR 61)   // İdarə paneli: bütün kartlar bir sorğuda (QAYDALAR 60) — müqavilə/müştəri siyahısı brauzerə yüklənmir
];

$report = (string) ($_GET['report'] ?? '');
if (!isset($REPORT_SCREENS[$report])) { fail(400, 'Naməlum hesabat'); }
// Təhsilatçıya bağlı istifadəçi "Mənim ödənişlərim" (mobil) üçün Təhsilat (mobil) hüququ ilə də baxa bilər —
// onun üçün sətirlər yalnız öz ödənişləridir (authz_payment_collector_scope)
$mobileOwn = ($report === 'collections' && !empty($ctx['collectorId']) && authz_can($ctx, 'collector-mobile', 1));
// Təhsilatçıya bağlı istifadəçi (mobil) yalnız "Mənim ödənişlərim"i görür — digər hesabatlara girişi yoxdur
if (!empty($ctx['collectorId']) && $report !== 'collections') {
    audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: hesabat — ' . $report . ' (təhsilatçı istifadəçisi)', ['entity' => 'reports']);
    fail(403, 'Bu hesabata baxmaq üçün icazəniz yoxdur.');
}
if (!$mobileOwn && !authz_can($ctx, $REPORT_SCREENS[$report], 1)) {
    audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: hesabat — ' . $report, ['entity' => 'reports']);
    fail(403, 'Bu hesabata baxmaq üçün icazəniz yoxdur.');
}

function report_date_param($name) {
    $v = (string) ($_GET[$name] ?? '');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        fail(400, 'Tarix düzgün deyil (' . $name . ')');
    }
    return $v;
}

/* ---------- İdarə paneli (QAYDALAR 60) ----------
   Əvvəl brauzer bütün müqavilələri + müştəriləri yükləyib kartları özü hesablayırdı; indi hamısı burada, bir sorğuda.
   Qaydalar köhnə brauzer hesabı ilə EYNİDİR (phpit [AQ] tutuşdurur):
     açıq = status «Bağlı» deyil VƏ yarımçıq (sahə satışı) deyil;
     Ümumi satış = Σ(məbləğ − geri qaytarma); Toplanmış = Σ(ödəniş − endirim + ilkin); Qalan borc = Σ(xalis − ilkin − ödəniş(endirim daxil));
     dövr [from, to) — to daxil DEYİL (brauzerdəki dashPeriod: hesabat ayı və ya «5-dən 5-dək»);
     Toplanan = dövrdə ödənişlər (geri qaytarma/endirim xaric); Bağlanan = status Bağlı, status tarixi dövrdə;
     Yeni = yarımçıq olmayan, müqavilə tarixi dövrdə (bağlananlar da), satış = ümumi məbləğ;
     Geri qaytarma/Endirim = bütün görünən müqavilələr (bağlılar da) — cəmi + dövrdə (api.php agg=ret ilə eyni);
     pid bağlanmış ayındırsa — «anlıq» kartlar ayın şəklindən (period_snapshot_summary).
   Əhatə: authz_contract_scope (admin/əhatəsiz üçün əlavə şərt yoxdur). */
if ($report === 'dashboard') {
    $from = report_date_param('from');
    $to = report_date_param('to');
    if ($from >= $to) { fail(400, 'Başlanğıc tarixi son tarixdən kiçik olmalıdır.'); }
    if ((strtotime($to) - strtotime($from)) > 400 * 86400) { fail(400, 'Dövr çox uzundur.'); }
    $snapshot = null;
    $pid = (string) ($_GET['pid'] ?? '');
    if ($pid !== '') {
        $per = null;
        foreach (periods_all($pdo, true) as $p) { if ((string) $p['id'] === $pid) { $per = $p; break; } }
        if ($per === null) { fail(404, 'Hesabat ayı tapılmadı.'); }
        if ($per['status'] === 'bagli') { $snapshot = period_snapshot_summary($pdo, $ctx, $per); }
    }

    $GLOBALS['DASH_TIMING'] = [];
    $d = dash_summary($pdo, $ctx, $from, $to);
    report_timing_header($t0, $tm + $GLOBALS['DASH_TIMING']);
    echo json_encode(array_merge(['from' => $from, 'to' => $to], $d, ['snapshot' => $snapshot]), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Gündəlik ödənişlər — təhsilatçılar üzrə (QAYDALAR 63) ----------
   Sətir = gün (from..to, hamısı), sütun = təhsilatçı, xana = həmin gün QƏBUL ETDİYİ ödənişlərin cəmi
   (Təhsilat hesabatının «Toplanmış»ı ilə eyni: geri qaytarma və endirim xaric; ilkin ödəniş daxil deyil). Əhatə — authz_payment_collector_scope.
   Sütunlar: dövrdə işləyən təhsilatçılar (işə qəbul ≤ son, işdən çıxma boş və ya ≥ başlanğıc; əhatəli istifadəçidə — əhatədəki təhsilatçılar)
   + dövrdə ödənişi olan digərləri («left») + «Təyin olunmayıb» (yalnız ödəniş varsa). collector = uuid | __none__ (boş = hamısı). */
/* ---------- Anbar qalıqları (QAYDALAR 66) ----------
   date (günün sonuna), warehouse (boş = hamısı). Say — reyestrdən (anbar × mal); orta maya MAL ÜZRƏ BİR (bütün anbarlar: Σ maya ÷ Σ say);
   dəyər = say × orta maya. Cavab: goods (adlar), warehouses, cells [{g, w, q}], avg {g: orta maya}. */
if ($report === 'stock-balance') {
    $date = report_date_param('date');
    $wh = (string) ($_GET['warehouse'] ?? '');
    $avg = [];
    $st = $pdo->prepare("SELECT goodsId, SUM(say) AS q, SUM(maya) AS c FROM stock_moves WHERE tarix <= ? GROUP BY goodsId");
    $st->execute([$date]);
    foreach ($st->fetchAll() as $r) { $avg[$r['goodsId']] = (float) $r['q'] > STOCK_EPS ? round((float) $r['c'] / (float) $r['q'], 4) : 0; }
    $sql = "SELECT warehouseId, goodsId, SUM(say) AS q FROM stock_moves WHERE tarix <= ?" . ($wh !== '' ? " AND warehouseId = ?" : '') . " GROUP BY warehouseId, goodsId";
    $st = $pdo->prepare($sql);
    $st->execute($wh !== '' ? [$date, $wh] : [$date]);
    $cells = []; $gIds = [];
    foreach ($st->fetchAll() as $r) {
        if (abs((float) $r['q']) <= STOCK_EPS) continue;
        $cells[] = ['g' => $r['goodsId'], 'w' => $r['warehouseId'], 'q' => round((float) $r['q'], 3)];
        $gIds[$r['goodsId']] = 1;
    }
    $goods = [];
    foreach ($pdo->query("SELECT id, kod, ad, kateqoriyaId, vahid, aktiv FROM goods WHERE xidmet = 0 OR xidmet IS NULL")->fetchAll() as $g) {
        $goods[] = ['id' => $g['id'], 'kod' => (string) $g['kod'], 'ad' => (string) $g['ad'], 'kat' => (string) $g['kateqoriyaId'], 'vahid' => (string) $g['vahid'], 'aktiv' => (int) $g['aktiv']];
    }
    $whs = [];
    foreach ($pdo->query("SELECT id, ad, nov, aktiv FROM warehouses ORDER BY ad")->fetchAll() as $w) { $whs[] = ['id' => $w['id'], 'ad' => $w['ad'], 'nov' => $w['nov'], 'aktiv' => (int) $w['aktiv']]; }
    $avgOut = [];
    foreach ($avg as $g => $a) { $avgOut[$g] = $a; }
    report_timing_header($t0, $tm);
    echo json_encode(['date' => $date, 'warehouse' => $wh, 'goods' => $goods, 'warehouses' => $whs, 'cells' => $cells, 'avg' => (object) $avgOut], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- Mal hərəkəti (QAYDALAR 66) ----------
   from–to (≤ 1 il), warehouse (boş = hamısı), goods (boş = hamısı). Hər (anbar, mal): əvvələ qalıq, giriş, çıxış, sona qalıq — say və maya
   (reyestrdəki maya: mədaxil/ilkin — sənədin məbləği, köçürmə — orta maya ilə). + dövrün hərəkətləri (sənədlə, ≤ 5000). */
if ($report === 'stock-moves') {
    $from = report_date_param('from');
    $to = report_date_param('to');
    if ($from > $to) fail(400, 'Başlanğıc tarixi sondan böyük ola bilməz');
    if ((new DateTime($from))->modify('+1 year') <= new DateTime($to)) fail(400, 'Dövr 1 ildən uzun ola bilməz');
    $wh = (string) ($_GET['warehouse'] ?? ''); $gd = (string) ($_GET['goods'] ?? '');
    $w = []; $p = [];
    if ($wh !== '') { $w[] = 'm.warehouseId = ?'; $p[] = $wh; }
    if ($gd !== '') { $w[] = 'm.goodsId = ?'; $p[] = $gd; }
    $ws = $w ? ' AND ' . implode(' AND ', $w) : '';
    $st = $pdo->prepare("SELECT m.warehouseId AS w, m.goodsId AS g,
            SUM(CASE WHEN m.tarix < ? THEN m.say ELSE 0 END) AS oq, SUM(CASE WHEN m.tarix < ? THEN m.maya ELSE 0 END) AS oc,
            SUM(CASE WHEN m.tarix >= ? AND m.say > 0 THEN m.say ELSE 0 END) AS iq, SUM(CASE WHEN m.tarix >= ? AND m.say > 0 THEN m.maya ELSE 0 END) AS ic,
            SUM(CASE WHEN m.tarix >= ? AND m.say < 0 THEN -m.say ELSE 0 END) AS xq, SUM(CASE WHEN m.tarix >= ? AND m.say < 0 THEN -m.maya ELSE 0 END) AS xc
        FROM stock_moves m WHERE m.tarix <= ?$ws GROUP BY m.warehouseId, m.goodsId");
    $st->execute(array_merge([$from, $from, $from, $from, $from, $from, $to], $p));
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $o = ['w' => $r['w'], 'g' => $r['g'], 'oq' => round((float) $r['oq'], 3), 'oc' => round((float) $r['oc'], 2), 'iq' => round((float) $r['iq'], 3), 'ic' => round((float) $r['ic'], 2),
            'xq' => round((float) $r['xq'], 3), 'xc' => round((float) $r['xc'], 2)];
        $o['cq'] = round($o['oq'] + $o['iq'] - $o['xq'], 3); $o['cc'] = round($o['oc'] + $o['ic'] - $o['xc'], 2);
        if (abs($o['oq']) <= STOCK_EPS && abs($o['iq']) <= STOCK_EPS && abs($o['xq']) <= STOCK_EPS) continue;
        $rows[] = $o;
    }
    $st = $pdo->prepare("SELECT m.tarix, m.warehouseId AS w, m.goodsId AS g, m.say, m.maya, d.id AS docId, d.nov, d.nomre, d.supplierId, d.warehouseId AS dw, d.fromWarehouseId AS dfw
        FROM stock_moves m JOIN stock_docs d ON d.id = m.docId WHERE m.tarix >= ? AND m.tarix <= ?$ws ORDER BY m.tarix, m.seq LIMIT 5000");
    $st->execute(array_merge([$from, $to], $p));
    $moves = [];
    foreach ($st->fetchAll() as $r) {
        $moves[] = ['d' => $r['tarix'], 'w' => $r['w'], 'g' => $r['g'], 'q' => round((float) $r['say'], 3), 'c' => round((float) $r['maya'], 2), 'doc' => $r['docId'], 'nov' => $r['nov'], 'nomre' => $r['nomre'],
            'other' => $r['nov'] === 'kocurme' ? ((float) $r['say'] < 0 ? $r['dw'] : $r['dfw']) : '', 'sup' => (string) $r['supplierId']];
    }
    $goods = [];
    foreach ($pdo->query("SELECT id, kod, ad, vahid FROM goods")->fetchAll() as $g) { $goods[$g['id']] = ['kod' => (string) $g['kod'], 'ad' => (string) $g['ad'], 'vahid' => (string) $g['vahid']]; }
    $whs = []; foreach ($pdo->query("SELECT id, ad FROM warehouses")->fetchAll() as $x) { $whs[$x['id']] = $x['ad']; }
    $sups = []; foreach ($pdo->query("SELECT id, ad FROM suppliers")->fetchAll() as $x) { $sups[$x['id']] = $x['ad']; }
    report_timing_header($t0, $tm);
    echo json_encode(['from' => $from, 'to' => $to, 'rows' => $rows, 'moves' => $moves, 'truncated' => count($moves) >= 5000, 'goods' => (object) $goods, 'warehouses' => (object) $whs, 'suppliers' => (object) $sups], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($report === 'daily-payments') {
    // Bölgü (QAYDALAR 64): day — günlər (from, to); cal — təqvim ayları (mfrom, mto = YYYY-MM, ≤ 12; gələcək aylar boş sətir);
    // per — hesabat ayları (pfrom, pto = ay id-ləri, ≤ 12; açıq ay — bu günə). Xanalar gün üzrə yığılır, sonra ay sətirlərinə toplanır.
    $group = (string) ($_GET['group'] ?? 'day');
    $buckets = null;
    if ($group === 'cal') {
        $mf = (string) ($_GET['mfrom'] ?? ''); $mt = (string) ($_GET['mto'] ?? '');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mf) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mt)) { fail(400, 'Ay düzgün deyil (İİİİ-AA).'); }
        if ($mf > $mt) { fail(400, 'Başlanğıc ayı son aydan böyük ola bilməz.'); }
        $buckets = []; $y = (int) substr($mf, 0, 4); $m = (int) substr($mf, 5, 2);
        while (sprintf('%04d-%02d', $y, $m) <= $mt) {
            if (count($buckets) >= 12) { fail(400, 'Ən çox 12 ay seçilə bilər.'); }
            $k = sprintf('%04d-%02d', $y, $m);
            $buckets[] = ['key' => $k, 'from' => $k . '-01', 'to' => date('Y-m-t', strtotime($k . '-01'))];
            if (++$m > 12) { $m = 1; $y++; }
        }
        $from = $buckets[0]['from']; $to = $buckets[count($buckets) - 1]['to'];
    } elseif ($group === 'per') {
        $all = periods_all($pdo, true);
        $ix = [];
        foreach ($all as $i => $pp) { $ix[(string) $pp['id']] = $i; }
        $pf = (string) ($_GET['pfrom'] ?? ''); $pt = (string) ($_GET['pto'] ?? '');
        if (!isset($ix[$pf]) || !isset($ix[$pt])) { fail(404, 'Hesabat ayı tapılmadı.'); }
        if ($ix[$pf] > $ix[$pt]) { fail(400, 'Başlanğıc ayı son aydan sonra ola bilməz.'); }
        if ($ix[$pt] - $ix[$pf] >= 12) { fail(400, 'Ən çox 12 hesabat ayı seçilə bilər.'); }
        $buckets = [];
        for ($i = $ix[$pf]; $i <= $ix[$pt]; $i++) {
            $pp = $all[$i];
            $buckets[] = ['key' => (string) $pp['id'], 'label' => (string) $pp['ad'], 'from' => (string) $pp['baslama'],
                'to' => $pp['status'] === 'bagli' ? (string) $pp['son'] : baku_today(), 'open' => $pp['status'] !== 'bagli'];
        }
        $from = $buckets[0]['from']; $to = $buckets[count($buckets) - 1]['to'];
    } elseif ($group === 'day') {
        $from = report_date_param('from');
        $to = report_date_param('to');
        if ($from > $to) { fail(400, 'Başlanğıc tarixi son tarixdən böyük ola bilməz.'); }
        if ((strtotime($to) - strtotime($from)) > 366 * 86400) { fail(400, 'Dövr ən çox 1 il ola bilər.'); }
    } else { fail(400, 'Bölgü düzgün deyil.'); }
    $sel = trim((string) ($_GET['collector'] ?? ''));
    if ($sel !== '' && $sel !== '__none__' && !preg_match('/^[0-9a-fA-F-]{36}$/', $sel)) { fail(400, 'Təhsilatçı düzgün deyil'); }
    [$sSql, $params] = authz_payment_collector_scope($ctx, 'p', 'dp');
    $where = ["p.odemeTarixi >= :dfrom", "p.odemeTarixi <= :dto", $sSql,
        "(p.emeliyyatNovu IS NULL OR p.emeliyyatNovu NOT IN ('Geri qaytarma', 'Endirim'))"];
    $params[':dfrom'] = $from; $params[':dto'] = $to;
    if ($sel === '__none__') { $where[] = "(p.collectorId IS NULL OR p.collectorId = '')"; }
    elseif ($sel !== '') { $where[] = "p.collectorId = :dsel"; $params[':dsel'] = $sel; }
    $st = $pdo->prepare("SELECT SUBSTR(p.odemeTarixi, 1, 10) AS d, COALESCE(p.collectorId, '') AS col, SUM(p.meblag) AS s, COUNT(*) AS n
        FROM payments p WHERE " . implode(' AND ', $where) . " GROUP BY SUBSTR(p.odemeTarixi, 1, 10), COALESCE(p.collectorId, '')");
    $st->execute($params);
    $cells = []; $withPay = []; $agg = [];
    foreach ($st->fetchAll() as $r) {
        $d = (string) $r['d']; $col = (string) $r['col'];
        $withPay[$col] = true;
        if ($buckets === null) { $cells[] = ['d' => $d, 'col' => $col, 'sum' => round((float) $r['s'], 2), 'n' => (int) $r['n']]; continue; }
        foreach ($buckets as $b) {
            if ($d >= $b['from'] && $d <= $b['to']) {
                $k = $b['key'] . '|' . $col;
                if (!isset($agg[$k])) $agg[$k] = ['d' => $b['key'], 'col' => $col, 'sum' => 0.0, 'n' => 0];
                $agg[$k]['sum'] += (float) $r['s']; $agg[$k]['n'] += (int) $r['n'];
                break;
            }
        }
    }
    foreach ($agg as $c) { $c['sum'] = round($c['sum'], 2); $cells[] = $c; }
    // Sütunlar
    $cw = ["(iseQebulTarixi IS NULL OR iseQebulTarixi <= :wto)", "(isdenCixmaTarixi IS NULL OR isdenCixmaTarixi >= :wfrom)"];
    $cpar = [':wto' => $to, ':wfrom' => $from];
    if ($sel !== '') { $cw[] = '1=0'; }   // bir təhsilatçı seçilib — yalnız o (aşağıda)
    elseif (authz_scoped($ctx)) {
        $ids = !empty($ctx['collectorId']) ? [$ctx['collectorId']] : ($ctx['scope']['collectors'] ?? []);
        if ($ids) { $ph = []; foreach (array_values($ids) as $i => $id) { $ph[] = ':wc' . $i; $cpar[':wc' . $i] = $id; } $cw[] = 'id IN (' . implode(',', $ph) . ')'; }
        else { $cw[] = '1=0'; }
    }
    $working = [];
    $cs = $pdo->prepare("SELECT id FROM collectors WHERE " . implode(' AND ', $cw));
    $cs->execute($cpar);
    foreach ($cs->fetchAll() as $r) { $working[(string) $r['id']] = true; }
    $need = $working;
    foreach ($withPay as $id => $_) { if ($id !== '') $need[$id] = true; }
    if ($sel !== '' && $sel !== '__none__') { $need[$sel] = true; }
    $cols = [];
    if ($need) {
        $ids = array_keys($need);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $ns = $pdo->prepare("SELECT id, soyad, ad, ataAdi, iseQebulTarixi, isdenCixmaTarixi FROM collectors WHERE id IN ($ph)");
        $ns->execute($ids);
        $found = [];
        foreach ($ns->fetchAll() as $r) {
            $found[(string) $r['id']] = true;
            $cols[] = ['id' => (string) $r['id'], 'name' => audit_full_name($r), 'left' => !isset($working[(string) $r['id']]) && $sel === ''];
        }
        foreach ($ids as $id) { if (!isset($found[$id])) $cols[] = ['id' => $id, 'name' => '(silinib)', 'left' => true]; }
        usort($cols, function ($a, $b) { return strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])); });
    }
    // ---- Plan sətirləri (QAYDALAR 64-ə əlavə, 2026-12-27; istifadəçinin nümunəsi Gundelik_odenisler_01.12_-26.12_2026.xlsx) ----
    // Plan / Gecikmə / Cəmi borc öhdəliyi — Cari ay planının hesabı (mp_contract_plans), müqavilənin HAZIRKI təhsilatçısına; dövr: $from — planın sonu
    // (gün / təqvim ayı: son tarixin ayının sonu; hesabat ayı: son ayın sonu, açıq ay — başlanğıc + 1 ay − 1 gün), yəni son ayın taksiti daxildir.
    // Plan ödənişi / Gecikmə ödənişi — dövrün ödənişləri (xanalarla eyni süzgəc) müqavilə üzrə tarix sırası ilə: ƏVVƏL dövrün taksiti, SONRA gecikmə
    // (istifadəçi qərarı); planı aşan hissə «Plan ödənişi»-nə; ödənişi QƏBUL EDƏN təhsilatçının sütununa. Plan ödənişi + Gecikmə ödənişi = Cəmi ödənilib.
    if ($group === 'per') {
        $lb = $buckets[count($buckets) - 1];
        $planTo = !empty($lb['open']) ? (new DateTime($lb['from']))->modify('+1 month')->modify('-1 day')->format('Y-m-d') : $lb['to'];
    } else {
        $planTo = date('Y-m-t', strtotime(substr($to, 0, 7) . '-01'));
    }
    $plan = []; $rem = [];
    $padd = function ($c, $k, $v) use (&$plan) { if (!isset($plan[$c])) $plan[$c] = ['p' => 0.0, 'g' => 0.0, 'pp' => 0.0, 'gp' => 0.0, 'n' => 0, 'nn' => 0, 'ng' => 0, 'nm' => 0]; $plan[$c][$k] += $v; };
    // Müqavilə sayları (2026-12-27 əlavəsi, istifadəçi qərarları): dəst — plan hesabındakı müqavilələr (dövrün əvvəlində açıq, dövrdə bağlananlar da);
    // Məhkəmə / İcra — HAZIRKI statusa görə ayrıca; qalanlarda Gecikən — dövrün əvvəlinə qrafik borcu (Gecikmə) > 0, Normal — qalanı. Normal + Gecikən + Məhkəmə = Cəmi.
    $sids = contract_status_ids($pdo);
    $courtIds = array_flip(array_values(array_filter([(string) ($sids['mehkeme'] ?? ''), (string) ($sids['icra'] ?? '')])));
    foreach (mp_contract_plans($pdo, $ctx, $sel, $from, $planTo) as $r) {
        $P = max(0, (float) $r['_plan'] - (float) $r['_arrears']); $G = max(0, (float) $r['_arrears']);
        $c = (string) ($r['currentCollectorId'] ?? '');
        $padd($c, 'p', $P); $padd($c, 'g', $G);
        $padd($c, 'n', 1);
        if (isset($courtIds[(string) ($r['statusId'] ?? '')])) $padd($c, 'nm', 1);
        elseif ((float) $r['_arrears'] > 0.004) $padd($c, 'ng', 1);
        else $padd($c, 'nn', 1);
        $rem[(string) $r['id']] = [$P, $G];
    }
    $ps = $pdo->prepare("SELECT p.contractId, COALESCE(p.collectorId, '') AS col, p.meblag FROM payments p WHERE " . implode(' AND ', $where) . " ORDER BY p.contractId, p.odemeTarixi, p.id");
    $ps->execute($params);
    foreach ($ps->fetchAll() as $r) {
        $amt = (float) $r['meblag']; $col = (string) $r['col']; $cid = (string) $r['contractId'];
        if ($amt <= 0 || !isset($rem[$cid])) { $padd($col, 'pp', $amt); continue; }
        $toP = min($amt, $rem[$cid][0]); $rem[$cid][0] -= $toP;
        $rest = $amt - $toP;
        $toG = min($rest, $rem[$cid][1]); $rem[$cid][1] -= $toG;
        $padd($col, 'pp', $toP + ($rest - $toG)); $padd($col, 'gp', $toG);
    }
    // planı olan, amma sütunlarda olmayan təhsilatçı (məs. işdən çıxıb, müqavilələri hələ ondadır) və «Təyin olunmayıb»
    $have = []; foreach ($cols as $c) { $have[$c['id']] = true; }
    $extra = [];
    foreach ($plan as $c => $v) { if (!isset($have[$c]) && ($v['p'] + $v['g'] + $v['pp'] + $v['gp'] > 0.004 || $v['n'] > 0)) $extra[] = (string) $c; }
    $noneExtra = in_array('', $extra, true);
    $extra = array_values(array_filter($extra, function ($x) { return $x !== ''; }));
    if ($extra) {
        $ns = $pdo->prepare("SELECT id, soyad, ad, ataAdi FROM collectors WHERE id IN (" . implode(',', array_fill(0, count($extra), '?')) . ")");
        $ns->execute($extra);
        $nm = []; foreach ($ns->fetchAll() as $r) { $nm[(string) $r['id']] = audit_full_name($r); }
        $last = ($cols && $cols[count($cols) - 1]['id'] === '') ? array_pop($cols) : null;
        foreach ($extra as $id) { $cols[] = ['id' => $id, 'name' => $nm[$id] ?? '(silinib)', 'left' => !isset($working[$id]) && $sel === '']; }
        if ($last) $cols[] = $last;
    }
    if ($noneExtra) { $cols[] = ['id' => '', 'name' => '', 'left' => false]; }
    $planOut = [];
    foreach ($plan as $c => $v) { $planOut[$c] = ['p' => round($v['p'], 2), 'g' => round($v['g'], 2), 'pp' => round($v['pp'], 2), 'gp' => round($v['gp'], 2),
        'n' => (int) $v['n'], 'nn' => (int) $v['nn'], 'ng' => (int) $v['ng'], 'nm' => (int) $v['nm']]; }
    report_timing_header($t0, $tm);
    echo json_encode(['group' => $group, 'from' => $from, 'to' => $to, 'planTo' => $planTo, 'buckets' => $buckets, 'cols' => $cols, 'cells' => $cells, 'plan' => (object) $planOut], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Ayın yekunu + müqayisə (QAYDALAR 61) ----------
   GET ?report=period-summary&pid=<ay> [&cmp=<ay1,ay2,...> ≤ 12]. Hesab periods.php → period_month_report. */
if ($report === 'period-summary') {
    $all = periods_all($pdo, true);
    if (!$all) { fail(404, 'Hesabat ayları hələ yaradılmayıb (Administrasiya → Hesabat ayları).'); }
    $byIdP = [];
    foreach ($all as $pp) { $byIdP[(string) $pp['id']] = $pp; }
    $pid = (string) ($_GET['pid'] ?? '');
    if (!isset($byIdP[$pid])) { fail(404, 'Hesabat ayı tapılmadı.'); }
    $cmpIds = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($_GET['cmp'] ?? ''))), 'strlen')));
    if (count($cmpIds) > 12) { fail(400, 'Müqayisə üçün ən çox 12 ay seçilə bilər.'); }
    foreach ($cmpIds as $id) { if (!isset($byIdP[$id])) { fail(404, 'Hesabat ayı tapılmadı.'); } }
    $tm['prep'] = (microtime(true) - $t0) * 1000;
    $res = period_month_report($pdo, $ctx, $byIdP[$pid], true);
    $cmp = [];
    usort($cmpIds, function ($a, $b) use ($byIdP) { return strcmp((string) $byIdP[$a]['baslama'], (string) $byIdP[$b]['baslama']); });
    foreach ($cmpIds as $id) {
        $m = ($id === $pid) ? ['period' => $res['period'], 'general' => $res['general']] : period_month_report($pdo, $ctx, $byIdP[$id], false);
        $cmp[] = $m;
    }
    $res['compare'] = $cmp;
    report_timing_header($t0, $tm);
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Təhsilat hesabatı ----------
   Sətir = ödəniş və ya geri qaytarma (ilkin ödəniş "rows"-a daxil deyil — o, müqavilənin üstündədir; ayrıca "ilkin" siyahısında).
   Təhsilatçı = ödənişin ÖZÜNƏ yazılmış təhsilatçı (payments.collectorId); boşdursa "Təyin olunmayıb".
   Əhatə: müqavilə əhatədədir VƏ YA ödənişin təhsilatçısı əhatədədir (authz_payment_collector_scope). */
if ($report === 'collections') {
    $from = report_date_param('from');
    $to = report_date_param('to');
    if ($from > $to) { fail(400, 'Başlanğıc tarixi son tarixdən böyük ola bilməz.'); }

    [$sSql, $params] = authz_payment_collector_scope($ctx, 'p', 'rs');
    $where = ["p.odemeTarixi >= :dfrom", "p.odemeTarixi <= :dto", $sSql];
    $params[':dfrom'] = $from;
    $params[':dto'] = $to;

    // Təhsilatçı: boş = hamısı; bir və ya bir neçə (vergüllə) — uuid və/və ya __none__ (təyin olunmayıb); aralarında VƏ YA
    $collector = trim((string) ($_GET['collector'] ?? ''));
    $sel = $collector === '' ? [] : array_values(array_unique(array_filter(array_map('trim', explode(',', $collector)), 'strlen')));
    if (count($sel) > 500) { fail(400, 'Çox təhsilatçı seçilib'); }
    foreach ($sel as $v) { if ($v !== '__none__' && !preg_match('/^[0-9a-fA-F-]{36}$/', $v)) { fail(400, 'Təhsilatçı düzgün deyil'); } }
    $colCond = function ($expr, $prefix) use ($sel) {   // [sql, params]; seçim yoxdursa ['', []]
        if (!$sel) return ['', []];
        $or = []; $ph = []; $pp = [];
        foreach ($sel as $i => $v) {
            if ($v === '__none__') { $or[] = "($expr IS NULL OR $expr = '')"; continue; }
            $ph[] = ':' . $prefix . $i; $pp[':' . $prefix . $i] = $v;
        }
        if ($ph) { $or[] = "$expr IN (" . implode(',', $ph) . ')'; }
        return ['(' . implode(' OR ', $or) . ')', $pp];
    };
    [$cc, $cp] = $colCond('p.collectorId', 'fcol');
    if ($cc !== '') { $where[] = $cc; $params += $cp; }
    $where[] = "(p.emeliyyatNovu IS NULL OR p.emeliyyatNovu <> 'Endirim')";   // endirim pul deyil — Təhsilat hesabatına düşmür (ayrıca «Endirimlər» hesabatı)

    $st = $pdo->prepare("SELECT p.id, p.contractId, p.meblag, p.odemeTarixi, p.collectorId, p.emeliyyatNovu,
            c.nomre, c.statusId, cu.soyad, cu.ad, cu.ataAdi
        FROM payments p
        LEFT JOIN contracts c ON c.id = p.contractId
        LEFT JOIN customers cu ON cu.id = c.customerId
        WHERE " . implode(' AND ', $where) . "
        ORDER BY p.odemeTarixi ASC, p.createdAt ASC");
    $st->execute($params);

    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $isRet = ((string) $r['emeliyyatNovu'] === 'Geri qaytarma');
        $rows[] = [
            'id' => $r['id'],
            'cid' => $r['contractId'],
            'nomre' => (string) ($r['nomre'] ?? ''),
            'st' => (string) ($r['statusId'] ?? ''),          // müqavilənin statusu (köməkçi məlumat dəyəri)
            'cust' => audit_full_name($r),                    // yalnız ad (yığcam)
            'col' => (string) ($r['collectorId'] ?? ''),
            'ret' => $isRet,
            'amt' => abs((float) $r['meblag']),               // geri qaytarma bazada mənfidir — burada müsbət
            'date' => (string) $r['odemeTarixi'],
        ];
    }
    // İlkin ödəniş / çatdırılma xidməti: müqavilə tarixi dövrdə olan, ilkin ödənişi > 0 müqavilələr (bağlılar da — keçmiş pul).
    // Ödənişə yazılmış təhsilatçı yoxdur → təhsilatçı filtri müqavilənin HAZIRKI təhsilatçısına tətbiq olunur; əhatə — müqavilə əhatəsi.
    // Mobil "Mənim ödənişlərim"də qaytarılmır (təhsilatçı ilkin ödəniş qəbul etmir).
    $ilkin = [];
    if (!$mobileOwn) {
        [$kSql, $kp] = authz_contract_scope($ctx, 'c', 'ik');
        $kw = ["c.tarix >= :kfrom", "c.tarix <= :kto", "c.ilkinOdenis > 0", $kSql, fs_complete_sql('c')];   // yarımçıq (sahə satışı) — hesabatlara düşmür
        $kp[':kfrom'] = $from; $kp[':kto'] = $to;
        [$cc2, $cp2] = $colCond('c.currentCollectorId', 'kcol');
        if ($cc2 !== '') { $kw[] = $cc2; $kp += $cp2; }
        $st = $pdo->prepare("SELECT c.id, c.nomre, c.tarix, c.meblag, c.ilkinOdenis, c.salespersonId, c.currentCollectorId, c.statusId, cu.soyad, cu.ad, cu.ataAdi
            FROM contracts c LEFT JOIN customers cu ON cu.id = c.customerId WHERE " . implode(' AND ', $kw) . " ORDER BY c.tarix ASC, c.nomre ASC");
        $st->execute($kp);
        foreach ($st->fetchAll() as $r) {
            $ilkin[] = ['cid' => $r['id'], 'nomre' => (string) $r['nomre'], 'st' => (string) ($r['statusId'] ?? ''), 'cust' => audit_full_name($r),
                'date' => (string) $r['tarix'], 'amt' => (float) $r['ilkinOdenis'], 'sale' => (float) $r['meblag'],
                'sp' => (string) ($r['salespersonId'] ?? ''), 'col' => (string) ($r['currentCollectorId'] ?? '')];
        }
    }
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'ilkin' => $ilkin, 'from' => $from, 'to' => $to], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Müqavilə axtarışı ----------
   Filtrlər arasında VƏ. Sətirlər yalnız authz_contract_scope() şərtindən keçir. Mətn filtrləri hissə ilə (LIKE),
   telefon rəqəmlərlə. Təhsilatçı/kurator: "cur" — hazırkı (indeksli sütun), "all" — tarixçədə nə vaxtsa olub
   (SQL-də id mətninə görə ön-süzgəc, PHP-də JSON üzrə dəqiq yoxlama). Məhkəməlik = məhkəmə qeydi dolu.
   Borc sahələri (ödənilib, qalıq, qrafik borcu) serverdə brauzerdəki düsturlarla hesablanır. */
if ($report === 'contracts') {
    $g = function ($k) { return trim((string) ($_GET[$k] ?? '')); };
    $num = function ($k) use ($g) {
        $v = str_replace(',', '.', $g($k));
        if ($v === '') return null;
        if (!is_numeric($v)) { fail(400, 'Rəqəm düzgün deyil (' . $k . ')'); }
        return (float) $v;
    };
    $uuidP = function ($k) use ($g) {
        $v = $g($k);
        if ($v !== '' && $v !== '__none__' && !preg_match('/^[0-9a-fA-F-]{36}$/', $v)) { fail(400, 'Seçim düzgün deyil (' . $k . ')'); }
        return $v;
    };
    $like = function ($v) { return '%' . addcslashes(mb_strtolower($v), '%_\\') . '%'; };

    [$cSql, $params] = authz_contract_scope($ctx, 'c', 'sc');
    $where = [$cSql, fs_complete_sql('c')];   // yarımçıq (sahə satışı) — hesabatlara düşmür (QAYDALAR 45)
    if (($v = $g('nomre')) !== '') { $where[] = 'LOWER(c.nomre) LIKE :nomre'; $params[':nomre'] = $like($v); }
    if (($v = $g('tarixDan')) !== '') { report_date_param('tarixDan'); $where[] = 'c.tarix >= :tdan'; $params[':tdan'] = $v; }
    if (($v = $g('tarixDek')) !== '') { report_date_param('tarixDek'); $where[] = 'c.tarix <= :tdek'; $params[':tdek'] = $v; }
    if (($v = preg_replace('/\s+/u', ' ', $g('musteri'))) !== '') {
        $where[] = "LOWER(CONCAT_WS(' ', cu.soyad, cu.ad, cu.ataAdi)) LIKE :must"; $params[':must'] = $like($v);
    }
    if (($v = $g('fin')) !== '') { $where[] = 'LOWER(cu.finKod) LIKE :fin'; $params[':fin'] = $like($v); }
    if (($v = preg_replace('/\D/', '', $g('tel'))) !== '') {
        $clean = function ($col) { return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($col,''),' ',''),'-',''),'(',''),')',''),'+','')"; };
        $where[] = '(' . $clean('cu.elaqeNomre1') . ' LIKE :tel1 OR ' . $clean('cu.elaqeNomre2') . ' LIKE :tel2)';
        $params[':tel1'] = '%' . $v . '%'; $params[':tel2'] = '%' . $v . '%';
    }
    if (($v = $uuidP('satici')) !== '') { $where[] = 'c.salespersonId = :sat'; $params[':sat'] = $v; }
    $hist = [];   // PHP-də dəqiq yoxlanacaq "Ümumi" şərtləri
    foreach ([['tehsilatci', 'currentCollectorId', 'tehsilatciTeyinatlari', 'collectorId'], ['kurator', 'currentCuratorId', 'kuratorTeyinatlari', 'curatorId']] as [$k, $curCol, $jsonCol, $idKey]) {
        $v = $uuidP($k);
        if ($v === '') continue;
        $mode = ($g($k . 'Mode') === 'all') ? 'all' : 'cur';
        if ($v === '__none__') {
            if ($mode === 'cur') { $where[] = "(c.$curCol IS NULL OR c.$curCol = '')"; }
            else { $hist[] = [$jsonCol, $idKey, null]; }   // tarixçəsi ümumiyyətlə boş olanlar
        } elseif ($mode === 'cur') {
            $where[] = "c.$curCol = :$k"; $params[":$k"] = $v;
        } else {
            $where[] = "c.$jsonCol LIKE :{$k}h"; $params[":{$k}h"] = '%' . $v . '%';
            $hist[] = [$jsonCol, $idKey, $v];
        }
    }
    foreach ([['satis', 'c.meblag'], ['ilkin', 'c.ilkinOdenis'], ['muddet', 'c.muddet']] as [$k, $col]) {
        if (($x = $num($k . 'Min')) !== null) { $where[] = "$col >= :{$k}min"; $params[":{$k}min"] = $x; }
        if (($x = $num($k . 'Max')) !== null) { $where[] = "$col <= :{$k}max"; $params[":{$k}max"] = $x; }
    }
    if (($v = $g('qeyd')) !== '') { $where[] = 'LOWER(c.qeyd) LIKE :qeyd'; $params[':qeyd'] = $like($v); }
    // Status: boş — Bağlı XARİC (defolt); '__all__' — hamısı (Bağlı daxil)
    if ($g('status') === '__all__') { /* süzgəc yoxdur */ }
    elseif ($g('status') === '') { [$oSql, $oP] = contract_open_sql($pdo, 'c', 'op'); $where[] = $oSql; $params += $oP; }
    elseif (($v = $uuidP('status')) !== '') {
        if ($v === '__none__') { $where[] = "(c.statusId IS NULL OR c.statusId = '')"; }
        else { $where[] = 'c.statusId = :stat'; $params[':stat'] = $v; }
    }
    $borcMin = $num('borcMin'); $borcMax = $num('borcMax'); $qMin = $num('qrafikMin'); $qMax = $num('qrafikMax');
    $court = ($g('mehkeme') === '1');

    $st = $pdo->prepare("SELECT c.id, c.nomre, c.tarix, c.customerId, c.salespersonId, c.meblag, c.ilkinOdenis, c.muddet,
            c.tehsilatciTeyinatlari, c.kuratorTeyinatlari, c.mehkemeQeydleri, c.currentCollectorId, c.currentCuratorId, c.statusId, c.statusTarix,
            cu.soyad, cu.ad, cu.ataAdi, cu.finKod, cu.elaqeNomre1, cu.elaqeNomre2,
            COALESCE(ps.paid, 0) AS paid, COALESCE(ps.ret, 0) AS ret
        FROM contracts c
        LEFT JOIN customers cu ON cu.id = c.customerId
        LEFT JOIN (SELECT contractId,
                SUM(CASE WHEN emeliyyatNovu = 'Geri qaytarma' THEN 0 ELSE meblag END) AS paid,
                SUM(CASE WHEN emeliyyatNovu = 'Geri qaytarma' THEN -meblag ELSE 0 END) AS ret
            FROM payments GROUP BY contractId) ps ON ps.contractId = c.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY c.tarix DESC, c.nomre ASC");
    $st->execute($params);

    $today = baku_today();
    $eps = 0.0001;
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $tt = json_decode((string) $r['tehsilatciTeyinatlari'], true); $tt = is_array($tt) ? $tt : [];
        $kt = json_decode((string) $r['kuratorTeyinatlari'], true); $kt = is_array($kt) ? $kt : [];
        $mq = json_decode((string) $r['mehkemeQeydleri'], true); $mq = is_array($mq) ? $mq : [];
        $ok = true;
        foreach ($hist as [$jsonCol, $idKey, $id]) {
            $list = ($jsonCol === 'tehsilatciTeyinatlari') ? $tt : $kt;
            $ids = [];
            foreach ($list as $a) { if (is_array($a) && (string) ($a[$idKey] ?? '') !== '') { $ids[] = (string) $a[$idKey]; } }
            if ($id === null ? (count($ids) > 0) : !in_array($id, $ids, true)) { $ok = false; break; }
        }
        if (!$ok) continue;
        if ($court && count($mq) === 0) continue;
        $paid = (float) $r['paid']; $ret = (float) $r['ret'];
        $net = (float) $r['meblag'] - $ret; $ilkin = (float) $r['ilkinOdenis']; $m = (int) $r['muddet'];
        $monthly = $m > 0 ? max(0, ($net - $ilkin) / $m) : 0;
        $debt = $net - $ilkin - $paid;
        $sched = max(0, $monthly * schedule_due_count($r['tarix'], $m, $today) - $paid);
        if ($borcMin !== null && $debt < $borcMin - $eps) continue;
        if ($borcMax !== null && $debt > $borcMax + $eps) continue;
        if ($qMin !== null && $sched < $qMin - $eps) continue;
        if ($qMax !== null && $sched > $qMax + $eps) continue;
        $hl = function ($list, $idKey) {
            $o = [];
            foreach ($list as $a) { if (is_array($a)) { $o[] = ['id' => (string) ($a[$idKey] ?? ''), 'from' => (string) ($a['baslama'] ?? ''), 'to' => (string) ($a['son'] ?? '')]; } }
            return $o;
        };
        $rows[] = [
            'id' => $r['id'], 'nomre' => (string) $r['nomre'], 'tarix' => (string) ($r['tarix'] ?? ''),
            'cust' => audit_full_name($r), 'fin' => (string) ($r['finKod'] ?? ''),
            'phones' => array_values(array_filter([(string) $r['elaqeNomre1'], (string) $r['elaqeNomre2']], 'strlen')),
            'sp' => (string) $r['salespersonId'], 'col' => (string) ($r['currentCollectorId'] ?? ''), 'cur' => (string) ($r['currentCuratorId'] ?? ''),
            'colHist' => $hl($tt, 'collectorId'), 'curHist' => $hl($kt, 'curatorId'),
            'sale' => (float) $r['meblag'], 'ilkin' => $ilkin, 'muddet' => $m, 'paid' => round($paid, 2), 'ret' => round($ret, 2),
            'debt' => round($debt, 2), 'sched' => round($sched, 2), 'court' => count($mq) > 0,
            'st' => (string) ($r['statusId'] ?? ''), 'stDate' => (string) ($r['statusTarix'] ?? ''),
        ];
    }
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'today' => $today], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Borclu müştərilərə satışlar ----------
   Sətir = yeni satış (müqavilə N). Satış anında əvvəlki borc = müştərinin N-dən ƏVVƏLKİ tarixli, BU GÜN HƏLƏ AÇIQ olan
   (qalığı > 0) müqavilələri üzrə: satış − (N tarixindən əvvəl) geri qaytarma − ilkin − (N tarixindən əvvəl) ödənişlər; hər müqavilə ≥ 0.
   Bağlanmış müqavilələr (həm köhnə, həm yeni satış kimi) nəzərə alınmır (istifadəçi qərarı). Hamısı əhatə daxilində (authz_contract_scope).
   Meyar: əvvəlki borc ≥ minBorc (defolt 60). "Satışdan sonra ümumi borc" = əvvəlki borc + (yeni satış − onun ilkin ödənişi).
   "Bu gün ümumi borc" = müştərinin (əhatədəki) bütün müqavilələri üzrə bugünkü qalıq. */
if ($report === 'debtor-sales') {
    $g = function ($k) { return trim((string) ($_GET[$k] ?? '')); };
    $num = function ($k, $def = null) use ($g) {
        $v = str_replace(',', '.', $g($k));
        if ($v === '') return $def;
        if (!is_numeric($v)) { fail(400, 'Rəqəm düzgün deyil (' . $k . ')'); }
        return (float) $v;
    };
    $dan = $g('tarixDan'); if ($dan !== '') { report_date_param('tarixDan'); }
    $dek = $g('tarixDek'); if ($dek !== '') { report_date_param('tarixDek'); }
    foreach (['satici', 'tehsilatci'] as $k) {
        $v = $g($k);
        if ($v !== '' && $v !== '__none__' && !preg_match('/^[0-9a-fA-F-]{36}$/', $v)) { fail(400, 'Seçim düzgün deyil (' . $k . ')'); }
    }
    $minBorc = $num('minBorc', 60.0);
    $ayMin = $num('ayMin');
    $musteri = mb_strtolower(preg_replace('/\s+/u', ' ', $g('musteri')));
    $sat = $g('satici');
    $teh = $g('tehsilatci');

    [$cSql, $params] = authz_contract_scope($ctx, 'c', 'sc');
    $st = $pdo->prepare("SELECT c.id, c.nomre, c.tarix, c.createdAt, c.customerId, c.salespersonId, c.currentCollectorId, c.meblag, c.ilkinOdenis, c.statusId,
            cu.soyad, cu.ad, cu.ataAdi, cu.elaqeNomre1, cu.elaqeNomre2
        FROM contracts c LEFT JOIN customers cu ON cu.id = c.customerId
        WHERE $cSql AND " . fs_complete_sql('c') . " AND c.customerId IS NOT NULL AND c.customerId <> ''
        ORDER BY c.customerId, c.tarix, c.createdAt");
    $st->execute($params);
    $contracts = $st->fetchAll();
    $pay = [];
    $ps = $pdo->prepare("SELECT p.contractId, p.meblag, p.odemeTarixi, p.emeliyyatNovu FROM payments p
        WHERE p.contractId IN (SELECT c.id FROM contracts c WHERE $cSql)");
    $ps->execute($params);
    foreach ($ps->fetchAll() as $p) { $pay[$p['contractId']][] = $p; }
    // müqavilə üzrə ödəniş/qaytarma cəmi: $date verilibsə yalnız həmin tarixdən ƏVVƏL olanlar
    $upTo = function ($cid, $date) use ($pay) {
        $paid = 0.0; $ret = 0.0; $last = '';
        foreach ($pay[$cid] ?? [] as $p) {
            $d = (string) $p['odemeTarixi'];
            if ($date !== null && $d >= $date) continue;
            if ($p['emeliyyatNovu'] === 'Geri qaytarma') { $ret += -(float) $p['meblag']; }
            else { $paid += (float) $p['meblag']; if ((float) $p['meblag'] > 0 && $p['emeliyyatNovu'] !== 'Endirim' && $d > $last) { $last = $d; } }
        }
        return [$paid, $ret, $last];
    };
    $monthsBetween = function ($from, $to) {   // brauzerdəki monthsSince() ilə eyni
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $from, $a) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $to, $b)) return 0;
        $m = ((int) $b[1] - (int) $a[1]) * 12 + ((int) $b[2] - (int) $a[2]);
        if ((int) $b[3] < (int) $a[3]) { $m--; }
        return max(0, $m);
    };
    $byCust = [];
    $closedId = contract_closed_id($pdo);
    foreach ($contracts as $c) {
        if ($closedId !== '' && (string) ($c['statusId'] ?? '') === $closedId) continue;   // Bağlı müqavilələr hesabatda iştirak etmir
        [$paid, $ret] = $upTo($c['id'], null);
        $c['debtNow'] = (float) $c['meblag'] - $ret - (float) $c['ilkinOdenis'] - $paid;
        $byCust[$c['customerId']][] = $c;
    }
    $rows = [];
    foreach ($byCust as $list) {
        $custDebtNow = 0.0;
        foreach ($list as $c) { if ($c['debtNow'] > 0) { $custDebtNow += $c['debtNow']; } }
        foreach ($list as $n) {
            $nd = (string) $n['tarix'];
            if ($nd === '' || $n['debtNow'] <= 0.009) continue;   // bağlanmış yeni satış da nəzərə alınmır
            if ($dan !== '' && $nd < $dan) continue;
            if ($dek !== '' && $nd > $dek) continue;
            if ($sat !== '' && (string) $n['salespersonId'] !== $sat) continue;
            if ($teh === '__none__' ? (string) $n['currentCollectorId'] !== '' : ($teh !== '' && (string) $n['currentCollectorId'] !== $teh)) continue;
            if ($musteri !== '' && mb_strpos(mb_strtolower(audit_full_name($n)), $musteri) === false) continue;
            $prior = 0.0; $cnt = 0; $last = ''; $oldest = '';
            foreach ($list as $o) {
                if ($o['id'] === $n['id'] || (string) $o['tarix'] === '' || (string) $o['tarix'] >= $nd) continue;   // yalnız ƏVVƏLKİ tarixli
                if ($o['debtNow'] <= 0.009) continue;                                                              // bağlanmış — nəzərə alınmır
                [$paid, $ret, $l] = $upTo($o['id'], $nd);
                $d = (float) $o['meblag'] - $ret - (float) $o['ilkinOdenis'] - $paid;
                if ($d <= 0.009) continue;
                $prior += $d; $cnt++;
                if ($l > $last) { $last = $l; }
                if ($oldest === '' || (string) $o['tarix'] < $oldest) { $oldest = (string) $o['tarix']; }
            }
            if ($cnt === 0 || $prior < $minBorc - 0.0001) continue;
            $months = $monthsBetween($last !== '' ? $last : schedule_grace_start($oldest), $nd);   // ödəniş yoxdursa — güzəşt bitəndən
            if ($ayMin !== null && $months < $ayMin) continue;
            $after = $prior + (float) $n['meblag'] - (float) $n['ilkinOdenis'];
            $rows[] = [
                'id' => $n['id'], 'nomre' => (string) $n['nomre'], 'tarix' => $nd, 'customerId' => (string) $n['customerId'],
                'cust' => audit_full_name($n), 'phones' => array_values(array_filter([(string) $n['elaqeNomre1'], (string) $n['elaqeNomre2']], 'strlen')),
                'sp' => (string) $n['salespersonId'], 'col' => (string) ($n['currentCollectorId'] ?? ''),
                'sale' => (float) $n['meblag'], 'oldCount' => $cnt, 'prior' => round($prior, 2), 'lastPay' => $last, 'months' => $months,
                'after' => round($after, 2), 'now' => round($custDebtNow, 2), 'st' => (string) ($n['statusId'] ?? ''),
            ];
        }
    }
    usort($rows, function ($a, $b) { return strcmp($b['tarix'], $a['tarix']) ?: strcmp($a['nomre'], $b['nomre']); });
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'minBorc' => $minBorc], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Cari ay üzrə təhsilat planı ----------
   Yalnız CARİ ay (Bakı vaxtı). Taksit öz ayında ödənilməli sayılır; 1-ci taksitin ayı = müqavilə tarixi + 40 gün (schedule_due_count — brauzerlə eyni).
   Müqavilə üzrə: aylıq = (satış − qaytarma − ilkin) / müddət; ayın 1-dək ödənilib = ayın 1-dən ƏVVƏLKİ ödənişlər.
     Plan            = max(0, min(aylıq × (bu ay daxil çatmış taksit sayı) − ayın 1-dək ödənilib, ayın 1-dəki qalıq borc))
     Keçmiş gecikmə  = max(0, min(aylıq × (keçən ayın sonunadək çatmış taksit sayı) − ayın 1-dək ödənilib, Plan))
     Bu ayın taksiti = Plan − Keçmiş gecikmə
     Yığılıb         = bu ay (ayın 1-dən) edilmiş ödənişlər (geri qaytarma daxil deyil)
     Qalıq           = Plan − min(Yığılıb, Plan)
   Təhsilatçı = müqavilənin HAZIRKI təhsilatçısı (istifadəçi qərarı: yığılan da müqavilənin təhsilatçısına yazılır).
   Məhkəməlik defolt daxildir. Hamısı əhatə daxilində (authz_contract_scope). */
// Cari ayın planı — müqavilə üzrə (Cari ay planı hesabatı və «Təhsilatçılar üzrə» tabı EYNİ hesabdan istifadə edir).
// $teh: '' — hamısı, '__none__' — təhsilatçısız, uuid — həmin təhsilatçı. Əhatə + «Bağlı xaric». Hər sətir: xam sətir + hesablanmış sahələr.
/* ---------- Plan dövrü (Cari ay planı və «Təhsilatçılar üzrə»; QAYDALAR 41) ----------
   GET: pmode=interval&from=&to=  — tarix intervalı (ən çox 12 ay); yoxsa hesabat ayı: pid= (boş — cari açıq ay).
   Açıq hesabat ayının sonu = başlanğıc + 1 ay − 1 gün. Hesabat ayı yoxdursa — cari təqvim ayı. */
function mp_period($pdo) {
    $mode = (string) ($_GET['pmode'] ?? '');
    $plus = function ($d) { return (new DateTime($d))->modify('+1 month')->modify('-1 day')->format('Y-m-d'); };
    if ($mode === 'interval') {
        $from = report_date_param('from'); $to = report_date_param('to');
        if ($from > $to) { fail(400, 'Başlanğıc tarixi son tarixdən böyük ola bilməz.'); }
        $lim = (new DateTime($from))->modify('+12 months')->modify('-1 day')->format('Y-m-d');
        if ($to > $lim) { fail(400, 'İnterval ən çox 12 ay ola bilər (' . period_fmt($from) . ' – ' . period_fmt($lim) . ').'); }
        return ['mode' => 'interval', 'pid' => '', 'from' => $from, 'to' => $to, 'label' => period_fmt($from) . ' – ' . period_fmt($to), 'open' => false];
    }
    if ($mode !== '' && $mode !== 'ay') { fail(400, 'Dövr rejimi düzgün deyil'); }
    $pid = (string) ($_GET['pid'] ?? '');
    $all = periods_all($pdo);
    $p = null;
    foreach ($all as $x) { if ($pid !== '' ? $x['id'] === $pid : $x['status'] === 'acik') { $p = $x; break; } }
    if ($pid !== '' && !$p) { fail(400, 'Hesabat ayı tapılmadı.'); }
    if ($p) {
        $open = $p['status'] === 'acik';
        return ['mode' => 'ay', 'pid' => $p['id'], 'from' => (string) $p['baslama'], 'to' => $open ? $plus((string) $p['baslama']) : (string) $p['son'],
            'label' => $p['ad'], 'open' => $open];
    }
    $ms = substr(baku_today(), 0, 8) . '01';   // hesabat ayı yoxdur — cari təqvim ayı
    return ['mode' => 'ay', 'pid' => '', 'from' => $ms, 'to' => $plus($ms), 'label' => PERIOD_MONTHS[(int) substr($ms, 5, 2) - 1] . ' ' . substr($ms, 0, 4), 'open' => true];
}

// Dövr üzrə plan (müqavilə sətirləri). Taksitin son günü = ayın son günü:
//   gecikmə — son günü $from-dan ƏVVƏL olan taksitlər − $from-dək ödənilən; cari — son günü [$from, $to] içində olan taksitlər;
//   plan = gecikmə + cari (qalıq borcdan çox deyil); dövrdəki endirim planı azaldır (əvvəl gecikmədən); yığılıb — dövrdəki ödənişlər
//   (qaytarma və endirim xaric). Bağlı müqavilə yalnız $from-dan ƏVVƏL bağlanıbsa çıxarılır (dövrdə / sonra bağlananlar qalır).
function mp_contract_plans($pdo, $ctx, $teh, $from, $to) {
    $prevEnd = (new DateTime(substr($from, 0, 8) . '01'))->modify('-1 day')->format('Y-m-d');            // gecikmə: bu tarixədək başlayan aylar
    $toEnd = (new DateTime(substr($to, 0, 8) . '01'))->modify('+1 month')->modify('-1 day')->format('Y-m-d');
    $dueTo = $to === $toEnd ? $to : (new DateTime(substr($to, 0, 8) . '01'))->modify('-1 day')->format('Y-m-d');   // ayı $to-da bitən taksitlər
    [$cSql, $params] = authz_contract_scope($ctx, 'c', 'sc');
    $where = [$cSql, fs_complete_sql('c')];   // yarımçıq — planda yoxdur
    $bid = contract_closed_id($pdo);
    if ($bid !== '') {
        $where[] = '(c.statusId IS NULL OR c.statusId <> :opbagli OR (c.statusTarix IS NOT NULL AND c.statusTarix >= :opfrom))';
        $params[':opbagli'] = $bid; $params[':opfrom'] = $from;
    }
    if ($teh === '__none__') { $where[] = "(c.currentCollectorId IS NULL OR c.currentCollectorId = '')"; }
    elseif ($teh !== '') { $where[] = 'c.currentCollectorId = :fcol'; $params[':fcol'] = $teh; }
    $params += [':ms1' => $from, ':ms2' => $from, ':ms3' => $from, ':me2' => $to, ':me3' => $to];
    $st = $pdo->prepare("SELECT c.id, c.nomre, c.tarix, c.meblag, c.ilkinOdenis, c.muddet, c.currentCollectorId, c.mehkemeQeydleri, c.statusId,
            cu.soyad, cu.ad, cu.ataAdi, cu.elaqeNomre1, cu.elaqeNomre2, cu.faktikiUnvan, cu.qeydiyyatUnvani,
            COALESCE(ps.before_, 0) AS paidBefore, COALESCE(ps.month_, 0) AS paidMonth, COALESCE(ps.discM, 0) AS discMonth, COALESCE(ps.ret, 0) AS ret, COALESCE(ps.paidAll, 0) AS paidAll, ps.lastPay
        FROM contracts c
        LEFT JOIN customers cu ON cu.id = c.customerId
        LEFT JOIN (SELECT contractId,
                SUM(CASE WHEN emeliyyatNovu <> 'Geri qaytarma' AND odemeTarixi < :ms1 THEN meblag ELSE 0 END) AS before_,
                SUM(CASE WHEN emeliyyatNovu NOT IN ('Geri qaytarma', 'Endirim') AND odemeTarixi >= :ms2 AND odemeTarixi <= :me2 THEN meblag ELSE 0 END) AS month_,   -- yığılan: endirim pul deyil
                SUM(CASE WHEN emeliyyatNovu = 'Endirim' AND odemeTarixi >= :ms3 AND odemeTarixi <= :me3 THEN meblag ELSE 0 END) AS discM,
                SUM(CASE WHEN emeliyyatNovu = 'Geri qaytarma' THEN -meblag ELSE 0 END) AS ret,
                SUM(CASE WHEN emeliyyatNovu = 'Geri qaytarma' THEN 0 ELSE meblag END) AS paidAll,   -- bütün ödəniş + endirim (bu günə) — «Müqavilə qalığı», Müqavilə axtarışının «Cari borc»u ilə eyni
                MAX(CASE WHEN emeliyyatNovu NOT IN ('Geri qaytarma', 'Endirim') AND meblag > 0 THEN odemeTarixi END) AS lastPay
            FROM payments GROUP BY contractId) ps ON ps.contractId = c.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY c.nomre ASC");
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $m = (int) $r['muddet'];
        $net = (float) $r['meblag'] - (float) $r['ret'];
        $ilkin = (float) $r['ilkinOdenis'];
        $monthly = $m > 0 ? max(0, ($net - $ilkin) / $m) : 0;
        $before = (float) $r['paidBefore'];
        $debtStart = $net - $ilkin - $before;
        $dueCnt = schedule_due_count($r['tarix'], $m, $dueTo);
        $plan = max(0, min($monthly * $dueCnt - $before, $debtStart));
        $planRaw = $plan;
        $arrears = max(0, min($monthly * schedule_due_count($r['tarix'], $m, $prevEnd) - $before, $plan));
        // dövrün endirimi pul deyil («yığılıb»a düşmür), amma yığılmalı məbləği azaldır: əvvəl gecikmədən, sonra cari hissədən
        $disc = max(0, (float) $r['discMonth']);
        if ($disc > 0) { $arrears = max(0, $arrears - $disc); $plan = max(0, $plan - $disc); }
        $r['_monthly'] = $monthly;
        $r['_plan'] = round($plan, 2);
        $r['_arrears'] = round($arrears, 2);
        $r['_coll'] = round(max(0, (float) $r['paidMonth']), 2);
        $r['_debt'] = round($net - (float) $r['ilkinOdenis'] - (float) $r['paidAll'], 2);   // müqavilənin bütün qalığı bu günə (QAYDALAR 51)
        // planı 0 olanda səbəb (hesabatda nişan): borc yoxdur / qrafik yoxdur / ödəniş vaxtı çatmayıb / endirim / qabaqcadan ödənib
        $why = '';
        if ($plan < 0.01) {
            if ($debtStart - $disc <= 0.01) $why = 'Borc yoxdur';
            elseif ($m <= 0) $why = 'Qrafik yoxdur';
            elseif ($dueCnt <= 0) $why = 'Ödəniş vaxtı çatmayıb';
            elseif ($planRaw >= 0.01) $why = 'Endirim edilib';
            else $why = 'Qabaqcadan ödənib';
        }
        $r['_why'] = $why;
        $r['_open'] = ($bid === '' || (string) ($r['statusId'] ?? '') !== $bid);
        $out[] = $r;
    }
    return $out;
}

if ($report === 'monthly-plan') {
    $g = function ($k) { return trim((string) ($_GET[$k] ?? '')); };
    $teh = $g('tehsilatci');
    if ($teh !== '' && $teh !== '__none__' && !preg_match('/^[0-9a-fA-F-]{36}$/', $teh)) { fail(400, 'Seçim düzgün deyil (tehsilatci)'); }
    $court = $g('mehkeme');            // '' — hamısı, '1' — yalnız məhkəməlik, '0' — məhkəməlik xaric
    if (!in_array($court, ['', '0', '1'], true)) { fail(400, 'Seçim düzgün deyil (mehkeme)'); }
    // Sətirlər: '' — bütün açıq müqavilələr (defolt; planı 0 və ödənişi olmayan Bağlı müqavilə çıxır), 'pp' — planı və ya dövrdə ödənişi olanlar,
    // '1' — yalnız planı olanlar
    $rowsMode = $g('planOnly');
    if (!in_array($rowsMode, ['', 'pp', '1', 'pay'], true)) { fail(400, 'Seçim düzgün deyil (planOnly)'); }   // 'pay' — yalnız dövrdə ödəniş edilənlər (QAYDALAR 51)
    $today = baku_today();
    $per = mp_period($pdo);

    $rows = [];
    foreach (mp_contract_plans($pdo, $ctx, $teh, $per['from'], $per['to']) as $r) {
        $mq = json_decode((string) $r['mehkemeQeydleri'], true);
        $isCourt = is_array($mq) && count($mq) > 0;
        if ($court === '1' && !$isCourt) continue;
        if ($court === '0' && $isCourt) continue;
        $monthly = $r['_monthly']; $plan = $r['_plan']; $arrears = $r['_arrears']; $coll = $r['_coll'];
        if ($rowsMode === 'pay' && $coll < 0.01) continue;   // yalnız dövrdə ödəniş edilənlər (yığılıb > 0; endirim/geri qaytarma sayılmır)
        if ($plan < 0.01) {
            if ($rowsMode === '1') continue;
            if ($coll < 0.01 && ($rowsMode === 'pp' || !$r['_open'])) continue;
        }
        $covered = min($coll, $plan);
        $rows[] = [
            'id' => $r['id'], 'nomre' => (string) $r['nomre'], 'tarix' => (string) ($r['tarix'] ?? ''),
            'cust' => audit_full_name($r),
            'phones' => array_values(array_filter([(string) $r['elaqeNomre1'], (string) $r['elaqeNomre2']], 'strlen')),
            'addr' => (string) (($r['faktikiUnvan'] ?? '') !== '' ? $r['faktikiUnvan'] : ($r['qeydiyyatUnvani'] ?? '')),
            'col' => (string) ($r['currentCollectorId'] ?? ''),
            'monthly' => round($monthly, 2),
            'months' => $monthly > 0 ? (int) ceil($arrears / $monthly - 0.005) : 0,
            'arrears' => $arrears, 'cur' => round($plan - $arrears, 2), 'plan' => $plan,
            'coll' => $coll, 'covered' => round($covered, 2), 'rest' => round($plan - $covered, 2), 'debt' => $r['_debt'],
            'lastPay' => (string) ($r['lastPay'] ?? ''), 'court' => $isCourt, 'st' => (string) ($r['statusId'] ?? ''),
            'why' => (string) $r['_why'],
        ];
    }
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'month' => substr($per['from'], 0, 7), 'today' => $today, 'period' => $per], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Hesabat: Təhsilatçılar üzrə plan (QAYDALAR 54; əvvəl «Təhsilatçı hesabatları» ekranının tabı idi) ----------
   Dövr — Cari ay planı ilə eyni seçim (mp_period: hesabat ayı və ya interval). Hüquq: «Hesabat: Təhsilatçılar üzrə plan» → Baxış. Təhsilatçı üzrə:
     Keçmişdən qalan borc / Cari ayda yığmalı / Cəmi plan — Cari ay planı hesabatının qaydası (mp_contract_plans; əhatə; müqavilənin hazırkı təhsilatçısı);
     Yığılıb — Cari ay planının «Yığılıb»-ı: dövrdə müqaviləyə daxil olan real ödənişlər (endirim/geri qaytarma xaric), müqavilənin
       HAZIRKI təhsilatçısına (gündəlik əl hesabatları — collector_reports — artıq istifadə olunmur). Faizləri brauzer hesablayır. */
if ($report === 'collector-plan') {
    $today = baku_today();
    $per = mp_period($pdo);
    $by = [];
    $get = function ($col) use (&$by) {
        if (!isset($by[$col])) $by[$col] = ['col' => $col, 'arrears' => 0.0, 'cur' => 0.0, 'plan' => 0.0, 'contracts' => 0, 'coll' => 0.0];
        return $col;
    };
    foreach (mp_contract_plans($pdo, $ctx, '', $per['from'], $per['to']) as $r) {
        // say — Cari ay planının defolt «Sətirlər» qaydası: planı, dövrdə ödənişi olan və ya açıq müqavilələr (cəmlərə planı 0 olan təsir etmir)
        if ($r['_plan'] < 0.01 && $r['_coll'] < 0.01 && !$r['_open']) continue;
        $k = $get((string) ($r['currentCollectorId'] ?? ''));
        $by[$k]['arrears'] += $r['_arrears'];
        $by[$k]['cur'] += $r['_plan'] - $r['_arrears'];
        $by[$k]['plan'] += $r['_plan'];
        $by[$k]['coll'] += $r['_coll'];
        $by[$k]['contracts']++;
    }
    $rows = [];
    foreach ($by as $x) {
        foreach (['arrears', 'cur', 'plan', 'coll'] as $f) { $x[$f] = round($x[$f], 2); }
        $rows[] = $x;
    }
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'month' => substr($per['from'], 0, 7), 'today' => $today, 'period' => $per], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Borc ödənişləri (şirkətin borcları üzrə əməliyyatlar) ----------
   Sətir = əməliyyat (company_debt_ops) seçilmiş tarix intervalında: ödəniş (əsas borc), faiz ödənişi, borc artımı.
   Filtrlər: tarix (məcburi), borc yeri, tip, növ. Müqaviləyə bağlı deyil — əhatə tətbiq olunmur (yalnız hesabat hüququ). */
if ($report === 'debt-payments') {
    $from = report_date_param('from');
    $to = report_date_param('to');
    if ($from > $to) { fail(400, 'Başlanğıc tarixi son tarixdən böyük ola bilməz.'); }
    $where = ['o.tarix >= :dfrom', 'o.tarix <= :dto'];
    $params = [':dfrom' => $from, ':dto' => $to];
    $debt = (string) ($_GET['debt'] ?? '');
    if ($debt !== '') {
        if (!preg_match('/^[0-9a-fA-F-]{36}$/', $debt)) { fail(400, 'Borc düzgün deyil'); }
        $where[] = 'o.debtId = :debt'; $params[':debt'] = $debt;
    }
    $tip = (string) ($_GET['tip'] ?? '');
    if ($tip !== '') {
        if (!isset(CD_TYPES[$tip])) { fail(400, 'Tip düzgün deyil'); }
        $where[] = 'd.tip = :tip'; $params[':tip'] = $tip;
    }
    $nov = (string) ($_GET['nov'] ?? '');
    if ($nov !== '') {
        if (!isset(CD_OPS[$nov])) { fail(400, 'Növ düzgün deyil'); }
        $where[] = 'o.nov = :nov'; $params[':nov'] = $nov;
    }
    $st = $pdo->prepare("SELECT o.id, o.debtId, o.tarix, o.meblag, o.nov, o.qeyd, d.ad, d.tip
        FROM company_debt_ops o JOIN company_debts d ON d.id = o.debtId
        WHERE " . implode(' AND ', $where) . " ORDER BY o.tarix ASC, o.createdAt ASC");
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = ['id' => $r['id'], 'debt' => $r['debtId'], 'ad' => (string) $r['ad'], 'tip' => (string) $r['tip'], 'nov' => (string) $r['nov'],
            'amt' => round((float) $r['meblag'], 2), 'date' => (string) $r['tarix'], 'qeyd' => (string) ($r['qeyd'] ?? '')];
    }
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'from' => $from, 'to' => $to], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Zənglər (hesabat) ----------
   Dövrün zəngləri (əhatə + "Bağlı xaric" — calls.php → call_history_rows); brauzer əməkdaşlar üzrə cəmləyir.
   Vədin vəziyyəti bu günə görə: yerinə yetirilib / pozulub / gözlənilir (calls.php → call_promise_state). */
if ($report === 'calls') {
    $users = [];
    foreach ($pdo->query("SELECT userId, MAX(userName) AS userName FROM contract_calls GROUP BY userId ORDER BY MAX(userName)")->fetchAll() as $r) {
        $users[] = ['id' => (string) $r['userId'], 'name' => (string) $r['userName']];
    }
    if (($_GET['meta'] ?? '') === '1') { echo json_encode(['users' => $users], JSON_UNESCAPED_UNICODE); exit; }   // filtr siyahısı
    $from = report_date_param('from');
    $to = report_date_param('to');
    if ($from > $to) { fail(400, 'Başlanğıc tarixi son tarixdən böyük ola bilməz.'); }
    $user = (string) ($_GET['user'] ?? '');
    if ($user !== '' && !preg_match('/^[0-9a-fA-F-]{36}$/', $user)) { fail(400, 'Əməkdaş düzgün deyil'); }
    $rows = call_history_rows($pdo, $ctx, ['from' => $from, 'to' => $to, 'user' => $user], baku_today());
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'users' => $users, 'from' => $from, 'to' => $to], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Bağlanan müqavilələr ----------
   İki siyahı bir sorğuda (tablar brauzerdə): "soon" — bağlanmasına ≤ N taksit qalanlar, "closed" — son N ayda bağlananlar.
   Qaydalar closing.php-dədir. Əhatə: authz_contract_scope; «Bağlı xaric» qaydasına istisna (2-ci siyahı bağlılardır).
   Filtrlər: months (1–24, defolt 2), satici, tehsilatci (boş | __none__ | id), problemsiz (1 | 0, defolt 1), diger ('' | none | nooverdue). */
/* ---------- SMS-lər (sms_log; QAYDALAR 42) ----------
   Dövr — göndərmə vaxtı (Bakı günü), filtrlər: növ, nəticə. Əhatə: müqavilənin əhatəsi; satış SMS-i (müqavilə hələ yoxdur) — sahə satışının
   əhatəsi (satıcı, authz_field_sale_scope). «Yenidən göndərildi» — uğurlu təkrar cəhd varsa.
   Təhsilatçı — SMS göndəriləndə yadda saxlanan (sms_log.collectorId, sonradan dəyişmir); köhnə SMS-lərdə: ödəniş SMS-i — ödənişi qəbul edən,
   digərləri — müqavilənin hazırkı təhsilatçısı («hazırkı» işarəsi). Satıcı — satış SMS-ində sahə satışının, digərlərində müqavilənin satıcısı.
   Filtr «tehsilatci»: '' | id | __none__ (bu qaydadakı təhsilatçıya görə). */
if ($report === 'sms') {
    $from = report_date_param('from');
    $to = report_date_param('to');
    if ($from > $to) { fail(400, 'Başlanğıc tarixi son tarixdən böyük ola bilməz.'); }
    sms_ensure($pdo);
    $nov = (string) ($_GET['nov'] ?? '');
    if ($nov !== '' && !isset(SMS_TYPES[$nov])) { fail(400, 'Növ düzgün deyil'); }
    $stt = (string) ($_GET['status'] ?? '');
    if ($stt !== '' && !in_array($stt, ['sent', 'failed', 'skipped'], true)) { fail(400, 'Nəticə düzgün deyil'); }
    fs_ensure($pdo);
    [$cSql, $params] = authz_contract_scope($ctx, 'c', 'sc');
    [$fSql, $fParams] = authz_field_sale_scope($ctx, 'fs', 'sf');
    $params = array_merge($params, $fParams);
    // Bakı = UTC+4 (yay vaxtı yoxdur): günün sərhədləri UTC-də
    $params[':uf'] = (new DateTime($from . ' 00:00:00'))->modify('-4 hours')->format('Y-m-d H:i:s');
    $params[':ut'] = (new DateTime($to . ' 00:00:00'))->modify('+1 day')->modify('-4 hours')->format('Y-m-d H:i:s');
    $w = ["l.createdAt >= :uf", "l.createdAt < :ut", "((c.id IS NOT NULL AND $cSql) OR (c.id IS NULL AND fs.id IS NOT NULL AND $fSql))"];
    if ($nov !== '') { $w[] = 'l.nov = :nov'; $params[':nov'] = $nov; }
    if ($stt !== '') { $w[] = 'l.status = :stt'; $params[':stt'] = $stt; }
    $colExpr = "COALESCE(NULLIF(l.collectorId, ''), NULLIF(p.collectorId, ''), CASE WHEN l.paymentId IS NULL OR l.paymentId = '' THEN NULLIF(c.currentCollectorId, '') END)";
    $teh = (string) ($_GET['tehsilatci'] ?? '');
    if ($teh === '__none__') { $w[] = "$colExpr IS NULL"; }
    elseif ($teh !== '') { if (!preg_match('/^[0-9a-fA-F-]{36}$/', $teh)) fail(400, 'Təhsilatçı düzgün deyil'); $w[] = "$colExpr = :fteh"; $params[':fteh'] = $teh; }
    $st = $pdo->prepare("SELECT l.*, c.nomre, cu.soyad, cu.ad, cu.ataAdi, p.collectorId AS payCol, c.currentCollectorId AS curCol, fs.fin AS fsFin,
            COALESCE(fs.salespersonId, c.salespersonId) AS spId,
            (SELECT COUNT(*) FROM sms_log r WHERE r.retryOf = l.id AND r.status = 'sent') AS resent
        FROM sms_log l LEFT JOIN contracts c ON c.id = l.contractId LEFT JOIN field_sales fs ON fs.id = l.fieldSaleId
            LEFT JOIN customers cu ON cu.id = l.customerId LEFT JOIN payments p ON p.id = l.paymentId
        WHERE " . implode(' AND ', $w) . " ORDER BY l.createdAt ASC");
    $st->execute($params);
    $rows = [];
    $names = [];
    $nm = function ($t, $id) use ($pdo, &$names) { $k = $t . ':' . $id; if (!isset($names[$k])) $names[$k] = audit_ref_label($pdo, $t, $id); return $names[$k]; };
    foreach ($st->fetchAll() as $r) {
        $col = (string) ($r['collectorId'] ?? ''); $colCur = false;
        if ($col === '') $col = (string) ($r['payCol'] ?? '');
        if ($col === '' && (string) ($r['paymentId'] ?? '') === '' && (string) ($r['curCol'] ?? '') !== '') { $col = (string) $r['curCol']; $colCur = true; }
        $rows[] = ['id' => $r['id'], 'at' => (new DateTime($r['createdAt'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Baku'))->format('Y-m-d H:i'),
            'nov' => $r['nov'], 'contract' => (string) $r['contractId'], 'no' => (string) $r['nomre'],
            'customer' => trim(audit_full_name($r)) !== '' ? audit_full_name($r) : ((string) ($r['fsFin'] ?? '') !== '' ? 'FİN ' . $r['fsFin'] : ''), 'msisdn' => (string) ($r['msisdn'] ?? ''),
            'metn' => (string) ($r['metn'] ?? ''), 'parts' => (int) $r['parts'], 'status' => $r['status'], 'reason' => (string) ($r['errorText'] ?? ''),
            'user' => (string) ($r['username'] ?? ''), 'col' => $col, 'colName' => $col !== '' ? $nm('collectors', $col) : '', 'colCurrent' => $colCur,
            'sp' => (string) ($r['spId'] ?? ''), 'spName' => (string) ($r['spId'] ?? '') !== '' ? $nm('salespeople', $r['spId']) : '', 'retry' => $r['retryOf'] !== null && $r['retryOf'] !== '', 'resent' => (int) $r['resent'] > 0];
    }
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'from' => $from, 'to' => $to], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Endirimlər (borcun silinməsi) ----------
   Sətir = emeliyyatNovu 'Endirim' olan əməliyyat (dövr: əməliyyat tarixi). Əhatə: müqavilənin əhatəsi (authz_contract_scope).
   Endirimi edən əməkdaş = audit_log-da həmin sətrin CREATE yazısının istifadəçisi (idxal/köhnə sətirlərdə boş). */
if ($report === 'discounts') {
    $from = report_date_param('from');
    $to = report_date_param('to');
    if ($from > $to) { fail(400, 'Başlanğıc tarixi son tarixdən böyük ola bilməz.'); }
    [$cSql, $params] = authz_contract_scope($ctx, 'c', 'sc');
    $params[':dfrom'] = $from; $params[':dto'] = $to;
    $st = $pdo->prepare("SELECT p.id, p.contractId, p.meblag, p.odemeTarixi, p.qeyd, c.nomre, c.statusId, c.currentCollectorId,
            cu.soyad, cu.ad, cu.ataAdi,
            (SELECT a.username FROM audit_log a WHERE a.entity = 'payments' AND a.action = 'CREATE' AND a.entityId = p.id ORDER BY a.id ASC LIMIT 1) AS usr
        FROM payments p JOIN contracts c ON c.id = p.contractId LEFT JOIN customers cu ON cu.id = c.customerId
        WHERE p.emeliyyatNovu = 'Endirim' AND p.odemeTarixi >= :dfrom AND p.odemeTarixi <= :dto AND $cSql
        ORDER BY p.odemeTarixi ASC, c.nomre ASC");
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = ['id' => $r['id'], 'contract' => $r['contractId'], 'no' => (string) $r['nomre'], 'status' => (string) ($r['statusId'] ?? ''),
            'collector' => (string) ($r['currentCollectorId'] ?? ''),
            'customer' => trim(implode(' ', array_filter([(string) $r['soyad'], (string) $r['ad'], (string) $r['ataAdi']], 'strlen'))),
            'amt' => round((float) $r['meblag'], 2), 'date' => (string) $r['odemeTarixi'], 'qeyd' => (string) ($r['qeyd'] ?? ''), 'user' => (string) ($r['usr'] ?? '')];
    }
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'from' => $from, 'to' => $to], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- FİN-siz riskli müştərilər (QAYDALAR 59) ----------
   FİN-i boş olan müştərilər, əgər (əhatədəki) müqavilələrindən birinin statusu HAZIRDA Məhkəmə/İcra-dırsa və ya açıq müqavilədə
   4-dən çox taksit ödənilməyibsə (mobil satış qadağası ilə EYNİ qayda — fs_contract_risk). Məqsəd: FİN-i kartda doldurmaq ki,
   mobil satışda qadağa işləsin. Sətir = müştəri; müqavilələr — müştərinin BÜTÜN açıq (əhatədəki) müqavilələri qalığı ilə (riskli olanlar işarəli),
   «Qalıq borc» — onların cəmi. Filtr: tehsilatci (riskli müqavilənin hazırkı təhsilatçısı; uuid | __none__), nov (court | late). */
if ($report === 'risky-nofin') {
    $g = function ($k) { return trim((string) ($_GET[$k] ?? '')); };
    $teh = $g('tehsilatci');
    if ($teh !== '' && $teh !== '__none__' && !preg_match('/^[0-9a-fA-F-]{36}$/', $teh)) { fail(400, 'Seçim düzgün deyil (tehsilatci)'); }
    $nov = $g('nov');
    if (!in_array($nov, ['', 'court', 'late'], true)) { fail(400, 'Növ filtri düzgün deyil'); }
    $sids = contract_status_ids($pdo);
    $today = baku_today();
    [$cSql, $params] = authz_contract_scope($ctx, 'c', 'rn');
    $noFin = "(cu.finKod IS NULL OR TRIM(cu.finKod) = '')";
    $st = $pdo->prepare("SELECT c.id, c.nomre, c.tarix, c.customerId, c.currentCollectorId, c.meblag, c.ilkinOdenis, c.muddet, c.statusId,
            cu.soyad, cu.ad, cu.ataAdi, cu.elaqeNomre1, cu.elaqeNomre2
        FROM contracts c JOIN customers cu ON cu.id = c.customerId WHERE $cSql AND $noFin");
    $st->execute($params);
    $contracts = $st->fetchAll();
    $ps = $pdo->prepare("SELECT p.contractId,
            COALESCE(SUM(CASE WHEN p.emeliyyatNovu = 'Geri qaytarma' THEN 0 ELSE p.meblag END), 0) AS paid,
            COALESCE(SUM(CASE WHEN p.emeliyyatNovu = 'Geri qaytarma' THEN -p.meblag ELSE 0 END), 0) AS ret
        FROM payments p WHERE p.contractId IN (SELECT c.id FROM contracts c JOIN customers cu ON cu.id = c.customerId WHERE $cSql AND $noFin) GROUP BY p.contractId");
    $ps->execute($params);
    $sums = [];
    foreach ($ps->fetchAll() as $x) $sums[(string) $x['contractId']] = [(float) $x['paid'], (float) $x['ret']];
    // 1) hər müqavilənin riski və qalığı; 2) riskli müqaviləsi (filtrə uyğun) olan müştərilər; 3) onların BÜTÜN açıq müqavilələri + ümumi qalıq
    $bid = (string) ($sids['bagli'] ?? '');
    $info = []; $hit = [];
    foreach ($contracts as $c) {
        [$paid, $ret] = $sums[(string) $c['id']] ?? [0.0, 0.0];
        $k = fs_contract_risk($c, $paid, $ret, $sids, $today);
        $risky = $k['court'] || $k['late'] !== null;
        $col = (string) ($c['currentCollectorId'] ?? '');
        $info[] = [$c, $k, $risky, round(max(0, (float) $c['meblag'] - $ret - (float) $c['ilkinOdenis'] - $paid), 2), $col];
        if (!$risky) continue;
        if ($nov === 'court' && !$k['court']) continue;
        if ($nov === 'late' && $k['late'] === null) continue;
        if ($teh !== '' && ($teh === '__none__' ? $col !== '' : $col !== $teh)) continue;
        $hit[(string) $c['customerId']] = true;
    }
    $by = [];
    foreach ($info as [$c, $k, $risky, $qaliq, $col]) {
        $cid = (string) $c['customerId'];
        if (!isset($hit[$cid])) continue;
        if (!$risky && $bid !== '' && (string) ($c['statusId'] ?? '') === $bid) continue;   // Bağlı (riskli olmayan) — göstərilmir
        if (!isset($by[$cid])) $by[$cid] = ['id' => $cid, 'name' => audit_full_name($c), 'tel' => array_values(array_filter([(string) $c['elaqeNomre1'], (string) $c['elaqeNomre2']], 'strlen')),
            'items' => [], 'court' => 0, 'late' => 0, 'maxLate' => 0, 'sched' => 0.0, 'qaliq' => 0.0, 'open' => 0, 'cols' => []];
        $b = &$by[$cid];
        $b['items'][] = ['cid' => (string) $c['id'], 'no' => (string) $c['nomre'], 'tarix' => (string) $c['tarix'], 'st' => (string) ($c['statusId'] ?? ''),
            'court' => $k['court'], 'late' => $k['late'], 'sched' => $k['sched'], 'qaliq' => $qaliq, 'risky' => $risky, 'col' => $col];
        $b['open']++; $b['qaliq'] = round($b['qaliq'] + $qaliq, 2);
        if ($k['court']) $b['court']++;
        elseif ($k['late'] !== null) { $b['late']++; $b['maxLate'] = max($b['maxLate'], $k['late']); $b['sched'] = round($b['sched'] + $k['sched'], 2); }
        if ($risky && $col !== '' && !in_array($col, $b['cols'], true)) $b['cols'][] = $col;
        unset($b);
    }
    foreach ($by as &$b) { usort($b['items'], function ($x, $y) { return ($y['risky'] <=> $x['risky']) ?: strcmp($y['tarix'], $x['tarix']); }); } unset($b);
    $rows = array_values($by);
    usort($rows, function ($a, $b) { return ($b['court'] <=> $a['court']) ?: ($b['maxLate'] <=> $a['maxLate']) ?: strcmp($a['name'], $b['name']); });
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['rows' => $rows, 'today' => $today, 'lateMonths' => FS_BLOCK_LATE_MONTHS], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($report === 'closing') {
    $g = function ($k) { return trim((string) ($_GET[$k] ?? '')); };
    $mRaw = $g('months');
    if ($mRaw === '') $mRaw = '2';
    if (!ctype_digit($mRaw) || (int) $mRaw < 1 || (int) $mRaw > 24) { fail(400, 'Ay sayı 1–24 arasında olmalıdır.'); }
    $N = (int) $mRaw;
    foreach (['satici', 'tehsilatci'] as $k) {
        $v = $g($k);
        if ($v !== '' && $v !== '__none__' && !preg_match('/^[0-9a-fA-F-]{36}$/', $v)) { fail(400, 'Seçim düzgün deyil (' . $k . ')'); }
    }
    $sat = $g('satici'); $teh = $g('tehsilatci');
    $probOnly = $g('problemsiz') !== '0';
    $diger = $g('diger');
    if (!in_array($diger, ['', 'none', 'nooverdue'], true)) { fail(400, 'Digər borc filtri düzgün deyil'); }
    $today = baku_today();
    $since = (new DateTime($today))->modify('-' . $N . ' month')->format('Y-m-d');
    $ids = contract_status_ids($pdo);
    $closedId = (string) ($ids['bagli'] ?? '');
    $normalId = (string) ($ids['normal'] ?? '');

    [$cSql, $params] = authz_contract_scope($ctx, 'c', 'sc');
    $st = $pdo->prepare("SELECT c.id, c.nomre, c.tarix, c.customerId, c.salespersonId, c.currentCollectorId, c.meblag, c.ilkinOdenis, c.muddet, c.statusId,
            cu.soyad, cu.ad, cu.ataAdi, cu.elaqeNomre1, cu.elaqeNomre2
        FROM contracts c LEFT JOIN customers cu ON cu.id = c.customerId WHERE $cSql AND " . fs_complete_sql('c'));
    $st->execute($params);
    $contracts = $st->fetchAll();
    $ps = $pdo->prepare("SELECT p.contractId, p.meblag, p.odemeTarixi, p.emeliyyatNovu FROM payments p WHERE p.contractId IN (SELECT c.id FROM contracts c WHERE $cSql)");
    $ps->execute($params);
    $pay = []; $ret = [];
    foreach ($ps->fetchAll() as $p) {
        $cid = (string) $p['contractId'];
        if ($p['emeliyyatNovu'] === 'Geri qaytarma') { $ret[$cid] = ($ret[$cid] ?? 0) - (float) $p['meblag']; }
        elseif ((float) $p['meblag'] > 0) { $pay[$cid][] = [(string) $p['odemeTarixi'], (float) $p['meblag']]; }
    }
    // hər müqavilə üçün göstəricilər
    $info = [];
    foreach ($contracts as $c) {
        $cid = (string) $c['id'];
        $list = $pay[$cid] ?? [];
        $paid = 0.0; $last = '';
        foreach ($list as [$d, $m]) { $paid += $m; if ($d > $last) $last = $d; }
        $net = (float) $c['meblag'] - (float) ($ret[$cid] ?? 0);
        $target = $net - (float) $c['ilkinOdenis'];
        $mud = (int) $c['muddet'];
        $monthly = $mud > 0 ? max(0, $target / $mud) : 0;
        $qaliq = round($target - $paid, 2);
        $sched = round(max(0, $monthly * schedule_due_count($c['tarix'], $mud, $today) - $paid), 2);
        $info[$cid] = ['c' => $c, 'paid' => $paid, 'last' => $last, 'target' => $target, 'monthly' => $monthly, 'qaliq' => $qaliq, 'sched' => $sched,
            'closed' => $closedId !== '' && (string) $c['statusId'] === $closedId];
    }
    // müştərinin digər (bağlı olmayan, borclu) müqavilələri
    $byCust = [];
    foreach ($info as $cid => $x) {
        if ($x['closed'] || $x['qaliq'] <= 0.009) continue;
        $byCust[(string) $x['c']['customerId']][] = $cid;
    }
    $rows = ['soon' => [], 'closed' => []];
    foreach ($info as $cid => $x) {
        $c = $x['c'];
        if ($sat !== '' && ($sat === '__none__' ? (string) $c['salespersonId'] !== '' : (string) $c['salespersonId'] !== $sat)) continue;
        if ($teh !== '' && ($teh === '__none__' ? (string) $c['currentCollectorId'] !== '' : (string) $c['currentCollectorId'] !== $teh)) continue;
        $kind = null; $left = null; $closeDate = '';
        if (!$x['closed'] && $x['qaliq'] > 0.009 && $x['monthly'] > 0.009) {
            $left = (int) ceil(($x['qaliq'] - 0.009) / $x['monthly']);
            if ($left <= $N) $kind = 'soon';
        } elseif ($x['qaliq'] <= 0.009) {
            $closeDate = closing_date($c['tarix'], $x['target'], $pay[$cid] ?? []);
            if ($closeDate !== '' && $closeDate >= $since && $closeDate <= $today) $kind = 'closed';
        }
        if ($kind === null) continue;
        $arr = closing_max_arrears($c['tarix'], $c['muddet'], $x['monthly'], $pay[$cid] ?? [], $kind === 'closed' ? $closeDate : $today);
        $problem = $arr >= CLOSING_PROBLEM_ARREARS - 0.005 || ($kind === 'soon' && ((string) $c['statusId'] !== $normalId || $x['sched'] > 0.009));
        if ($probOnly && $problem) continue;
        $oSum = 0.0; $oCnt = 0; $oLate = false;
        foreach ($byCust[(string) $c['customerId']] ?? [] as $oid) {
            if ($oid === $cid) continue;
            $oCnt++; $oSum += $info[$oid]['qaliq']; if ($info[$oid]['sched'] > 0.009) $oLate = true;
        }
        if ($diger === 'none' && $oCnt > 0) continue;
        if ($diger === 'nooverdue' && $oLate) continue;
        $rows[$kind][] = [
            'cid' => $cid, 'no' => (string) $c['nomre'], 'tarix' => (string) $c['tarix'], 'st' => (string) ($c['statusId'] ?? ''),
            'cust' => audit_full_name($c), 'tel' => array_values(array_filter([(string) $c['elaqeNomre1'], (string) $c['elaqeNomre2']])),
            'sp' => (string) ($c['salespersonId'] ?? ''), 'col' => (string) ($c['currentCollectorId'] ?? ''),
            'sale' => (float) $c['meblag'], 'muddet' => (int) $c['muddet'], 'aylik' => round($x['monthly'], 2), 'paid' => round($x['paid'], 2),
            'qaliq' => max(0, $x['qaliq']), 'left' => $left, 'last' => $x['last'], 'closeDate' => $closeDate, 'maxArr' => $arr, 'problem' => $problem,
            'oCnt' => $oCnt, 'oSum' => round($oSum, 2), 'oLate' => $oLate,
        ];
    }
    usort($rows['soon'], function ($a, $b) { return ($a['left'] - $b['left']) ?: ($a['qaliq'] <=> $b['qaliq']) ?: strcmp($a['no'], $b['no']); });
    usort($rows['closed'], function ($a, $b) { return strcmp($b['closeDate'], $a['closeDate']) ?: strcmp($a['no'], $b['no']); });
    header('Server-Timing: total;dur=' . round((microtime(true) - $t0) * 1000, 1));
    echo json_encode(['soon' => $rows['soon'], 'closed' => $rows['closed'], 'since' => $since, 'today' => $today, 'months' => $N], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

fail(400, 'Naməlum hesabat');

