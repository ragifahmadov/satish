<?php
// SMS (SmileSMS, HTTP POST JSON) — qaydalar və göndərmə (QAYDALAR.md 42). permissions.php tərəfindən yüklənir.
//
// QAYDALAR:
//  * Giriş məlumatları YALNIZ mühit dəyişənlərindən: SMS_USER, SMS_PASS, SMS_NUMBER_ID (koda / sənədə / loga yazılmır).
//    Boşdursa SMS göndərilmir — «provayder qurulmayıb» kimi qeyd olunur. SMS_URL — yalnız test üçün (defolt SmileSMS ünvanı).
//  * Hərfli göndərən adı yalnız 7-bit SMS-i dəstəkləyir → mətn MƏCBURİ latın hərflərinə çevrilir; 1 SMS = 160, uzun — 153-lük hissələr; ≤ 612.
//  * Nömrə: müştərinin «Əlaqə nömrəsi 1»; 994 + 9 rəqəm, mobil operator kodu (10, 50, 51, 55, 60, 70, 77, 99); yoxsa göndərilmir.
//  * Qadağalar növ üzrədir (payment / overdue / ads / sale): ümumi, müştəri üzrə, təhsilatçı üzrə (həmin təhsilatçının QƏBUL ETDİYİ ödəniş).
//  * Satış SMS-i (növ 'sale', QAYDALAR 44): «Satış (mobil)» ekranında satış yazılandan sonra daxil edilmiş nömrəyə (field_sales.php).
//  * Ödəniş SMS-i: YALNIZ Təhsilat (mobil) ekranından qəbul olunan ödəniş (viaMobile + «Təhsilat (mobil)» → Dəyişiklik), ödəniş
//    yazılandan SONRA; ödəniş həmişə qalır; bir ödənişə bir SMS (sms_log-da həmin ödəniş üçün sətir varsa yenidən göndərilmir).
//  * Hər SMS cəhdi sms_log-a (göndərildi / göndərilmədi / keçildi + səbəb) və dəyişiklik loguna (audit_event SMS) yazılır.

const SMS_TYPES = ['payment' => 'Ödəniş', 'overdue' => 'Gecikmə', 'ads' => 'Reklam', 'sale' => 'Satış', 'otp' => 'OTP'];
const SMS_VARS = ['ad', 'soyad', 'tam_ad', 'muqavile', 'tarix', 'mebleg', 'qaliq', 'qrafik_borc', 'gecikme_ay'];
// Satış SMS-inin dəyişənləri (müqavilə hələ yoxdur): {mebleg} = satış məbləği, {xidmet} = xidmət/çatdırılma, {cemi} = ikisinin cəmi
const SMS_SALE_VARS = ['fin', 'tarix', 'mebleg', 'xidmet', 'cemi', 'satici'];
const SMS_BAN_COLS = ['payment' => 'tPayment', 'overdue' => 'tOverdue', 'ads' => 'tAds', 'sale' => 'tSale'];
// OTP (satışın müştəri tərəfindən təsdiqi, QAYDALAR 47): satış dəyişənləri + {kod} (MƏCBURİ)
const SMS_OTP_VARS = ['fin', 'tarix', 'mebleg', 'xidmet', 'cemi', 'satici', 'kod'];
function sms_type_vars($nov) { return $nov === 'sale' ? SMS_SALE_VARS : ($nov === 'otp' ? SMS_OTP_VARS : SMS_VARS); }
const SMS_MOBILE_CODES = ['10', '50', '51', '55', '60', '70', '77', '99'];
const SMS_MAX_LEN = 612;
const SMS_DEFAULT_URL = 'https://html.smilesms.az:8443/SmileWS2/webSmppBulk.jsp';
const SMS_ERRORS = [
    '0001' => 'Provayder: məlumat yoxlaması alınmadı', '0002' => 'Provayder: istifadəçi adı düzgün deyil', '0003' => 'Provayder: şifrə düzgün deyil',
    '0004' => 'Provayder: login və ya şifrə səhvdir', '0005' => 'Provayder: Number ID tapılmadı', '0006' => 'Provayder: nömrəyə (göndərənə) giriş yoxdur',
    '0007' => 'Nömrə düzgün deyil', '0009' => 'Provayder: sorğu düzgün deyil', '0010' => 'Provayder: bağlantı problemi',
    '0011' => 'Provayder: göndərən nömrəyə giriş yoxdur', '0013' => 'Provayder: SMS siyahısı boşdur', '0015' => 'Balans kifayət deyil',
    '0019' => 'Provayder: Number ID düzgün deyil', '0034' => 'Mətn düzgün deyil', '0035' => 'Nömrə düzgün deyil', '0036' => 'Balans kifayət deyil',
    '0064' => 'Bu nömrə üçün abunə yoxdur', '0500' => 'Provayder: daxili xəta', '9999' => 'Provayder: ümumi göndərmə xətası',
];

