<?php
// «Satış (mobil)» — satıcının yerində satış qeydi (sahə satışı) və satış SMS-i (QAYDALAR.md 44; plan: claude/PLAN-SATIS-MOBIL.md).
// permissions.php tərəfindən yüklənir. 1-ci mərhələ: yalnız yazılır (status 'new' — «yoxlanılmayıb»); ofisdə yoxlama/təsdiq,
// müştəri və müqavilənin yaradılması 2-ci mərhələdədir. Sahə satışı müqavilə DEYİL — heç bir hesabata (borc, plan, gecikmə, panel) düşmür.
//
// QAYDALAR:
//  * Yazmaq: ekran «Satış (mobil)» → Dəyişiklik VƏ istifadəçi satıcıya bağlı (users.salespersonId) — satıcı serverdə kontekstdən götürülür.
//  * Tarix — HƏMİŞƏ bu gün (Bakı); FİN 7 simvol (latın hərfi/rəqəm), nömrə — mobil (994 + 9 rəqəm), satış > 0, xidmət/çatdırılma ≥ 0,
//    vəsiqənin ön tərəfinin şəkli (JPEG/PNG, ≤ 3 MB), malın şəkli (1–3 ədəd, 1-ci məcburi; kind product1..3) və konum (GPS) MƏCBURİ. clientId ilə təkrar yazılmır (təkrar sorğuda əvvəlki nəticə).
//  * Müqaviləyə keçəndə (2-ci mərhələ): məbləğ = satış + xidmət, ilkin ödəniş = xidmət, borc = satış (borc düsturu dəyişmir).
//  * FİN üzrə yoxlama (yazmazdan əvvəl): bazadakı müştərinin adı, gecikmiş (qrafik üzrə) borcu və nömrə fərqi — yalnız XƏBƏRDARLIQ
//    (bloklamır). Bu, müqavilə əhatəsinə istisnadır: dəqiq FİN ilə yalnız bu yığcam məlumat qaytarılır (siyahı/axtarış yoxdur).
//  * Satış yazılıb commit olandan SONRA satış SMS-i (növ 'sale', yalnız bir aktiv şablon) daxil edilmiş nömrəyə; satış həmişə qalır.
//  * Şəkil ayrıca cədvəldə (field_sale_photos), açıq link yoxdur; loga şəkil yazılmır.

const FS_PHOTO_MAX = 3145728;   // baytla (deşifrədən sonra)
const FS_PRODUCT_MAX = 3;       // malın şəkli: ən az 1, ən çox 3

function fs_ensure($pdo) {
    static $done = false;
    if ($done) return;
    $my = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $cs = $my ? ' DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS field_sales (
        id CHAR(36) NOT NULL PRIMARY KEY, clientId CHAR(36) NOT NULL, createdAt DATETIME NOT NULL, tarix DATE NOT NULL,
        salespersonId CHAR(36) NOT NULL, userId VARCHAR(36) NULL, username VARCHAR(100) NULL,
        fin VARCHAR(7) NOT NULL, phone VARCHAR(20) NOT NULL, satis DECIMAL(12,2) NOT NULL, xidmet DECIMAL(12,2) NOT NULL,
        lat DECIMAL(10,7) NOT NULL, lng DECIMAL(10,7) NOT NULL, accuracy INT NULL,
        customerId CHAR(36) NULL, overdue DECIMAL(12,2) NULL, status VARCHAR(10) NOT NULL,
        reviewedAt DATETIME NULL, reviewedBy VARCHAR(100) NULL, rejectReason VARCHAR(255) NULL, contractId CHAR(36) NULL"
        . ($my ? ", UNIQUE KEY uq_fs_client (clientId), KEY ix_fs_sp (salespersonId), KEY ix_fs_status (status), KEY ix_fs_fin (fin)" : ", UNIQUE (clientId)") . ")" . $cs);
    $pdo->exec("CREATE TABLE IF NOT EXISTS field_sale_photos (
        id CHAR(36) NOT NULL PRIMARY KEY, fieldSaleId CHAR(36) NOT NULL, kind VARCHAR(10) NOT NULL, mime VARCHAR(30) NOT NULL,
        size INT NOT NULL, width INT NULL, height INT NULL, data MEDIUMTEXT NOT NULL, createdAt DATETIME NOT NULL"
        . ($my ? ", KEY ix_fsp_sale (fieldSaleId)" : "") . ")" . $cs);
    // OTP (QAYDALAR 47): bir satış (clientId) üçün bir sətir; kod — yalnız heş (password_hash); mətn — kod gizlədilmiş + tam mətnin sha256-ı
    $pdo->exec("CREATE TABLE IF NOT EXISTS field_sale_otps (
        id CHAR(36) NOT NULL PRIMARY KEY, clientId CHAR(36) NOT NULL, userId VARCHAR(36) NULL, salespersonId CHAR(36) NOT NULL,
        phone VARCHAR(20) NOT NULL, dataHash CHAR(64) NOT NULL, codeHash VARCHAR(255) NOT NULL, createdAt DATETIME NOT NULL, lastSentAt DATETIME NOT NULL,
        expiresAt DATETIME NOT NULL, sends INT NOT NULL, attempts INT NOT NULL, status VARCHAR(10) NOT NULL, metnMasked TEXT NULL, metnSha256 CHAR(64) NULL,
        providerId VARCHAR(40) NULL, verifiedAt DATETIME NULL, fieldSaleId CHAR(36) NULL"
        . ($my ? ", UNIQUE KEY uq_fso_client (clientId)" : ", UNIQUE (clientId)") . ")" . $cs);
    foreach (['otpStatus' => 'VARCHAR(10) NULL', 'otpId' => 'CHAR(36) NULL', 'otpVerifiedAt' => 'DATETIME NULL', 'otpSkipReason' => 'VARCHAR(255) NULL', 'blockOverride' => 'VARCHAR(255) NULL'] as $col => $def) {
        try { $pdo->query("SELECT $col FROM field_sales WHERE 1 = 0"); }
        catch (Throwable $e) { $pdo->exec("ALTER TABLE field_sales ADD COLUMN $col $def"); }
    }
    $done = true;
}

/* ---------- OTP: satışın müştəri tərəfindən təsdiqi (QAYDALAR 47) ----------
   Kodu SERVER yaradır (6 rəqəm, random_int), müştərinin daxil edilmiş nömrəsinə SMS (növ 'otp', şablonda {kod} məcburi; qadağa tətbiq
   olunmur — razılıq məcburidir). Kod 5 dəq. keçərlidir, 3 səhv cəhd, yenidən göndərmə ≥ 60 san. sonra, bir satışa ən çox 3 göndərmə.
   Kod satışın məlumatına bağlıdır (dataHash: FİN, nömrə, satış, xidmət, satıcı) — dəyişsə köhnə kod etibarsızdır. Satıcı kodu görmür;
   bazada və sms_log-da kod saxlanmır (heş və gizlədilmiş mətn + tam mətnin sha256-ı). SMS gəlmirsə satış OTP-siz yazıla bilər —
   səbəb MƏCBURİ, ofisdə «OTP-siz» nişanı. Satış SMS-i (növ 'sale') artıq göndərilmir — OTP SMS-i onu əvəz edir. */
const FS_OTP_TTL = 300, FS_OTP_RESEND = 60, FS_OTP_MAX_SENDS = 3, FS_OTP_MAX_ATTEMPTS = 3;

function fs_otp_hash($sp, $v) {
    return hash('sha256', implode('|', [$sp, $v['fin'], $v['phone'], number_format((float) $v['satis'], 2, '.', ''), number_format((float) $v['xidmet'], 2, '.', '')]));
}
function fs_otp_get($pdo, $clientId) {
    $st = $pdo->prepare("SELECT * FROM field_sale_otps WHERE clientId = ?"); $st->execute([(string) $clientId]);
    return $st->fetch() ?: null;
}
function fs_utc_ts($s) { return (new DateTime((string) $s, new DateTimeZone('UTC')))->getTimestamp(); }

