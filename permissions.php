<?php
require_once __DIR__ . '/security.php';   // təhlükəsizlik köməkçiləri (QAYDALAR 57)
// Səlahiyyətlər (ekran üzrə Baxış/Dəyişiklik/Silmə) və müqavilə ƏHATƏSİ (hansı satıcı/təhsilatçı/kuratorun
// müqavilələrini görür). Bu fayl yalnız sabit və funksiya elan edir; db.php tərəfindən yüklənir.
//
// QAYDALAR (QAYDALAR.md-də də var):
//  * Hər şey SERVERDƏ tətbiq olunur. Brauzerdə düyməni gizlətmək təhlükəsizlik deyil, yalnız rahatlıqdır.
//  * Müqavilə, ödəniş, müştəri məlumatı YALNIZ bu fayldakı əhatə şərtindən (authz_contract_scope) keçərək oxunur.
//    Yeni hesabat/ekran üçün ayrıca, süzgəcsiz SQL yazmayın.
//  * Yeni ekran/hesabat əlavə edəndə perm_screens() və perm_screen_needs()-də elan edin.

// Struktur dəyişəndə artırın — db.php strukturu yenidən yoxlasın
const SCOPE_SCHEMA_VERSION = 'scope-v9';   // v9: anbar reyestri indeksləri
// köhnə: 'scope-v8';   // v8: warehouses.salespersonId indeksi, «Mal kateqoriyaları» sistem tipi
// köhnə: 'scope-v7';   // v7: contracts.fieldSaleId, customers.fieldSaleId (sahə satışından yaranma)   // v6: contract_calls indeksləri   // v2: payments.odemeTarixi indeksi; v4: contracts.statusId, lookup_values.typeId indeksləri
const USERS_SCHEMA_VERSION = 'users-v5';   // v5: users.sessVer (şifrə dəyişəndə köhnə sessiyalar bitir)
// köhnə:    // v3: users.collectorId (istifadəçi ↔ təhsilatçı bağlantısı); v4: users.salespersonId (mobil satış)

/* ---------- reyestr ---------- */

function perm_screens() {
    return [
        'dashboard' => 'İdarə paneli',
        'salespeople' => 'Satıcılar',
        'collectors' => 'Təhsilatçılar',
        'curators' => 'Kuratorlar',
        'lookups' => 'Köməkçi məlumatlar',
        'company-debts' => 'Şirkətin borcları',
        'goods' => 'Anbar: Mallar',
        'warehouses' => 'Anbar: Anbarlar',
        'suppliers' => 'Anbar: Təchizatçılar',
        'stock-docs' => 'Anbar: Sənədlər',
        'report-stock' => 'Hesabat: Anbar qalıqları',
        'report-stock-moves' => 'Hesabat: Mal hərəkəti',
        'customers' => 'Müştərilər',
        'contracts' => 'Müqavilələr',
        'payments' => 'Ödənişlər',
        'collector-mobile' => 'Təhsilat (mobil)',
        'sales-mobile' => 'Satış (mobil)',
        'field-sales-review' => 'Sahə satışlarının yoxlanması',
        'reassign-collector' => 'Təhsilatçı dəyişikliyi',
        'reassign-curator' => 'Kurator dəyişikliyi',
        'debt-inquiry' => 'Müştəri borc sorğusu',
        'calls' => 'Zənglər',
        'report-overdue' => 'Hesabat: Gecikmiş müqavilələr',
        'report-collections' => 'Hesabat: Təhsilat hesabatı',
        'report-contracts' => 'Hesabat: Müqavilə axtarışı',
        'report-debtor-sales' => 'Hesabat: Borclu müştərilərə satışlar',
        'report-monthly-plan' => 'Hesabat: Cari ay təhsilat planı',
        'report-debt-payments' => 'Hesabat: Borc ödənişləri',
        'report-calls' => 'Hesabat: Zənglər',
        'report-closing' => 'Hesabat: Bağlanan müqavilələr',
        'report-discounts' => 'Hesabat: Endirimlər',
        'report-collector-plan' => 'Hesabat: Təhsilatçılar üzrə plan',
        'report-risky-nofin' => 'Hesabat: FİN-siz riskli müştərilər',
        'report-period-summary' => 'Hesabat: Ayın yekunu',
        'report-daily-payments' => 'Hesabat: Gündəlik / aylıq ödənişlər',
        'sales-import' => 'Aylıq satış idxalı',
        'periods' => 'Hesabat ayları (ayın bağlanması)',
        'sms-templates' => 'SMS şablonları',
        'sms-bans' => 'SMS qadağaları',
        'report-sms' => 'Hesabat: SMS-lər',
        'sms-bulk' => 'Toplu SMS',
    ];
}

// Ayrıca hüquqlar (ekran səviyyəsindən asılı olmayan)
function perm_extras() {
    return [
        'goods-return' => 'Mal qaytarılması',
        'court-notes' => 'Məhkəmə qeydi',
        'export' => 'Excelə export',
        'payment-edit' => 'Ödənişi dəyişmək',
        'payment-delete' => 'Ödənişi silmək',
        'contract-status' => 'Müqavilə statusunu dəyişmək',
        'discount' => 'Endirim / borcun silinməsi',
        'sms-resend' => 'Uğursuz SMS-i yenidən göndərmək',
        'period-write' => 'Bağlanmış aya yazmaq (yeni ödəniş, satış idxalı)',
        'fs-block-approve' => 'Bloklu mobil satışı təsdiq (istisna)',
        'stock-unpost' => 'Anbar sənədinin təsdiqini ləğv etmək',
    ];
}

function perm_level_labels() {
    return [0 => 'Yoxdur', 1 => 'Baxış', 2 => 'Dəyişiklik', 3 => 'Silmə'];
}

