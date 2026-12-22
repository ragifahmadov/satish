<?php
// ANBAR — 2-ci mərhələ: sənədlər (İlkin qalıq, Mədaxil, Köçürmə), hərəkət reyestri, qalıq və orta çəkili maya. QAYDALAR 66.
// permissions.php tərəfindən yüklənir. Yazan yeganə yer: stock-api.php (+ 1C ilkin qalıq idxalı goods-import-api.php). api.php bu cədvəllərə yazmır.
//
//  stock_docs       — nov (ilkin | medaxil | kocurme), nomre (İ-/M-/K-000001), tarix, warehouseId (haraya), fromWarehouseId (köçürmə),
//                     supplierId, supplierDocNo, status (draft | posted), postedAt, postedBy, cemSay, cemMebleg, qeyd, createdBy
//  stock_doc_lines  — docId, sira, goodsId, say, qiymet (vahid: alış / ilkin maya), mebleg (sətir cəmi), maya (təsdiqdə: sətrin mayası)
//  stock_moves      — reyestr (yalnız TƏSDİQDƏ): tarix, warehouseId, goodsId, say (±), maya (±), docId, lineId, kind (in | tr), seq
// Qaydalar:
//  * Qaralama qalığa təsir etmir. Təsdiq → reyestr; təsdiqin ləğvi → reyestrdən silinir. Hamısı bir tranzaksiyada + log.
//  * Mənfi qalıq qadağandır: hər (anbar, mal) üçün GÜNÜN SONUNDAKI qalıq heç bir tarixdə < 0 olmamalıdır (sonrakı günlər də yoxlanır).
//  * Orta çəkili maya MAL ÜZRƏ BİR (bütün anbarlar): «in» (ilkin/mədaxil) mayanı dəyişir; köçürmə («tr») malı həmin andakı orta maya ilə aparır,
//    ümumi qalığı və mayanı dəyişmir. Hər təsdiq/ləğvdən sonra həmin malların BÜTÜN tarixçəsi yenidən hesablanır (keçmiş tarixli sənəd də düzgün olur).
//    Sıra: tarix → əvvəl «in», sonra digərləri → seq.
//  * Bağlanmış hesabat ayına sənəd təsdiqlənmir və təsdiqi ləğv edilmir (period_date_locked; «Bağlanmış aya yazmaq» hüququ şamil olunmur).
//  * Xidmət və passiv mal, passiv anbar/təchizatçı sənədə yazılmır.

const STOCK_TYPES = ['ilkin' => 'İlkin qalıq', 'medaxil' => 'Mədaxil', 'kocurme' => 'Köçürmə'];
const STOCK_PREFIX = ['ilkin' => 'İ', 'medaxil' => 'M', 'kocurme' => 'K'];
const STOCK_STATUS = ['draft' => 'Qaralama', 'posted' => 'Təsdiqlənib'];
const STOCK_MAX_LINES = 1000;
const STOCK_EPS = 0.0005;

function stock_qty($x) { $x = str_replace([' ', ','], ['', '.'], (string) $x); return ($x === '' || !is_numeric($x)) ? null : round((float) $x, 3); }
function stock_money($x) { $x = str_replace([' ', ','], ['', '.'], (string) $x); return ($x === '' || !is_numeric($x)) ? null : round((float) $x, 2); }
function stock_fmt_qty($q) { $s = number_format((float) $q, 3, '.', ''); return rtrim(rtrim($s, '0'), '.'); }