// Kod göndər (və ya yenidən). $v — fs_validate_basic nəticəsi. Qaytarır cavab massivi; xətada fail().
function fs_otp_send($pdo, $ctx, $clientId, $sp, $v) {
    sms_ensure($pdo);
    $now = time();
    $o = fs_otp_get($pdo, $clientId);
    if ($o) {
        if ((string) $o['salespersonId'] !== $sp) fail(409, 'Bu sorğu artıq başqa satıcı üçün işlənib.');
        if ($o['status'] === 'verified') fail(409, 'Bu satış artıq OTP ilə təsdiqlənib.');
        $wait = FS_OTP_RESEND - ($now - fs_utc_ts($o['lastSentAt']));
        if ($wait > 0) fail(429, 'Yeni kodu ' . $wait . ' saniyə sonra göndərmək olar.');
        if ((int) $o['sends'] >= FS_OTP_MAX_SENDS) fail(429, 'Kod ' . FS_OTP_MAX_SENDS . ' dəfə göndərilib — limit bitib. SMS gəlmirsə satışı «OTP-siz» yazın (səbəb ilə).');
    }
    $t = $pdo->query("SELECT metn FROM sms_templates WHERE nov = 'otp' AND aktiv = 1 ORDER BY updatedAt DESC LIMIT 1")->fetchColumn();
    if ($t === false) fail(409, 'Aktiv OTP SMS şablonu yoxdur (SMS şablonları → növ «OTP»). Satışı «OTP-siz» yaza bilərsiniz.');
    $msisdn = sms_msisdn($v['phone']);
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $vars = ['fin' => $v['fin'], 'tarix' => period_fmt(baku_today()), 'mebleg' => sms_money($v['satis']), 'xidmet' => sms_money($v['xidmet']),
        'cemi' => sms_money((float) $v['satis'] + (float) $v['xidmet']), 'satici' => audit_ref_label($pdo, 'salespeople', $sp)];
    $text = sms_render($t, $vars + ['kod' => $code]);
    $masked = sms_render($t, $vars + ['kod' => '******']);
    if ($text === '' || strlen($text) > SMS_MAX_LEN) fail(409, 'OTP mətni boşdur və ya çox uzundur.');
    $id = $o ? $o['id'] : make_uuid();
    $nowS = gmdate('Y-m-d H:i:s', $now); $exp = gmdate('Y-m-d H:i:s', $now + FS_OTP_TTL);
    [$ok, $prov, $codeErr, $err] = sms_http_send($msisdn, $text);
    $hash = password_hash($code, PASSWORD_DEFAULT);
    if ($o) {
        $pdo->prepare("UPDATE field_sale_otps SET phone = ?, dataHash = ?, codeHash = ?, lastSentAt = ?, expiresAt = ?, sends = sends + 1, attempts = 0, status = ?, metnMasked = ?, metnSha256 = ?, providerId = ? WHERE id = ?")
            ->execute([$v['phone'], fs_otp_hash($sp, $v), $ok ? $hash : '', $nowS, $exp, $ok ? 'pending' : 'failed', $masked, hash('sha256', $text), $prov, $id]);
    } else {
        $pdo->prepare("INSERT INTO field_sale_otps (id, clientId, userId, salespersonId, phone, dataHash, codeHash, createdAt, lastSentAt, expiresAt, sends, attempts, status, metnMasked, metnSha256, providerId)
            VALUES (?,?,?,?,?,?,?,?,?,?,1,0,?,?,?,?)")->execute([$id, $clientId, (string) ($ctx['id'] ?? ''), $sp, $v['phone'], fs_otp_hash($sp, $v), $ok ? $hash : '', $nowS, $nowS, $exp,
            $ok ? 'pending' : 'failed', $masked, hash('sha256', $text), $prov]);
    }
    $code = null; $text = null;   // kod yaddaşda qalmasın
    sms_log_write($pdo, $ctx, ['nov' => 'otp', 'msisdn' => $msisdn, 'metn' => $masked, 'parts' => sms_parts($masked), 'status' => $ok ? 'sent' : 'failed',
        'providerId' => $prov, 'errorCode' => $codeErr, 'errorText' => $err, 'opId' => $id]);   // opId = OTP sətri: satış yazılanda fieldSaleId bağlanır
    $o2 = fs_otp_get($pdo, $clientId);
    if (!$ok) fail(502, 'Kod göndərilmədi: ' . $err . ((int) $o2['sends'] < FS_OTP_MAX_SENDS ? ' Bir az sonra yenidən cəhd edin və ya satışı «OTP-siz» yazın.' : ' Satışı «OTP-siz» yazın (səbəb ilə).'));
    return ['ok' => true, 'to' => '+' . $msisdn, 'ttl' => FS_OTP_TTL, 'resendIn' => FS_OTP_RESEND, 'sendsLeft' => FS_OTP_MAX_SENDS - (int) $o2['sends']];
}

// Satış yazılmazdan əvvəl kodun yoxlanması. Səhvdə cəhd sayı artır (ayrıca yazılır) və fail(). Uğurda OTP sətri qaytarılır.
function fs_otp_check($pdo, $clientId, $sp, $v, $code) {
    $o = fs_otp_get($pdo, $clientId);
    if (!$o || $o['status'] === 'failed') fail(400, 'Əvvəlcə müştəriyə kod göndərin.');
    if ((string) $o['salespersonId'] !== $sp) fail(409, 'Bu sorğu artıq başqa satıcı üçün işlənib.');
    if ($o['status'] === 'verified') return $o;
    if ($o['status'] === 'locked' || (int) $o['attempts'] >= FS_OTP_MAX_ATTEMPTS) fail(400, 'Səhv cəhdlərin sayı bitib — yeni kod göndərin.');
    if (time() > fs_utc_ts($o['expiresAt'])) fail(400, 'Kodun müddəti (5 dəqiqə) bitib — yeni kod göndərin.');
    if (!hash_equals((string) $o['dataHash'], fs_otp_hash($sp, $v))) fail(400, 'Kod göndəriləndən sonra satışın məlumatı (FİN, nömrə, məbləğ) dəyişib — yeni kod göndərin.');
    $code = preg_replace('/\D+/', '', (string) $code);
    if (strlen($code) !== 6 || !password_verify($code, (string) $o['codeHash'])) {
        $att = (int) $o['attempts'] + 1;
        $pdo->prepare("UPDATE field_sale_otps SET attempts = ?, status = ? WHERE id = ?")->execute([$att, $att >= FS_OTP_MAX_ATTEMPTS ? 'locked' : 'pending', $o['id']]);
        fail(400, $att >= FS_OTP_MAX_ATTEMPTS ? 'Kod səhvdir. Səhv cəhdlərin sayı bitib — yeni kod göndərin.' : 'Kod səhvdir (qalan cəhd: ' . (FS_OTP_MAX_ATTEMPTS - $att) . ').');
    }
    return $o;
}

function fs_norm_fin($v) { return strtoupper(preg_replace('/\s+/', '', (string) $v)); }
function fs_valid_fin($fin) { return (bool) preg_match('/^[0-9A-Z]{7}$/', $fin); }
// Nömrə saxlanma forması: 0 + 9 rəqəm (məs. 0557800707); mobil deyilsə ''
function fs_norm_phone($v) { $m = sms_msisdn($v); return $m === '' ? '' : '0' . substr($m, 3); }
function fs_money($v) {
    $s = str_replace([' ', ','], ['', '.'], trim((string) $v));
    if ($s === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $s)) return null;
    return round((float) $s, 2);
}
function fs_mask_phone($p) { $d = preg_replace('/\D+/', '', (string) $p); return strlen($d) < 4 ? '***' : substr($d, 0, 3) . ' *** ** ' . substr($d, -2); }

// FİN üzrə bazadakı müştəri (ilk tapılan; böyük/kiçik hərf və boşluq fərqsiz) və ya null
function fs_customer_by_fin($pdo, $fin) {
    $st = $pdo->prepare("SELECT id, soyad, ad, ataAdi, finKod, elaqeNomre1, elaqeNomre2 FROM customers WHERE UPPER(REPLACE(finKod, ' ', '')) = ? ORDER BY createdAt ASC");
    $st->execute([$fin]);
    $rows = $st->fetchAll();
    if (!$rows) return null;
    $r = $rows[0]; $r['_count'] = count($rows);
    return $r;
}