function sms_config() {
    $u = (string) getenv('SMS_USER'); $p = (string) getenv('SMS_PASS'); $n = (string) getenv('SMS_NUMBER_ID');
    $url = (string) getenv('SMS_URL');
    return ['ok' => $u !== '' && $p !== '' && $n !== '', 'user' => $u, 'pass' => $p, 'numberId' => $n, 'url' => $url !== '' ? $url : SMS_DEFAULT_URL];
}

function sms_ensure($pdo) {
    static $done = false;
    if ($done) return;
    $cs = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS sms_templates (
        id CHAR(36) NOT NULL PRIMARY KEY, nov VARCHAR(10) NOT NULL, ad VARCHAR(100) NOT NULL, metn TEXT NOT NULL, aktiv TINYINT NOT NULL,
        createdAt DATETIME NOT NULL, updatedAt DATETIME NULL)" . $cs);
    $pdo->exec("CREATE TABLE IF NOT EXISTS sms_bans (
        id CHAR(36) NOT NULL PRIMARY KEY, scope VARCHAR(10) NOT NULL, targetId CHAR(36) NULL,
        tPayment TINYINT NOT NULL, tOverdue TINYINT NOT NULL, tAds TINYINT NOT NULL, qeyd VARCHAR(255) NULL, createdBy VARCHAR(100) NULL, createdAt DATETIME NOT NULL)" . $cs);
    $pdo->exec("CREATE TABLE IF NOT EXISTS sms_log (
        id CHAR(36) NOT NULL PRIMARY KEY, createdAt DATETIME NOT NULL, nov VARCHAR(10) NOT NULL, contractId CHAR(36) NULL, customerId CHAR(36) NULL,
        paymentId CHAR(36) NULL, msisdn VARCHAR(20) NULL, metn TEXT NULL, parts INT NOT NULL, status VARCHAR(10) NOT NULL, errorCode VARCHAR(20) NULL,
        errorText VARCHAR(255) NULL, providerId VARCHAR(40) NULL, userId VARCHAR(36) NULL, username VARCHAR(100) NULL, retryOf CHAR(36) NULL, opId CHAR(36) NULL)" . $cs);
    try { $pdo->query("SELECT opId FROM sms_log WHERE 1 = 0"); }      // 1-ci mərhələdə yaranmış cədvələ toplu göndərmə sütunu
    catch (Throwable $e) { $pdo->exec("ALTER TABLE sms_log ADD COLUMN opId CHAR(36) NULL"); }
    try { $pdo->query("SELECT fieldSaleId FROM sms_log WHERE 1 = 0"); }   // satış SMS-i (sahə satışı; müqavilə hələ yoxdur)
    catch (Throwable $e) { $pdo->exec("ALTER TABLE sms_log ADD COLUMN fieldSaleId CHAR(36) NULL"); }
    try { $pdo->query("SELECT collectorId FROM sms_log WHERE 1 = 0"); }   // SMS göndəriləndə təhsilatçı (sonradan dəyişmir; «SMS-lər» hesabatı)
    catch (Throwable $e) { $pdo->exec("ALTER TABLE sms_log ADD COLUMN collectorId CHAR(36) NULL"); }
    try { $pdo->query("SELECT tSale FROM sms_bans WHERE 1 = 0"); }        // satış SMS-i qadağası
    catch (Throwable $e) { $pdo->exec("ALTER TABLE sms_bans ADD COLUMN tSale TINYINT NOT NULL DEFAULT 0"); }
    $done = true;
}

