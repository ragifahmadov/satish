<?php
// ANBAR — 1C-dən mal və anbar siyahısının idxalı (QAYDALAR 65). YALNIZ ADMIN. POST multipart:
//   kind=goods|warehouses, action=preview|commit, file=.xlsx (1C: «Номенклатура» / «Склады» → «Вывести список» → .xlsx)
//   preview — fayl oxunur, bazaya heç nə yazılmır: hər sətir üçün yeni / yenilənəcək / dəyişməz / buraxılır (səbəb ilə)
//   commit  — eyni hesablama SERVERDƏ YENİDƏN aparılır və BİR tranzaksiyada yazılır; hər sətir loga (bir opId) + IMPORT xülasəsi
// Uyğunlaşdırma: əvvəl kod, kod yoxdursa ad (lk_norm: İ/I/ı/i, boşluqlar). Kodsuz və adı təkrarlanan sətirlər yazılmır.
// Mövcud sətir silinmir; əl ilə yazılmış satış qiyməti, IMEI/xidmət/aktiv işarələri və qeyd üzərinə yazılmır.
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(function ($num, $str, $file, $line) { throw new ErrorException($str, 0, $num, $file, $line); });
set_exception_handler(function ($e) {
    if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); }
    http_response_code(500);
    echo json_encode(['error' => function_exists('sec_public_error') ? sec_public_error($e) : 'Server xətası.']);
    exit;
});
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib_xlsx.php';
require_login(true);

const GI_MAX_ROWS = 20000;
const GI_MAX_BYTES = 10485760;

function gi_out($d) { echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function gi_fail($code, $msg) { http_response_code($code); gi_out(['error' => $msg]); }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { gi_fail(405, 'Yalnız POST'); }
$ctx = current_user();
$pdo = get_pdo();
$kind = (string) ($_POST['kind'] ?? '');
$action = (string) ($_POST['action'] ?? '');
if (!isset(['goods' => 1, 'warehouses' => 1, 'balances' => 1][$kind])) { gi_fail(400, 'Naməlum idxal növü.'); }
if (!in_array($action, ['preview', 'commit'], true)) { gi_fail(400, 'Naməlum əməliyyat.'); }
if (!authz_is_admin($ctx)) {
    audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: 1C-dən idxal — ' . ['goods' => 'mallar', 'warehouses' => 'anbarlar', 'balances' => 'ilkin qalıq'][$kind], ['entity' => $kind === 'balances' ? 'stock_docs' : $kind]);
    gi_fail(403, '1C-dən idxal yalnız administrator üçündür.');
}
if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) { gi_fail(400, 'Faylı seçin (.xlsx).'); }
if ((int) ($_FILES['file']['size'] ?? 0) > GI_MAX_BYTES) { gi_fail(400, 'Fayl çox böyükdür (maksimum 10 MB).'); }
$fileName = (string) ($_FILES['file']['name'] ?? '');
if (!preg_match('/\.xlsx$/i', $fileName)) { gi_fail(400, 'Yalnız .xlsx faylı qəbul olunur (1C-də «Сохранить как» → Excel 2007 .xlsx).'); }

/* ---------- İLKİN QALIQ (QAYDALAR 66): 1C «Себестоимость остатков» → hər anbar üçün QARALAMA «İlkin qalıq» sənədi ----------
   Sütunlar adla: Склад (yoxdursa — adı mövcud anbarın adı olan sətir anbar başlığı sayılır), Номенклатура/Наименование, Код, Количество, Сумма/Себестоимость/Стоимость.
   Mal: kod, yoxdursa ad (tək olmalıdır). Say ≤ 0, mənfi maya, xidmət/passiv mal, tapılmayan anbar/mal — buraxılır (səbəb ilə); maya 0 — xəbərdarlıq.
   Artıq «İlkin qalıq» sənədi olan anbar buraxılır (təkrar olmasın). Təsdiq — «Anbar: Sənədlər» ekranında, əl ilə. */