// Müştərinin açıq (bağlı olmayan) müqavilələri üzrə qrafik borcu (gecikmə) — bu günə görə
function fs_customer_overdue($pdo, $customerId) {
    $bid = contract_closed_id($pdo);
    $st = $pdo->prepare("SELECT id, nomre, tarix, meblag, ilkinOdenis, muddet FROM contracts WHERE customerId = ?" . ($bid !== '' ? " AND (statusId IS NULL OR statusId <> ?)" : ''));
    $st->execute($bid !== '' ? [(string) $customerId, $bid] : [(string) $customerId]);
    $today = baku_today(); $sum = 0.0; $n = 0;
    foreach ($st->fetchAll() as $c) {
        [$paid, $ret] = contract_status_sums($pdo, $c['id']);
        $m = (int) $c['muddet'];
        $monthly = $m > 0 ? max(0, ((float) $c['meblag'] - $ret - (float) $c['ilkinOdenis']) / $m) : 0;
        $sched = round(max(0, $monthly * schedule_due_count($c['tarix'], $m, $today) - $paid), 2);
        if ($sched > 0.009) { $sum += $sched; $n++; }
    }
    return [round($sum, 2), $n];
}

/* ---- Satış qadağası və məbləğ xəbərdarlığı (QAYDALAR 58) ----
   FİN-ə görə bazadakı BÜTÜN müştərilərin müqavilələri yoxlanır:
   1) statusu HAZIRDA «Məhkəmə» və ya «İcra» olan müqavilə varsa — satış olmaz;
   2) açıq (Bağlı olmayan) müqavilədə 4-dən çox taksit ödənilməyibsə (qrafik borcu ÷ aylıq taksit > 4, bu günə görə) — satış olmaz.
   Satıcıya ümumi mesaj (FS_BLOCK_MSG), səbəb — logda (FIELD_SALE_BLOCKED) və ofisdə.
   3) satış + xidmət/çatdırılma > 800 AZN — yalnız xəbərdarlıq (telefonda və ofis kartında). */
const FS_BLOCK_MSG = 'Bu müştəriyə satış etmək olmaz — ofislə əlaqə saxlayın.';
const FS_BLOCK_LATE_MONTHS = 4;
const FS_WARN_AMOUNT = 800;
// Bir müqavilənin risk qiyməti (eyni qayda mobil satışda, ofis təsdiqində və «FİN-siz riskli müştərilər» hesabatında).
// $paid, $ret — contract_status_sums mənasında; $sids — contract_status_ids. Qaytarır: ['court' => bool, 'late' => ödənilməmiş taksit sayı (float) | null, 'sched' => qrafik borcu]
function fs_contract_risk($c, $paid, $ret, $sids, $today) {
    $sid = (string) ($c['statusId'] ?? '');
    $court = array_values(array_filter([(string) ($sids['mehkeme'] ?? ''), (string) ($sids['icra'] ?? '')]));
    if ($sid !== '' && in_array($sid, $court, true)) return ['court' => true, 'late' => null, 'sched' => 0.0];
    $bid = (string) ($sids['bagli'] ?? '');
    $m = (int) $c['muddet'];
    if (($bid !== '' && $sid === $bid) || $m <= 0) return ['court' => false, 'late' => null, 'sched' => 0.0];   // bağlı / yarımçıq — qrafik yoxdur
    $monthly = max(0, ((float) $c['meblag'] - $ret - (float) $c['ilkinOdenis']) / $m);
    if ($monthly < 0.01) return ['court' => false, 'late' => null, 'sched' => 0.0];
    $sched = max(0, $monthly * schedule_due_count($c['tarix'], $m, $today) - $paid);
    $n = $sched / $monthly;
    return ['court' => false, 'late' => $n > FS_BLOCK_LATE_MONTHS + 1e-6 ? round($n, 1) : null, 'sched' => round($sched, 2)];
}
// Müştəri id-ləri üzrə qadağa. Qaytarır: ['blocked' => bool, 'reasons' => [mətnlər], 'court' => [№], 'late' => [[№, taksit sayı]]]
function fs_block_for_customers($pdo, array $cids) {
    $out = ['blocked' => false, 'reasons' => [], 'court' => [], 'late' => []];
    $cids = array_values(array_unique(array_filter(array_map('strval', $cids), 'strlen')));
    if (!$cids) return $out;
    $sids = contract_status_ids($pdo);
    $in = implode(',', array_fill(0, count($cids), '?'));
    $st = $pdo->prepare("SELECT id, nomre, tarix, meblag, ilkinOdenis, muddet, statusId FROM contracts WHERE customerId IN ($in)");
    $st->execute($cids);
    $today = baku_today();
    foreach ($st->fetchAll() as $c) {
        [$paid, $ret] = contract_status_sums($pdo, $c['id']);
        $k = fs_contract_risk($c, $paid, $ret, $sids, $today);
        if ($k['court']) $out['court'][] = (string) $c['nomre'];
        elseif ($k['late'] !== null) $out['late'][] = [(string) $c['nomre'], $k['late']];
    }
    if ($out['court']) $out['reasons'][] = 'Məhkəmə/İcra statusunda müqavilə: ' . implode(', ', $out['court']);
    if ($out['late']) $out['reasons'][] = FS_BLOCK_LATE_MONTHS . '-dən çox taksit ödənilməyib: ' . implode(', ', array_map(fn($x) => $x[0] . ' (' . str_replace('.', ',', (string) $x[1]) . ')', $out['late']));
    $out['blocked'] = (bool) $out['reasons'];
    return $out;
}
// Müştəri(lər)in açıq (Bağlı olmayan) müqavilələri üzrə ümumi qalıq borc: [cəm, açıq müqavilə sayı] (QAYDALAR 59)
// Qalıq = satış − geri qaytarma − ilkin − ödənişlər (endirim daxil), mənfi olmur. Yarımçıq (müddətsiz) müqavilə də borcdur — daxildir.
function fs_customer_debt($pdo, array $cids) {
    $cids = array_values(array_unique(array_filter(array_map('strval', $cids), 'strlen')));
    if (!$cids) return [0.0, 0];
    $bid = (string) (contract_status_ids($pdo)['bagli'] ?? '');
    $in = implode(',', array_fill(0, count($cids), '?'));
    $st = $pdo->prepare("SELECT id, meblag, ilkinOdenis FROM contracts WHERE customerId IN ($in)" . ($bid !== '' ? " AND (statusId IS NULL OR statusId <> ?)" : ''));
    $st->execute($bid !== '' ? array_merge($cids, [$bid]) : $cids);
    $sum = 0.0; $n = 0;
    foreach ($st->fetchAll() as $c) {
        [$paid, $ret] = contract_status_sums($pdo, $c['id']);
        $sum += max(0, (float) $c['meblag'] - $ret - (float) $c['ilkinOdenis'] - $paid); $n++;
    }
    return [round($sum, 2), $n];
}
// FİN üzrə bazadakı BÜTÜN müştərilərin ümumi qalıq borcu: ['sum' => , 'contracts' => ] (ofis kartı)
function fs_fin_debt($pdo, $fin) {
    $ids = $pdo->prepare("SELECT id FROM customers WHERE UPPER(REPLACE(finKod, ' ', '')) = ?");
    $ids->execute([$fin]);
    [$s, $n] = fs_customer_debt($pdo, array_column($ids->fetchAll(), 'id'));
    return ['sum' => $s, 'contracts' => $n];
}
// FİN-ə görə bazadakı BÜTÜN müştərilər üzrə qadağa
function fs_sale_block($pdo, $fin) {
    $ids = $pdo->prepare("SELECT id FROM customers WHERE UPPER(REPLACE(finKod, ' ', '')) = ?");
    $ids->execute([$fin]);
    return fs_block_for_customers($pdo, array_column($ids->fetchAll(), 'id'));
}
// Qadağa varsa: loga yazır (səbəb ilə) və satıcıya ümumi mesajla 409
function fs_block_or_fail($pdo, $fin, $stage) {
    $b = fs_sale_block($pdo, $fin);
    if (!$b['blocked']) return;
    try {
        audit_event($pdo, 'FIELD_SALE_BLOCKED', 'Mobil satış qadağan edildi (' . $stage . '): FİN ' . $fin . ' — ' . implode('; ', $b['reasons']), ['entity' => 'field_sales', 'entityLabel' => $fin]);
    } catch (Throwable $e) { error_log('fs_block audit: ' . $e->getMessage()); }
    fail(409, FS_BLOCK_MSG);
}