// MySQL-də sətir kilidi (eyni malın paralel təsdiqi növbəyə düşsün); SQLite testində kilid yoxdur
function stock_lock($pdo, $table, $ids) {
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
    if (!$ids || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
    sort($ids);
    $st = $pdo->prepare("SELECT id FROM `$table` WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") FOR UPDATE");
    $st->execute($ids);
}

function stock_doc_label($doc) {
    return (STOCK_TYPES[$doc['nov']] ?? $doc['nov']) . ' ' . $doc['nomre'] . ', ' . audit_date($doc['tarix']);
}

/* ---------- yoxlama (yadda saxlama və təsdiq) ---------- */

// [xəta | '', təmiz başlıq, təmiz sətirlər]. $in: nov, tarix, warehouseId, fromWarehouseId, supplierId, supplierDocNo, qeyd, lines[{goodsId, say, qiymet, mebleg?}]
function stock_validate($pdo, $in, $forPost) {
    $nov = (string) ($in['nov'] ?? '');
    if (!isset(STOCK_TYPES[$nov])) return ['Sənədin növü düzgün deyil.', null, null];
    $tarix = (string) ($in['tarix'] ?? '');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tarix, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return ['Tarixi seçin.', null, null];
    if ($tarix > baku_today()) return ['Gələcək tarix seçmək olmaz.', null, null];
    $wh = function ($id, $label) use ($pdo) {
        if ($id === '') return [$label . ' seçin.', null];
        $st = $pdo->prepare("SELECT id, ad, aktiv FROM warehouses WHERE id = ?");
        $st->execute([$id]);
        $r = $st->fetch();
        if (!$r) return [$label . ' tapılmadı.', null];
        if (!(int) $r['aktiv']) return ['Anbar «' . $r['ad'] . '» passivdir.', null];
        return ['', $r];
    };
    $to = (string) ($in['warehouseId'] ?? '');
    [$e, $toRow] = $wh($to, $nov === 'kocurme' ? 'Hansı anbara' : 'Anbarı');
    if ($e !== '') return [$e, null, null];
    $from = '';
    if ($nov === 'kocurme') {
        $from = (string) ($in['fromWarehouseId'] ?? '');
        [$e, $fromRow] = $wh($from, 'Hansı anbardan');
        if ($e !== '') return [$e, null, null];
        if ($from === $to) return ['Köçürmədə anbarlar fərqli olmalıdır.', null, null];
    }
    $sup = '';
    if ($nov === 'medaxil') {
        $sup = (string) ($in['supplierId'] ?? '');
        if ($sup === '') return ['Təchizatçını seçin.', null, null];
        $st = $pdo->prepare("SELECT ad, aktiv FROM suppliers WHERE id = ?");
        $st->execute([$sup]);
        $r = $st->fetch();
        if (!$r) return ['Təchizatçı tapılmadı.', null, null];
        if (!(int) $r['aktiv']) return ['Təchizatçı «' . $r['ad'] . '» passivdir.', null, null];
    }
    $lines = is_array($in['lines'] ?? null) ? array_values($in['lines']) : [];
    if (!$lines) return ['Ən azı bir mal sətri yazın.', null, null];
    if (count($lines) > STOCK_MAX_LINES) return ['Sətir çox çoxdur (maksimum ' . STOCK_MAX_LINES . ').', null, null];
    $gSt = $pdo->prepare("SELECT id, kod, ad, aktiv, xidmet FROM goods WHERE id = ?");
    $seen = []; $out = []; $cemSay = 0; $cemMeb = 0;
    foreach ($lines as $i => $l) {
        $n = $i + 1;
        if (!is_array($l)) return [$n . '-ci sətir düzgün deyil.', null, null];
        $gid = (string) ($l['goodsId'] ?? '');
        if ($gid === '') return [$n . '-ci sətirdə malı seçin.', null, null];
        $gSt->execute([$gid]);
        $g = $gSt->fetch();
        if (!$g) return [$n . '-ci sətir: mal tapılmadı.', null, null];
        if ((int) $g['xidmet']) return [$n . '-ci sətir: «' . $g['ad'] . '» xidmətdir — anbar uçotu yoxdur.', null, null];
        if (!(int) $g['aktiv']) return [$n . '-ci sətir: «' . $g['ad'] . '» passivdir.', null, null];
        if (isset($seen[$gid])) return [$n . '-ci sətir: «' . $g['ad'] . '» sənəddə iki dəfə yazılıb (' . $seen[$gid] . '-ci sətirdə də).', null, null];
        $seen[$gid] = $n;
        $say = stock_qty($l['say'] ?? '');
        if ($say === null || $say <= 0) return [$n . '-ci sətir («' . $g['ad'] . '»): say müsbət olmalıdır.', null, null];
        $row = ['goodsId' => $gid, 'say' => $say, 'qiymet' => null, 'mebleg' => null, '_ad' => $g['ad'], '_kod' => $g['kod']];
        if ($nov !== 'kocurme') {
            $meb = array_key_exists('mebleg', $l) && $l['mebleg'] !== '' && $l['mebleg'] !== null ? stock_money($l['mebleg']) : null;
            $q = stock_money($l['qiymet'] ?? '');
            if ($meb === null) {
                if ($q === null || $q < 0) return [$n . '-ci sətir («' . $g['ad'] . '»): ' . ($nov === 'medaxil' ? 'alış qiyməti' : 'maya') . ' düzgün deyil.', null, null];
                $meb = round($say * $q, 2);
            } else {
                if ($meb < 0) return [$n . '-ci sətir («' . $g['ad'] . '»): məbləğ mənfi ola bilməz.', null, null];
                if ($q === null) $q = round($meb / $say, 2);
            }
            $row['qiymet'] = $q; $row['mebleg'] = $meb;
            $cemMeb += $meb;
        }
        $cemSay += $say;
        $out[] = $row;
    }
    $head = ['nov' => $nov, 'tarix' => $tarix, 'warehouseId' => $to, 'fromWarehouseId' => $nov === 'kocurme' ? $from : null,
        'supplierId' => $nov === 'medaxil' ? $sup : null, 'supplierDocNo' => $nov === 'medaxil' ? inv_clean($in['supplierDocNo'] ?? '', 60) : '',
        'qeyd' => (string) ($in['qeyd'] ?? ''), 'cemSay' => round($cemSay, 3), 'cemMebleg' => $nov === 'kocurme' ? null : round($cemMeb, 2)];
    return ['', $head, $out];
}

function stock_next_nomre($pdo, $nov) {
    $st = $pdo->prepare("SELECT nomre FROM stock_docs WHERE nov = ?");
    $st->execute([$nov]);
    $max = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) { if (preg_match('/(\d+)$/', (string) $x, $m)) $max = max($max, (int) $m[1]); }
    return STOCK_PREFIX[$nov] . '-' . str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
}

