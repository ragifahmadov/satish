<?php
/* Təhlükəsizlik (QAYDALAR 57): sessiya cookie-si, hərəkətsizlik müddəti, CSRF (mənbə yoxlaması), giriş cəhdi limiti,
   təhlükəsizlik başlıqları, istifadəçiyə göstərilən xəta mətni. permissions.php-dən yüklənir (real və test mühitində eyni kod).

   Ayarlar (Railway dəyişənləri, hamısı istəyə bağlı):
     CSRF_CHECK=off           — mənbə yoxlamasını müvəqqəti söndürür (yalnız problem olsa; loga yazılır)
     ADMIN_INIT_PASSWORD      — bazada heç bir admin yoxdursa ilk admin bu parolla yaradılır (koddakı defolt parol silinib)
*/

const SEC_LOGIN_MAX_FAILS = 5;          // 15 dəqiqədə 5 uğursuz cəhd →
const SEC_LOGIN_WINDOW_MIN = 15;        // … 15 dəqiqəlik blok (eyni istifadəçi adı VƏ YA eyni IP)
const SEC_IDLE_OFFICE_SEC = 8 * 3600;   // hərəkətsizlik: ofis istifadəçisi 8 saat
const SEC_IDLE_MOBILE_SEC = 12 * 3600;  // bağlı təhsilatçı/satıcı (mobil) 12 saat
const SEC_ACTIVITY_WRITE_SEC = 300;     // «son fəaliyyət» sessiyaya ən çox 5 dəqiqədə bir yazılır

function sec_is_https() {
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') return true;
    $p = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));   // Railway proxy
    return $p !== '' && strpos($p, 'https') === 0;
}

// Sessiya cookie-si: JavaScript oxumur (HttpOnly), HTTPS-də Secure, başqa saytdan göndərilmir (SameSite=Lax);
// yalnız serverin yaratdığı ID qəbul olunur (strict mode). Fayl ömrü hərəkətsizlik müddətindən uzundur — müddəti biz yoxlayırıq.
function sec_session_start() {
    if (session_status() !== PHP_SESSION_NONE) return;
    if (!headers_sent()) {
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.gc_maxlifetime', (string) (SEC_IDLE_MOBILE_SEC + 3600));
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => sec_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    }
    session_start();
}

function sec_send_headers() {
    static $sent = false;
    if ($sent || headers_sent()) return;
    $sent = true;
    header('X-Frame-Options: DENY');                       // başqa saytda iframe içində açılmır (clickjacking)
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(self), geolocation=(self), microphone=()');
    if (sec_is_https()) header('Strict-Transport-Security: max-age=31536000');
}

function sec_client_ip() {
    $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($xff !== '') { $ip = trim(explode(',', $xff)[0]); if ($ip !== '') return substr($ip, 0, 60); }
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 60);
}

/* CSRF: məlumat dəyişən (GET/HEAD/OPTIONS olmayan) sorğu yalnız bu saytın öz səhifəsindən gələ bilər.
   Brauzer bunu Sec-Fetch-Site və Origin başlıqları ilə bildirir (başqa sayt onları saxtalaşdıra bilmir).
   Başlıq heç yoxdursa (köhnə brauzer, curl) — buraxılır: hücum brauzer vasitəsilə olur, brauzer isə başlığı göndərir. */
function sec_host_of($url) {
    $p = parse_url((string) $url);
    if (!$p || empty($p['host'])) return '';
    $h = strtolower($p['host']);
    $port = $p['port'] ?? null;
    $scheme = strtolower($p['scheme'] ?? '');
    if ($port && !(($scheme === 'https' && $port == 443) || ($scheme === 'http' && $port == 80))) $h .= ':' . $port;
    return $h;
}
function sec_own_hosts() {
    $out = [];
    foreach (['HTTP_HOST', 'HTTP_X_FORWARDED_HOST'] as $k) {
        foreach (explode(',', (string) ($_SERVER[$k] ?? '')) as $h) {
            $h = strtolower(trim($h));
            if ($h === '') continue;
            $out[] = $h;
            $out[] = preg_replace('/:(80|443)$/', '', $h);
        }
    }
    return array_values(array_unique($out));
}
// Qaytarır: '' — icazəlidir, əks halda səbəb
function sec_origin_denied() {
    $m = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($m, ['GET', 'HEAD', 'OPTIONS'], true)) return '';
    if (strtolower((string) getenv('CSRF_CHECK')) === 'off') return '';
    $site = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($site !== '' && !in_array($site, ['same-origin', 'none'], true)) return 'Sec-Fetch-Site=' . $site;
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $own = sec_own_hosts();
    if ($origin !== '' && $origin !== 'null') {
        $h = sec_host_of($origin);
        return in_array($h, $own, true) ? '' : 'Origin=' . $h;
    }
    if ($ref !== '') {
        $h = sec_host_of($ref);
        return in_array($h, $own, true) ? '' : 'Referer=' . $h;
    }
    if ($origin === 'null') return 'Origin=null';
    return '';
}
function sec_check_origin($jsonMode) {
    $why = sec_origin_denied();
    if ($why === '') return;
    try {
        audit_event(get_pdo(), 'ACCESS_DENIED', 'Başqa saytdan gələn sorğu rədd edildi (CSRF)',
            ['path' => (string) ($_SERVER['SCRIPT_NAME'] ?? ''), 'reason' => $why]);
    } catch (Throwable $e) { error_log('csrf audit: ' . $e->getMessage()); }
    deny_access($jsonMode, 403, 'Sorğu rədd edildi: başqa saytdan göndərilib. Səhifəni yeniləyib yenidən cəhd edin.');
}

