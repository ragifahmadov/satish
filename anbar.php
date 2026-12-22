<?php
// ANBAR — 1-ci mərhələ: kitabçalar (mallar, anbarlar, təchizatçılar). permissions.php tərəfindən yüklənir. QAYDALAR 65.
//  goods:      kod (1C kodu, unikal, boş ola bilər), ad, kateqoriyaId (→ lookup «Mal kateqoriyaları»), vahid, satisQiymeti (≥0),
//              barkod, imeiVar (müqavilədə IMEI/seriya xanası — MƏCBURİ DEYİL), xidmet (mayasız, anbar uçotu yoxdur), aktiv, qeyd
//  warehouses: kod, ad (unikal), nov (esas | satici), salespersonId (yalnız satici; bir satıcının ən çox BİR aktiv anbarı), unvan, mesulSexs, aktiv, qeyd
//  suppliers:  kod, ad (unikal), voen, telefon, unvan, aktiv, qeyd
// Bütün yazılar ümumi api.php ilə gedir (hüquq + log orada); burada yalnız yoxlama və təmizləmə.
// Mal hərəkəti, qalıq, maya — 2-ci mərhələdən. Silmə qadağası (sənəddə istifadə) da onda əlavə olunur (inv_delete_denied).

const INV_COLS = ['goods' => 1, 'warehouses' => 1, 'suppliers' => 1];
const INV_WH_TYPES = ['esas' => 'Əsas anbar', 'satici' => 'Satıcı anbarı'];
const INV_CAT_TYPE = 'goods-category';   // köməkçi məlumatın sistem tipi (lookups.php → lk_system_types)
const INV_DEFAULT_UNIT = 'ədəd';

function inv_clean($s, $max = 0) {
    $s = trim(preg_replace('/\s+/u', ' ', (string) $s));
    return $max > 0 ? mb_substr($s, 0, $max) : $s;
}
function inv_flag($v, $default) {
    if ($v === null || $v === '') return $default;
    return ((int) $v || $v === true || $v === 'true') ? 1 : 0;
}

// «Mal kateqoriyaları» tipinin id-si (yoxdursa sistem tipləri yaradılır)
function inv_category_type_id($pdo) {
    $st = $pdo->prepare("SELECT id FROM lookup_types WHERE kod = ?");
    $st->execute([INV_CAT_TYPE]);
    $id = $st->fetchColumn();
    if (!$id) { lookup_seed($pdo); $st->execute([INV_CAT_TYPE]); $id = $st->fetchColumn(); }
    return $id ? (string) $id : '';
}

// Eyni cədvəldə ad/kod təkrarı (I/İ/ı/i və boşluqlar fərq etmir). $selfId — redaktə olunan sətir.
function inv_dup($pdo, $col, $field, $value, $selfId) {
    if ($value === '') return false;
    $st = $pdo->query("SELECT id, `$field` AS v FROM `$col`");
    foreach ($st->fetchAll() as $r) {
        if ((string) $r['id'] !== $selfId && lk_norm($r['v']) === lk_norm($value)) return true;
    }
    return false;
}