function stock_doc_get($pdo, $id) {
    global $SCHEMA;
    $st = $pdo->prepare("SELECT * FROM stock_docs WHERE id = ?");
    $st->execute([(string) $id]);
    $r = $st->fetch();
    if (!$r) return null;
    $doc = row_out($r, $SCHEMA['stock_docs']);
    $ls = $pdo->prepare("SELECT * FROM stock_doc_lines WHERE docId = ? ORDER BY sira");
    $ls->execute([(string) $id]);
    $doc['lines'] = array_map(function ($x) use ($SCHEMA) { return row_out($x, $SCHEMA['stock_doc_lines']); }, $ls->fetchAll());
    return $doc;
}

// Log üçün sənədin mətn təsviri (sətirlər — «kod ad: say × qiymət»)
function stock_doc_text($pdo, $doc) {
    $names = function ($table, $id) use ($pdo) {
        if (!$id) return '';
        $st = $pdo->prepare("SELECT ad FROM `$table` WHERE id = ?");
        $st->execute([$id]);
        return (string) ($st->fetchColumn() ?: '(tapılmadı)');
    };
    $h = ['Tarix' => audit_date($doc['tarix'])];
    if ($doc['nov'] === 'kocurme') { $h['Haradan'] = $names('warehouses', $doc['fromWarehouseId']); $h['Haraya'] = $names('warehouses', $doc['warehouseId']); }
    else { $h['Anbar'] = $names('warehouses', $doc['warehouseId']); }
    if ($doc['nov'] === 'medaxil') { $h['Təchizatçı'] = $names('suppliers', $doc['supplierId']); $h['Təchizatçının sənədi'] = (string) $doc['supplierDocNo']; }
    $h['Qeyd'] = (string) $doc['qeyd'];
    $gl = [];
    foreach ($doc['lines'] as $l) {
        $g = $pdo->prepare("SELECT kod, ad FROM goods WHERE id = ?");
        $g->execute([$l['goodsId']]);
        $gr = $g->fetch() ?: ['kod' => '', 'ad' => '(tapılmadı)'];
        $gl[] = ($gr['kod'] !== '' ? $gr['kod'] . ' ' : '') . $gr['ad'] . ': ' . stock_fmt_qty($l['say'])
            . ($doc['nov'] !== 'kocurme' ? ' × ' . number_format((float) $l['qiymet'], 2, '.', '') . ' = ' . number_format((float) $l['mebleg'], 2, '.', '') : '');
    }
    $h['Sətirlər'] = audit_cut(implode("\n", $gl), 1000);
    return $h;
}