// Latın hərflərinə çevirmə (7-bit): Azərbaycan hərfləri, ₼ → AZN, tipoqrafik işarələr; qalan ASCII olmayan simvollar silinir
function sms_translit($s) {
    $s = strtr((string) $s, ['ə' => 'e', 'Ə' => 'E', 'ş' => 's', 'Ş' => 'S', 'ç' => 'c', 'Ç' => 'C', 'ğ' => 'g', 'Ğ' => 'G', 'ı' => 'i', 'İ' => 'I',
        'ö' => 'o', 'Ö' => 'O', 'ü' => 'u', 'Ü' => 'U', '₼' => 'AZN', '«' => '"', '»' => '"', '“' => '"', '”' => '"', '„' => '"', '‘' => "'", '’' => "'",
        '–' => '-', '—' => '-', '…' => '...', "\u{00A0}" => ' ', '№' => 'N']);
    $s = preg_replace('/[^\x20-\x7E\n]/u', '', $s);
    return trim(preg_replace('/[ \t]+/', ' ', $s));
}
function sms_parts($text) { $n = strlen((string) $text); return $n <= 160 ? 1 : (int) ceil($n / 153); }

// Telefon → 994XXXXXXXXX (yalnız mobil), yoxsa ''
function sms_msisdn($phone) {
    $d = preg_replace('/\D+/', '', (string) $phone);
    if (strlen($d) === 12 && substr($d, 0, 3) === '994') $d = substr($d, 3);
    elseif (strlen($d) === 10 && $d[0] === '0') $d = substr($d, 1);
    if (strlen($d) !== 9 || !in_array(substr($d, 0, 2), SMS_MOBILE_CODES, true)) return '';
    return '994' . $d;
}

// Şablonda naməlum dəyişənlər (yoxlama üçün)
function sms_unknown_vars($tpl, $nov = 'payment') {
    preg_match_all('/\{([a-z_]+)\}/', (string) $tpl, $m);
    return array_values(array_diff(array_unique($m[1]), sms_type_vars($nov)));
}
function sms_render($tpl, $vars) {
    $out = preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($vars) { return array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0]; }, (string) $tpl);
    return sms_translit($out);
}
function sms_money($v) { return number_format((float) $v, 2, '.', ''); }

// Müqavilə üzrə dəyişənlər (bu günə görə: qalıq, qrafik borcu, gecikmə ayı)
function sms_contract_vars($pdo, $contractId) {
    $st = $pdo->prepare("SELECT c.id, c.nomre, c.tarix, c.meblag, c.ilkinOdenis, c.muddet, c.customerId, cu.soyad, cu.ad, cu.ataAdi, cu.elaqeNomre1
        FROM contracts c LEFT JOIN customers cu ON cu.id = c.customerId WHERE c.id = ?");
    $st->execute([(string) $contractId]);
    $c = $st->fetch();
    if (!$c) return null;
    [$paid, $ret] = contract_status_sums($pdo, $c['id']);
    $net = (float) $c['meblag'] - $ret; $ilkin = (float) $c['ilkinOdenis']; $m = (int) $c['muddet'];
    $monthly = $m > 0 ? max(0, ($net - $ilkin) / $m) : 0;
    $debt = max(0, $net - $ilkin - $paid);
    $sched = max(0, $monthly * schedule_due_count($c['tarix'], $m, baku_today()) - $paid);
    return ['row' => $c, 'vars' => [
        'ad' => (string) $c['ad'], 'soyad' => (string) $c['soyad'], 'tam_ad' => trim($c['soyad'] . ' ' . $c['ad'] . ' ' . $c['ataAdi']),
        'muqavile' => (string) $c['nomre'], 'qaliq' => sms_money($debt), 'qrafik_borc' => sms_money($sched),
        'gecikme_ay' => (string) ($monthly > 0.009 ? (int) ceil($sched / $monthly - 0.005) : 0)]];
}

// Qadağa varmı? Səbəb mətni və ya ''
function sms_banned($pdo, $type, $customerId, $collectorId) {
    $f = SMS_BAN_COLS[$type];
    $st = $pdo->prepare("SELECT scope FROM sms_bans WHERE $f = 1 AND (scope = 'all' OR (scope = 'customer' AND targetId = ?) OR (scope = 'collector' AND targetId = ?))");
    $st->execute([(string) $customerId, (string) $collectorId]);
    $s = $st->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('all', $s, true)) return 'Qadağa: bu növ SMS-lər ümumi dayandırılıb';
    if (in_array('customer', $s, true)) return 'Qadağa: müştəriyə SMS göndərilmir';
    if (in_array('collector', $s, true)) return 'Qadağa: bu təhsilatçının ödənişlərinə SMS göndərilmir';
    return '';
}

