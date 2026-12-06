<?php
// «Satış (mobil)» — satıcının yerində satış qeydi (sahə satışı) və satış SMS-i (QAYDALAR.md 44; plan: claude/PLAN-SATIS-MOBIL.md).
// permissions.php tərəfindən yüklənir. 1-ci mərhələ: yalnız yazılır (status 'new' — «yoxlanılmayıb»); ofisdə yoxlama/təsdiq,
// müştəri və müqavilənin yaradılması 2-ci mərhələdədir. Sahə satışı müqavilə DEYİL — heç bir hesabata (borc, plan, gecikmə, panel) düşmür.
//
// QAYDALAR:
//  * Yazmaq: ekran «Satış (mobil)» → Dəyişiklik VƏ istifadəçi satıcıya bağlı (users.salespersonId) — satıcı serverdə kontekstdən götürülür.
//  * Tarix — HƏMİŞƏ bu gün (Bakı); FİN 7 simvol (latın hərfi/rəqəm), nömrə — mobil (994 + 9 rəqəm), satış > 0, xidmət/çatdırılma ≥ 0,
//    vəsiqənin ön tərəfinin şəkli (JPEG/PNG, ≤ 3 MB) və konum (GPS) MƏCBURİ. clientId ilə təkrar yazılmır (təkrar sorğuda əvvəlki nəticə).
//  * Müqaviləyə keçəndə (2-ci mərhələ): məbləğ = satış + xidmət, ilkin ödəniş = xidmət, borc = satış (borc düsturu dəyişmir).
//  * FİN üzrə yoxlama (yazmazdan əvvəl): bazadakı müştərinin adı, gecikmiş (qrafik üzrə) borcu və nömrə fərqi — yalnız XƏBƏRDARLIQ
//    (bloklamır). Bu, müqavilə əhatəsinə istisnadır: dəqiq FİN ilə yalnız bu yığcam məlumat qaytarılır (siyahı/axtarış yoxdur).
//  * Satış yazılıb commit olandan SONRA satış SMS-i (növ 'sale', yalnız bir aktiv şablon) daxil edilmiş nömrəyə; satış həmişə qalır.
//  * Şəkil ayrıca cədvəldə (field_sale_photos), açıq link yoxdur; loga şəkil yazılmır.

const FS_PHOTO_MAX = 3145728;   // baytla (deşifrədən sonra)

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
    $done = true;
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

// Yazmazdan əvvəl göstəriləcək yoxlama (xəbərdarlıqlar). $phone — daxil edilmiş nömrə (fərq üçün), boş ola bilər.
function fs_lookup($pdo, $fin, $phone) {
    $cu = fs_customer_by_fin($pdo, $fin);
    if (!$cu) return ['found' => false];
    [$od, $odn] = fs_customer_overdue($pdo, $cu['id']);
    $p1 = fs_norm_phone($cu['elaqeNomre1'] ?? '');
    $np = fs_norm_phone($phone);
    $cur = trim((string) ($cu['elaqeNomre1'] ?? ''));
    return ['found' => true, 'name' => audit_full_name($cu), 'overdue' => $od, 'overdueContracts' => $odn,
        'phoneDiff' => $np !== '' && $cur !== '' && $p1 !== $np, 'phoneMasked' => $cur !== '' ? fs_mask_phone($cur) : '', 'many' => (int) $cu['_count'] > 1];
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
function fs_validate($body) {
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
    $lat = $body['lat'] ?? null; $lng = $body['lng'] ?? null;
    if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180 || ((float) $lat == 0 && (float) $lng == 0)) {
        return ['Konum (GPS) alınmayıb — telefonda konumu açın və yenidən cəhd edin.', null];
    }
    $acc = isset($body['acc']) && is_numeric($body['acc']) ? (int) max(0, min(100000, round((float) $body['acc']))) : null;
    $photo = fs_photo_parse($body['photo'] ?? null);
    if (is_string($photo)) return [$photo, null];
    return ['', ['fin' => $fin, 'phone' => $phone, 'satis' => $satis, 'xidmet' => $xidmet, 'lat' => round((float) $lat, 7), 'lng' => round((float) $lng, 7), 'acc' => $acc, 'photo' => $photo]];
}

function fs_out_row($pdo, $r) {
    return ['id' => $r['id'], 'tarix' => (string) $r['tarix'], 'fin' => $r['fin'], 'phone' => $r['phone'], 'satis' => (float) $r['satis'], 'xidmet' => (float) $r['xidmet'],
        'cemi' => round((float) $r['satis'] + (float) $r['xidmet'], 2), 'status' => $r['status'],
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