/* ---------- reyestr, maya, qalıq ---------- */

// Malın bütün tarixçəsi üzrə orta maya: «in» sabit, «tr» (köçürmə) — həmin andakı orta ilə. Dəyişən sətirlər yenilənir.
function stock_recalc_goods($pdo, $goodsId) {
    $st = $pdo->prepare("SELECT id, tarix, say, maya, kind, lineId FROM stock_moves WHERE goodsId = ?
        ORDER BY tarix, CASE WHEN kind = 'in' THEN 0 ELSE 1 END, seq, id");
    $st->execute([(string) $goodsId]);
    $Q = 0.0; $C = 0.0; $trCost = []; $upd = $pdo->prepare("UPDATE stock_moves SET maya = ? WHERE id = ?");
    $lineCost = [];
    foreach ($st->fetchAll() as $r) {
        $say = (float) $r['say'];
        if ($r['kind'] === 'in') { $Q += $say; $C += (float) $r['maya']; continue; }
        $lid = (string) $r['lineId'];
        if (!isset($trCost[$lid])) { $trCost[$lid] = ($Q > STOCK_EPS) ? round(abs($say) * $C / $Q, 2) : 0.0; }
        $want = $say < 0 ? -$trCost[$lid] : $trCost[$lid];
        if (abs((float) $r['maya'] - $want) > 0.004) $upd->execute([$want, $r['id']]);
        $lineCost[$lid] = $trCost[$lid];
    }
    $ul = $pdo->prepare("UPDATE stock_doc_lines SET maya = ? WHERE id = ?");
    foreach ($lineCost as $lid => $c) { $ul->execute([$c, $lid]); }
}

// (anbar, mal) üzrə günün sonundakı qalıq heç vaxt mənfi olmamalıdır. Xəta mətni və ya ''.
function stock_negative_check($pdo, $pairs) {
    $st = $pdo->prepare("SELECT tarix, SUM(say) AS s FROM stock_moves WHERE warehouseId = ? AND goodsId = ? GROUP BY tarix ORDER BY tarix");
    foreach ($pairs as [$w, $g]) {
        $st->execute([$w, $g]);
        $run = 0.0;
        foreach ($st->fetchAll() as $r) {
            $run += (float) $r['s'];
            if ($run < -STOCK_EPS) {
                $n1 = $pdo->prepare("SELECT ad FROM goods WHERE id = ?"); $n1->execute([$g]);
                $n2 = $pdo->prepare("SELECT ad FROM warehouses WHERE id = ?"); $n2->execute([$w]);
                return 'Qalıq çatmır: «' . ($n1->fetchColumn() ?: '?') . '» — «' . ($n2->fetchColumn() ?: '?') . '» anbarında ' . period_fmt($r['tarix'])
                    . ' tarixində qalıq ' . stock_fmt_qty($run) . ' olardı (çatmayan: ' . stock_fmt_qty(-$run) . '). Mənfi qalıq qadağandır.';
            }
        }
    }
    return '';
}

// Sənədin təsdiqi (tranzaksiya ÇAĞIRANDADIR). [xəta, http kodu].
function stock_post($pdo, $ctx, $doc) {
    [$err, $head, $lines] = stock_validate($pdo, ['nov' => $doc['nov'], 'tarix' => $doc['tarix'], 'warehouseId' => $doc['warehouseId'], 'fromWarehouseId' => $doc['fromWarehouseId'],
        'supplierId' => $doc['supplierId'], 'supplierDocNo' => $doc['supplierDocNo'], 'qeyd' => $doc['qeyd'],
        'lines' => array_map(function ($l) { return ['goodsId' => $l['goodsId'], 'say' => $l['say'], 'qiymet' => $l['qiymet'], 'mebleg' => $l['mebleg']]; }, $doc['lines'])], true);
    if ($err !== '') return [$err, 400];
    $lock = period_date_locked($pdo, $ctx, $doc['tarix']);
    if ($lock !== '') return [$lock, 409];
    $gids = array_map(function ($l) { return $l['goodsId']; }, $doc['lines']);
    stock_lock($pdo, 'goods', $gids);
    $seq = (int) $pdo->query("SELECT COALESCE(MAX(seq), 0) FROM stock_moves")->fetchColumn();
    $ins = $pdo->prepare("INSERT INTO stock_moves (id, createdAt, tarix, warehouseId, goodsId, say, maya, docId, lineId, kind, seq) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
    $now = date('Y-m-d H:i:s');
    $pairs = [];
    $ul = $pdo->prepare("UPDATE stock_doc_lines SET maya = ? WHERE id = ?");
    foreach ($doc['lines'] as $l) {
        if ($doc['nov'] === 'kocurme') {
            $ins->execute([make_uuid(), $now, $doc['tarix'], $doc['fromWarehouseId'], $l['goodsId'], -(float) $l['say'], 0, $doc['id'], $l['id'], 'tr', ++$seq]);
            $ins->execute([make_uuid(), $now, $doc['tarix'], $doc['warehouseId'], $l['goodsId'], (float) $l['say'], 0, $doc['id'], $l['id'], 'tr', ++$seq]);
            $pairs[] = [$doc['fromWarehouseId'], $l['goodsId']];
        } else {
            $ins->execute([make_uuid(), $now, $doc['tarix'], $doc['warehouseId'], $l['goodsId'], (float) $l['say'], (float) $l['mebleg'], $doc['id'], $l['id'], 'in', ++$seq]);
            $ul->execute([(float) $l['mebleg'], $l['id']]);
        }
    }
    foreach (array_unique($gids) as $g) { stock_recalc_goods($pdo, $g); }
    $neg = stock_negative_check($pdo, $pairs);
    if ($neg !== '') return [$neg, 409];
    $pdo->prepare("UPDATE stock_docs SET status = 'posted', postedAt = ?, postedBy = ? WHERE id = ?")->execute([$now, (string) ($ctx['username'] ?? ''), $doc['id']]);
    return ['', 200];
}

// Təsdiqin ləğvi (tranzaksiya ÇAĞIRANDADIR). [xəta, http kodu].
function stock_unpost($pdo, $ctx, $doc) {
    $lock = period_date_locked($pdo, $ctx, $doc['tarix']);
    if ($lock !== '') return [$lock, 409];
    $gids = array_map(function ($l) { return $l['goodsId']; }, $doc['lines']);
    stock_lock($pdo, 'goods', $gids);
    $pdo->prepare("DELETE FROM stock_moves WHERE docId = ?")->execute([$doc['id']]);
    $pairs = [];
    foreach ($doc['lines'] as $l) { $pairs[] = [$doc['warehouseId'], $l['goodsId']]; }
    foreach (array_unique($gids) as $g) { stock_recalc_goods($pdo, $g); }
    $neg = stock_negative_check($pdo, $pairs);
    if ($neg !== '') return ['Təsdiqi ləğv etmək olmaz — ' . mb_strtolower(mb_substr($neg, 0, 1)) . mb_substr($neg, 1), 409];
    $pdo->prepare("UPDATE stock_docs SET status = 'draft', postedAt = NULL, postedBy = NULL WHERE id = ?")->execute([$doc['id']]);
    $pdo->prepare("UPDATE stock_doc_lines SET maya = NULL WHERE docId = ?")->execute([$doc['id']]);
    return ['', 200];
}

// Malın/anbarın/təchizatçının sənəddə istifadəsi (silmə qadağası üçün)
function stock_usage($pdo, $col, $id) {
    if ($col === 'goods') { $st = $pdo->prepare("SELECT COUNT(*) FROM stock_doc_lines WHERE goodsId = ?"); }
    elseif ($col === 'warehouses') { $st = $pdo->prepare("SELECT COUNT(*) FROM stock_docs WHERE warehouseId = ? OR fromWarehouseId = ?"); $st->execute([(string) $id, (string) $id]); return (int) $st->fetchColumn(); }
    elseif ($col === 'suppliers') { $st = $pdo->prepare("SELECT COUNT(*) FROM stock_docs WHERE supplierId = ?"); }
    else { return 0; }
    $st->execute([(string) $id]);
    return (int) $st->fetchColumn();
}