// Hər ekranın ehtiyac duyduğu məlumat: kolleksiya => sahə dəsti ('full' tam, 'ref_addr' ad+əlaqə+ünvan, 'ref' ad+əlaqə)
// və yığcam sorğular: @sums (ödəniş cəmləri), @last (son ödəniş tarixi), @month (aylıq cəm), @cpay (müqavilə üzrə ödənişlər).
// "Ekrana baxış" hüququ olmayan istifadəçi başqa ekran üçün lazım olan sahələri YALNIZ yığcam şəkildə (ad kimi) alır.
function perm_screen_needs() {
    return [
        'dashboard' => ['@month' => 1],   // kartlar report-api.php?report=dashboard-dan (QAYDALAR 60); @month — köhnə agg=month|ret uyğunluğu üçün
        'salespeople' => ['salespeople' => 'full'],
        'collectors' => ['collectors' => 'full'],
        'curators' => ['curators' => 'full'],
        // «Təhsilatçı hesabatları» ekranı LƏĞV EDİLİB (QAYDALAR 54): ekran açarı yoxdur — collector_reports cədvəli bazada qalır,
        // adi istifadəçi oxuya/yaza bilməz (yalnız admin, API ilə); köhnə saxlanmış 'collector-reports' hüququ nəzərə alınmır.
        // Köməkçi məlumatlar (tiplər və dəyərlər) — müqaviləyə bağlı deyil, əhatə yoxdur
        'lookups' => ['lookup_types' => 'full', 'lookup_values' => 'full'],
        // Şirkətin borcları — müqaviləyə bağlı deyil, əhatə yoxdur
        'company-debts' => ['company_debts' => 'full', 'company_debt_ops' => 'full'],
        // Anbar kitabçaları (QAYDALAR 65) — müqaviləyə bağlı deyil, əhatə yoxdur. Mal kartında kateqoriya siyahısı, anbarda satıcı adları
        'goods' => ['goods' => 'full', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        'warehouses' => ['warehouses' => 'full', 'salespeople' => 'ref'],
        'suppliers' => ['suppliers' => 'full'],
        // Anbar sənədləri və hesabatlar (QAYDALAR 66): sənəd/qalıq stock-api.php və report-api.php-dən; burada yalnız seçim siyahıları
        'stock-docs' => ['goods' => 'ref', 'warehouses' => 'ref', 'suppliers' => 'ref'],
        'report-stock' => ['warehouses' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        'report-stock-moves' => ['warehouses' => 'ref', 'goods' => 'ref'],
        'customers' => ['customers' => 'full'],
        'contracts' => ['contracts' => 'full', 'customers' => 'ref', 'salespeople' => 'ref', 'collectors' => 'ref', 'curators' => 'ref', '@sums' => 1, '@cpay' => 1, 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        'payments' => ['contracts' => 'ref', 'customers' => 'ref', 'collectors' => 'ref', 'payments' => 'full', '@sums' => 1, '@cpay' => 1, 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        // Mobil təhsilat ekranı öz yığcam API-si ilə işləyir (mobile-api.php) — ümumi siyahılara ehtiyac yoxdur
        'collector-mobile' => [],
        // Mobil satış ekranı (satis.php) öz API-si ilə işləyir (satis-api.php); Baxış = ekran, Dəyişiklik = satışı yazmaq
        'sales-mobile' => [],
        // Sahə satışlarının yoxlanması: öz API-si (field-sales-api.php; əhatə — satıcı); filtr üçün yalnız satıcı adları
        'field-sales-review' => ['salespeople' => 'ref'],
        'reassign-collector' => ['contracts' => 'ref', 'customers' => 'ref', 'collectors' => 'ref', '@sums' => 1, 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        'reassign-curator' => ['contracts' => 'ref', 'customers' => 'ref', 'curators' => 'ref', '@sums' => 1, 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        'debt-inquiry' => ['customers' => 'ref_addr', 'contracts' => 'ref', 'collectors' => 'ref', '@sums' => 1, 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        // Zənglər: siyahılar və kart calls-api.php-dən (əhatə serverdə); burada yalnız filtr/forma siyahıları
        'calls' => ['collectors' => 'ref', 'curators' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        'report-overdue' => ['contracts' => 'ref', 'customers' => 'ref', 'salespeople' => 'ref', 'collectors' => 'ref', 'curators' => 'ref', '@sums' => 1, '@last' => 1, 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        // Təhsilat hesabatının sətirləri report-api.php-dən gəlir (müqavilə №, müştəri adı — yığcam); burada yalnız təhsilatçı siyahısı
        'report-collections' => ['collectors' => 'ref', 'salespeople' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],   // satıcılar — ilkin ödəniş tabları
        // Müqavilə axtarışının sətirləri report-api.php-dən gəlir; burada yalnız filtr siyahıları (adlar)
        'report-contracts' => ['salespeople' => 'ref', 'collectors' => 'ref', 'curators' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        // Borclu müştərilərə satışlar: sətirlər report-api.php-dən; burada yalnız filtr siyahıları
        'report-debtor-sales' => ['salespeople' => 'ref', 'collectors' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        // Cari ay təhsilat planı: sətirlər report-api.php-dən; burada yalnız təhsilatçı siyahısı
        'report-monthly-plan' => ['collectors' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        // Borc ödənişləri (şirkətin borcları): sətirlər report-api.php-dən; burada yalnız borc yerləri (filtr siyahısı)
        'report-debt-payments' => ['company_debts' => 'ref'],
        'report-calls' => ['lookup_types' => 'ref', 'lookup_values' => 'ref'],
        // Bağlanan müqavilələr: sətirlər report-api.php-dən; burada yalnız filtr siyahıları
        'report-closing' => ['salespeople' => 'ref', 'collectors' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        // Endirimlər: sətirlər report-api.php-dən; burada yalnız ad/status siyahıları
        'report-discounts' => ['collectors' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        // Təhsilatçılar üzrə plan: sətirlər report-api.php-dən (təhsilatçı id + cəmlər); burada yalnız adlar
        'report-collector-plan' => ['collectors' => 'ref'],
        // FİN-siz riskli müştərilər: sətirlər report-api.php-dən (əhatə serverdə); burada yalnız təhsilatçı adları (QAYDALAR 59)
        'report-risky-nofin' => ['collectors' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
        'report-period-summary' => [],   // hamısı report-api.php?report=period-summary-dən (adlar serverdən, əhatə serverdə) — QAYDALAR 61
        'report-daily-payments' => ['collectors' => 'ref'],   // filtrdə təhsilatçı siyahısı; cədvəl report-api-dan (QAYDALAR 63)
        // Aylıq satış idxalı: ayrıca səhifə (sales-import.php + sales-import-api.php) öz API-si ilə işləyir — ümumi siyahılara ehtiyac yoxdur.
        // Baxış = faylı yoxlamaq; Dəyişiklik = idxal etmək (api.php-dən keçmir: yazma və log sales-import-api.php-dədir)
        'sales-import' => [],
        // Hesabat ayları: öz API-si (periods-api.php); Baxış = siyahı və yekun, Dəyişiklik = ayı bağlamaq; yenidən açmaq — yalnız admin
        'periods' => [],
        // SMS: öz API-si (sms-api.php, report-api.php?report=sms); qadağa ekranında müştəri/təhsilatçı seçimi üçün yalnız adlar
        'sms-templates' => [],
        'sms-bans' => ['customers' => 'ref', 'collectors' => 'ref'],
        'report-sms' => ['collectors' => 'ref'],
        // Toplu SMS: namizədlər sms-bulk-api.php-dən (əhatə serverdə); filtr siyahıları üçün yalnız adlar
        'sms-bulk' => ['collectors' => 'ref', 'salespeople' => 'ref', 'curators' => 'ref', 'lookup_types' => 'ref', 'lookup_values' => 'ref'],
    ];
}

// Sinxronlaşdırma zamanı silinməməli olan, $SCHEMA-da olmayan (serverin özünün yazdığı) sütunlar
function perm_protected_columns($table) {
    if ($table === 'contracts') return ['currentCollectorId', 'currentCuratorId', 'fieldSaleId'];
    if ($table === 'customers') return ['createdBy', 'fieldSaleId'];
    return [];
}

function perm_full_permissions() {
    $screens = [];
    foreach (perm_screens() as $k => $_) { $screens[$k] = 3; }
    $extras = [];
    foreach (perm_extras() as $k => $_) { $extras[$k] = true; }
    return ['screens' => $screens, 'extras' => $extras];
}

/* ---------- daxil olan məlumatın təmizlənməsi ---------- */

function perm_clean_ids($v) {
    $out = [];
    if (is_array($v)) {
        foreach ($v as $x) {
            if (is_string($x) && preg_match('/^[0-9a-fA-F-]{36}$/', $x)) { $out[$x] = true; }
        }
    }
    return array_keys($out);
}

function perm_normalize_screens($in) {
    $out = [];
    foreach (perm_screens() as $k => $_) {
        $lv = (is_array($in) && isset($in[$k])) ? (int) $in[$k] : 0;
        $out[$k] = max(0, min(3, $lv));
    }
    return $out;
}

function perm_normalize_extras($in) {
    $out = [];
    foreach (perm_extras() as $k => $_) {
        $out[$k] = (is_array($in) && !empty($in[$k]));
    }
    return $out;
}

// Yalnız dəqiq 'all' məhdudiyyətsizdir; başqa hər şey 'selected' (təhlükəsiz tərəf)
function perm_normalize_scope($in) {
    $in = is_array($in) ? $in : [];
    return [
        'mode' => (($in['mode'] ?? '') === 'all') ? 'all' : 'selected',
        'salespeople' => perm_clean_ids($in['salespeople'] ?? []),
        'collectors' => perm_clean_ids($in['collectors'] ?? []),
        'curators' => perm_clean_ids($in['curators'] ?? []),
    ];
}

/* ---------- istifadəçi konteksti ---------- */

// $sessionUser: sessiyadakı {id, username}; $row: users cədvəlindən (role, permissions, scope, username)
// Rol və hüquqlar HƏR sorğuda bazadan oxunur — admin dəyişiklik edən kimi qüvvəyə minir.
function authz_build_ctx($sessionUser, $row) {
    $role = (($row['role'] ?? '') === 'admin') ? 'admin' : 'user';
    $perm = json_decode((string) ($row['permissions'] ?? ''), true);
    if (!is_array($perm)) { $perm = []; }
    $scope = perm_normalize_scope(json_decode((string) ($row['scope'] ?? ''), true));

    $screens = [];
    foreach (perm_screens() as $k => $_) {
        $lv = ($role === 'admin') ? 3 : (int) ($perm['screens'][$k] ?? 0);
        $screens[$k] = max(0, min(3, $lv));
    }
    $extras = [];
    foreach (perm_extras() as $k => $_) {
        $extras[$k] = ($role === 'admin') ? true : !empty($perm['extras'][$k]);
    }
    // Təhsilatçıya bağlı istifadəçi (mobil təhsilat): əhatə MƏCBURİDİR — yalnız hazırkı təhsilatçısı özü olan müqavilələr
    // (Səlahiyyətlər ekranındakı əhatə seçimi nəzərə alınmır). Admin bağlana bilməz.
    $collectorId = null;
    $cRaw = (string) ($row['collectorId'] ?? '');
    if ($role !== 'admin' && preg_match('/^[0-9a-fA-F-]{36}$/', $cRaw)) {
        $collectorId = $cRaw;
        $scope = ['mode' => 'selected', 'salespeople' => [], 'collectors' => [$collectorId], 'curators' => []];
    }
    // Satıcıya bağlı istifadəçi (mobil satış): satışlar bu satıcının adına yazılır, sahə satışlarından yalnız öz satışlarını görür.
    // Yalnız satıcıya bağlıdırsa müqavilə əhatəsi MƏCBURİDİR — satıcısı özü olan müqavilələr. Eyni istifadəçi həm təhsilatçıya,
    // həm satıcıya bağlana bilər: onda müqavilə əhatəsi TƏHSİLATÇI qaydasıdır (mobil təhsilatın qaydaları dəyişmir).
    $salespersonId = null;
    $sRaw = (string) ($row['salespersonId'] ?? '');
    if ($role !== 'admin' && preg_match('/^[0-9a-fA-F-]{36}$/', $sRaw)) {
        $salespersonId = $sRaw;
        if ($collectorId === null) $scope = ['mode' => 'selected', 'salespeople' => [$salespersonId], 'collectors' => [], 'curators' => []];
    }
    // İşdən çıxmış təhsilatçı/satıcıya bağlı istifadəçi: mobil ekranlar bağlanır (QAYDALAR 55); əhatə məcburi qalır
    $linkedLeft = ($collectorId !== null || $salespersonId !== null) ? person_linked_left($collectorId, $salespersonId) : [];
    if (isset($linkedLeft['collector'])) $screens['collector-mobile'] = 0;
    if (isset($linkedLeft['salesperson'])) $screens['sales-mobile'] = 0;
    return [
        'id' => $sessionUser['id'] ?? ($row['id'] ?? null),
        'username' => $row['username'] ?? ($sessionUser['username'] ?? ''),
        'role' => $role,
        'screens' => $screens,
        'extras' => $extras,
        'scopeMode' => ($role === 'admin') ? 'all' : $scope['mode'],
        'scope' => ['salespeople' => $scope['salespeople'], 'collectors' => $scope['collectors'], 'curators' => $scope['curators']],
        'collectorId' => $collectorId,
        'salespersonId' => $salespersonId,
        'linkedLeft' => $linkedLeft,
    ];
}

function authz_is_admin($ctx) {
    return is_array($ctx) && (($ctx['role'] ?? '') === 'admin');
}

function authz_can($ctx, $screen, $level) {
    if (authz_is_admin($ctx)) return true;
    return is_array($ctx) && ((int) ($ctx['screens'][$screen] ?? 0)) >= $level;
}

function authz_extra($ctx, $key) {
    if (authz_is_admin($ctx)) return true;
    return is_array($ctx) && !empty($ctx['extras'][$key]);
}

// Müqavilə əhatəsi məhdudlaşdırılıb?
function authz_scoped($ctx) {
    if (!is_array($ctx)) return true;            // naməlum kontekst: qapalı davran (məhdud sayılır)
    if (authz_is_admin($ctx)) return false;
    return (($ctx['scopeMode'] ?? 'selected') !== 'all');
}

/* ---------- oxuma qaydaları ---------- */

// Kolleksiya üçün oxuma səviyyəsi: 'full' | 'ref_addr' | 'ref' | null (icazə yoxdur)
function authz_read_tier($ctx, $col) {
    if (authz_is_admin($ctx)) return 'full';
    $rank = ['ref' => 1, 'ref_addr' => 2, 'full' => 3];
    $best = 0;
    $bestName = null;
    foreach (perm_screen_needs() as $screen => $cols) {
        if (!authz_can($ctx, $screen, 1)) continue;
        if (!isset($cols[$col])) continue;
        $r = $rank[$cols[$col]] ?? 0;
        if ($r > $best) { $best = $r; $bestName = $cols[$col]; }
    }
    return $bestName;
}

// Yığcam sorğu bayrağı ('@sums', '@last', '@month', '@cpay') üçün icazə
function authz_has_flag($ctx, $flag) {
    if (authz_is_admin($ctx)) return true;
    foreach (perm_screen_needs() as $screen => $cols) {
        if (isset($cols[$flag]) && authz_can($ctx, $screen, 1)) return true;
    }
    return false;
}

function perm_ref_fields($col, $schema) {
    if ($col === 'customers') return ['kod', 'soyad', 'ad', 'ataAdi', 'finKod', 'elaqeNomre1', 'elaqeNomre2'];
    if (in_array($col, ['salespeople', 'collectors', 'curators'], true)) {
        return ['kod', 'soyad', 'ad', 'ataAdi', 'elaqeNomre1', 'elaqeNomre2'];
    }
    if ($col === 'contracts') {
        $out = [];
        foreach ($schema as $def) {
            if (!in_array($def[0], ['qeyd', 'mehkemeQeydleri'], true)) { $out[] = $def[0]; }
        }
        return $out;
    }
    return null;   // başqa kolleksiyalarda yığcam dəst yoxdur
}

// Sətri sahə dəstinə uyğun kəsir. Yalnız 'full' tam sətir qaytarır; qalan hər şey (naməlum daxil) yığcamdır.
function authz_project($row, $col, $tier, $schema) {
    if ($tier === 'full') return $row;
    $fields = perm_ref_fields($col, $schema);
    if ($fields === null) return $row;
    if ($tier === 'ref_addr' && $col === 'customers') {
        $fields = array_merge($fields, ['qeydiyyatUnvani', 'faktikiUnvan']);
    }
    $out = ['id' => $row['id'], 'createdAt' => $row['createdAt']];
    foreach ($fields as $f) {
        if (array_key_exists($f, $row)) { $out[$f] = $row[$f]; }
    }
    return $out;
}

/* ---------- əhatə (hansı müqavilələr görünür) ---------- */

// "Görünən müqavilələr" SQL şərti. $alias — contracts cədvəlinin ləqəbi; $prefix — parametr adlarının
// önşəkili (eyni sorğuda bir neçə dəfə istifadə olunsa fərqli olmalıdır).
// Qaytarır [sql, params]. Məhdudiyyətsiz istifadəçi üçün ['1=1', []].
// Müqavilə seçilmiş satıcılardan, ya təhsilatçılardan, ya da kuratorlardan birinə aiddirsə görünür (OR).
function authz_contract_scope($ctx, $alias, $prefix) {
    if (!authz_scoped($ctx)) return ['1=1', []];
    $map = ['salespeople' => 'salespersonId', 'collectors' => 'currentCollectorId', 'curators' => 'currentCuratorId'];
    $parts = [];
    $params = [];
    $n = 0;
    foreach ($map as $key => $colName) {
        $ids = $ctx['scope'][$key] ?? [];
        if (!$ids) continue;
        $ph = [];
        foreach ($ids as $id) {
            $n++;
            $name = ':' . $prefix . $n;
            $ph[] = $name;
            $params[$name] = $id;
        }
        $parts[] = $alias . '.' . $colName . ' IN (' . implode(',', $ph) . ')';
    }
    if (!$parts) return ['0=1', []];   // heç nə seçilməyibsə — heç nə görünmür
    return ['(' . implode(' OR ', $parts) . ')', $params];
}

// Sahə satışları (field_sales) əhatəsi: satıcıya bağlı istifadəçi — yalnız öz satıcısının satışları; məhdudiyyətsiz — hamısı;
// əks halda yalnız əhatədəki SATICILARIN satışları (sahə satışında təhsilatçı/kurator hələ yoxdur). $alias — field_sales ləqəbi.
function authz_field_sale_scope($ctx, $alias, $prefix) {
    if (!empty($ctx['salespersonId'])) return [$alias . '.salespersonId = :' . $prefix . 'me', [':' . $prefix . 'me' => $ctx['salespersonId']]];
    if (!authz_scoped($ctx)) return ['1=1', []];
    $ids = $ctx['scope']['salespeople'] ?? [];
    if (!$ids) return ['0=1', []];
    $ph = []; $params = [];
    foreach (array_values($ids) as $i => $id) { $ph[] = ':' . $prefix . $i; $params[':' . $prefix . $i] = $id; }
    return [$alias . '.salespersonId IN (' . implode(',', $ph) . ')', $params];
}

function authz_contract_visible($pdo, $ctx, $contractId) {
    if (!authz_scoped($ctx)) return true;
    [$sql, $params] = authz_contract_scope($ctx, 'c', 'sv');
    $st = $pdo->prepare("SELECT 1 FROM contracts c WHERE c.id = :cid AND $sql");
    $params[':cid'] = (string) $contractId;
    $st->execute($params);
    return (bool) $st->fetchColumn();
}

// Ödənişlər üçün "kim topladı" əhatəsi (HƏLƏLİK YALNIZ Təhsilat hesabatında): ödəniş görünür, əgər
//   müqavilə istifadəçinin əhatəsindədirsə  VƏ YA  ödənişin öz təhsilatçısı (payments.collectorId) onun əhatəsindədirsə.
// Beləliklə müqavilə sonradan başqa təhsilatçıya keçsə də, təhsilatçının əvvəl topladığı ödənişlər onun əhatəsində qalır.
// $pAlias — payments cədvəlinin ləqəbi. Qaytarır [sql, params]; məhdudiyyətsiz istifadəçi üçün ['1=1', []].
function authz_payment_collector_scope($ctx, $pAlias, $prefix) {
    if (!authz_scoped($ctx)) return ['1=1', []];
    // Təhsilatçıya bağlı istifadəçi: YALNIZ özünün topladığı ödənişlər (müqavilə əhatəsi buraya qatılmır)
    if (!empty($ctx['collectorId'])) return ["$pAlias.collectorId = :{$prefix}me", [':' . $prefix . 'me' => $ctx['collectorId']]];
    [$cSql, $params] = authz_contract_scope($ctx, 'c', $prefix . 'c');
    $parts = [];
    if ($cSql !== '0=1') { $parts[] = "$pAlias.contractId IN (SELECT c.id FROM contracts c WHERE $cSql)"; }
    $ids = $ctx['scope']['collectors'] ?? [];
    if ($ids) {
        $ph = [];
        $n = 0;
        foreach ($ids as $id) {
            $n++;
            $name = ':' . $prefix . 'p' . $n;
            $ph[] = $name;
            $params[$name] = $id;
        }
        $parts[] = "$pAlias.collectorId IN (" . implode(',', $ph) . ")";
    }
    if (!$parts) return ['0=1', []];
    return ['(' . implode(' OR ', $parts) . ')', $params];
}

function authz_customer_visible($pdo, $ctx, $customerId) {
    if (!authz_scoped($ctx)) return true;
    [$sql, $params] = authz_contract_scope($ctx, 'c', 'sv');
    $st = $pdo->prepare("SELECT 1 FROM customers WHERE id = :cid AND (
        EXISTS (SELECT 1 FROM contracts c WHERE c.customerId = customers.id AND $sql) OR customers.createdBy = :uid)");
    $params[':cid'] = (string) $customerId;
    $params[':uid'] = (string) ($ctx['id'] ?? '');
    $st->execute($params);
    return (bool) $st->fetchColumn();
}

function authz_customer_has_contracts($pdo, $customerId) {
    $st = $pdo->prepare("SELECT 1 FROM contracts WHERE customerId = :cid LIMIT 1");
    $st->execute([':cid' => (string) $customerId]);
    return (bool) $st->fetchColumn();
}

/* ---------- yazma qaydaları ---------- */

// Əməliyyat üçün tələb olunan hüquqlar (DB-yə baxmadan, yalnız kolleksiya/metod/sahələrə görə)
function authz_write_needs($col, $method, $body) {
    $lvl = ($method === 'DELETE') ? 3 : 2;
    $needs = [];
    if ($col === 'contracts') {
        if ($method !== 'PUT') {
            $needs[] = ['screen' => 'contracts', 'level' => $lvl];
            return $needs;
        }
        $fields = is_array($body) ? array_keys($body) : [];
        $special = ['tehsilatciTeyinatlari', 'kuratorTeyinatlari', 'mehkemeQeydleri', 'statusId'];
        if (array_diff($fields, $special) || !$fields) { $needs[] = ['screen' => 'contracts', 'level' => 2]; }
        if (in_array('tehsilatciTeyinatlari', $fields, true)) { $needs[] = ['screen' => 'reassign-collector', 'level' => 2]; }
        if (in_array('kuratorTeyinatlari', $fields, true)) { $needs[] = ['screen' => 'reassign-curator', 'level' => 2]; }
        if (in_array('mehkemeQeydleri', $fields, true)) { $needs[] = ['extra' => 'court-notes']; }
        if (in_array('statusId', $fields, true)) { $needs[] = ['extra' => 'contract-status']; }   // api.php dəyişməyən statusId-ni əvvəlcədən çıxarır
        return $needs;
    }
    if ($col === 'payments') {
        // Qəbul: Ödənişlər → Dəyişiklik. Mövcud ödənişi dəyişmək / silmək: ekrana baxış + ayrıca hüquq
        // ("Ödənişi dəyişmək" / "Ödənişi silmək"); ödəniş qəbul edən hər kəs avtomatik redaktə/silmə hüququ almır.
        // Qəbul: Ödənişlər → Dəyişiklik VƏ YA Təhsilat (mobil) → Dəyişiklik
        // Endirim (borcun bir hissəsinin / qalanının silinməsi — pul deyil): Ödənişlər → Baxış + «Endirim / borcun silinməsi»
        if ($method === 'POST' && is_array($body) && (($body['emeliyyatNovu'] ?? '') === 'Endirim')) { $needs[] = ['screen' => 'payments', 'level' => 1]; $needs[] = ['extra' => 'discount']; return $needs; }
        if ($method === 'POST') { $needs[] = ['any' => [['screen' => 'payments', 'level' => 2], ['screen' => 'collector-mobile', 'level' => 2]]]; }
        elseif ($method === 'PUT') { $needs[] = ['screen' => 'payments', 'level' => 1]; $needs[] = ['extra' => 'payment-edit']; }
        else { $needs[] = ['screen' => 'payments', 'level' => 1]; $needs[] = ['extra' => 'payment-delete']; }
        if ($method !== 'DELETE' && is_array($body) && (($body['emeliyyatNovu'] ?? '') === 'Geri qaytarma')) {
            $needs[] = ['extra' => 'goods-return'];
        }
        return $needs;
    }
    if ($col === 'collector_reports') { $needs[] = ['screen' => 'collector-reports', 'level' => $lvl]; return $needs; }   // ekran ləğv edilib — yalnız admin (QAYDALAR 54)
    if ($col === 'lookup_types' || $col === 'lookup_values') { $needs[] = ['screen' => 'lookups', 'level' => $lvl]; return $needs; }
    if ($col === 'company_debts' || $col === 'company_debt_ops') { $needs[] = ['screen' => 'company-debts', 'level' => $lvl]; return $needs; }
    if ($col === 'contract_calls') { $needs[] = ['screen' => 'calls', 'level' => $lvl]; return $needs; }
    $needs[] = ['screen' => $col, 'level' => $lvl];   // customers, salespeople, collectors, curators
    return $needs;
}

// Boş sətir = icazə var; əks halda istifadəçiyə göstəriləcək xəta mətni
function authz_write_denied($ctx, $col, $method, $body) {
    if (authz_is_admin($ctx)) return '';
    $screens = perm_screens();
    $extras = perm_extras();
    $levels = perm_level_labels();
    foreach (authz_write_needs($col, $method, $body) as $n) {
        if (isset($n['any'])) {
            $ok = false;
            $names = [];
            foreach ($n['any'] as $alt) {
                if (authz_can($ctx, $alt['screen'], $alt['level'])) { $ok = true; break; }
                $names[] = '"' . ($screens[$alt['screen']] ?? $alt['screen']) . '"';
            }
            if (!$ok) {
                return 'İcazə yoxdur: ' . implode(' və ya ', $names) . ' üzrə "' . ($levels[$n['any'][0]['level']] ?? '') . '" hüququ lazımdır.';
            }
        } elseif (isset($n['screen'])) {
            if (!authz_can($ctx, $n['screen'], $n['level'])) {
                return 'İcazə yoxdur: "' . ($screens[$n['screen']] ?? $n['screen']) . '" üzrə "' . ($levels[$n['level']] ?? '') . '" hüququ lazımdır.';
            }
        } elseif (isset($n['extra'])) {
            if (!authz_extra($ctx, $n['extra'])) {
                return 'İcazə yoxdur: "' . ($extras[$n['extra']] ?? $n['extra']) . '" hüququ lazımdır.';
            }
        }
    }
    return '';
}

// Əhatə yoxlaması (DB-yə baxır): əhatəli istifadəçi əhatəsindən kənar qeydi dəyişə/sila bilməz.
// Boş sətir = icazə var.
function authz_scope_write_denied($pdo, $ctx, $col, $method, $id, $body) {
    if (!authz_scoped($ctx)) return '';
    $outMsg = 'Bu qeyd sizin əhatənizdə deyil.';
    $body = is_array($body) ? $body : [];

    if ($col === 'contracts') {
        if ($method === 'POST') {
            $sp = (string) ($body['salespersonId'] ?? '');
            $allowed = $ctx['scope']['salespeople'] ?? [];
            if ($sp === '' || !in_array($sp, $allowed, true)) {
                return 'Yeni müqavilədə satıcı sizin əhatənizdəki satıcılardan biri olmalıdır (əks halda müqavilə sizdən gizlənərdi).';
            }
            return '';
        }
        if (!authz_contract_visible($pdo, $ctx, $id)) return $outMsg;
        // 4b (QAYDALAR 57): satıcı dəyişirsə — yeni satıcı istifadəçinin əhatəsindəki satıcılardan olmalıdır
        if ($method === 'PUT' && array_key_exists('salespersonId', $body)) {
            $st = $pdo->prepare("SELECT salespersonId FROM contracts WHERE id = ?");
            $st->execute([(string) $id]);
            $cur = (string) $st->fetchColumn();
            $sp = (string) ($body['salespersonId'] ?? '');
            if ($sp !== $cur && !in_array($sp, $ctx['scope']['salespeople'] ?? [], true)) {
                return 'Satıcını yalnız sizin əhatənizdəki satıcılardan birinə dəyişmək olar.';
            }
        }
        return '';
    }
    if ($col === 'payments') {
        if ($method === 'POST') {
            return authz_contract_visible($pdo, $ctx, $body['contractId'] ?? '') ? '' : $outMsg;
        }
        $st = $pdo->prepare("SELECT contractId FROM payments WHERE id = :id");
        $st->execute([':id' => (string) $id]);
        $cid = $st->fetchColumn();
        if ($cid === false || !authz_contract_visible($pdo, $ctx, $cid)) return $outMsg;
        if ($method === 'PUT' && isset($body['contractId']) && !authz_contract_visible($pdo, $ctx, $body['contractId'])) return $outMsg;
        return '';
    }
    if ($col === 'customers') {
        if ($method === 'POST') return '';   // yeni müştəri: yaradan görür (createdBy)
        if (!authz_customer_visible($pdo, $ctx, $id)) return $outMsg;
        if ($method === 'DELETE' && authz_customer_has_contracts($pdo, $id)) {
            return 'Müqaviləsi olan müştərini əhatəli istifadəçi silə bilməz.';
        }
        return '';
    }
    if ($col === 'contract_calls') {   // zəng: müqaviləsi əhatədə olmalıdır (əlavədə body-dəki, dəyişmə/silmədə qeydin öz müqaviləsi)
        if ($method === 'POST') return authz_contract_visible($pdo, $ctx, $body['contractId'] ?? '') ? '' : $outMsg;
        $st = $pdo->prepare("SELECT contractId FROM contract_calls WHERE id = :id");
        $st->execute([':id' => (string) $id]);
        $cid = $st->fetchColumn();
        return ($cid !== false && authz_contract_visible($pdo, $ctx, $cid)) ? '' : $outMsg;
    }
    if ($col === 'company_debts' || $col === 'company_debt_ops') return '';   // şirkətin borcları — əhatə yoxdur
    if (isset(INV_COLS[$col])) return '';   // anbar kitabçaları — əhatə yoxdur (QAYDALAR 65)
    if ($col === 'lookup_types' || $col === 'lookup_values') return '';   // köməkçi məlumatlar müqaviləyə bağlı deyil — əhatə yoxdur
    if ($col === 'collector_reports') return '';   // müqaviləyə bağlı deyil — əhatə yoxdur (Satıcılar/Müştərilər kimi yalnız ekran hüququ)
    // salespeople, collectors, curators: əhatəli istifadəçi yenisini yarada bilməz, yalnız öz əhatəsindəkini dəyişə bilər
    if ($method === 'POST') return 'Əhatəli istifadəçi yeni ' . mb_strtolower(audit_entity_name($col)) . ' yarada bilməz.';
    $allowed = $ctx['scope'][$col] ?? [];
    return in_array((string) $id, $allowed, true) ? '' : $outMsg;
}

/* ---------- hazırkı təhsilatçı / kurator (müqavilədə indeksli sütun) ---------- */

// Təyinat tarixçəsindən hazırkı şəxsin id-si: "son" tarixi boş olan; yoxdursa sonuncu. (Brauzerdəki activeAssigneeId ilə eyni qayda.)
function derive_current_assignee($list, $idKey) {
    if (!is_array($list) || !$list) return null;
    $pick = null;
    foreach ($list as $a) {
        if (!is_array($a)) continue;
        $son = $a['son'] ?? '';
        if ($son === '' || $son === null) { $pick = $a; break; }
    }
    if ($pick === null) {
        $vals = array_values($list);
        for ($i = count($vals) - 1; $i >= 0; $i--) {
            if (is_array($vals[$i])) { $pick = $vals[$i]; break; }
        }
    }
    $v = is_array($pick) ? ($pick[$idKey] ?? '') : '';
    return (is_string($v) && $v !== '') ? $v : null;
}

function add_column_if_missing($pdo, $table, $col, $def) {
    $st = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($col));
    if ($st->fetch()) return false;
    try {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
        return true;
    } catch (Throwable $e) {
        if (strpos($e->getMessage(), 'Duplicate column') !== false) return false;   // paralel sorğu artıq əlavə edib
        throw $e;
    }
}

// Əhatə üçün lazım olan, serverin özünün yazdığı sütunlar. db.php sinxronlaşdırmasında (kilid altında) çağırılır.
function ensure_scope_columns($pdo) {
    add_column_if_missing($pdo, 'contracts', 'currentCollectorId', 'CHAR(36) NULL');
    add_column_if_missing($pdo, 'contracts', 'currentCuratorId', 'CHAR(36) NULL');
    add_column_if_missing($pdo, 'customers', 'createdBy', 'CHAR(36) NULL');
    add_column_if_missing($pdo, 'contracts', 'fieldSaleId', 'CHAR(36) NULL');   // sahə satışından yaranıb (QAYDALAR 45)
    add_column_if_missing($pdo, 'customers', 'fieldSaleId', 'CHAR(36) NULL');
    add_index_if_missing($pdo, 'contracts', 'currentCollectorId');
    add_index_if_missing($pdo, 'contracts', 'currentCuratorId');
    add_index_if_missing($pdo, 'customers', 'createdBy');
    add_index_if_missing($pdo, 'payments', 'odemeTarixi');   // Təhsilat hesabatı: tarix intervalı
    add_index_if_missing($pdo, 'collector_reports', 'collectorId');   // təhsilatçı + gün yoxlaması
    add_index_if_missing($pdo, 'contracts', 'statusId');   // statussuz müqavilə yoxlaması (hər girişdə), status filtri
    add_index_if_missing($pdo, 'lookup_values', 'typeId');
    add_index_if_missing($pdo, 'company_debt_ops', 'debtId');
    add_index_if_missing($pdo, 'warehouses', 'salespersonId');   // satıcının anbarı
    add_index_if_missing($pdo, 'stock_moves', 'goodsId');        // anbar: malın tarixçəsi (maya), qalıq
    add_index_if_missing($pdo, 'stock_moves', 'warehouseId');
    add_index_if_missing($pdo, 'stock_moves', 'docId');
    add_index_if_missing($pdo, 'stock_doc_lines', 'docId');
    add_index_if_missing($pdo, 'stock_doc_lines', 'goodsId');
    add_index_if_missing($pdo, 'stock_docs', 'tarix');
    add_index_if_missing($pdo, 'contract_calls', 'contractId');   // müqavilənin zəngləri, son zəng
    add_index_if_missing($pdo, 'contract_calls', 'zengVaxti');    // tarixçə / hesabat: tarix intervalı
    lookup_seed($pdo);   // sistem tipləri (statuslar, zəng nəticələri) — yalnız çatışmayanlar
    backfill_current_assignees($pdo);
}

// Mövcud müqavilələr üçün hazırkı təhsilatçı/kurator sütunlarını tarixçədən doldurur (təkrar işə salmaq təhlükəsizdir)
function backfill_current_assignees($pdo) {
    $rows = $pdo->query("SELECT id, tehsilatciTeyinatlari AS tt, kuratorTeyinatlari AS kt,
            currentCollectorId AS cc, currentCuratorId AS ck
        FROM contracts
        WHERE JSON_LENGTH(tehsilatciTeyinatlari) > 0 OR JSON_LENGTH(kuratorTeyinatlari) > 0
           OR currentCollectorId IS NOT NULL OR currentCuratorId IS NOT NULL")->fetchAll();
    $upd = $pdo->prepare("UPDATE contracts SET currentCollectorId = ?, currentCuratorId = ? WHERE id = ?");
    foreach ($rows as $r) {
        $cc = derive_current_assignee(json_decode((string) $r['tt'], true), 'collectorId');
        $ck = derive_current_assignee(json_decode((string) $r['kt'], true), 'curatorId');
        if ($cc !== $r['cc'] || $ck !== $r['ck']) {
            $upd->execute([$cc, $ck, $r['id']]);
        }
    }
}

/* ---------- ödənişin təhsilatçısı ---------- */

// Yeni ödənişə yazılacaq təhsilatçı: müqavilənin HAZIRKI təhsilatçısı (server özü təyin edir, brauzerin
// göndərdiyi dəyər nəzərə alınmır). Müqavilə tapılmasa və ya təhsilatçı təyin olunmayıbsa null.
function payment_collector_for_contract($pdo, $contractId) {
    $st = $pdo->prepare("SELECT currentCollectorId FROM contracts WHERE id = ?");
    $st->execute([(string) $contractId]);
    $v = $st->fetchColumn();
    return (is_string($v) && $v !== '') ? $v : null;
}

const PAYMENT_NO_COLLECTOR_MSG = 'Bu müqaviləyə təhsilatçı təyin olunmayıb. Ödəniş qəbul etmək üçün əvvəlcə «Təhsilatçı dəyişikliyi» ekranında müqaviləyə təhsilatçı təyin edin.';

// Mövcud ödənişi dəyişmək/silmək (DB-yə baxır): "Geri qaytarma" sətrinə toxunmaq üçün "Mal qaytarılması" hüququ da lazımdır.
// Boş sətir = icazə var. Sətir tapılmasa boş qaytarır (api.php özü 404 / heç nə etmir).
function authz_payment_row_denied($pdo, $ctx, $id) {
    if (authz_is_admin($ctx)) return '';
    $st = $pdo->prepare("SELECT emeliyyatNovu FROM payments WHERE id = ?");
    $st->execute([(string) $id]);
    $nov = $st->fetchColumn();
    if ($nov === 'Endirim' && !authz_extra($ctx, 'discount')) {
        return 'İcazə yoxdur: "' . perm_extras()['discount'] . '" hüququ lazımdır.';
    }
    if ($nov === 'Geri qaytarma' && !authz_extra($ctx, 'goods-return')) {
        return 'İcazə yoxdur: "' . perm_extras()['goods-return'] . '" hüququ lazımdır.';
    }
    return '';
}

// Bakı vaxtı ilə bugünkü tarix (təyinatların başlama/son tarixi üçün)
function baku_today() {
    return (new DateTime('now', new DateTimeZone('Asia/Baku')))->format('Y-m-d');
}

// Təhsilatçı dəyişikliyi ("Təhsilatçı dəyişikliyi" ekranı ilə EYNİ qayda): açıq təyinatlar bu günlə bağlanır,
// yeni təhsilatçı bu gündən açıq təyinat kimi əlavə olunur.
function collector_reassign_list($list, $newCollectorId, $today) {
    $out = [];
    foreach ((is_array($list) ? $list : []) as $a) {
        if (!is_array($a)) continue;
        if (($a['son'] ?? '') === '' || $a['son'] === null) { $a['son'] = $today; }
        $out[] = $a;
    }
    $out[] = ['collectorId' => $newCollectorId, 'baslama' => $today, 'son' => ''];
    return $out;
}

// Təhsilatçıya bağlı istifadəçinin ödəniş qəbulu: yalnız BU GÜNÜN tarixi, yalnız adi ödəniş (geri qaytarma yox),
// müqavilənin təhsilatçısını dəyişmək yox. Boş sətir = icazə var.
function authz_collector_payment_denied($ctx, $body) {
    if (empty($ctx['collectorId'])) return '';
    if ((string) ($body['odemeTarixi'] ?? '') !== baku_today()) return 'Təhsilatçı ödənişi yalnız bugünkü tarixlə qəbul edə bilər.';
    if (in_array((string) ($body['emeliyyatNovu'] ?? ''), ['Geri qaytarma', 'Endirim'], true) || (float) ($body['meblag'] ?? 0) <= 0) return 'Təhsilatçı yalnız müsbət məbləğli ödəniş qəbul edə bilər.';
    if ((string) ($body['reassignCollectorId'] ?? '') !== '') return 'Təhsilatçı müqavilənin təhsilatçısını dəyişə bilməz.';
    return '';
}

// Endirim / borcun silinməsi (emeliyyatNovu = 'Endirim'): borcu ödəniş kimi azaldır, amma PUL DEYİL (təhsilat, toplanan, yığılan,
// son ödəniş tarixi, vədin icrasında sayılmır). Yoxlama: məbləğ > 0, qalıq borcdan çox deyil (redaktədə köhnə məbləğ geri qaytarılıb),
// tarix düzgün və gələcək deyil, səbəb (qeyd) məcburi. Boş sətir = olar.
function discount_prepare($pdo, $contractId, $body, $old) {
    $m = (float) ($body['meblag'] ?? 0);
    if (!($m > 0)) return 'Endirim məbləği müsbət olmalıdır.';
    $d = (string) ($body['odemeTarixi'] ?? '');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $x) || !checkdate((int) $x[2], (int) $x[3], (int) $x[1])) return 'Endirimin tarixi düzgün deyil.';
    if ($d > baku_today()) return 'Endirimin tarixi gələcək ola bilməz.';
    if (trim((string) ($body['qeyd'] ?? '')) === '') return 'Endirimin səbəbini yazın.';
    $st = $pdo->prepare("SELECT meblag, ilkinOdenis FROM contracts WHERE id = ?");
    $st->execute([(string) $contractId]);
    $c = $st->fetch();
    if (!$c) return 'Müqavilə tapılmadı.';
    [$paid, $ret] = contract_status_sums($pdo, $contractId);
    $debt = (float) $c['meblag'] - $ret - (float) $c['ilkinOdenis'] - $paid + (is_array($old) ? (float) $old['meblag'] : 0);
    if ($m > round($debt, 2) + 0.009) return 'Endirim qalıq borcdan (' . number_format(max(0, $debt), 2, '.', ' ') . ' ₼) çox ola bilməz.';
    return '';
}

// Ödəniş başlamazdan əvvəl güzəşt (gün): 1-ci taksitin AYI = müqavilə tarixi + 40 gün düşən ay.
const SCHEDULE_GRACE_DAYS = 40;
function schedule_grace_start($tarix) {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $tarix, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return '';
    return (new DateTime($m[1] . '-' . $m[2] . '-' . $m[3]))->modify('+' . SCHEDULE_GRACE_DAYS . ' days')->format('Y-m-d');
}
// Qrafik üzrə keçmiş ayların sayı — brauzerdəki scheduleDueCount() ilə EYNİ qayda: 1-ci ay = (müqavilə tarixi + 40 gün) ayı,
// i-ci ay ondan i−1 ay sonra; ayın 1-i bu gündən (Bakı) gec deyilsə ay keçmiş (taksit çatmış) sayılır.
function schedule_due_count($tarix, $muddet, $today) {
    $g = schedule_grace_start($tarix);
    if ($g === '' || (int) $muddet <= 0) return 0;
    $y = (int) substr($g, 0, 4); $mo = (int) substr($g, 5, 2);
    $due = 0;
    for ($i = 1; $i <= (int) $muddet; $i++) {
        $t = $y * 12 + ($mo - 1) + ($i - 1);
        $d = sprintf('%04d-%02d-01', intdiv($t, 12), $t % 12 + 1);
        if ($d <= $today) { $due = $i; } else { break; }
    }
    return $due;
}

/* ---------- Təhsilatçı hesabatları ---------- */

// Əlavə/dəyişiklikdən əvvəl: sahələri yoxlayır, boşları 0 edir, "Göndərilən"i server hesablayır.
// $old — redaktədə mövcud sətir (row_out), əlavədə null. Qaytarır [xəta mətni | '', tam body].
function collector_report_prepare($pdo, $body, $old, $id) {
    $v = is_array($old) ? $old : [];
    foreach (['tarix', 'collectorId', 'tehsilatMeblegi', 'benzinXerci', 'digerXerc', 'senedSayi', 'qeyd'] as $k) {
        if (array_key_exists($k, $body)) { $v[$k] = $body[$k]; }
    }
    $tarix = (string) ($v['tarix'] ?? '');
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tarix, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return ['Tarixi seçin.', $body];
    if ($tarix > baku_today()) return ['Gələcək tarix seçmək olmaz.', $body];
    $col = (string) ($v['collectorId'] ?? '');
    $st = $pdo->prepare("SELECT 1 FROM collectors WHERE id = ?");
    $st->execute([$col]);
    if ($col === '' || !$st->fetchColumn()) return ['Təhsilatçını seçin.', $body];
    $num = function ($x) { $x = str_replace(',', '.', trim((string) ($x ?? ''))); return $x === '' ? 0.0 : (is_numeric($x) ? round((float) $x, 2) : null); };
    $raw = trim((string) ($v['tehsilatMeblegi'] ?? ''));
    $t = $num($raw); $b = $num($v['benzinXerci'] ?? ''); $d = $num($v['digerXerc'] ?? '');
    if ($raw === '' || $t === null) return ['Təhsilat məbləğini daxil edin.', $body];
    if ($b === null || $d === null) return ['Xərc məbləği düzgün deyil.', $body];
    if ($t < 0 || $b < 0 || $d < 0) return ['Məbləğlər mənfi ola bilməz.', $body];
    $sRaw = trim((string) ($v['senedSayi'] ?? ''));
    if ($sRaw !== '' && !preg_match('/^\d+$/', $sRaw)) return ['Sənəd sayı müsbət tam ədəd olmalıdır.', $body];
    $g = round($t - $b - $d, 2);
    if ($g < 0) return ['Xərclər təhsilat məbləğindən çox ola bilməz (göndərilən məbləğ mənfi alınır).', $body];
    $q = $pdo->prepare("SELECT id FROM collector_reports WHERE collectorId = ? AND tarix = ?" . ($id !== null ? " AND id <> ?" : ""));
    $q->execute($id !== null ? [$col, $tarix, (string) $id] : [$col, $tarix]);
    if ($q->fetchColumn()) {
        return ['Bu təhsilatçının ' . substr($tarix, 8, 2) . '.' . substr($tarix, 5, 2) . '.' . substr($tarix, 0, 4) . ' tarixli hesabatı artıq var — onu redaktə edin.', $body];
    }
    $out = ['tarix' => $tarix, 'collectorId' => $col, 'tehsilatMeblegi' => $t, 'benzinXerci' => $b, 'digerXerc' => $d,
        'senedSayi' => $sRaw === '' ? 0 : (int) $sRaw, 'gonderilenMebleg' => $g, 'qeyd' => (string) ($v['qeyd'] ?? '')];
    return ['', $out];
}

require_once __DIR__ . '/lookups.php';   // köməkçi məlumatlar + müqavilə statusu qaydaları
require_once __DIR__ . '/company-debts.php';   // şirkətin borcları
require_once __DIR__ . '/anbar.php';
require_once __DIR__ . '/stock.php';   // anbar sənədləri, reyestr, orta maya (QAYDALAR 66)   // anbar kitabçaları: mallar, anbarlar, təchizatçılar (QAYDALAR 65)
require_once __DIR__ . '/calls.php';
require_once __DIR__ . '/periods.php';
require_once __DIR__ . '/sms.php';   // SMS (SmileSMS): şablon, qadağa, göndərmə, log (QAYDALAR 42)   // hesabat ayları, ayın bağlanması və kilid (QAYDALAR 40)
require_once __DIR__ . '/field_sales.php';   // Satış (mobil): sahə satışları, vəsiqə şəkli, satış SMS-i (QAYDALAR 44)
require_once __DIR__ . '/closing.php';   // «Bağlanan müqavilələr» hesabatının qaydaları   // zənglər (ofis əməkdaşının müştəriyə zəngləri)

/* ---------- İşə qəbul / işdən çıxma tarixi: satıcı, təhsilatçı, kurator (QAYDALAR 55) ----------
   İşləyir = çıxma tarixi boşdur VƏ YA yoxlanan gün ≤ çıxma tarixi (çıxma günü hələ işləyir; gələcək tarix olar).
   • Tarixlər: YYYY-MM-DD; çıxma ≥ qəbul.
   • Müqavilə: satıcı müqavilə tarixində işdən çıxıbsa — 400; YENİ/DƏYİŞƏN təhsilatçı/kurator təyinatının başlanğıcında şəxs işdən
     çıxıbsa — 400 (köhnə, dəyişməyən təyinatlara toxunulmur). Qəbul tarixindən əvvəlki tarix — yalnız brauzerdə xəbərdarlıq.
   • İstifadə olunan şəxsi silmək olmaz (409) — işdən çıxma tarixi yazılır.
   • Bağlı istifadəçi: təhsilatçısı/satıcısı işdən çıxıbsa (bu gün > çıxma) mobil ekran hüququ sıfırlanır. */
const PERSON_COLS = ['salespeople' => 'Satıcı', 'collectors' => 'Təhsilatçı', 'curators' => 'Kurator'];
function person_iso_ok($d) {
    if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) return false;
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}
function person_fmt($iso) { $p = explode('-', (string) $iso); return count($p) === 3 ? $p[2] . '.' . $p[1] . '.' . $p[0] : (string) $iso; }
// $body — göndərilən sahələr; $old — köhnə sətir (redaktədə). Qaytarır: [xəta, düzəldilmiş body]
function person_dates_prepare(array $body, $old) {
    foreach (['iseQebulTarixi', 'isdenCixmaTarixi'] as $f) {
        if (!array_key_exists($f, $body)) continue;
        $v = trim((string) ($body[$f] ?? ''));
        if ($v === '') { $body[$f] = null; continue; }
        if (!person_iso_ok($v)) return [($f === 'iseQebulTarixi' ? 'İşə qəbul' : 'İşdən çıxma') . ' tarixi düzgün deyil.', $body];
        $body[$f] = $v;
    }
    $q = array_key_exists('iseQebulTarixi', $body) ? $body['iseQebulTarixi'] : ($old['iseQebulTarixi'] ?? null);
    $c = array_key_exists('isdenCixmaTarixi', $body) ? $body['isdenCixmaTarixi'] : ($old['isdenCixmaTarixi'] ?? null);
    if ($q && $c && $c < $q) return ['İşdən çıxma tarixi işə qəbul tarixindən əvvəl ola bilməz.', $body];
    return ['', $body];
}
// Şəxs $date günü işləmirsə (işdən çıxıb) — xəta mətni, işləyirsə ''
function person_left_msg(PDO $pdo, $col, $id, $date, $what) {
    if ($id === null || $id === '' || !isset(PERSON_COLS[$col]) || !person_iso_ok((string) $date)) return '';
    $st = $pdo->prepare("SELECT soyad, ad, isdenCixmaTarixi FROM `$col` WHERE id = ?");
    $st->execute([(string) $id]);
    $r = $st->fetch();
    if (!$r || empty($r['isdenCixmaTarixi'])) return '';
    $c = substr((string) $r['isdenCixmaTarixi'], 0, 10);
    if ((string) $date <= $c) return '';
    return PERSON_COLS[$col] . ' ' . trim($r['soyad'] . ' ' . $r['ad']) . ' ' . person_fmt($c) . ' tarixində işdən çıxıb — ' . $what . ' (' . person_fmt($date) . ') ondan sonradır.';
}
function person_assign_key($a, $idKey) {
    return (string) ($a[$idKey] ?? '') . '|' . (string) ($a['baslama'] ?? '');
}
// Müqavilə yazısı: $new — yeni vəziyyət (köhnə + göndərilən), $old — köhnə (yenidə null)
function person_contract_check(PDO $pdo, array $new, $old) {
    $tarix = (string) ($new['tarix'] ?? '');
    if (!$old || (string) ($new['salespersonId'] ?? '') !== (string) ($old['salespersonId'] ?? '') || $tarix !== (string) ($old['tarix'] ?? '')) {
        $why = person_left_msg($pdo, 'salespeople', $new['salespersonId'] ?? '', $tarix, 'müqavilə tarixi');
        if ($why !== '') return $why;
    }
    foreach ([['tehsilatciTeyinatlari', 'collectorId', 'collectors'], ['kuratorTeyinatlari', 'curatorId', 'curators']] as [$f, $idKey, $col]) {
        $list = $new[$f] ?? [];
        if (is_string($list)) $list = json_decode($list, true);
        if (!is_array($list)) continue;
        $had = [];
        $oldList = $old[$f] ?? [];
        if (is_string($oldList)) $oldList = json_decode($oldList, true);
        foreach ((array) $oldList as $a) if (is_array($a)) $had[person_assign_key($a, $idKey)] = true;
        foreach ($list as $a) {
            if (!is_array($a) || isset($had[person_assign_key($a, $idKey)])) continue;   // köhnə təyinat — toxunulmur
            $why = person_left_msg($pdo, $col, $a[$idKey] ?? '', (string) ($a['baslama'] ?? ''), 'təyinatın başlanğıcı');
            if ($why !== '') return $why;
        }
    }
    return '';
}
// İstifadə olunan şəxsi silmək olmaz: istinadların siyahısı (boşdursa — silinə bilər)
function person_refs(PDO $pdo, $col, $id) {
    $id = (string) $id;
    $like = '%"' . str_replace(['%', '_'], ['\%', '\_'], $id) . '"%';
    $q = [
        'salespeople' => [['müqavilə', "SELECT COUNT(*) FROM contracts WHERE salespersonId = ?", $id], ['istifadəçi', "SELECT COUNT(*) FROM users WHERE salespersonId = ?", $id],
                          ['sahə satışı', "SELECT COUNT(*) FROM field_sales WHERE salespersonId = ?", $id]],
        'collectors' => [['müqavilə (təyinat)', "SELECT COUNT(*) FROM contracts WHERE currentCollectorId = ? OR tehsilatciTeyinatlari LIKE ?", [$id, $like]],
                         ['ödəniş', "SELECT COUNT(*) FROM payments WHERE collectorId = ?", $id], ['istifadəçi', "SELECT COUNT(*) FROM users WHERE collectorId = ?", $id],
                         ['təhsilatçı hesabatı', "SELECT COUNT(*) FROM collector_reports WHERE collectorId = ?", $id]],
        'curators' => [['müqavilə (təyinat)', "SELECT COUNT(*) FROM contracts WHERE currentCuratorId = ? OR kuratorTeyinatlari LIKE ?", [$id, $like]]],
    ][$col] ?? [];
    $out = [];
    foreach ($q as [$label, $sql, $p]) {
        try { $st = $pdo->prepare($sql); $st->execute(is_array($p) ? $p : [$p]); $n = (int) $st->fetchColumn(); }
        catch (Throwable $e) { $n = 0; }   // cədvəl hələ yaranmayıb
        if ($n > 0) $out[] = $n . ' ' . $label;
    }
    return $out;
}
function person_delete_denied(PDO $pdo, $col, $id) {
    if (!isset(PERSON_COLS[$col])) return '';
    $refs = person_refs($pdo, $col, $id);
    if (!$refs) return '';
    return PERSON_COLS[$col] . ' istifadə olunur (' . implode(', ', $refs) . ') — silmək olmaz. Bunun əvəzinə «İşdən çıxma tarixi» yazın.';
}
// Təhsilatçının/kuratorun hazırkı açıq (Bağlı olmayan) müqavilələrinin sayı — çıxma tarixi yazılanda xəbərdarlıq üçün
function person_open_contracts(PDO $pdo, $col, $id) {
    $c = ['collectors' => 'currentCollectorId', 'curators' => 'currentCuratorId'][$col] ?? null;
    if ($c === null) return 0;
    $st = $pdo->prepare("SELECT COUNT(*) FROM contracts c LEFT JOIN lookup_values v ON v.id = c.statusId WHERE c.`$c` = ? AND (v.kod IS NULL OR v.kod <> 'bagli')");
    $st->execute([(string) $id]);
    return (int) $st->fetchColumn();
}
// Bağlı istifadəçinin təhsilatçısı/satıcısı bu gün işləmirsə — mobil ekran hüququ sıfırlanır (authz_build_ctx çağırır)
function person_linked_left($collectorId, $salespersonId) {
    $out = [];
    try {
        $pdo = get_pdo();
        $today = baku_today();
        foreach ([['collectors', $collectorId, 'collector'], ['salespeople', $salespersonId, 'salesperson']] as [$col, $id, $k]) {
            if (!$id) continue;
            $st = $pdo->prepare("SELECT isdenCixmaTarixi FROM `$col` WHERE id = ?");
            $st->execute([(string) $id]);
            $c = substr((string) $st->fetchColumn(), 0, 10);
            if ($c !== '' && $today > $c) $out[$k] = $c;
        }
    } catch (Throwable $e) { error_log('person_linked_left: ' . $e->getMessage()); }
    return $out;
}