// Provayderə göndərmə: [$ok, $providerId, $errCode, $errText]. Şəbəkə gözləməsi ən çox 5 san.
function sms_http_send($msisdn, $text) {
    $cfg = sms_config();
    if (!$cfg['ok']) return [false, '', 'NOCONF', 'Provayder qurulmayıb (SMS_USER / SMS_PASS / SMS_NUMBER_ID)'];
    $body = json_encode([['msisdn' => $msisdn, 'msgBody' => $text, 'dataCoding' => '0']]);
    $headers = ['Content-Type: application/json', 'X-Username: ' . $cfg['user'], 'X-Password: ' . $cfg['pass'], 'X-Number-Id: ' . $cfg['numberId']];
    $raw = false; $http = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($cfg['url']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5]);
        $raw = curl_exec($ch); $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch); curl_close($ch);
        if ($raw === false) return [false, '', 'NET', 'Provayderə qoşulmaq olmadı: ' . $cerr];
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 5, 'ignore_errors' => true]]);
        $raw = @file_get_contents($cfg['url'], false, $ctx);
        if ($raw === false) return [false, '', 'NET', 'Provayderə qoşulmaq olmadı'];
    }
    $j = json_decode((string) $raw, true);
    if (is_array($j) && strcasecmp((string) ($j['status'] ?? ''), 'Ok') === 0) {
        return [true, (string) (($j['ids'] ?? [''])[0] ?? ''), '', ''];
    }
    $code = is_array($j) ? (string) ($j['error'] ?? '') : '';
    $k = substr($code, 0, 4);
    $txt = SMS_ERRORS[$k] ?? ('Provayder xətası: ' . ($code !== '' ? $code : ('HTTP ' . $http . ' ' . mb_substr(trim((string) $raw), 0, 80))));
    return [false, '', $code !== '' ? $k : ('HTTP' . $http), $txt];
}

// sms_log + audit (log yazılmasa da SMS nəticəsi itmir — audit_event xətanı udur; sms_log isə məcburidir)
// $audit = false — toplu göndərmədə: hər SMS ayrıca loga yazılmır, hissə üzrə bir xülasə (SMS_BULK, eyni opId)
function sms_log_write($pdo, $ctx, $e, $audit = true) {
    $id = make_uuid();
    $pdo->prepare("INSERT INTO sms_log (id, createdAt, nov, contractId, customerId, paymentId, msisdn, metn, parts, status, errorCode, errorText, providerId, userId, username, retryOf, opId, fieldSaleId, collectorId)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([$id, gmdate('Y-m-d H:i:s'), $e['nov'], $e['contractId'] ?? null, $e['customerId'] ?? null, $e['paymentId'] ?? null,
        $e['msisdn'] ?? null, $e['metn'] ?? null, (int) ($e['parts'] ?? 0), $e['status'], $e['errorCode'] ?? null, isset($e['errorText']) ? mb_substr($e['errorText'], 0, 250) : null,
        $e['providerId'] ?? null, (string) ($ctx['id'] ?? ''), (string) ($ctx['username'] ?? ''), $e['retryOf'] ?? null, $e['opId'] ?? null, $e['fieldSaleId'] ?? null, ($e['collectorId'] ?? '') !== '' ? $e['collectorId'] : null]);
    if (!$audit) return $id;
    $lbl = ['sent' => 'göndərildi', 'failed' => 'göndərilmədi', 'skipped' => 'keçildi'][$e['status']];
    audit_event($pdo, 'SMS', 'SMS (' . SMS_TYPES[$e['nov']] . ') ' . $lbl . ($e['msisdn'] ?? '' ? ': ' . $e['msisdn'] : '') . (!empty($e['errorText']) ? ' — ' . $e['errorText'] : ''),
        ['entity' => 'sms_log', 'entityId' => $id, 'contractId' => $e['contractId'] ?? null]);   // satış SMS-ində müqavilə yoxdur (fieldSaleId sms_log-da)
    return $id;
}