if ($kind === 'balances') {
    try { $sheet = xlsx_read_sheet($_FILES['file']['tmp_name']); } catch (Throwable $e) { gi_fail(400, 'Fayl oxunmadı: ' . $e->getMessage()); }
    if (count($sheet) > GI_MAX_ROWS) { gi_fail(400, 'Faylda sətir çox çoxdur.'); }
    $BC = ['ad' => ['номенклатура', 'наименование', 'товар', 'mal', 'ad'], 'kod' => ['код', 'kod'], 'wh' => ['склад', 'структурнаяединица', 'anbar'],
        'q' => ['количество', 'остаток', 'конечныйостаток', 'say'], 'c' => ['сумма', 'себестоимость', 'стоимость', 'суммасебестоимости', 'maya', 'məbləğ']];
    $hdr = null; $ix = [];
    $n = 0;
    foreach ($sheet as $ri => $cells) {
        if (++$n > 40) break;
        $keys = [];
        foreach ($cells as $ci => $v) { $k = gi_hkey($v); if ($k !== '' && !isset($keys[$k])) $keys[$k] = $ci; }
        $hasAd = false; foreach ($BC['ad'] as $c) { if (isset($keys[$c])) { $hasAd = true; break; } }
        $hasQ = false; foreach ($BC['q'] as $c) { if (isset($keys[$c])) { $hasQ = true; break; } }
        if ($hasAd && $hasQ) {
            $hdr = $ri;
            foreach ($BC as $f => $list) { foreach ($list as $c) { if (isset($keys[$c])) { $ix[$f] = $keys[$c]; break; } } }
            break;
        }
    }
    if ($hdr === null) gi_fail(400, 'Başlıq tapılmadı: faylda «Номенклатура» və «Количество» sütunları olmalıdır.');
    if (!isset($ix['c'])) gi_fail(400, 'Faylda maya sütunu yoxdur («Сумма» / «Себестоимость»).');
    $whBy = []; $whAll = [];
    foreach ($pdo->query("SELECT id, kod, ad, aktiv FROM warehouses")->fetchAll() as $w) { $whBy[lk_norm($w['ad'])] = $w; if ($w['kod'] !== '') $whBy['#' . lk_norm($w['kod'])] = $w; $whAll[$w['id']] = $w; }
    $gKod = []; $gName = []; $gAll = [];
    foreach ($pdo->query("SELECT id, kod, ad, aktiv, xidmet FROM goods")->fetchAll() as $g) { $gAll[$g['id']] = $g; if ($g['kod'] !== '') $gKod[lk_norm($g['kod'])] = $g['id']; $gName[lk_norm($g['ad'])][] = $g['id']; }
    $hasIlkin = [];
    foreach ($pdo->query("SELECT warehouseId, nomre FROM stock_docs WHERE nov = 'ilkin'")->fetchAll() as $d) { $hasIlkin[$d['warehouseId']] = $d['nomre']; }
    $num = function ($v) { $v = str_replace([' ', ','], ['', '.'], trim((string) $v)); return is_numeric($v) ? (float) $v : null; };
    $cell = function ($cells, $f) use ($ix) { return isset($ix[$f]) ? trim((string) ($cells[$ix[$f]] ?? '')) : ''; };
    $curWh = null; $curWhName = '';
    $rows = []; $by = [];
    foreach ($sheet as $ri => $cells) {
        if ($ri <= $hdr) continue;
        $ad = inv_clean($cell($cells, 'ad'));
        if ($ad === '' || preg_match('/^(итого|всего|cəmi)/iu', $ad)) continue;
        if (isset($ix['wh'])) {
            $wn = inv_clean($cell($cells, 'wh'));
            if ($wn !== '') { $curWhName = $wn; $curWh = $whBy[lk_norm($wn)] ?? null; }
        } elseif (isset($whBy[lk_norm($ad)]) && $cell($cells, 'kod') === '') {   // anbar başlığı sətri (iyerarxik hesabat)
            $curWhName = $ad; $curWh = $whBy[lk_norm($ad)]; continue;
        }
        $kod = inv_clean($cell($cells, 'kod'), 50);
        if (preg_match('/^\d+\.0+$/', $kod)) $kod = preg_replace('/\.0+$/', '', $kod);
        $q = $num($cell($cells, 'q')); $c = $num($cell($cells, 'c'));
        $r = ['n' => $ri + 1, 'wh' => $curWhName, 'kod' => $kod, 'ad' => $ad, 'q' => $q === null ? null : round($q, 3), 'c' => $c === null ? null : round($c, 2), 'act' => 'ok', 'why' => ''];
        $gid = null;
        if ($kod !== '' && isset($gKod[lk_norm($kod)])) $gid = $gKod[lk_norm($kod)];
        elseif (count($gName[lk_norm($ad)] ?? []) === 1) $gid = $gName[lk_norm($ad)][0];
        if ($curWhName === '') { $r['act'] = 'skip'; $r['why'] = 'Anbar müəyyən deyil'; }
        elseif (!$curWh) { $r['act'] = 'skip'; $r['why'] = 'Anbar «' . $curWhName . '» bazada yoxdur — əvvəl anbarı yaradın / idxal edin'; }
        elseif (!(int) $curWh['aktiv']) { $r['act'] = 'skip'; $r['why'] = 'Anbar passivdir'; }
        elseif (isset($hasIlkin[$curWh['id']])) { $r['act'] = 'skip'; $r['why'] = 'Bu anbarda artıq ilkin qalıq sənədi var (' . $hasIlkin[$curWh['id']] . ')'; }
        elseif ($gid === null) { $r['act'] = 'skip'; $r['why'] = count($gName[lk_norm($ad)] ?? []) > 1 ? 'Bazada bu adda bir neçə mal var — kodla ixrac edin' : 'Mal bazada tapılmadı — əvvəl malları idxal edin'; }
        elseif ((int) $gAll[$gid]['xidmet']) { $r['act'] = 'skip'; $r['why'] = 'Xidmətdir — anbar uçotu yoxdur'; }
        elseif (!(int) $gAll[$gid]['aktiv']) { $r['act'] = 'skip'; $r['why'] = 'Mal passivdir'; }
        elseif ($q === null || $q <= 0) { $r['act'] = 'skip'; $r['why'] = 'Say müsbət deyil'; }
        elseif ($c !== null && $c < 0) { $r['act'] = 'skip'; $r['why'] = 'Mənfi maya (1C-də düzəldin)'; }
        elseif ($c === null || $c == 0) { $r['act'] = 'warn'; $r['why'] = 'Maya 0 / boş — 0 ilə yazılacaq'; }
        if ($r['act'] !== 'skip') {
            $k = $curWh['id'] . '|' . $gid;
            if (!isset($by[$curWh['id']])) $by[$curWh['id']] = [];
            if (!isset($by[$curWh['id']][$gid])) $by[$curWh['id']][$gid] = ['goodsId' => $gid, 'say' => 0, 'mebleg' => 0];
            $by[$curWh['id']][$gid]['say'] += $q; $by[$curWh['id']][$gid]['mebleg'] += (float) $c;
        }
        $rows[] = $r;
    }
    $whSum = [];
    foreach ($by as $wid => $ls) {
        $whSum[] = ['id' => $wid, 'ad' => $whAll[$wid]['ad'], 'lines' => count($ls), 'q' => round(array_sum(array_column($ls, 'say')), 3), 'c' => round(array_sum(array_column($ls, 'mebleg')), 2)];
    }
    $cnt = ['ok' => 0, 'warn' => 0, 'skip' => 0];
    foreach ($rows as $r) $cnt[$r['act']]++;
    if ($action === 'preview') gi_out(['kind' => 'balances', 'file' => $fileName, 'counts' => $cnt, 'warehouses' => $whSum, 'rows' => $rows]);
    $tarix = (string) ($_POST['tarix'] ?? '');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tarix, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) gi_fail(400, 'İlkin qalığın tarixini seçin.');
    if ($tarix > baku_today()) gi_fail(400, 'Gələcək tarix seçmək olmaz.');
    if (!$by) gi_fail(400, 'Yazılacaq sətir yoxdur.');
    $_SERVER['HTTP_X_OP_ID'] = make_uuid();
    $_SERVER['HTTP_X_OP_LABEL'] = rawurlencode('1C-dən idxal: ilkin qalıq');
    $made = [];
    $pdo->beginTransaction();
    try {
        foreach ($by as $wid => $ls) {
            $lines = [];
            foreach ($ls as $l) { $lines[] = ['goodsId' => $l['goodsId'], 'say' => round($l['say'], 3), 'mebleg' => round($l['mebleg'], 2), 'qiymet' => null]; }
            [$err, $head, $clean] = stock_validate($pdo, ['nov' => 'ilkin', 'tarix' => $tarix, 'warehouseId' => $wid, 'qeyd' => '1C idxalı: ' . $fileName, 'lines' => $lines], false);
            if ($err !== '') { $pdo->rollBack(); gi_fail(400, '«' . $whAll[$wid]['ad'] . '»: ' . $err); }
            $id = make_uuid(); $now = date('Y-m-d H:i:s');
            $pdo->prepare("INSERT INTO stock_docs (id, createdAt, nov, nomre, tarix, warehouseId, fromWarehouseId, supplierId, supplierDocNo, status, postedAt, postedBy, cemSay, cemMebleg, qeyd, createdBy)
                VALUES (?,?,?,?,?,?,NULL,NULL,'','draft',NULL,NULL,?,?,?,?)")
                ->execute([$id, $now, 'ilkin', stock_next_nomre($pdo, 'ilkin'), $tarix, $wid, $head['cemSay'], $head['cemMebleg'], $head['qeyd'], (string) ($ctx['username'] ?? '')]);
            $ins = $pdo->prepare("INSERT INTO stock_doc_lines (id, createdAt, docId, sira, goodsId, say, qiymet, mebleg, maya) VALUES (?,?,?,?,?,?,?,?,NULL)");
            foreach ($clean as $i => $l) { $ins->execute([make_uuid(), $now, $id, $i + 1, $l['goodsId'], $l['say'], $l['qiymet'], $l['mebleg']]); }
            $doc = stock_doc_get($pdo, $id);
            $ch = []; foreach (stock_doc_text($pdo, $doc) as $k => $v) { if ($v !== '') $ch[] = ['f' => $k, 'l' => $k, 'o' => '', 'n' => $v]; }
            audit_insert($pdo, ['action' => 'CREATE', 'entity' => 'stock_docs', 'entityId' => $id, 'entityLabel' => audit_cut(stock_doc_label($doc), 250),
                'summary' => audit_cut('Yaradıldı (qaralama, 1C idxalı): ' . stock_doc_label($doc) . ' — ' . count($clean) . ' sətir', 500), 'changes' => $ch]);
            $made[] = ['id' => $id, 'nomre' => $doc['nomre'], 'ad' => $whAll[$wid]['ad'], 'lines' => count($clean)];
        }
        audit_insert($pdo, ['action' => 'IMPORT', 'entity' => 'stock_docs', 'summary' => audit_cut('1C-dən ilkin qalıq (' . $fileName . '): ' . count($made) . ' qaralama sənəd, '
            . ($cnt['ok'] + $cnt['warn']) . ' sətir (' . $cnt['warn'] . ' mayasız), ' . $cnt['skip'] . ' buraxıldı; tarix ' . period_fmt($tarix), 500)]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    gi_out(['ok' => true, 'docs' => $made, 'counts' => $cnt]);
}

/* ---------- faylın oxunması ---------- */

// Başlığın normal forması: kiçik hərf, nöqtə/boşluq/ulduz yox («Ед. изм.» = «ед.изм» = «едизм»)
function gi_hkey($s) { return preg_replace('/[\s\.\*:_\-]+/u', '', mb_strtolower(trim((string) $s))); }

$CAND = [
    'goods' => [
        'ad' => ['наименование', 'номенклатура', 'наименованиеполное', 'ad', 'malınadı', 'malinadi', 'mal'],
        'kod' => ['код', 'kod'],
        'kat' => ['группа', 'категория', 'родитель', 'группаноменклатуры', 'категорияноменклатуры', 'kateqoriya', 'qrup'],
        'vahid' => ['едизм', 'единицаизмерения', 'единица', 'базоваяединицаизмерения', 'vahid'],
        'barkod' => ['штрихкод', 'barkod'],
        'artikul' => ['артикул', 'artikul'],
        'qiymet' => ['цена', 'розничнаяцена', 'ценапродажи', 'satışqiyməti', 'satisqiymeti'],
        'grp' => ['этогруппа', 'группа?'],
    ],
    'warehouses' => [
        'ad' => ['наименование', 'склад', 'структурнаяединица', 'ad', 'anbar'],
        'kod' => ['код', 'kod'],
    ],
];

try { $sheet = xlsx_read_sheet($_FILES['file']['tmp_name']); }
catch (Throwable $e) { gi_fail(400, 'Fayl oxunmadı: ' . $e->getMessage()); }
if (count($sheet) > GI_MAX_ROWS) { gi_fail(400, 'Faylda sətir çox çoxdur (maksimum ' . GI_MAX_ROWS . ').'); }

// Başlıq sətri: ilk 40 sətirdə «ad» sütununun adlarından biri dəqiq olan sətir
$hdrRow = null; $colIx = [];
$n = 0;
foreach ($sheet as $ri => $cells) {
    if (++$n > 40) break;
    $keys = [];
    foreach ($cells as $ci => $v) { $k = gi_hkey($v); if ($k !== '') $keys[$k] = $ci; }
    foreach ($CAND[$kind]['ad'] as $c) {
        if (isset($keys[$c])) { $hdrRow = $ri; break 2; }
    }
}
if ($hdrRow === null) {
    gi_fail(400, $kind === 'goods' ? 'Başlıq tapılmadı: faylda «Наименование» (və ya «Номенклатура») sütunu olmalıdır.' : 'Başlıq tapılmadı: faylda «Наименование» (və ya «Склад») sütunu olmalıdır.');
}
$keys = [];
foreach ($sheet[$hdrRow] as $ci => $v) { $k = gi_hkey($v); if ($k !== '' && !isset($keys[$k])) $keys[$k] = $ci; }
foreach ($CAND[$kind] as $f => $list) {
    foreach ($list as $c) { if (isset($keys[$c])) { $colIx[$f] = $keys[$c]; break; } }
}
$found = [];
foreach ($colIx as $f => $ci) { $found[$f] = trim((string) $sheet[$hdrRow][$ci]); }

$cell = function ($cells, $f) use ($colIx) { return isset($colIx[$f]) ? trim((string) ($cells[$colIx[$f]] ?? '')) : ''; };
$fileRows = [];
foreach ($sheet as $ri => $cells) {
    if ($ri <= $hdrRow) continue;
    $ad = inv_clean($cell($cells, 'ad'));
    if ($ad === '') continue;
    $grpFlag = mb_strtolower($cell($cells, 'grp'));
    if ($grpFlag !== '' && in_array($grpFlag, ['да', 'истина', 'true', '1', 'bəli'], true)) continue;   // 1C qrup sətri (mal deyil)
    $kod = inv_clean($cell($cells, 'kod'), 50);
    if (preg_match('/^\d+\.0+$/', $kod)) $kod = preg_replace('/\.0+$/', '', $kod);   // Excel rəqəmi 123.0
    $r = ['n' => $ri + 1, 'ad' => mb_substr($ad, 0, 150), 'kod' => $kod];
    if ($kind === 'goods') {
        $r['kat'] = inv_clean($cell($cells, 'kat'), 100);
        $r['vahid'] = inv_unit_from_1c($cell($cells, 'vahid'));
        $bk = inv_clean($cell($cells, 'barkod'), 64);
        if ($bk === '') $bk = inv_clean($cell($cells, 'artikul'), 64);   // barkod yoxdursa — artikul (hər ikisi boş ola bilər)
        $r['barkod'] = $bk;
        $q = str_replace([' ', ','], ['', '.'], $cell($cells, 'qiymet'));
        $r['qiymet'] = (is_numeric($q) && (float) $q > 0) ? round((float) $q, 2) : null;   // 0 / boş — qiymət yoxdur (1C «Оптовая цена» = 0)
        $r['xidmetEhtimal'] = (bool) preg_match('/X[İI]DM[ƏE]T|ENDIR[İI]M|[ÇC]ATDIR|D[ƏE]Y[İI][ŞS][İI]M/iu', $ad);
    }
    $fileRows[] = $r;
}
if (!$fileRows) { gi_fail(400, 'Faylda idxal olunacaq sətir tapılmadı (başlıqdan sonra adlar boşdur).'); }

/* ---------- plan (preview və commit üçün EYNİ) ---------- */

function gi_plan($pdo, $kind, $fileRows) {
    global $SCHEMA;
    $schema = $SCHEMA[$kind];
    $exist = [];
    foreach ($pdo->query("SELECT * FROM `$kind`")->fetchAll() as $row) { $exist[$row['id']] = row_out($row, $schema); }
    $byKod = []; $byName = [];
    foreach ($exist as $id => $e) {
        if ((string) $e['kod'] !== '') $byKod[lk_norm($e['kod'])] = $id;
        $byName[lk_norm($e['ad'])][] = $id;
    }
    // faylda təkrarlar
    $fKod = []; $fNameNoKod = [];
    foreach ($fileRows as $r) {
        if ($r['kod'] !== '') { $fKod[lk_norm($r['kod'])] = ($fKod[lk_norm($r['kod'])] ?? 0) + 1; }
        else { $fNameNoKod[lk_norm($r['ad'])] = ($fNameNoKod[lk_norm($r['ad'])] ?? 0) + 1; }
    }
    // kateqoriyalar
    $cats = []; $newCats = [];
    if ($kind === 'goods') {
        $tid = inv_category_type_id($pdo);
        $st = $pdo->prepare("SELECT id, ad FROM lookup_values WHERE typeId = ?");
        $st->execute([$tid]);
        foreach ($st->fetchAll() as $c) { $cats[lk_norm($c['ad'])] = ['id' => $c['id'], 'ad' => $c['ad']]; }
    }
    $usedIds = []; $seenKod = [];
    $out = [];
    foreach ($fileRows as $r) {
        $p = $r + ['act' => 'create', 'why' => '', 'id' => null, 'diff' => []];
        $nk = lk_norm($r['kod']); $nn = lk_norm($r['ad']);
        $match = null;
        if ($r['kod'] !== '') {
            if (isset($seenKod[$nk])) { $p['act'] = 'skip'; $p['why'] = 'Faylda təkrar kod (' . $r['kod'] . ') — yalnız birinci sətir götürülür'; $out[] = $p; continue; }
            $seenKod[$nk] = 1;
            if (isset($byKod[$nk])) { $match = $byKod[$nk]; }
            else {
                // kodsuz mövcud sətir eyni adla — ona kod verilir
                $cand = array_values(array_filter($byName[$nn] ?? [], function ($id) use ($exist) { return (string) $exist[$id]['kod'] === ''; }));
                if (count($cand) === 1) $match = $cand[0];
            }
        } else {
            if (($fNameNoKod[$nn] ?? 0) > 1) { $p['act'] = 'skip'; $p['why'] = 'Kod yoxdur və faylda bu ad ' . $fNameNoKod[$nn] . ' dəfə var — əl ilə həll edin'; $out[] = $p; continue; }
            $cand = $byName[$nn] ?? [];
            if (count($cand) > 1) { $p['act'] = 'skip'; $p['why'] = 'Kod yoxdur və bazada bu adda ' . count($cand) . ' sətir var — əl ilə həll edin'; $out[] = $p; continue; }
            if (count($cand) === 1) $match = $cand[0];
        }
        if ($match !== null && isset($usedIds[$match])) { $p['act'] = 'skip'; $p['why'] = 'Bu sətir faylın başqa sətri ilə artıq uyğunlaşdırılıb'; $out[] = $p; continue; }
        if ($kind === 'warehouses' && $match === null && isset($byName[$nn])) {
            $p['act'] = 'skip'; $p['why'] = 'Bu adda anbar artıq var (başqa kodla) — anbar adı unikal olmalıdır'; $out[] = $p; continue;
        }
        if ($match === null) { $out[] = $p; continue; }
        $usedIds[$match] = 1;
        $e = $exist[$match];
        $p['id'] = $match;
        $set = [];
        if ((string) $e['ad'] !== $r['ad'] && ($r['kod'] !== '' || lk_norm($e['ad']) !== $nn)) $set['ad'] = $r['ad'];
        if ((string) $e['kod'] === '' && $r['kod'] !== '') $set['kod'] = $r['kod'];
        if ($kind === 'goods') {
            if ($r['kat'] !== '') {
                $cur = (string) ($e['kateqoriyaId'] ?? '');
                $want = $cats[lk_norm($r['kat'])]['id'] ?? ('new:' . lk_norm($r['kat']));
                if ($cur !== $want) $set['kateqoriyaId'] = $want;
            }
            if ($r['vahid'] !== '' && (string) $e['vahid'] !== $r['vahid']) $set['vahid'] = $r['vahid'];
            if ($r['barkod'] !== '' && (string) $e['barkod'] !== $r['barkod']) $set['barkod'] = $r['barkod'];
            if ($r['qiymet'] !== null && !((float) $e['satisQiymeti'] > 0)) $set['satisQiymeti'] = $r['qiymet'];
        }
        if ($kind === 'warehouses' && isset($set['ad'])) {
            foreach ($byName[lk_norm($set['ad'])] ?? [] as $oid) { if ($oid !== $match) { unset($set['ad']); break; } }
        }
        if (!$set) { $p['act'] = 'same'; }
        else {
            $p['act'] = 'update'; $p['set'] = $set;
            foreach ($set as $f => $nv) {
                $ov = $e[$f] ?? '';
                if ($f === 'kateqoriyaId') { $ov = audit_ref_label($pdo, 'lookup_values', $ov); $nv = $r['kat']; }
                $p['diff'][] = audit_field_label($kind, $f) . ': «' . $ov . '» → «' . $nv . '»';
            }
        }
        $out[] = $p;
    }
    // yeni kateqoriyalar — yalnız yazılacaq (yeni / yenilənən) sətirlərdən; buraxılan sətrin kateqoriyası yaradılmır
    if ($kind === 'goods') {
        foreach ($out as $p) {
            if (($p['act'] === 'create' || ($p['act'] === 'update' && isset($p['set']['kateqoriyaId']))) && $p['kat'] !== ''
                && !isset($cats[lk_norm($p['kat'])]) && !isset($newCats[lk_norm($p['kat'])])) $newCats[lk_norm($p['kat'])] = $p['kat'];
        }
    }
    return [$out, $newCats, $cats];
}

[$plan, $newCats, $cats] = gi_plan($pdo, $kind, $fileRows);
$counts = ['create' => 0, 'update' => 0, 'same' => 0, 'skip' => 0];
foreach ($plan as $p) { $counts[$p['act']]++; }
$label = $kind === 'goods' ? 'mal' : 'anbar';

if ($action === 'preview') {
    $rows = array_map(function ($p) use ($kind) {
        $o = ['n' => $p['n'], 'kod' => $p['kod'], 'ad' => $p['ad'], 'act' => $p['act'], 'why' => $p['why'], 'diff' => $p['diff']];
        if ($kind === 'goods') { $o += ['kat' => $p['kat'], 'vahid' => $p['vahid'], 'barkod' => $p['barkod'], 'qiymet' => $p['qiymet'], 'xidmet' => $p['xidmetEhtimal']]; }
        return $o;
    }, $plan);
    gi_out(['kind' => $kind, 'file' => $fileName, 'columns' => $found, 'counts' => $counts, 'newCats' => array_values($newCats), 'rows' => $rows]);
}

/* ---------- commit ---------- */
if ($counts['create'] + $counts['update'] === 0 && !$newCats) {
    gi_out(['ok' => true, 'counts' => $counts, 'newCats' => 0, 'message' => 'Dəyişiklik yoxdur — bazaya heç nə yazılmadı.']);
}
$schema = $SCHEMA[$kind];
$_SERVER['HTTP_X_OP_ID'] = make_uuid();
$_SERVER['HTTP_X_OP_LABEL'] = rawurlencode('1C-dən idxal: ' . ($kind === 'goods' ? 'mallar' : 'anbarlar'));
$pdo->beginTransaction();
try {
    // planı tranzaksiya daxilində yenidən qururuq (önizləmədən sonra baza dəyişmiş ola bilər)
    [$plan, $newCats, $cats] = gi_plan($pdo, $kind, $fileRows);
    $counts = ['create' => 0, 'update' => 0, 'same' => 0, 'skip' => 0];
    foreach ($plan as $p) { $counts[$p['act']]++; }
    $now = date('Y-m-d H:i:s');
    $catId = [];
    foreach ($cats as $k => $c) { $catId[$k] = $c['id']; }
    if ($kind === 'goods' && $newCats) {
        $tid = inv_category_type_id($pdo);
        $vs = $SCHEMA['lookup_values'];
        $st = $pdo->prepare("SELECT COALESCE(MAX(sira), 0) FROM lookup_values WHERE typeId = ?");
        $st->execute([$tid]);
        $sira = (int) $st->fetchColumn();
        foreach ($newCats as $k => $ad) {
            $id = make_uuid();
            $pdo->prepare("INSERT INTO lookup_values (id, createdAt, typeId, kod, ad, sira, reng, defolt, aktiv, sistem, qeyd) VALUES (?,?,?,NULL,?,?,'',0,1,0,'')")
                ->execute([$id, $now, $tid, mb_substr($ad, 0, 100), ++$sira]);
            $sel = $pdo->prepare("SELECT * FROM lookup_values WHERE id = ?");
            $sel->execute([$id]);
            audit_log_create($pdo, 'lookup_values', $vs, row_out($sel->fetch(), $vs));
            $catId[$k] = $id;
        }
    }
    $selRow = $pdo->prepare("SELECT * FROM `$kind` WHERE id = ?");
    foreach ($plan as $p) {
        if ($p['act'] === 'create') {
            $data = ['kod' => $p['kod'], 'ad' => $p['ad'], 'aktiv' => 1, 'qeyd' => ''];
            if ($kind === 'goods') {
                $data += ['kateqoriyaId' => $p['kat'] !== '' ? ($catId[lk_norm($p['kat'])] ?? null) : null, 'vahid' => $p['vahid'] !== '' ? $p['vahid'] : INV_DEFAULT_UNIT,
                    'satisQiymeti' => $p['qiymet'], 'barkod' => $p['barkod'], 'imeiVar' => 0, 'xidmet' => 0];
            } else {
                $data += ['nov' => 'esas', 'salespersonId' => null, 'unvan' => '', 'mesulSexs' => ''];
            }
            $id = make_uuid();
            $cols = ['id', 'createdAt']; $ph = ['?', '?']; $vals = [$id, $now];
            foreach ($schema as [$name, $type]) { $cols[] = "`$name`"; $ph[] = '?'; $vals[] = cast_in($data[$name] ?? null, $type); }
            $pdo->prepare("INSERT INTO `$kind` (" . implode(',', $cols) . ") VALUES (" . implode(',', $ph) . ")")->execute($vals);
            $selRow->execute([$id]);
            audit_log_create($pdo, $kind, $schema, row_out($selRow->fetch(), $schema));
        } elseif ($p['act'] === 'update') {
            $selRow->execute([$p['id']]);
            $old = row_out($selRow->fetch(), $schema);
            $set = $p['set'];
            if (isset($set['kateqoriyaId']) && strpos((string) $set['kateqoriyaId'], 'new:') === 0) { $set['kateqoriyaId'] = $catId[substr($set['kateqoriyaId'], 4)] ?? null; }
            $sets = []; $vals = [];
            foreach ($schema as [$name, $type]) { if (array_key_exists($name, $set)) { $sets[] = "`$name` = ?"; $vals[] = cast_in($set[$name], $type); } }
            $vals[] = $p['id'];
            $pdo->prepare("UPDATE `$kind` SET " . implode(',', $sets) . " WHERE id = ?")->execute($vals);
            $selRow->execute([$p['id']]);
            audit_log_update($pdo, $kind, $schema, $old, row_out($selRow->fetch(), $schema));
        }
    }
    audit_insert($pdo, ['action' => 'IMPORT', 'entity' => $kind,
        'summary' => '1C-dən idxal (' . audit_cut($fileName, 80) . '): ' . $counts['create'] . ' yeni ' . $label . ', ' . $counts['update'] . ' yeniləndi, '
            . $counts['same'] . ' dəyişməz, ' . $counts['skip'] . ' buraxıldı' . ($kind === 'goods' && $newCats ? ', ' . count($newCats) . ' yeni kateqoriya' : ''),
        'changes' => [['l' => 'Fayl', 'n' => audit_cut($fileName, 200)], ['l' => 'Yeni', 'n' => (string) $counts['create']], ['l' => 'Yenilənib', 'n' => (string) $counts['update']],
            ['l' => 'Dəyişməz', 'n' => (string) $counts['same']], ['l' => 'Buraxılıb', 'n' => (string) $counts['skip']]]]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    throw $e;
}
gi_out(['ok' => true, 'counts' => $counts, 'newCats' => count($newCats)]);
