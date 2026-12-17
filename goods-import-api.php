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
if (!isset(['goods' => 1, 'warehouses' => 1][$kind])) { gi_fail(400, 'Naməlum idxal növü.'); }
if (!in_array($action, ['preview', 'commit'], true)) { gi_fail(400, 'Naməlum əməliyyat.'); }
if (!authz_is_admin($ctx)) {
    audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: 1C-dən idxal — ' . ($kind === 'goods' ? 'mallar' : 'anbarlar'), ['entity' => $kind]);
    gi_fail(403, '1C-dən idxal yalnız administrator üçündür.');
}
if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) { gi_fail(400, 'Faylı seçin (.xlsx).'); }
if ((int) ($_FILES['file']['size'] ?? 0) > GI_MAX_BYTES) { gi_fail(400, 'Fayl çox böyükdür (maksimum 10 MB).'); }
$fileName = (string) ($_FILES['file']['name'] ?? '');
if (!preg_match('/\.xlsx$/i', $fileName)) { gi_fail(400, 'Yalnız .xlsx faylı qəbul olunur (1C-də «Сохранить как» → Excel 2007 .xlsx).'); }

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