// Ödəniş SMS-i (mobil): ödəniş artıq yazılıb. Qaytarır: ['status' => sent|failed|skipped, 'text' => istifadəçiyə mesaj]
function sms_after_payment($pdo, $ctx, $pay) {
    sms_ensure($pdo);
    $pid = (string) ($pay['id'] ?? '');
    $ex = sms_payment_status($pdo, $pid);
    if ($ex !== null) return $ex;   // bir ödənişə bir SMS
    $cv = sms_contract_vars($pdo, $pay['contractId'] ?? '');
    $e = ['nov' => 'payment', 'contractId' => $pay['contractId'] ?? null, 'paymentId' => $pid, 'parts' => 0, 'collectorId' => $pay['collectorId'] ?? null];   // ödənişi qəbul edən
    $skip = function ($why) use ($pdo, $ctx, &$e) { $e['status'] = 'skipped'; $e['errorText'] = $why; sms_log_write($pdo, $ctx, $e); return ['status' => 'skipped', 'text' => 'SMS göndərilmədi: ' . $why]; };
    if (!$cv) return $skip('Müqavilə tapılmadı');
    $e['customerId'] = $cv['row']['customerId'];
    $why = sms_banned($pdo, 'payment', $cv['row']['customerId'], $pay['collectorId'] ?? '');
    if ($why !== '') return $skip($why);
    $t = $pdo->query("SELECT metn FROM sms_templates WHERE nov = 'payment' AND aktiv = 1 ORDER BY updatedAt DESC LIMIT 1")->fetchColumn();
    if ($t === false) return $skip('Aktiv ödəniş şablonu yoxdur');
    $msisdn = sms_msisdn($cv['row']['elaqeNomre1'] ?? '');
    if ($msisdn === '') return $skip('Müştərinin «Əlaqə nömrəsi 1» mobil nömrə deyil və ya boşdur');
    $vars = $cv['vars'] + ['tarix' => period_fmt((string) ($pay['odemeTarixi'] ?? '')), 'mebleg' => sms_money($pay['meblag'] ?? 0)];
    $text = sms_render($t, $vars);
    if ($text === '' || strlen($text) > SMS_MAX_LEN) return $skip('Mətn boşdur və ya çox uzundur (' . strlen($text) . ' > ' . SMS_MAX_LEN . ')');
    $e['msisdn'] = $msisdn; $e['metn'] = $text; $e['parts'] = sms_parts($text);
    [$ok, $prov, $code, $err] = sms_http_send($msisdn, $text);
    $e['status'] = $ok ? 'sent' : 'failed'; $e['providerId'] = $prov; $e['errorCode'] = $code; $e['errorText'] = $err;
    sms_log_write($pdo, $ctx, $e);
    return $ok ? ['status' => 'sent', 'text' => 'SMS göndərildi: +' . $msisdn] : ['status' => 'failed', 'text' => 'SMS göndərilmədi: ' . $err];
}
// Bu ödəniş üçün artıq SMS cəhdi olubsa — onun nəticəsi (təkrar sorğuda yenidən göndərilmir)
function sms_payment_status($pdo, $paymentId) {
    sms_ensure($pdo);
    $st = $pdo->prepare("SELECT status, msisdn, errorText FROM sms_log WHERE paymentId = ? AND nov = 'payment' ORDER BY createdAt DESC LIMIT 1");
    $st->execute([(string) $paymentId]);
    $r = $st->fetch();
    if (!$r) return null;
    return $r['status'] === 'sent' ? ['status' => 'sent', 'text' => 'SMS göndərildi: +' . $r['msisdn']] : ['status' => $r['status'], 'text' => 'SMS göndərilmədi: ' . $r['errorText']];
}

/* ---------- Toplu SMS (2-ci mərhələ; QAYDALAR 43) ----------
   Namizədlər müqavilə əhatəsindən (authz_contract_scope) keçir. Gecikmə — hər müqavilə bir SMS; Reklam — hər müştəri bir SMS
   (müştərinin uyğun gələn ilk müqaviləsinin məlumatı ilə). {mebleg} toplu SMS-də = qrafik borcu, {tarix} = bu gün.
   Filtrlər: status, gecikmə ayı (min–maks), qalıq (min–maks), qrafik borcu (var/yox), son ödəniş (dan–dək), müqavilə tarixi (dan–dək),
   təhsilatçı / satıcı / kurator (hazırkı; __none__ — təyin olunmayıb), problemsiz, bağlılar daxil. */