// Yazmadan əvvəl yoxlama. [xəta | '', təmiz body]. $old — redaktədə mövcud sətir (row_out), əlavədə null.
function inv_prepare($pdo, $col, $body, $old) {
    $v = is_array($old) ? $old : [];
    foreach ($body as $k => $x) { $v[$k] = $x; }
    $selfId = is_array($old) ? (string) $old['id'] : '';
    $ad = inv_clean($v['ad'] ?? '');
    if ($ad === '') return ['Adı daxil edin.', $body];
    if (mb_strlen($ad) > 150) return ['Ad çox uzundur (maksimum 150 simvol).', $body];
    $kod = inv_clean($v['kod'] ?? '');
    if (mb_strlen($kod) > 50) return ['Kod çox uzundur (maksimum 50 simvol).', $body];
    if (inv_dup($pdo, $col, 'kod', $kod, $selfId)) return ['Bu kod artıq istifadə olunur.', $body];
    $out = ['kod' => $kod, 'ad' => $ad, 'aktiv' => inv_flag($v['aktiv'] ?? null, 1), 'qeyd' => (string) ($v['qeyd'] ?? '')];

    if ($col === 'goods') {
        // Mal adı təkrarı QADAĞAN DEYİL (1C-də eyni adlı fərqli mallar var) — kodla ayrılır
        $kat = (string) ($v['kateqoriyaId'] ?? '');
        if ($kat !== '') {
            $st = $pdo->prepare("SELECT 1 FROM lookup_values WHERE id = ? AND typeId = ?");
            $st->execute([$kat, inv_category_type_id($pdo)]);
            if (!$st->fetchColumn()) return ['Kateqoriya tapılmadı.', $body];
        }
        $vahid = inv_clean($v['vahid'] ?? '', 20);
        $q = $v['satisQiymeti'] ?? '';
        $q = str_replace([' ', ','], ['', '.'], (string) $q);
        if ($q !== '' && (!is_numeric($q) || (float) $q < 0)) return ['Satış qiyməti düzgün deyil.', $body];
        $barkod = inv_clean($v['barkod'] ?? '', 64);
        if (is_array($old) && inv_flag($v['xidmet'] ?? null, 0) && !(int) $old['xidmet'] && stock_usage($pdo, 'goods', $selfId) > 0) {
            return ['Anbar sənədində istifadə olunan mal xidmət ola bilməz.', $body];
        }
        return ['', $out + ['kateqoriyaId' => $kat !== '' ? $kat : null, 'vahid' => $vahid !== '' ? $vahid : INV_DEFAULT_UNIT,
            'satisQiymeti' => $q === '' ? null : round((float) $q, 2), 'barkod' => $barkod,
            'imeiVar' => inv_flag($v['imeiVar'] ?? null, 0), 'xidmet' => inv_flag($v['xidmet'] ?? null, 0)]];
    }

    if (inv_dup($pdo, $col, 'ad', $ad, $selfId)) return [($col === 'warehouses' ? 'Bu adda anbar' : 'Bu adda təchizatçı') . ' artıq var.', $body];
    $unvan = inv_clean($v['unvan'] ?? '', 190);

    if ($col === 'warehouses') {
        $nov = (string) ($v['nov'] ?? '');
        if (!isset(INV_WH_TYPES[$nov])) return ['Anbarın növünü seçin.', $body];
        $sp = $nov === 'satici' ? (string) ($v['salespersonId'] ?? '') : '';
        if ($nov === 'satici') {
            if ($sp === '') return ['Satıcı anbarı üçün satıcını seçin.', $body];
            $st = $pdo->prepare("SELECT 1 FROM salespeople WHERE id = ?");
            $st->execute([$sp]);
            if (!$st->fetchColumn()) return ['Satıcı tapılmadı.', $body];
            if ($out['aktiv']) {
                $st = $pdo->prepare("SELECT ad FROM warehouses WHERE salespersonId = ? AND nov = 'satici' AND aktiv = 1 AND id <> ?");
                $st->execute([$sp, $selfId]);
                $other = $st->fetchColumn();
                if ($other !== false) return ['Bu satıcının artıq aktiv anbarı var: «' . $other . '». Bir satıcının bir aktiv anbarı olur.', $body];
            }
        }
        return ['', $out + ['nov' => $nov, 'salespersonId' => $sp !== '' ? $sp : null, 'unvan' => $unvan, 'mesulSexs' => inv_clean($v['mesulSexs'] ?? '', 150)]];
    }

    // suppliers
    $voen = inv_clean($v['voen'] ?? '', 20);
    if ($voen !== '' && !preg_match('/^\d{10}$/', $voen)) return ['VÖEN 10 rəqəm olmalıdır.', $body];
    return ['', $out + ['voen' => $voen, 'telefon' => inv_clean($v['telefon'] ?? '', 60), 'unvan' => $unvan]];
}

// Silmə qadağası (boş sətir = olar). 1-ci mərhələdə sənəd yoxdur; 2-ci mərhələdə mal hərəkəti olan sətir silinmir (passiv edilir).
function inv_delete_denied($pdo, $col, $id) {
    $n = stock_usage($pdo, $col, $id);
    return $n > 0 ? 'Bu qeyd ' . $n . ' anbar sənədində istifadə olunur — silmək olmaz, «Aktiv» işarəsini götürün.' : '';
}

// Başqa kitabçalardan istinad: satıcının anbarı varsa satıcı silinmir; kateqoriyası mallarda istifadə olunan dəyər silinmir
function inv_salesperson_delete_denied($pdo, $id) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM warehouses WHERE salespersonId = ?");
    $st->execute([(string) $id]);
    return (int) $st->fetchColumn() > 0 ? 'Bu satıcının anbarı var — satıcı silinmir (işdən çıxma tarixi yazın, anbarı passiv edin).' : '';
}
function inv_lookup_usage($pdo, $valueId) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM goods WHERE kateqoriyaId = ?");
    $st->execute([(string) $valueId]);
    return (int) $st->fetchColumn();
}

function inv_unit_from_1c($u) {
    $u = inv_clean($u, 20);
    $m = ['шт' => 'ədəd', 'шт.' => 'ədəd', 'кг' => 'kq', 'м' => 'm', 'л' => 'l', 'компл' => 'dəst', 'компл.' => 'dəst', 'упак' => 'qutu', 'уп' => 'qutu'];
    $k = mb_strtolower($u);
    return $m[$k] ?? $u;
}