// Yazmazdan əvvəl göstəriləcək yoxlama (xəbərdarlıqlar). $phone — daxil edilmiş nömrə (fərq üçün), boş ola bilər.
// $office=true — ofis kartı üçün: qadağanın səbəbi də qaytarılır; satıcıya isə yalnız ümumi mesaj (QAYDALAR 58)
function fs_lookup($pdo, $fin, $phone, $office = false) {
    $cu = fs_customer_by_fin($pdo, $fin);
    if (!$cu) return ['found' => false];
    $blk = fs_sale_block($pdo, $fin);
    if ($blk['blocked'] && !$office) return ['found' => true, 'blocked' => true, 'msg' => FS_BLOCK_MSG];
    [$od, $odn] = fs_customer_overdue($pdo, $cu['id']);
    $p1 = fs_norm_phone($cu['elaqeNomre1'] ?? '');
    $np = fs_norm_phone($phone);
    $cur = trim((string) ($cu['elaqeNomre1'] ?? ''));
    return ['found' => true, 'name' => audit_full_name($cu), 'overdue' => $od, 'overdueContracts' => $odn,
        'phoneDiff' => $np !== '' && $cur !== '' && $p1 !== $np, 'phoneMasked' => $cur !== '' ? fs_mask_phone($cur) : '', 'many' => (int) $cu['_count'] > 1]
        + ($office ? ['blockReasons' => $blk['reasons'], 'debt' => fs_fin_debt($pdo, $fin)] : []);
}

// Şəkil: data URL (image/jpeg | image/png, base64) → [mime, base64, size, w, h] və ya xəta mətni (string)
function fs_photo_parse($dataUrl) {
    if (!is_string($dataUrl) || !preg_match('#^data:(image/(?:jpeg|png));base64,([A-Za-z0-9+/=\r\n]+)$#', $dataUrl, $m)) return 'Vəsiqənin şəklini çəkin (JPEG və ya PNG).';
    $bin = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
    if ($bin === false || $bin === '') return 'Şəkil oxunmadı — yenidən çəkin.';
    if (strlen($bin) > FS_PHOTO_MAX) return 'Şəkil çox böyükdür (ən çox 3 MB).';
    try { $info = @getimagesizefromstring($bin); } catch (Throwable $e) { $info = false; }   // pozuq fayl — xəbərdarlıq istisnaya çevrilir
    if (!$info || !in_array($info['mime'] ?? '', ['image/jpeg', 'image/png'], true)) return 'Şəkil oxunmadı — yenidən çəkin.';
    if ((int) $info[0] < 200 || (int) $info[1] < 200) return 'Şəkil çox kiçikdir — yenidən çəkin.';
    return [$info['mime'], base64_encode($bin), strlen($bin), (int) $info[0], (int) $info[1]];
}

// Daxil olan sahələrin yoxlanması: [xəta mətni | '', təmiz dəyərlər]
// FİN, nömrə, məbləğlər (OTP göndərmək üçün də): [xəta | '', ['fin', 'phone', 'satis', 'xidmet']]
function fs_validate_basic($body) {
    $fin = fs_norm_fin($body['fin'] ?? '');
    if (!fs_valid_fin($fin)) return ['FİN 7 simvol olmalıdır (latın hərfləri və rəqəmlər).', null];
    $phone = fs_norm_phone($body['phone'] ?? '');
    if ($phone === '') return ['Mobil nömrəni düzgün daxil edin (məs. 055 780 07 07).', null];
    $satis = fs_money($body['satis'] ?? '');
    if ($satis === null || $satis <= 0) return ['Satış məbləğini düzgün daxil edin (məs. 950 və ya 950,50).', null];
    if ($satis > 1000000) return ['Satış məbləği çox böyükdür.', null];
    $xv = trim((string) ($body['xidmet'] ?? ''));
    $xidmet = $xv === '' ? 0.0 : fs_money($xv);
    if ($xidmet === null || $xidmet < 0) return ['Xidmət/çatdırılma məbləğini düzgün daxil edin (0 ola bilər).', null];
    if ($xidmet > 1000000) return ['Xidmət/çatdırılma məbləği çox böyükdür.', null];
    return ['', ['fin' => $fin, 'phone' => $phone, 'satis' => $satis, 'xidmet' => $xidmet]];
}
function fs_validate($body) {
    [$e0, $b0] = fs_validate_basic($body);
    if ($e0 !== '') return [$e0, null];
    ['fin' => $fin, 'phone' => $phone, 'satis' => $satis, 'xidmet' => $xidmet] = $b0;
    $lat = $body['lat'] ?? null; $lng = $body['lng'] ?? null;
    if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180 || ((float) $lat == 0 && (float) $lng == 0)) {
        return ['Konum (GPS) alınmayıb — telefonda konumu açın və yenidən cəhd edin.', null];
    }
    $acc = isset($body['acc']) && is_numeric($body['acc']) ? (int) max(0, min(100000, round((float) $body['acc']))) : null;
    $photo = fs_photo_parse($body['photo'] ?? null);
    if (is_string($photo)) return [$photo, null];
    $pr = $body['products'] ?? [];
    if (!is_array($pr) || !$pr) return ['Malın şəklini çəkin (ən az 1).', null];
    if (count($pr) > FS_PRODUCT_MAX) return ['Malın ən çox ' . FS_PRODUCT_MAX . ' şəkli ola bilər.', null];
    $products = [];
    foreach (array_values($pr) as $i => $x) {
        $pp = fs_photo_parse($x);
        if (is_string($pp)) return ['Malın ' . ($i + 1) . '-ci şəkli: ' . $pp, null];
        $products[] = $pp;
    }
    return ['', ['fin' => $fin, 'phone' => $phone, 'satis' => $satis, 'xidmet' => $xidmet, 'lat' => round((float) $lat, 7), 'lng' => round((float) $lng, 7), 'acc' => $acc, 'photo' => $photo, 'products' => $products]];
}

function fs_out_row($pdo, $r) {
    return ['id' => $r['id'], 'tarix' => (string) $r['tarix'], 'fin' => $r['fin'], 'phone' => $r['phone'], 'satis' => (float) $r['satis'], 'xidmet' => (float) $r['xidmet'],
        'cemi' => round((float) $r['satis'] + (float) $r['xidmet'], 2), 'status' => $r['status'],
        'otp' => (string) ($r['otpStatus'] ?? ''), 'otpSkipReason' => (string) ($r['otpSkipReason'] ?? ''),
        'salesperson' => audit_ref_label($pdo, 'salespeople', $r['salespersonId'])];
}