const SMS_BULK_MAX_CHUNK = 50;

function sms_bulk_filters($src) {
    $g = function ($k) use ($src) { return trim((string) ($src[$k] ?? '')); };
    $f = [];
    foreach (['statusId', 'tehsilatci', 'satici', 'kurator'] as $k) {
        $v = $g($k);
        if ($v !== '' && $v !== '__none__' && !preg_match('/^[0-9a-fA-F-]{36}$/', $v)) fail(400, 'Seçim düzgün deyil (' . $k . ')');
        $f[$k] = $v;
    }
    foreach (['gecMin', 'gecMax'] as $k) { $v = $g($k); if ($v !== '' && !ctype_digit($v)) fail(400, 'Gecikmə ayı tam ədəd olmalıdır'); $f[$k] = $v; }
    foreach (['qaliqMin', 'qaliqMax'] as $k) { $v = str_replace(',', '.', $g($k)); if ($v !== '' && !is_numeric($v)) fail(400, 'Qalıq borc rəqəm olmalıdır'); $f[$k] = $v; }
    foreach (['payFrom', 'payTo', 'tarixFrom', 'tarixTo'] as $k) { $v = $g($k); if ($v !== '' && !period_valid_date($v)) fail(400, 'Tarix düzgün deyil (' . $k . ')'); $f[$k] = $v; }
    $f['qrafik'] = $g('qrafik'); if (!in_array($f['qrafik'], ['', 'var', 'yox'], true)) fail(400, 'Qrafik borcu filtri düzgün deyil');
    $f['problemsiz'] = $g('problemsiz') === '1' ? '1' : '';
    $f['bagli'] = $g('bagli') === '1' ? '1' : '';
    $d = $g('recentDays'); if ($d === '') $d = '7';
    if (!ctype_digit($d) || (int) $d > 365) fail(400, 'Gün sayı 0–365 olmalıdır');
    $f['recentDays'] = (int) $d;
    return $f;
}

// Şablon (aktiv, növü gecikmə və ya reklam)
function sms_bulk_template($pdo, $id) {
    $st = $pdo->prepare("SELECT * FROM sms_templates WHERE id = ?"); $st->execute([(string) $id]); $t = $st->fetch();
    if (!$t) fail(400, 'Şablon seçin.');
    if (!in_array($t['nov'], ['overdue', 'ads'], true)) fail(400, 'Toplu göndərmə üçün «Gecikmə» və ya «Reklam» şablonu seçin.');
    if ((int) $t['aktiv'] !== 1) fail(400, 'Şablon passivdir.');
    return $t;
}