/* ---- Giriş cəhdi limiti: cədvəl login_throttle (açar: 'u:<istifadəçi adı>' və 'ip:<IP>', uğursuz cəhdin vaxtı, UTC) ---- */
function sec_throttle_ensure(PDO $pdo) {
    static $done = false;
    if ($done) return;
    $marker = sys_get_temp_dir() . '/satis_throttle_ready.txt';
    if (@file_get_contents($marker) !== 'v1') {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS login_throttle (k VARCHAR(190) NOT NULL, createdAt DATETIME NOT NULL, KEY idx_k_t (k, createdAt)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            $pdo->exec("CREATE TABLE IF NOT EXISTS login_throttle (k VARCHAR(190) NOT NULL, createdAt DATETIME NOT NULL)");
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_k_t ON login_throttle (k, createdAt)");
        }
        @file_put_contents($marker, 'v1');
    }
    $done = true;
}
function sec_throttle_keys($username, $ip) {
    $u = mb_strtolower(trim((string) $username), 'UTF-8');
    $k = [];
    if ($u !== '') $k[] = 'u:' . mb_substr($u, 0, 150, 'UTF-8');
    if ($ip !== '') $k[] = 'ip:' . $ip;
    return $k;
}
function sec_utc($ts) { return gmdate('Y-m-d H:i:s', $ts); }
// Bloklanıbsa — qalan dəqiqə (≥1), deyilsə 0
function sec_throttle_wait(PDO $pdo, $username, $ip, $now = null) {
    $now = $now ?? time();
    $from = sec_utc($now - SEC_LOGIN_WINDOW_MIN * 60);
    $wait = 0;
    $st = $pdo->prepare("SELECT createdAt FROM login_throttle WHERE k = ? AND createdAt > ? ORDER BY createdAt DESC LIMIT 1 OFFSET " . (SEC_LOGIN_MAX_FAILS - 1));
    foreach (sec_throttle_keys($username, $ip) as $k) {
        $st->execute([$k, $from]);
        $t = $st->fetchColumn();
        if ($t) {
            $until = strtotime($t . ' UTC') + SEC_LOGIN_WINDOW_MIN * 60;
            $wait = max($wait, (int) ceil(($until - $now) / 60));
        }
    }
    return $wait > 0 ? $wait : 0;
}
function sec_throttle_fail(PDO $pdo, $username, $ip, $now = null) {
    $now = $now ?? time();
    $st = $pdo->prepare("INSERT INTO login_throttle (k, createdAt) VALUES (?, ?)");
    foreach (sec_throttle_keys($username, $ip) as $k) $st->execute([$k, sec_utc($now)]);
    if (mt_rand(1, 50) === 1) $pdo->prepare("DELETE FROM login_throttle WHERE createdAt < ?")->execute([sec_utc($now - 86400)]);   // köhnələri təmizlə
}
function sec_throttle_clear(PDO $pdo, $username) {
    $k = sec_throttle_keys($username, '');
    if ($k) $pdo->prepare("DELETE FROM login_throttle WHERE k = ?")->execute([$k[0]]);
}

/* İstifadəçiyə göstərilən server xətası: daxili detal (SQL, fayl, sətir) yalnız server loguna və admin-ə; digərlərinə — kod.
   Kod server logunda tapılır (Railway → Logs). */
function sec_public_error(Throwable $e) {
    $ref = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    error_log('[' . $ref . '] ' . get_class($e) . ': ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
    $admin = false;
    try { $admin = function_exists('current_user') && function_exists('authz_is_admin') && authz_is_admin(current_user()); } catch (Throwable $x) {}
    return 'Server xətası (kod ' . $ref . ')' . ($admin ? ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')' : '. Adminə bildirin.');
}

// login.php?err=… yalnız bu mətnləri göstərir (başqa mətn — saxta xəbərdarlıq üçün istifadə olunmasın)
function sec_login_messages() {
    return [
        'Giriş tələb olunur.', 'Hesabınız bloklanıb və ya mövcud deyil.', 'Bu səhifəyə girişiniz yoxdur.',
        'Uzun müddət hərəkətsizlik — təhlükəsizlik üçün sessiya bağlandı. Yenidən daxil olun.',
        'Şifrəniz dəyişdirilib — yenidən daxil olun.',
        'Sorğu rədd edildi: başqa saytdan göndərilib. Səhifəni yeniləyib yenidən cəhd edin.',
    ];
}