// Satış SMS-i (növ 'sale'): satış artıq yazılıb. Qaytarır ['status' => sent|failed|skipped, 'text' => istifadəçiyə mesaj]
function fs_sale_sms($pdo, $ctx, $fs) {
    sms_ensure($pdo);
    $ex = fs_sale_sms_status($pdo, $fs['id']);
    if ($ex !== null) return $ex;   // bir satışa bir SMS
    $e = ['nov' => 'sale', 'fieldSaleId' => $fs['id'], 'customerId' => $fs['customerId'] ?: null, 'parts' => 0];
    $skip = function ($why) use ($pdo, $ctx, &$e) { $e['status'] = 'skipped'; $e['errorText'] = $why; sms_log_write($pdo, $ctx, $e); return ['status' => 'skipped', 'text' => 'SMS göndərilmədi: ' . $why]; };
    $why = sms_banned($pdo, 'sale', (string) ($fs['customerId'] ?? ''), '');
    if ($why !== '') return $skip($why);
    $t = $pdo->query("SELECT metn FROM sms_templates WHERE nov = 'sale' AND aktiv = 1 ORDER BY updatedAt DESC LIMIT 1")->fetchColumn();
    if ($t === false) return $skip('Aktiv satış şablonu yoxdur');
    $msisdn = sms_msisdn($fs['phone']);
    if ($msisdn === '') return $skip('Nömrə mobil deyil');
    $vars = ['fin' => $fs['fin'], 'tarix' => period_fmt((string) $fs['tarix']), 'mebleg' => sms_money($fs['satis']), 'xidmet' => sms_money($fs['xidmet']),
        'cemi' => sms_money((float) $fs['satis'] + (float) $fs['xidmet']), 'satici' => audit_ref_label($pdo, 'salespeople', $fs['salespersonId'])];
    $text = sms_render($t, $vars);
    if ($text === '' || strlen($text) > SMS_MAX_LEN) return $skip('Mətn boşdur və ya çox uzundur (' . strlen($text) . ' > ' . SMS_MAX_LEN . ')');
    $e['msisdn'] = $msisdn; $e['metn'] = $text; $e['parts'] = sms_parts($text);
    [$ok, $prov, $code, $err] = sms_http_send($msisdn, $text);
    $e['status'] = $ok ? 'sent' : 'failed'; $e['providerId'] = $prov; $e['errorCode'] = $code; $e['errorText'] = $err;
    sms_log_write($pdo, $ctx, $e);
    return $ok ? ['status' => 'sent', 'text' => 'SMS göndərildi: +' . $msisdn] : ['status' => 'failed', 'text' => 'SMS göndərilmədi: ' . $err];
}
function fs_sale_sms_status($pdo, $fieldSaleId) {
    sms_ensure($pdo);
    $st = $pdo->prepare("SELECT status, msisdn, errorText FROM sms_log WHERE fieldSaleId = ? AND nov = 'sale' ORDER BY createdAt DESC LIMIT 1");
    $st->execute([(string) $fieldSaleId]);
    $r = $st->fetch();
    if (!$r) return null;
    return $r['status'] === 'sent' ? ['status' => 'sent', 'text' => 'SMS göndərildi: +' . $r['msisdn']] : ['status' => $r['status'], 'text' => 'SMS göndərilmədi: ' . $r['errorText']];
}

/* ---------- 2-ci mərhələ: ofisdə yoxlama (QAYDALAR 45) ----------
   Ekran «Sahə satışlarının yoxlanması» (`field-sales-review`): Baxış — siyahı, kart, vəsiqə şəkli; Dəyişiklik — təsdiq / rədd.
   Təsdiq (BİR tranzaksiya, bir opId): FİN (yoxlayıcı düzəldə bilər — loga) üzrə müştəri: varsa ona bağlanır və nömrəsi yenilənir
   (yeni → «Əlaqə nömrəsi 1», köhnə → «Əlaqə nömrəsi 2», 2-ci dolu olsa da); yoxdursa YARIMÇIQ müştəri (FİN + nömrə). Müqavilə:
   nömrəsiz, müddətsiz (yarımçıq), tarix = satış günü, satıcı, məbləğ = satış + xidmət, ilkin ödəniş = xidmət, status Normal.
   Satış tarixi bağlanmış hesabat ayına düşsə də təsdiq olunur (logda qeyd). Rədd — səbəb məcburi.
   YARIMÇIQ müqavilə (fieldSaleId var VƏ nömrə boş və ya müddət ≤ 0) hesabatlara düşmür (fs_complete_sql); nömrə/müddət yazılanda
   adi müqaviləyə çevrilir. Yarımçıq müştəri — sahə satışından yaranıb və adı (soyad, ad) boşdur. */
const FS_STATUS = ['new' => 'Yoxlanılmayıb', 'approved' => 'Təsdiqlənib', 'rejected' => 'Rədd edilib'];

function fs_complete_sql($a) {
    return "($a.fieldSaleId IS NULL OR $a.fieldSaleId = '' OR (COALESCE($a.nomre, '') <> '' AND COALESCE($a.muddet, 0) > 0))";
}
function fs_contract_incomplete($row) {
    return is_array($row) && (string) ($row['fieldSaleId'] ?? '') !== '' && (trim((string) ($row['nomre'] ?? '')) === '' || (int) ($row['muddet'] ?? 0) <= 0);
}

function fs_review_need($pdo, $ctx, $level, $what) {
    if (!authz_can($ctx, 'field-sales-review', $level)) {
        audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: Sahə satışlarının yoxlanması — ' . $what, ['entity' => 'field_sales']);
        fail(403, $level >= 2 ? 'Təsdiq / rədd üçün «Sahə satışlarının yoxlanması» ekranında «Dəyişiklik» hüququ lazımdır.' : 'Bu ekrana icazəniz yoxdur.');
    }
}