// Namizədlər. $onlyIds — göndərmə zamanı (müqavilə və ya müştəri id-ləri): digər filtrlər tətbiq olunmur, bağlılar daxil
function sms_bulk_candidates($pdo, $ctx, $tpl, $f, $onlyIds = null) {
    sms_ensure($pdo);
    $nov = $tpl['nov']; $today = baku_today();
    [$cSql, $params] = authz_contract_scope($ctx, 'c', 'sc');
    $w = [$cSql, fs_complete_sql('c')];   // yarımçıq (sahə satışı) müqavilə — toplu SMS-ə düşmür
    $bid = contract_closed_id($pdo);
    if ($onlyIds === null) {
        if ($f['bagli'] !== '1' && $bid !== '') { $w[] = '(c.statusId IS NULL OR c.statusId <> :bid)'; $params[':bid'] = $bid; }
        if ($f['statusId'] !== '') { $w[] = 'c.statusId = :fst'; $params[':fst'] = $f['statusId']; }
        foreach (['tehsilatci' => 'currentCollectorId', 'satici' => 'salespersonId', 'kurator' => 'currentCuratorId'] as $k => $col) {
            if ($f[$k] === '__none__') $w[] = "(c.$col IS NULL OR c.$col = '')";
            elseif ($f[$k] !== '') { $w[] = "c.$col = :f$k"; $params[":f$k"] = $f[$k]; }
        }
        if ($f['tarixFrom'] !== '') { $w[] = 'c.tarix >= :tf'; $params[':tf'] = $f['tarixFrom']; }
        if ($f['tarixTo'] !== '') { $w[] = 'c.tarix <= :tt'; $params[':tt'] = $f['tarixTo']; }
    } else {
        if (!$onlyIds) return [];
        $ph = [];
        foreach (array_values($onlyIds) as $i => $v) { $ph[] = ':oid' . $i; $params[':oid' . $i] = (string) $v; }
        $w[] = ($nov === 'ads' ? 'c.customerId' : 'c.id') . ' IN (' . implode(',', $ph) . ')';
    }
    $st = $pdo->prepare("SELECT c.id, c.nomre, c.tarix, c.meblag, c.ilkinOdenis, c.muddet, c.statusId, c.customerId, c.currentCollectorId,
            cu.soyad, cu.ad, cu.ataAdi, cu.elaqeNomre1,
            COALESCE(ps.paid, 0) AS paid, COALESCE(ps.ret, 0) AS ret, ps.lastPay
        FROM contracts c LEFT JOIN customers cu ON cu.id = c.customerId
        LEFT JOIN (SELECT contractId,
                SUM(CASE WHEN emeliyyatNovu = 'Geri qaytarma' THEN 0 ELSE meblag END) AS paid,
                SUM(CASE WHEN emeliyyatNovu = 'Geri qaytarma' THEN -meblag ELSE 0 END) AS ret,
                MAX(CASE WHEN emeliyyatNovu NOT IN ('Geri qaytarma', 'Endirim') AND meblag > 0 THEN odemeTarixi END) AS lastPay
            FROM payments GROUP BY contractId) ps ON ps.contractId = c.id
        WHERE " . implode(' AND ', $w) . " ORDER BY c.nomre ASC");
    $st->execute($params);
    $list = $st->fetchAll();
    $ids = contract_status_ids($pdo); $normalId = (string) ($ids['normal'] ?? '');
    $pays = [];
    if ($onlyIds === null && $f['problemsiz'] === '1' && $list) {   // «problemsiz»: müqavilə boyu ayın sonunda gecikmə 2 taksitə çatmayıb (Bağlanan müqavilələr qaydası)
        $cids = array_column($list, 'id');
        foreach (array_chunk($cids, 500) as $ch) {
            $ps = $pdo->prepare("SELECT contractId, odemeTarixi, meblag FROM payments WHERE emeliyyatNovu <> 'Geri qaytarma' AND meblag > 0 AND contractId IN (" . implode(',', array_fill(0, count($ch), '?')) . ")");
            $ps->execute($ch);
            foreach ($ps->fetchAll() as $p) $pays[$p['contractId']][] = [(string) $p['odemeTarixi'], (float) $p['meblag']];
        }
    }
    $rows = [];
    foreach ($list as $c) {
        $net = (float) $c['meblag'] - (float) $c['ret']; $ilkin = (float) $c['ilkinOdenis']; $m = (int) $c['muddet']; $paid = (float) $c['paid'];
        $monthly = $m > 0 ? max(0, ($net - $ilkin) / $m) : 0;
        $qaliq = round($net - $ilkin - $paid, 2);
        $sched = round(max(0, $monthly * schedule_due_count($c['tarix'], $m, $today) - $paid), 2);
        $gec = $monthly > 0.009 ? (int) ceil($sched / $monthly - 0.005) : 0;
        if ($onlyIds === null) {
            if ($f['gecMin'] !== '' && $gec < (int) $f['gecMin']) continue;
            if ($f['gecMax'] !== '' && $gec > (int) $f['gecMax']) continue;
            if ($f['qaliqMin'] !== '' && $qaliq < (float) $f['qaliqMin'] - 0.004) continue;
            if ($f['qaliqMax'] !== '' && $qaliq > (float) $f['qaliqMax'] + 0.004) continue;
            if ($f['qrafik'] === 'var' && $sched <= 0.009) continue;
            if ($f['qrafik'] === 'yox' && $sched > 0.009) continue;
            $lp = (string) ($c['lastPay'] ?? '');
            if ($f['payFrom'] !== '' && ($lp === '' || $lp < $f['payFrom'])) continue;
            if ($f['payTo'] !== '' && ($lp === '' || $lp > $f['payTo'])) continue;
            if ($f['problemsiz'] === '1') {
                if ((string) $c['statusId'] !== $normalId || $sched > 0.009) continue;
                if (closing_max_arrears($c['tarix'], $m, $monthly, $pays[$c['id']] ?? [], $today) >= CLOSING_PROBLEM_ARREARS) continue;
            }
        }
        $rows[] = ['c' => $c, 'qaliq' => $qaliq, 'sched' => $sched, 'gec' => $gec];
    }
    // reklam: hər müştəri bir dəfə (ilk uyğun müqavilə)
    $byKey = [];
    foreach ($rows as $r) {
        $k = $nov === 'ads' ? (string) $r['c']['customerId'] : (string) $r['c']['id'];
        if ($k === '') continue;
        if (!isset($byKey[$k])) { $byKey[$k] = $r; $byKey[$k]['nos'] = [(string) $r['c']['nomre']]; }
        else $byKey[$k]['nos'][] = (string) $r['c']['nomre'];
    }
    // qadağalar və son N gün
    $bans = $pdo->prepare("SELECT scope, targetId FROM sms_bans WHERE " . ($nov === 'ads' ? 'tAds' : 'tOverdue') . " = 1");
    $bans->execute();
    $gBan = false; $cBan = [];
    foreach ($bans->fetchAll() as $b) { if ($b['scope'] === 'all') $gBan = true; elseif ($b['scope'] === 'customer') $cBan[(string) $b['targetId']] = true; }
    $recent = [];
    if (($f['recentDays'] ?? 0) > 0) {
        $cut = (new DateTime('now', new DateTimeZone('UTC')))->modify('-' . (int) $f['recentDays'] . ' days')->format('Y-m-d H:i:s');
        $rq = $pdo->prepare("SELECT customerId, MAX(createdAt) AS d FROM sms_log WHERE nov = ? AND status = 'sent' AND createdAt >= ? GROUP BY customerId");
        $rq->execute([$nov, $cut]);
        foreach ($rq->fetchAll() as $x) $recent[(string) $x['customerId']] = (string) $x['d'];
    }
    $out = [];
    foreach ($byKey as $k => $r) {
        $c = $r['c'];
        $msisdn = sms_msisdn($c['elaqeNomre1'] ?? '');
        $vars = ['ad' => (string) $c['ad'], 'soyad' => (string) $c['soyad'], 'tam_ad' => trim($c['soyad'] . ' ' . $c['ad'] . ' ' . $c['ataAdi']),
            'muqavile' => (string) $c['nomre'], 'tarix' => period_fmt($today), 'mebleg' => sms_money($r['sched']), 'qaliq' => sms_money(max(0, $r['qaliq'])),
            'qrafik_borc' => sms_money($r['sched']), 'gecikme_ay' => (string) $r['gec']];
        $text = sms_render($tpl['metn'], $vars);
        $ban = $gBan ? 'Qadağa: bu növ SMS-lər ümumi dayandırılıb' : (isset($cBan[(string) $c['customerId']]) ? 'Qadağa: müştəriyə SMS göndərilmir' : '');
        $rd = $recent[(string) $c['customerId']] ?? '';
        $out[$k] = ['id' => $k, 'contract' => (string) $c['id'], 'customer' => (string) $c['customerId'], 'nos' => $r['nos'],
            'name' => $vars['tam_ad'], 'phone' => (string) ($c['elaqeNomre1'] ?? ''), 'msisdn' => $msisdn, 'status' => (string) ($c['statusId'] ?? ''),
            'col' => (string) ($c['currentCollectorId'] ?? ''), 'gec' => $r['gec'], 'qaliq' => $r['qaliq'], 'qrafik' => $r['sched'], 'lastPay' => (string) ($c['lastPay'] ?? ''),
            'ban' => $ban, 'recent' => $rd !== '' ? (new DateTime($rd, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Baku'))->format('Y-m-d H:i') : '',
            'text' => $text, 'parts' => sms_parts($text), 'tooLong' => strlen($text) > SMS_MAX_LEN];
    }
    return $out;
}