// Siyahı. $f: status ('' = hamısı), from, to (satış tarixi), satici
function fs_review_list($pdo, $ctx, $f) {
    [$sSql, $p] = authz_field_sale_scope($ctx, 'fs', 'rv');
    $w = [$sSql];
    if ($f['status'] !== '') { $w[] = 'fs.status = :st'; $p[':st'] = $f['status']; }
    if ($f['from'] !== '') { $w[] = 'fs.tarix >= :fr'; $p[':fr'] = $f['from']; }
    if ($f['to'] !== '') { $w[] = 'fs.tarix <= :to'; $p[':to'] = $f['to']; }
    if ($f['satici'] !== '') { $w[] = 'fs.salespersonId = :sp'; $p[':sp'] = $f['satici']; }
    if (($f['otp'] ?? '') === 'verified') $w[] = "fs.otpStatus = 'verified'";
    elseif (($f['otp'] ?? '') === 'skipped') $w[] = "fs.otpStatus = 'skipped'";
    elseif (($f['otp'] ?? '') === 'none') $w[] = "(fs.otpStatus IS NULL OR fs.otpStatus = '')";
    $st = $pdo->prepare("SELECT fs.*, c.nomre AS cNomre, c.muddet AS cMuddet, cu.soyad, cu.ad, cu.ataAdi
        FROM field_sales fs LEFT JOIN contracts c ON c.id = fs.contractId LEFT JOIN customers cu ON cu.id = fs.customerId
        WHERE " . implode(' AND ', $w) . " ORDER BY fs.createdAt DESC LIMIT 2000");
    $st->execute($p);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = fs_review_row($pdo, $r);
    }
    return $out;
}
function fs_review_row($pdo, $r) {
    $at = (new DateTime($r['createdAt'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Baku'))->format('Y-m-d H:i');
    $rv = $r['reviewedAt'] ? (new DateTime($r['reviewedAt'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Baku'))->format('Y-m-d H:i') : '';
    return ['id' => $r['id'], 'at' => $at, 'tarix' => (string) $r['tarix'], 'fin' => $r['fin'], 'phone' => $r['phone'], 'satis' => (float) $r['satis'], 'xidmet' => (float) $r['xidmet'],
        'cemi' => round((float) $r['satis'] + (float) $r['xidmet'], 2), 'sp' => (string) $r['salespersonId'], 'salesperson' => audit_ref_label($pdo, 'salespeople', $r['salespersonId']),
        'user' => (string) ($r['username'] ?? ''), 'status' => $r['status'], 'customer' => (string) ($r['customerId'] ?? ''),
        'customerName' => trim(audit_full_name($r)), 'contract' => (string) ($r['contractId'] ?? ''),
        'contractNo' => (string) ($r['cNomre'] ?? ''), 'incomplete' => (string) ($r['contractId'] ?? '') !== '' && (trim((string) ($r['cNomre'] ?? '')) === '' || (int) ($r['cMuddet'] ?? 0) <= 0),
        'lat' => (float) $r['lat'], 'lng' => (float) $r['lng'], 'acc' => $r['accuracy'] !== null ? (int) $r['accuracy'] : null,
        'overdueAtSale' => $r['overdue'] !== null ? (float) $r['overdue'] : null,
        'overLimit' => round((float) $r['satis'] + (float) $r['xidmet'], 2) > FS_WARN_AMOUNT,   // 800 AZN-dən çox (QAYDALAR 58)
        'blockOverride' => (string) ($r['blockOverride'] ?? ''),
        'reviewedAt' => $rv, 'reviewedBy' => (string) ($r['reviewedBy'] ?? ''), 'rejectReason' => (string) ($r['rejectReason'] ?? ''),
        'otp' => (string) ($r['otpStatus'] ?? ''), 'otpSkipReason' => (string) ($r['otpSkipReason'] ?? ''),
        'otpAt' => !empty($r['otpVerifiedAt']) ? (new DateTime($r['otpVerifiedAt'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Baku'))->format('Y-m-d H:i:s') : ''];
}
// Bir satış (əhatə daxilində) və ya null
function fs_review_get($pdo, $ctx, $id) {
    [$sSql, $p] = authz_field_sale_scope($ctx, 'fs', 'rg');
    $st = $pdo->prepare("SELECT fs.*, c.nomre AS cNomre, c.muddet AS cMuddet, cu.soyad, cu.ad, cu.ataAdi
        FROM field_sales fs LEFT JOIN contracts c ON c.id = fs.contractId LEFT JOIN customers cu ON cu.id = fs.customerId WHERE fs.id = :id AND $sSql");
    $st->execute(array_merge($p, [':id' => (string) $id]));
    return $st->fetch() ?: null;
}

// Logda op konteksti (bir əməliyyat) — audit_insert X-Op-Id başlığından oxuyur
function fs_op_begin($label) {
    $op = make_uuid();
    $_SERVER['HTTP_X_OP_ID'] = $op; $_SERVER['HTTP_X_OP_LABEL'] = rawurlencode($label);
    return $op;
}

/* ---- Oxşar müştərilər və «Bu müştəriyə bağla» (QAYDALAR 59) ----
   FİN bazada yoxdursa, eyni adam FİN-siz qeydə alınmış ola bilər. Ofis kartında:
   * telefonla (avtomatik, satışın nömrəsi — son 9 rəqəm) və soyad + ad (+ ata adı, yazılıbsa) ilə axtarış;
   * yalnız istifadəçinin ƏHATƏSİNDƏKİ müştərilər göstərilir (authz_contract_scope / createdBy); kənardakıların yalnız SAYI;
   * hər tapılan müştəri üçün qadağa səbəbləri (fs_block_for_customers) — ofis görür;
   * «Bu müştəriyə bağla»: FİN-i boş olan müştərinin kartına satışın FİN-i yazılır, satış ona bağlanır (log: müştəri dəyişikliyi + FIELD_SALE_LINK).
     Bundan sonra təsdiqdə qadağa yoxlaması həmin müştərinin müqavilələrini də əhatə edir. */
const FS_SIMILAR_MAX = 20;
function fs_similar($pdo, $ctx, $r, $soyad, $ad, $ata) {
    $soyad = trim((string) $soyad); $ad = trim((string) $ad); $ata = trim((string) $ata);
    $where = []; $p = [];
    $msisdn = sms_msisdn((string) $r['phone']);
    if ($msisdn !== '') {
        $d9 = substr($msisdn, 3);
        $clean = function ($col) { return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($col,''),' ',''),'-',''),'(',''),')',''),'+','')"; };
        $where[] = '(' . $clean('cu.elaqeNomre1') . ' LIKE :ph1 OR ' . $clean('cu.elaqeNomre2') . ' LIKE :ph2)';
        $p[':ph1'] = '%' . $d9; $p[':ph2'] = '%' . $d9;
    }
    if ($soyad !== '' && $ad !== '') {
        $w = 'LOWER(TRIM(cu.soyad)) = :sy AND LOWER(TRIM(cu.ad)) = :ad';
        $p[':sy'] = mb_strtolower($soyad); $p[':ad'] = mb_strtolower($ad);
        if ($ata !== '') { $w .= ' AND LOWER(TRIM(cu.ataAdi)) LIKE :ata'; $p[':ata'] = addcslashes(mb_strtolower($ata), '%_\\') . '%'; }
        $where[] = '(' . $w . ')';
    }
    if (!$where) return ['rows' => [], 'hidden' => 0, 'byName' => false];
    $st = $pdo->prepare("SELECT cu.id, cu.soyad, cu.ad, cu.ataAdi, cu.finKod, cu.elaqeNomre1, cu.elaqeNomre2, cu.createdBy FROM customers cu
        WHERE (" . implode(' OR ', $where) . ") ORDER BY cu.soyad, cu.ad LIMIT 200");
    $st->execute($p);
    $rows = []; $hidden = 0;
    foreach ($st->fetchAll() as $cu) {
        if (!authz_customer_visible($pdo, $ctx, $cu['id'])) { $hidden++; continue; }
        if (count($rows) >= FS_SIMILAR_MAX) continue;
        $fin = fs_norm_fin($cu['finKod'] ?? '');
        $by = [];
        $n1 = sms_msisdn((string) $cu['elaqeNomre1']); $n2 = sms_msisdn((string) $cu['elaqeNomre2']);
        if ($msisdn !== '' && ($n1 === $msisdn || $n2 === $msisdn)) $by[] = 'telefon';
        if ($soyad !== '' && $ad !== '' && mb_strtolower(trim((string) $cu['soyad'])) === mb_strtolower($soyad) && mb_strtolower(trim((string) $cu['ad'])) === mb_strtolower($ad)) $by[] = 'ad';
        if (!$by) $by[] = 'telefon';
        $cn = $pdo->prepare("SELECT nomre FROM contracts WHERE customerId = ? ORDER BY tarix DESC"); $cn->execute([$cu['id']]);
        $blk = fs_block_for_customers($pdo, [$cu['id']]);
        $rows[] = ['id' => $cu['id'], 'name' => audit_full_name($cu), 'fin' => $fin, 'phones' => array_values(array_filter([(string) $cu['elaqeNomre1'], (string) $cu['elaqeNomre2']], 'strlen')),
            'by' => $by, 'contracts' => array_values(array_filter(array_column($cn->fetchAll(), 'nomre'), 'strlen')),
            'blocked' => $blk['blocked'], 'blockReasons' => $blk['reasons'], 'debt' => fs_customer_debt($pdo, [$cu['id']])[0],
            'canLink' => $fin === '' && $r['status'] === 'new' && (string) ($r['customerId'] ?? '') === ''];
    }
    return ['rows' => $rows, 'hidden' => $hidden, 'byName' => $soyad !== '' && $ad !== ''];
}

function fs_link($pdo, $ctx, $id, $customerId, $finIn) {
    global $SCHEMA;
    $r = fs_review_get($pdo, $ctx, $id);
    if (!$r) fail(404, 'Satış tapılmadı və ya əhatənizdə deyil.');
    if ($r['status'] !== 'new') fail(409, 'Bu satış artıq ' . mb_strtolower(FS_STATUS[$r['status']] ?? $r['status']) . '.');
    if ((string) ($r['customerId'] ?? '') !== '') fail(409, 'Satış artıq müştəriyə bağlanıb.');
    $fin = $finIn === null || trim((string) $finIn) === '' ? $r['fin'] : fs_norm_fin($finIn);
    if (!fs_valid_fin($fin)) fail(400, 'FİN 7 simvol olmalıdır (latın hərfləri və rəqəmlər).');
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', (string) $customerId) || !authz_customer_visible($pdo, $ctx, $customerId)) fail(404, 'Müştəri tapılmadı və ya əhatənizdə deyil.');
    $ex = fs_customer_by_fin($pdo, $fin);
    if ($ex && $ex['id'] !== $customerId) fail(409, 'Bu FİN artıq bazada başqa müştəridədir — bağlamaq lazım deyil, təsdiqdə həmin müştəri götürüləcək.');
    $op = fs_op_begin('Sahə satışının müştəriyə bağlanması');
    $pdo->beginTransaction();
    try {
        $cs = $pdo->prepare("SELECT * FROM customers WHERE id = ?" . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '')); $cs->execute([$customerId]);
        $row = $cs->fetch();
        if (!$row) throw new RuntimeException('Müştəri tapılmadı.');
        $old = row_out($row, $SCHEMA['customers']);
        $cur = fs_norm_fin($old['finKod'] ?? '');
        if ($cur !== '' && $cur !== $fin) throw new RuntimeException('Bu müştərinin FİN-i fərqlidir (' . $cur . ') — bağlamaq olmaz.');
        if ($cur === '') {
            $pdo->prepare("UPDATE customers SET finKod = ? WHERE id = ?")->execute([$fin, $customerId]);
            $cs = $pdo->prepare("SELECT * FROM customers WHERE id = ?"); $cs->execute([$customerId]);
            audit_log_update($pdo, 'customers', $SCHEMA['customers'], $old, row_out($cs->fetch(), $SCHEMA['customers']));
        }
        $u = $pdo->prepare("UPDATE field_sales SET customerId = ?, fin = ? WHERE id = ? AND status = 'new' AND (customerId IS NULL OR customerId = '')");
        $u->execute([$customerId, $fin, $r['id']]);
        if ($u->rowCount() !== 1) throw new RuntimeException('Satış artıq dəyişib — yeniləyin.');
        $name = audit_full_name($old);
        $ch = [['l' => 'Müştəri', 'n' => $name], ['l' => 'Müştərinin FİN-i', 'o' => $cur, 'n' => $fin]];
        if ($fin !== $r['fin']) $ch[] = ['l' => 'FİN (yoxlayıcı düzəltdi)', 'o' => $r['fin'], 'n' => $fin];
        audit_insert($pdo, ['action' => 'FIELD_SALE_LINK', 'entity' => 'field_sales', 'entityId' => $r['id'], 'entityLabel' => 'FİN ' . $fin . ' — ' . sms_money($r['satis']) . ' ₼',
            'summary' => 'Sahə satışı mövcud müştəriyə bağlandı: ' . $name . ' (FİN ' . $fin . ($cur === '' ? ' karta yazıldı' : '') . ')', 'changes' => $ch]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); if ($e instanceof RuntimeException) fail(409, $e->getMessage()); throw $e; }
    return fs_review_row($pdo, fs_review_get($pdo, $ctx, $id));
}

function fs_reject($pdo, $ctx, $id, $reason) {
    $reason = trim((string) $reason);
    if ($reason === '') fail(400, 'Rədd səbəbini yazın.');
    $reason = mb_substr($reason, 0, 250);
    $r = fs_review_get($pdo, $ctx, $id);
    if (!$r) fail(404, 'Satış tapılmadı və ya əhatənizdə deyil.');
    if ($r['status'] !== 'new') fail(409, 'Bu satış artıq ' . mb_strtolower(FS_STATUS[$r['status']] ?? $r['status']) . '.');
    $pdo->beginTransaction();
    try {
        $u = $pdo->prepare("UPDATE field_sales SET status = 'rejected', reviewedAt = ?, reviewedBy = ?, rejectReason = ? WHERE id = ? AND status = 'new'");
        $u->execute([gmdate('Y-m-d H:i:s'), (string) ($ctx['username'] ?? ''), $reason, $r['id']]);
        if ($u->rowCount() !== 1) throw new RuntimeException('Bu satış artıq yoxlanılıb.');
        audit_insert($pdo, ['action' => 'FIELD_SALE_REJECT', 'entity' => 'field_sales', 'entityId' => $r['id'], 'entityLabel' => 'FİN ' . $r['fin'] . ' — ' . sms_money($r['satis']) . ' ₼',
            'summary' => 'Sahə satışı rədd edildi: FİN ' . $r['fin'] . ' — ' . $reason, 'changes' => [['l' => 'Status', 'o' => FS_STATUS['new'], 'n' => FS_STATUS['rejected']], ['l' => 'Səbəb', 'n' => $reason]]]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); if ($e instanceof RuntimeException) fail(409, $e->getMessage()); throw $e; }
    return fs_review_row($pdo, fs_review_get($pdo, $ctx, $id));
}

// Təsdiq. Qadağa (fs_sale_block — FİN üzrə, bağlanmış müştəri daxil) varsa: adi təsdiq olmur («ofislə/rəhbərlə əlaqə»);
// istisna yalnız «Bloklu mobil satışı təsdiq» (fs-block-approve) hüququ ilə VƏ səbəb yazılaraq (QAYDALAR 59).
const FS_OVERRIDE_EXTRA = 'fs-block-approve';
function fs_approve($pdo, $ctx, $id, $finIn, $override = null) {
    global $SCHEMA;
    $r = fs_review_get($pdo, $ctx, $id);
    if (!$r) fail(404, 'Satış tapılmadı və ya əhatənizdə deyil.');
    if ($r['status'] !== 'new') fail(409, 'Bu satış artıq ' . mb_strtolower(FS_STATUS[$r['status']] ?? $r['status']) . '.');
    $fin = $finIn === null || trim((string) $finIn) === '' ? $r['fin'] : fs_norm_fin($finIn);
    if (!fs_valid_fin($fin)) fail(400, 'FİN 7 simvol olmalıdır (latın hərfləri və rəqəmlər).');
    if ((string) ($r['customerId'] ?? '') !== '') {   // əvvəlcədən müştəriyə bağlanıb — FİN həmin müştərininki olmalıdır
        $lc = $pdo->prepare("SELECT finKod FROM customers WHERE id = ?"); $lc->execute([$r['customerId']]);
        $lf = $lc->fetchColumn();
        if ($lf === false || fs_norm_fin($lf) !== $fin) fail(409, 'Satış bağlandığı müştərinin FİN-i ilə uyğun gəlmir — FİN-i dəyişməyin.');
    }
    $blk = fs_sale_block($pdo, $fin);
    $ovr = '';
    if ($blk['blocked']) {
        $ovr = trim((string) $override);
        if ($ovr === '') {
            try { audit_event($pdo, 'FIELD_SALE_BLOCKED', 'Sahə satışının təsdiqi dayandırıldı: FİN ' . $fin . ' — ' . implode('; ', $blk['reasons']), ['entity' => 'field_sales', 'entityId' => $r['id'], 'entityLabel' => 'FİN ' . $fin]); }
            catch (Throwable $e) { error_log('fs_approve block audit: ' . $e->getMessage()); }
            fail(409, 'Bu müştəriyə satış qadağandır (' . implode('; ', $blk['reasons']) . '). Rəhbərlə əlaqə saxlayın: istisna yalnız «' . perm_extras()[FS_OVERRIDE_EXTRA] . '» hüququ ilə, səbəb yazılaraq mümkündür.');
        }
        if (!authz_extra($ctx, FS_OVERRIDE_EXTRA)) {
            audit_event($pdo, 'ACCESS_DENIED', 'İcazə verilmədi: bloklu sahə satışının təsdiqi — FİN ' . $fin, ['entity' => 'field_sales', 'entityId' => $r['id']]);
            fail(403, 'İcazə yoxdur: «' . perm_extras()[FS_OVERRIDE_EXTRA] . '» hüququ lazımdır.');
        }
        if (mb_strlen($ovr) < 5) fail(400, 'İstisnanın səbəbini ətraflı yazın (ən az 5 simvol).');
        $ovr = mb_substr($ovr, 0, 250);
    }
    $sp = $pdo->prepare("SELECT 1 FROM salespeople WHERE id = ?"); $sp->execute([$r['salespersonId']]);
    if (!$sp->fetchColumn()) fail(409, 'Satıcı bazada yoxdur — təsdiq olunmur.');
    $now = date('Y-m-d H:i:s');
    $phone = (string) $r['phone'];
    $locked = period_date_locked($pdo, ['role' => 'user'], (string) $r['tarix']) !== '';   // yalnız qeyd üçün (təsdiq bloklanmır)
    $op = fs_op_begin('Sahə satışının təsdiqi');
    $pdo->beginTransaction();
    try {
        if ((string) ($r['customerId'] ?? '') !== '') {   // əvvəlcədən bağlanmış müştəri (fs_link)
            $lq = $pdo->prepare("SELECT id, soyad, ad, ataAdi, finKod, elaqeNomre1, elaqeNomre2 FROM customers WHERE id = ?"); $lq->execute([$r['customerId']]);
            $cu = $lq->fetch() ?: null;
            if (!$cu) throw new RuntimeException('Bağlanmış müştəri tapılmadı.');
        } else {
            $cu = fs_customer_by_fin($pdo, $fin);
        }
        $note = [];
        if ($cu) {
            $cs = $pdo->prepare("SELECT * FROM customers WHERE id = ?"); $cs->execute([$cu['id']]);
            $old = row_out($cs->fetch(), $SCHEMA['customers']);
            $n1 = trim((string) $old['elaqeNomre1']);
            $set = null;
            if ($n1 === '') { $set = ['elaqeNomre1' => $phone]; $note[] = 'nömrə əlavə olundu'; }
            elseif (fs_norm_phone($n1) !== $phone) { $set = ['elaqeNomre1' => $phone, 'elaqeNomre2' => $n1]; $note[] = 'nömrə yeniləndi (köhnəsi → Əlaqə nömrəsi 2)'; }
            if ($set) {
                $pdo->prepare("UPDATE customers SET " . implode(', ', array_map(function ($k) { return "$k = ?"; }, array_keys($set))) . " WHERE id = ?")
                    ->execute(array_merge(array_values($set), [$cu['id']]));
                $cs->execute([$cu['id']]);
                audit_log_update($pdo, 'customers', $SCHEMA['customers'], $old, row_out($cs->fetch(), $SCHEMA['customers']));
            }
            $customerId = $cu['id'];
            $custLabel = audit_full_name($cu) !== '' ? audit_full_name($cu) : 'FİN ' . $fin;
        } else {
            $customerId = make_uuid();
            $row = ['id' => $customerId, 'createdAt' => $now];
            foreach ($SCHEMA['customers'] as [$k, $t]) $row[$k] = cast_in(null, $t);
            $row['finKod'] = $fin; $row['elaqeNomre1'] = $phone;
            $row['qeyd'] = 'Sahə satışından yaranıb (yarımçıq) — ' . period_fmt((string) $r['tarix']) . ', satıcı ' . audit_ref_label($pdo, 'salespeople', $r['salespersonId']);
            $row['createdBy'] = (string) ($ctx['id'] ?? ''); $row['fieldSaleId'] = $r['id'];
            $cols = array_keys($row);
            $pdo->prepare("INSERT INTO customers (" . implode(', ', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")->execute(array_values($row));
            $cs = $pdo->prepare("SELECT * FROM customers WHERE id = ?"); $cs->execute([$customerId]);
            audit_log_create($pdo, 'customers', $SCHEMA['customers'], row_out($cs->fetch(), $SCHEMA['customers']));
            $note[] = 'yeni yarımçıq müştəri';
            $custLabel = 'FİN ' . $fin . ' (yarımçıq)';
        }
        $contractId = make_uuid();
        $ids = contract_status_ids($pdo);
        $c = ['id' => $contractId, 'createdAt' => $now];
        foreach ($SCHEMA['contracts'] as [$k, $t]) $c[$k] = cast_in(null, $t);
        $c['nomre'] = ''; $c['tarix'] = (string) $r['tarix']; $c['customerId'] = $customerId; $c['salespersonId'] = (string) $r['salespersonId'];
        $c['meblag'] = round((float) $r['satis'] + (float) $r['xidmet'], 2); $c['ilkinOdenis'] = round((float) $r['xidmet'], 2); $c['muddet'] = 0;
        $c['qeyd'] = 'Sahə satışı (mobil): satış ' . sms_money($r['satis']) . ' ₼ + xidmət/çatdırılma ' . sms_money($r['xidmet']) . ' ₼; FİN ' . $fin;
        $c['statusId'] = (string) ($ids['normal'] ?? '') !== '' ? $ids['normal'] : null; $c['statusTarix'] = $c['statusId'] ? (string) $r['tarix'] : null;
        $c['fieldSaleId'] = $r['id'];
        $cols = array_keys($c);
        $pdo->prepare("INSERT INTO contracts (" . implode(', ', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")->execute(array_values($c));
        $cc = $pdo->prepare("SELECT * FROM contracts WHERE id = ?"); $cc->execute([$contractId]);
        audit_log_create($pdo, 'contracts', $SCHEMA['contracts'], row_out($cc->fetch(), $SCHEMA['contracts']));
        $u = $pdo->prepare("UPDATE field_sales SET status = 'approved', fin = ?, customerId = ?, contractId = ?, reviewedAt = ?, reviewedBy = ?, blockOverride = ? WHERE id = ? AND status = 'new'");
        $u->execute([$fin, $customerId, $contractId, gmdate('Y-m-d H:i:s'), (string) ($ctx['username'] ?? ''), $ovr !== '' ? $ovr : null, $r['id']]);
        if ($u->rowCount() !== 1) throw new RuntimeException('Bu satış artıq yoxlanılıb.');
        $ch = [['l' => 'Status', 'o' => FS_STATUS['new'], 'n' => FS_STATUS['approved']]];
        if ($fin !== $r['fin']) $ch[] = ['l' => 'FİN (yoxlayıcı düzəltdi)', 'o' => $r['fin'], 'n' => $fin];
        $ch[] = ['l' => 'Müştəri', 'n' => $custLabel . ($note ? ' — ' . implode(', ', $note) : '')];
        $ch[] = ['l' => 'Müqavilə', 'n' => 'yarımçıq: məbləğ ' . sms_money($c['meblag']) . ' ₼, ilkin ödəniş ' . sms_money($c['ilkinOdenis']) . ' ₼, borc ' . sms_money($r['satis']) . ' ₼'];
        if ($ovr !== '') $ch[] = ['l' => 'Qadağa istisnası', 'n' => $ovr . ' — qadağa: ' . implode('; ', $blk['reasons'])];
        if ($locked) $ch[] = ['l' => 'Qeyd', 'n' => 'Satış tarixi (' . period_fmt((string) $r['tarix']) . ') bağlanmış hesabat ayındadır — təsdiqə icazə verilir'];
        audit_insert($pdo, ['action' => 'FIELD_SALE_APPROVE', 'entity' => 'field_sales', 'entityId' => $r['id'], 'entityLabel' => 'FİN ' . $fin . ' — ' . sms_money($r['satis']) . ' ₼',
            'contractId' => $contractId, 'summary' => 'Sahə satışı təsdiqləndi: FİN ' . $fin . ', ' . $custLabel . ($fin !== $r['fin'] ? ' (FİN düzəldildi: ' . $r['fin'] . ' → ' . $fin . ')' : '') . ($ovr !== '' ? ' — QADAĞA İSTİSNASI: ' . $ovr : ''), 'changes' => $ch]);
        if ($ovr !== '') audit_insert($pdo, ['action' => 'FIELD_SALE_OVERRIDE', 'entity' => 'field_sales', 'entityId' => $r['id'], 'entityLabel' => 'FİN ' . $fin . ' — ' . sms_money($r['satis']) . ' ₼',
            'contractId' => $contractId, 'summary' => 'Bloklu sahə satışı istisna ilə təsdiqləndi: FİN ' . $fin . ' — səbəb: ' . $ovr, 'changes' => [['l' => 'Qadağa', 'n' => implode('; ', $blk['reasons'])], ['l' => 'Səbəb', 'n' => $ovr]]]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); if ($e instanceof RuntimeException) fail(409, $e->getMessage()); throw $e; }
    return fs_review_row($pdo, fs_review_get($pdo, $ctx, $id));
}
