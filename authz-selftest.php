<?php
// Səlahiyyət və əhatə məntiqinin ÖZ-ÖZÜNƏ TESTİ — yalnız admin, yalnız OXUYUR (heç nə yazmır/dəyişmir).
// Real bazanızda işə salın: /authz-selftest.php
//  1) qaydaların məntiqi (hüquq matrisi, oxuma səviyyələri, sahə kəsilməsi, hazırkı təhsilatçı/kurator),
//  2) SQL əhatə şərti real müqavilələrdə PHP-dəki müstəqil hesablama ilə eyni nəticə verirmi,
//  3) "hazırkı təhsilatçı/kurator" sütunları tarixçə ilə uyğundurmu.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';
require_admin(false);
header('Content-Type: text/html; charset=utf-8');
set_time_limit(120);

$results = [];
function t($name, $ok, $detail = '') {
    global $results;
    $results[] = [$name, (bool) $ok, $detail];
}
function mk($screens = [], $extras = [], $mode = 'all', $scope = []) {
    $c = authz_build_ctx(['id' => 'selftest', 'username' => 'selftest'], [
        'role' => 'user',
        'permissions' => json_encode(['screens' => $screens, 'extras' => $extras]),
        'scope' => json_encode(array_merge(['mode' => $mode], $scope)),
    ]);
    return $c;
}

/* ---------- 1) reyestr bütövlüyü ---------- */
$needs = perm_screen_needs();
$screens = perm_screens();
t('Hər ekranın "needs" elanı var', array_keys($screens) === array_keys($needs), implode(',', array_diff(array_keys($screens), array_keys($needs))));
t('Naməlum ekran açarı 0 səviyyəyə düşür', perm_normalize_screens(['yoxdur-belə' => 3, 'contracts' => 9])['contracts'] === 3 && !isset(perm_normalize_screens(['x' => 3])['x']));
t('Səviyyə 0-3 arasına kəsilir', perm_normalize_screens(['contracts' => -5])['contracts'] === 0 && perm_normalize_screens(['contracts' => 99])['contracts'] === 3);

/* ---------- 2) yeni/boş istifadəçi: heç nəyə giriş yoxdur ---------- */
$blank = authz_build_ctx(['id' => 'x'], ['role' => 'user', 'permissions' => null, 'scope' => null]);
$allZero = true;
foreach ($blank['screens'] as $lv) { if ($lv !== 0) $allZero = false; }
t('Hüquqsuz (NULL) istifadəçi: bütün ekranlar 0', $allZero);
t('Hüquqsuz istifadəçi: əhatə məhduddur və heç nə görünmür', authz_scoped($blank) && authz_contract_scope($blank, 'c', 'sc')[0] === '0=1');
t('Hüquqsuz istifadəçi heç bir kolleksiyanı oxuya bilmir', authz_read_tier($blank, 'contracts') === null && authz_read_tier($blank, 'customers') === null);
t('Hüquqsuz istifadəçi yığcam sorğulara da girə bilmir', !authz_has_flag($blank, '@sums') && !authz_has_flag($blank, '@cpay'));
$bad = authz_build_ctx(['id' => 'x'], ['role' => 'user', 'permissions' => '{pozuq json', 'scope' => 'pozuq']);
t('Pozuq JSON: yenə hüquqsuz və məhdud (qapalı davranış)', authz_scoped($bad) && authz_read_tier($bad, 'contracts') === null);
t('Naməlum kontekst qapalı davranır (məhdud sayılır)', authz_scoped(null) === true && authz_contract_scope(null, 'c', 'sc')[0] === '0=1');

/* ---------- 3) admin ---------- */
$adm = authz_build_ctx(['id' => 'a'], ['role' => 'admin', 'permissions' => null, 'scope' => null]);
t('Admin: hər şey açıq, əhatəsiz', authz_can($adm, 'contracts', 3) && authz_extra($adm, 'export') && !authz_scoped($adm) && authz_contract_scope($adm, 'c', 'sc')[0] === '1=1' && authz_read_tier($adm, 'customers') === 'full');

/* ---------- 4) yazma hüquqları matrisi ---------- */
$view = mk(['contracts' => 1]);
$edit = mk(['contracts' => 2]);
$del = mk(['contracts' => 3]);
$reCol = mk(['reassign-collector' => 2]);
$reCur = mk(['reassign-curator' => 2]);
$court = mk(['contracts' => 1], ['court-notes' => true]);
$pay = mk(['payments' => 2]);
$payRet = mk(['payments' => 2], ['goods-return' => true]);
$cust = mk(['customers' => 2]);
$payEd = mk(['payments' => 1], ['payment-edit' => true]);
$payDel = mk(['payments' => 1], ['payment-delete' => true]);
$payEdNoScreen = mk([], ['payment-edit' => true, 'payment-delete' => true]);
$cases = [
    // [ad, ctx, kolleksiya, metod, body, icazə verilməlidir?]
    ['Baxış-only: müqavilə yarada bilmir', $view, 'contracts', 'POST', [], false],
    ['Baxış-only: müqaviləni dəyişə bilmir', $view, 'contracts', 'PUT', ['meblag' => 1], false],
    ['Dəyişiklik: müqavilə yarada bilir', $edit, 'contracts', 'POST', [], true],
    ['Dəyişiklik: əsas sahələri dəyişə bilir', $edit, 'contracts', 'PUT', ['meblag' => 1, 'qeyd' => 'x'], true],
    ['Dəyişiklik: silə BİLMİR', $edit, 'contracts', 'DELETE', [], false],
    ['Silmə: silə bilir', $del, 'contracts', 'DELETE', [], true],
    ['Müqavilə redaktəsi təhsilatçı təyinatını dəyişə BİLMİR', $edit, 'contracts', 'PUT', ['tehsilatciTeyinatlari' => []], false],
    ['Müqavilə redaktəsi kurator təyinatını dəyişə BİLMİR', $edit, 'contracts', 'PUT', ['kuratorTeyinatlari' => []], false],
    ['Təhsilatçı dəyişikliyi hüququ: təyinatı dəyişə bilir', $reCol, 'contracts', 'PUT', ['tehsilatciTeyinatlari' => []], true],
    ['Təhsilatçı dəyişikliyi hüququ: kurator təyinatını dəyişə BİLMİR', $reCol, 'contracts', 'PUT', ['kuratorTeyinatlari' => []], false],
    ['Təhsilatçı dəyişikliyi hüququ: əsas sahəni dəyişə BİLMİR', $reCol, 'contracts', 'PUT', ['meblag' => 5], false],
    ['Kurator dəyişikliyi hüququ: kurator təyinatını dəyişə bilir', $reCur, 'contracts', 'PUT', ['kuratorTeyinatlari' => []], true],
    ['Məhkəmə qeydi hüququ olmadan məhkəmə qeydi YAZA BİLMİR', $edit, 'contracts', 'PUT', ['mehkemeQeydleri' => []], false],
    ['Məhkəmə qeydi hüququ ilə yaza bilir', $court, 'contracts', 'PUT', ['mehkemeQeydleri' => []], true],
    ['Məhkəmə qeydi + əsas sahə qarışıq: əsas sahə üçün hüquq yoxdur', $court, 'contracts', 'PUT', ['mehkemeQeydleri' => [], 'meblag' => 1], false],
    ['Ödəniş yaza bilir', $pay, 'payments', 'POST', ['emeliyyatNovu' => 'Ödəniş'], true],
    ['"Mal qaytarılması" hüququ olmadan geri qaytarma YAZA BİLMİR', $pay, 'payments', 'POST', ['emeliyyatNovu' => 'Geri qaytarma'], false],
    ['"Mal qaytarılması" hüququ ilə geri qaytarma yaza bilir', $payRet, 'payments', 'POST', ['emeliyyatNovu' => 'Geri qaytarma'], true],
    ['"Endirim" hüququ olmadan endirim YAZA BİLMİR (Ödənişlər 2 olsa da)', $pay, 'payments', 'POST', ['emeliyyatNovu' => 'Endirim'], false],
    ['"Endirim" hüququ + Ödənişlər (baxış) ilə endirim yaza bilir', mk(['payments' => 1], ['discount' => true]), 'payments', 'POST', ['emeliyyatNovu' => 'Endirim'], true],
    ['"Endirim" hüququ ekransız kifayət etmir', mk([], ['discount' => true]), 'payments', 'POST', ['emeliyyatNovu' => 'Endirim'], false],
    ['Ödənişi "Geri qaytarma"-ya çevirmək də hüquq tələb edir', $pay, 'payments', 'PUT', ['emeliyyatNovu' => 'Geri qaytarma'], false],
    ['Ödənişi silə BİLMİR (yalnız dəyişiklik)', $pay, 'payments', 'DELETE', [], false],
    ['Ödəniş qəbul edən (Dəyişiklik) "Ödənişi dəyişmək" olmadan ödənişi DƏYİŞƏ BİLMİR', $pay, 'payments', 'PUT', ['meblag' => 5], false],
    ['"Ödənişi dəyişmək" hüququ ilə dəyişə bilir', $payEd, 'payments', 'PUT', ['meblag' => 5], true],
    ['"Ödənişi dəyişmək" hüququ ilə silə BİLMİR', $payEd, 'payments', 'DELETE', [], false],
    ['"Ödənişi dəyişmək" hüququ ilə yeni ödəniş qəbul edə BİLMİR (Baxış)', $payEd, 'payments', 'POST', ['emeliyyatNovu' => 'Ödəniş'], false],
    ['"Ödənişi silmək" hüququ ilə silə bilir', $payDel, 'payments', 'DELETE', [], true],
    ['Köhnə "Silmə" səviyyəsi ödənişi silməyə kifayət etmir', mk(['payments' => 3]), 'payments', 'DELETE', [], false],
    ['Ödənişlər ekranı olmadan əlavə hüquqlar işləmir', $payEdNoScreen, 'payments', 'PUT', ['meblag' => 5], false],
    ['Müştəri yarada bilir', $cust, 'customers', 'POST', [], true],
    ['Müştəri ekranı hüququ ilə müqavilə yarada BİLMİR', $cust, 'contracts', 'POST', [], false],
    ['Müştəri ekranı hüququ ilə satıcı yarada BİLMİR', $cust, 'salespeople', 'POST', [], false],
];
foreach ($cases as $c) {
    $denied = authz_write_denied($c[1], $c[2], $c[3], $c[4]) !== '';
    t('Yazma: ' . $c[0], $denied === !$c[5], $denied ? 'rədd edildi' : 'icazə verildi');
}

/* ---------- 5) oxuma səviyyələri və sahə kəsilməsi ---------- */
$onlyContracts = mk(['contracts' => 1]);
t('Müqavilələr ekranı: müqavilə=full, müştəri=ref, satıcı=ref', authz_read_tier($onlyContracts, 'contracts') === 'full' && authz_read_tier($onlyContracts, 'customers') === 'ref' && authz_read_tier($onlyContracts, 'salespeople') === 'ref');
t('Müqavilələr ekranı: ödənişlərin TAM siyahısına girə bilmir, yığcam cəmlərə girə bilir', authz_read_tier($onlyContracts, 'payments') === null && authz_has_flag($onlyContracts, '@sums') && authz_has_flag($onlyContracts, '@cpay') && !authz_has_flag($onlyContracts, '@last'));
$onlyDebt = mk(['debt-inquiry' => 1]);
t('Borc sorğusu: müştəri=ref_addr (ünvanla), müqavilə=ref', authz_read_tier($onlyDebt, 'customers') === 'ref_addr' && authz_read_tier($onlyDebt, 'contracts') === 'ref');
$onlyCust = mk(['customers' => 1]);
t('Müştərilər ekranı: tam; müqavilələrə girişi yoxdur', authz_read_tier($onlyCust, 'customers') === 'full' && authz_read_tier($onlyCust, 'contracts') === null);
$rep = mk(['report-overdue' => 1]);
t('Hesabat: son ödəniş tarixi yığcam sorğusuna girə bilir', authz_has_flag($rep, '@last'));
$repCol = mk(['report-collections' => 1]);
t('Təhsilat hesabatı: yalnız təhsilatçı adları (ref); müqavilə/müştəri/ödəniş siyahılarına girişi yoxdur',
    authz_can($repCol, 'report-collections', 1) && authz_read_tier($repCol, 'collectors') === 'ref'
    && authz_read_tier($repCol, 'contracts') === null && authz_read_tier($repCol, 'customers') === null && authz_read_tier($repCol, 'payments') === null);
t('Təhsilat hesabatına hüququ olmayan (başqa hesabat) baxa bilmir', !authz_can($rep, 'report-collections', 1) && !authz_can($blank, 'report-collections', 1));
t('Ödənişlər ekranı: təhsilatçı adlarını (ref) oxuya bilir', authz_read_tier(mk(['payments' => 1]), 'collectors') === 'ref');
t('Ödəniş əhatəsi (təhsilatçı üzrə): admin/əhatəsiz 1=1, hüquqsuz 0=1',
    authz_payment_collector_scope($adm, 'p', 'x')[0] === '1=1' && authz_payment_collector_scope(mk([], [], 'all'), 'p', 'x')[0] === '1=1'
    && authz_payment_collector_scope($blank, 'p', 'x')[0] === '0=1');

$custRow = ['id' => '1', 'createdAt' => 'x', 'kod' => 'K', 'soyad' => 'S', 'ad' => 'A', 'ataAdi' => 'T', 'finKod' => 'F', 'elaqeNomre1' => '5', 'elaqeNomre2' => '',
    'vesiqeSeriya' => 'AZE', 'vesiqeNomre' => '123', 'dogumTarixi' => '2000-01-01', 'cinsiyet' => 'K', 'qeydiyyatUnvani' => 'ünvan1', 'faktikiUnvan' => 'ünvan2', 'qeyd' => 'gizli'];
$cs = $SCHEMA['customers'];
$ref = authz_project($custRow, 'customers', 'ref', $cs);
t('Müştəri "ref": vəsiqə, doğum tarixi, ünvan, qeyd GÖNDƏRİLMİR', !isset($ref['vesiqeNomre']) && !isset($ref['dogumTarixi']) && !isset($ref['qeydiyyatUnvani']) && !isset($ref['qeyd']) && $ref['soyad'] === 'S' && $ref['finKod'] === 'F');
$refA = authz_project($custRow, 'customers', 'ref_addr', $cs);
t('Müştəri "ref_addr": ünvanlar var, vəsiqə/qeyd yoxdur', isset($refA['qeydiyyatUnvani']) && isset($refA['faktikiUnvan']) && !isset($refA['vesiqeNomre']) && !isset($refA['qeyd']));
t('Müştəri "full": hamısı', authz_project($custRow, 'customers', 'full', $cs) === $custRow);
t('Naməlum səviyyə qapalı davranır (yığcam)', !isset(authz_project($custRow, 'customers', 'nese', $cs)['vesiqeNomre']));
$ctrRow = ['id' => '1', 'createdAt' => 'x', 'nomre' => 'N', 'meblag' => 5, 'qeyd' => 'gizli', 'mehkemeQeydleri' => [['tarix' => 'x', 'qeyd' => 'y']], 'tehsilatciTeyinatlari' => []];
$cr = authz_project($ctrRow, 'contracts', 'ref', $SCHEMA['contracts']);
t('Müqavilə "ref": qeyd və məhkəmə qeydləri GÖNDƏRİLMİR, maliyyə sahələri var', !isset($cr['qeyd']) && !isset($cr['mehkemeQeydleri']) && $cr['meblag'] === 5 && isset($cr['tehsilatciTeyinatlari']));

/* ---------- 5b) təhsilatçıya bağlı istifadəçi (mobil təhsilat) ---------- */
$cid = '11111111-2222-4333-8444-555555555555';
$linked = authz_build_ctx(['id' => 'x'], ['role' => 'user', 'permissions' => json_encode(['screens' => ['collector-mobile' => 2]]), 'scope' => json_encode(['mode' => 'all']), 'collectorId' => $cid]);
t('Bağlı təhsilatçı: əhatə məcburi — yalnız öz müqavilələri ("Bütün müqavilələr" seçimi nəzərə alınmır)',
    authz_scoped($linked) && $linked['scope']['collectors'] === [$cid] && !$linked['scope']['salespeople'] && strpos(authz_contract_scope($linked, 'c', 'sc')[0], 'currentCollectorId') !== false);
t('Bağlı təhsilatçı: hesabatda yalnız öz ödənişləri (payments.collectorId = özü)', authz_payment_collector_scope($linked, 'p', 'rs')[0] === 'p.collectorId = :rsme');
t('Admin təhsilatçıya bağlana bilməz (bağlantı nəzərə alınmır)', authz_build_ctx(['id' => 'a'], ['role' => 'admin', 'collectorId' => $cid])['collectorId'] === null);
t('Bağlı təhsilatçı: mobil hüququ ilə ödəniş qəbul edə bilir, dəyişə/silə bilmir',
    authz_write_denied($linked, 'payments', 'POST', ['emeliyyatNovu' => 'Ödəniş']) === '' && authz_write_denied($linked, 'payments', 'PUT', ['meblag' => 1]) !== '' && authz_write_denied($linked, 'payments', 'DELETE', []) !== '');
t('Bağlı təhsilatçı: yalnız bugünkü tarix, yalnız müsbət ödəniş, təhsilatçı dəyişikliyi yox',
    authz_collector_payment_denied($linked, ['odemeTarixi' => baku_today(), 'meblag' => 5]) === ''
    && authz_collector_payment_denied($linked, ['odemeTarixi' => '2000-01-01', 'meblag' => 5]) !== ''
    && authz_collector_payment_denied($linked, ['odemeTarixi' => baku_today(), 'meblag' => -5, 'emeliyyatNovu' => 'Geri qaytarma']) !== ''
    && authz_collector_payment_denied($linked, ['odemeTarixi' => baku_today(), 'meblag' => 5, 'reassignCollectorId' => $cid]) !== ''
    && authz_collector_payment_denied($linked, ['odemeTarixi' => baku_today(), 'meblag' => 5, 'emeliyyatNovu' => 'Endirim']) !== '');
t('Bağlı olmayan istifadəçiyə bu məhdudiyyət tətbiq olunmur', authz_collector_payment_denied(mk(['payments' => 2]), ['odemeTarixi' => '2000-01-01', 'meblag' => 5]) === '');

t('Müqavilə axtarışı: hüquq açarı və filtr siyahıları (adlar)', authz_can(mk(['report-contracts' => 1]), 'report-contracts', 1) && authz_read_tier(mk(['report-contracts' => 1]), 'curators') === 'ref' && authz_read_tier(mk(['report-contracts' => 1]), 'contracts') === null);
t('Qrafik üzrə keçmiş aylar (brauzerlə eyni qayda)', schedule_due_count('2026-01-15', 10, '2026-03-01') === 2 && schedule_due_count('2026-01-15', 10, '2026-01-31') === 0 && schedule_due_count('2026-01-15', 10, '2026-02-28') === 1 && schedule_due_count('2025-12-31', 3, '2027-01-01') === 3 && schedule_due_count('', 10, '2026-01-01') === 0
    && schedule_due_count('2026-01-25', 10, '2026-02-28') === 0 && schedule_due_count('2026-01-25', 10, '2026-03-01') === 1 && schedule_grace_start('2026-09-25') === '2026-11-04');   // 40 gün güzəşt: 25.01 → 1-ci taksit mart

$crOld = mk(['collector-reports' => 3]);   // köhnə saxlanmış hüquq — ekran ləğv edilib (QAYDALAR 54)
t('«Təhsilatçı hesabatları» ekranı ləğv edilib: reyestrdə yoxdur, köhnə hüquqla oxumaq/yazmaq olmaz',
    !isset(perm_screens()['collector-reports']) && authz_read_tier($crOld, 'collector_reports') === null
    && authz_write_denied($crOld, 'collector_reports', 'POST', []) !== '' && authz_write_denied($crOld, 'collector_reports', 'DELETE', []) !== '');
t('İşə qəbul / işdən çıxma (QAYDALAR 55): çıxma < qəbul rədd, səhv tarix rədd, boş → null, düzgün qəbul',
    person_dates_prepare(['iseQebulTarixi' => '2026-05-10', 'isdenCixmaTarixi' => '2026-05-01'], null)[0] !== ''
    && person_dates_prepare(['isdenCixmaTarixi' => '2026-02-30'], null)[0] !== ''
    && person_dates_prepare(['isdenCixmaTarixi' => ''], ['iseQebulTarixi' => '2026-01-01'])[1]['isdenCixmaTarixi'] === null
    && person_dates_prepare(['isdenCixmaTarixi' => '2026-05-10'], ['iseQebulTarixi' => '2026-05-10'])[0] === '');
t('İşə qəbul / işdən çıxma: sahələr satıcı, təhsilatçı və kuratorda var',
    (function () { global $SCHEMA; foreach (['salespeople', 'collectors', 'curators'] as $c) { $n = array_column($SCHEMA[$c], 0); if (!in_array('iseQebulTarixi', $n, true) || !in_array('isdenCixmaTarixi', $n, true)) return false; } return true; })());
t('Hesabat «Təhsilatçılar üzrə plan»: hüquq açarı; yalnız təhsilatçı adları (müqavilə/ödəniş/gündəlik hesabat siyahısı yox)',
    authz_can(mk(['report-collector-plan' => 1]), 'report-collector-plan', 1) && authz_read_tier(mk(['report-collector-plan' => 1]), 'collectors') === 'ref'
    && authz_read_tier(mk(['report-collector-plan' => 1]), 'contracts') === null && authz_read_tier(mk(['report-collector-plan' => 1]), 'collector_reports') === null);
t('Hesabat «FİN-siz riskli müştərilər»: hüquq açarı; müştəri/müqavilə siyahısı yox (sətirlər report-api.php-dən, əhatə ilə) (QAYDALAR 59)',
    authz_can(mk(['report-risky-nofin' => 1]), 'report-risky-nofin', 1) && !authz_can(mk([]), 'report-risky-nofin', 1)
    && authz_read_tier(mk(['report-risky-nofin' => 1]), 'customers') === null && authz_read_tier(mk(['report-risky-nofin' => 1]), 'contracts') === null);
t('Bloklu mobil satışın istisna ilə təsdiqi — ayrıca hüquq (fs-block-approve), standart olaraq yoxdur; admində var (QAYDALAR 59)',
    isset(perm_extras()['fs-block-approve']) && !authz_extra(mk(['field-sales-review' => 2]), 'fs-block-approve') && authz_extra(['role' => 'admin'], 'fs-block-approve')
    && FS_OVERRIDE_EXTRA === 'fs-block-approve');
t('Mobil satış qaydası (fs_contract_risk): Məhkəmə — qadağa; Bağlı — yox; 5 taksit — qadağa, 4 — yox',
    (function () { $s = ['mehkeme' => 'M', 'icra' => 'I', 'bagli' => 'B']; $c = ['statusId' => 'N', 'muddet' => 10, 'meblag' => 1000, 'ilkinOdenis' => 0, 'tarix' => '2020-01-01'];
        return fs_contract_risk(['statusId' => 'M'] + $c, 0, 0, $s, '2026-12-14')['court'] && fs_contract_risk(['statusId' => 'B'] + $c, 0, 0, $s, '2026-12-14')['late'] === null
            && fs_contract_risk($c, 500, 0, $s, '2026-12-14')['late'] == 5 && fs_contract_risk($c, 600, 0, $s, '2026-12-14')['late'] === null; })());

t('Borclu müştərilərə satışlar: hüquq açarı; yalnız satıcı/təhsilatçı adları (müqavilə/ödəniş siyahısı yox)', authz_can(mk(['report-debtor-sales' => 1]), 'report-debtor-sales', 1) && authz_read_tier(mk(['report-debtor-sales' => 1]), 'salespeople') === 'ref' && authz_read_tier(mk(['report-debtor-sales' => 1]), 'contracts') === null && authz_read_tier(mk(['report-debtor-sales' => 1]), 'payments') === null);
t('Cari ay təhsilat planı: hüquq açarı; yalnız təhsilatçı adları (müqavilə/ödəniş siyahısı yox)', authz_can(mk(['report-monthly-plan' => 1]), 'report-monthly-plan', 1) && authz_read_tier(mk(['report-monthly-plan' => 1]), 'collectors') === 'ref' && authz_read_tier(mk(['report-monthly-plan' => 1]), 'contracts') === null && authz_read_tier(mk(['report-monthly-plan' => 1]), 'payments') === null);
t('Köməkçi məlumatlar: ekran açarı; Baxış ilə yazmaq olmaz, Dəyişiklik ilə olar; Silmə ayrıca', authz_read_tier(mk(['lookups' => 1]), 'lookup_values') === 'full' && authz_write_denied(mk(['lookups' => 1]), 'lookup_types', 'POST', ['ad' => 'x']) !== '' && authz_write_denied(mk(['lookups' => 2]), 'lookup_values', 'PUT', ['ad' => 'x']) === '' && authz_write_denied(mk(['lookups' => 2]), 'lookup_values', 'DELETE', []) !== '');
t('Status adları müqavilə göstərən ekranın hüququ ilə oxunur (yığcam), əlaqəsiz ekranla yox', authz_read_tier(mk(['contracts' => 1]), 'lookup_values') === 'ref' && authz_read_tier(mk(['payments' => 1]), 'lookup_types') === 'ref' && authz_read_tier(mk(['salespeople' => 3]), 'lookup_values') === null);
t('Müqavilə statusunu dəyişmək: ayrıca hüquq (Müqavilələr → Dəyişiklik kifayət deyil; Baxış + hüquq kifayətdir)', authz_write_denied(mk(['contracts' => 3]), 'contracts', 'PUT', ['statusId' => 'x']) !== '' && authz_write_denied(mk(['contracts' => 1], ['contract-status' => true]), 'contracts', 'PUT', ['statusId' => 'x']) === '' && authz_write_denied(mk(['contracts' => 1], ['contract-status' => true]), 'contracts', 'PUT', ['statusId' => 'x', 'qeyd' => 'y']) !== '');
t('Şirkətin borcları: ekran açarı; Baxış ilə yazmaq olmaz, Dəyişiklik ilə olar, Silmə ayrıca; başqa ekranla oxumaq olmaz', authz_read_tier(mk(['company-debts' => 1]), 'company_debt_ops') === 'full' && authz_write_denied(mk(['company-debts' => 1]), 'company_debts', 'POST', ['ad' => 'x']) !== '' && authz_write_denied(mk(['company-debts' => 2]), 'company_debt_ops', 'POST', ['meblag' => 1]) === '' && authz_write_denied(mk(['company-debts' => 2]), 'company_debt_ops', 'DELETE', []) !== '' && authz_read_tier(mk(['contracts' => 3, 'payments' => 3]), 'company_debts') === null);
t('Borc ödənişləri hesabatı: hüquq açarı; yalnız borc yerlərinin adları (əməliyyat siyahısı yox)', authz_can(mk(['report-debt-payments' => 1]), 'report-debt-payments', 1) && authz_read_tier(mk(['report-debt-payments' => 1]), 'company_debts') === 'ref' && authz_read_tier(mk(['report-debt-payments' => 1]), 'company_debt_ops') === null);

/* ---------- 6) hazırkı təhsilatçı/kurator qaydası ---------- */
t('Boş tarixçə → null', derive_current_assignee([], 'collectorId') === null && derive_current_assignee(null, 'collectorId') === null);
t('Açıq (son boş) təyinat seçilir', derive_current_assignee([['collectorId' => 'A', 'baslama' => '1', 'son' => '2'], ['collectorId' => 'B', 'baslama' => '2', 'son' => '']], 'collectorId') === 'B');
t('Açıq təyinat yoxdursa sonuncu', derive_current_assignee([['collectorId' => 'A', 'son' => '2'], ['collectorId' => 'B', 'son' => '3']], 'collectorId') === 'B');
t('Birdən çox açıq təyinatda İLK açıq (brauzerdəki find() kimi)', derive_current_assignee([['collectorId' => 'A', 'son' => ''], ['collectorId' => 'B', 'son' => '']], 'collectorId') === 'A');
t('Kurator açarı ilə', derive_current_assignee([['curatorId' => 'K', 'son' => '']], 'curatorId') === 'K');
t('Pozuq element atılır', derive_current_assignee(['pozuq', ['collectorId' => 'Z', 'son' => '']], 'collectorId') === 'Z');

/* ---------- 7) əhatə SQL şərti real məlumatda ---------- */
$pdo = get_pdo();
$contracts = $pdo->query("SELECT id, customerId, salespersonId, currentCollectorId AS cc, currentCuratorId AS ck,
        tehsilatciTeyinatlari AS tt, kuratorTeyinatlari AS kt FROM contracts")->fetchAll();
$drift = 0;
foreach ($contracts as &$c) {
    $c['dc'] = derive_current_assignee(json_decode((string) $c['tt'], true), 'collectorId');
    $c['dk'] = derive_current_assignee(json_decode((string) $c['kt'], true), 'curatorId');
    if ($c['dc'] !== $c['cc'] || $c['dk'] !== $c['ck']) { $drift++; }
}
unset($c);
t('Hazırkı təhsilatçı/kurator sütunları tarixçə ilə uyğundur (' . count($contracts) . ' müqavilə)', $drift === 0, $drift . ' uyğunsuzluq');

$sample = [];
foreach (['salespeople', 'collectors', 'curators'] as $tname) {
    $sample[$tname] = $pdo->query("SELECT id FROM `$tname` ORDER BY createdAt ASC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
}
// sınaq ssenariləri: hər biri tək, hamısı birlikdə, boş seçim
$scenarios = [
    'boş seçim (heç nə görünməməlidir)' => ['salespeople' => [], 'collectors' => [], 'curators' => []],
    'yalnız satıcılar' => ['salespeople' => $sample['salespeople'], 'collectors' => [], 'curators' => []],
    'yalnız təhsilatçılar' => ['salespeople' => [], 'collectors' => $sample['collectors'], 'curators' => []],
    'yalnız kuratorlar' => ['salespeople' => [], 'collectors' => [], 'curators' => $sample['curators']],
    'satıcı+təhsilatçı+kurator (OR)' => $sample,
];
$payRows = $pdo->query("SELECT contractId, meblag, emeliyyatNovu, collectorId FROM payments")->fetchAll();
foreach ($scenarios as $label => $sc) {
    $ctx = mk([], [], 'selected', $sc);
    // müstəqil (PHP) hesablama — SQL sütunlarından yox, tarixçədən
    $visible = [];
    foreach ($contracts as $c) {
        $in = in_array($c['salespersonId'], $sc['salespeople'], true)
            || ($c['dc'] !== null && in_array($c['dc'], $sc['collectors'], true))
            || ($c['dk'] !== null && in_array($c['dk'], $sc['curators'], true));
        if ($in) { $visible[$c['id']] = $c['customerId']; }
    }
    [$sql, $params] = authz_contract_scope($ctx, 'c', 'sc');
    $st = $pdo->prepare("SELECT COUNT(*) FROM contracts c WHERE $sql");
    $st->execute($params);
    $sqlCount = (int) $st->fetchColumn();
    t('Əhatə [' . $label . ']: müqavilə sayı SQL = müstəqil hesab (' . count($visible) . ')', $sqlCount === count($visible), 'SQL ' . $sqlCount . ' / müstəqil ' . count($visible));

    $custRef = array_flip(array_values($visible));
    [$sql2, $params2] = authz_contract_scope($ctx, 'c', 'sc');
    $st = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE EXISTS (SELECT 1 FROM contracts c WHERE c.customerId = customers.id AND $sql2)");
    $st->execute($params2);
    $custSql = (int) $st->fetchColumn();
    $existing = array_flip($pdo->query("SELECT id FROM customers")->fetchAll(PDO::FETCH_COLUMN));
    $custExpected = count(array_intersect_key($custRef, $existing));
    t('Əhatə [' . $label . ']: görünən müştəri sayı SQL = müstəqil hesab (' . $custExpected . ')', $custSql === $custExpected, 'SQL ' . $custSql . ' / müstəqil ' . $custExpected);

    $refSum = 0.0;
    foreach ($payRows as $p) {
        if (isset($visible[$p['contractId']]) && $p['emeliyyatNovu'] !== 'Geri qaytarma') { $refSum += (float) $p['meblag']; }
    }
    [$sql3, $params3] = authz_contract_scope($ctx, 'c', 'sc');
    $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN p.emeliyyatNovu = 'Geri qaytarma' THEN 0 ELSE p.meblag END), 0)
        FROM payments p WHERE 1=1 AND p.contractId IN (SELECT c.id FROM contracts c WHERE $sql3)");
    $st->execute($params3);
    $sqlSum = (float) $st->fetchColumn();
    t('Əhatə [' . $label . ']: ödənişlər cəmi SQL = müstəqil hesab', abs($sqlSum - $refSum) < 0.01, 'SQL ' . round($sqlSum, 2) . ' / müstəqil ' . round($refSum, 2));

    // Təhsilat hesabatı: ödəniş görünür = müqavilə əhatədədir VƏ YA ödənişin təhsilatçısı əhatədədir
    $refPay = 0;
    foreach ($payRows as $p) {
        if (isset($visible[$p['contractId']]) || ((string) $p['collectorId'] !== '' && in_array($p['collectorId'], $sc['collectors'], true))) { $refPay++; }
    }
    [$sql4, $params4] = authz_payment_collector_scope($ctx, 'p', 'rs');
    $st = $pdo->prepare("SELECT COUNT(*) FROM payments p WHERE $sql4");
    $st->execute($params4);
    $sqlPay = (int) $st->fetchColumn();
    t('Əhatə [' . $label . ']: Təhsilat hesabatında görünən ödəniş sayı SQL = müstəqil hesab (' . $refPay . ')', $sqlPay === $refPay, 'SQL ' . $sqlPay . ' / müstəqil ' . $refPay);
}
// Yeni ödənişə yazılacaq təhsilatçı = müqavilənin hazırkı təhsilatçısı (tarixçədən)
$pcBad = 0;
foreach (array_slice($contracts, 0, 200) as $c) {
    if (payment_collector_for_contract($pdo, $c['id']) !== $c['dc']) { $pcBad++; }
}
t('Yeni ödənişin təhsilatçısı = müqavilənin hazırkı təhsilatçısı (ilk 200 müqavilə)', $pcBad === 0, $pcBad . ' uyğunsuzluq');
t('Mövcud olmayan müqavilə üçün təhsilatçı yoxdur (ödəniş rədd edilir)', payment_collector_for_contract($pdo, '00000000-0000-0000-0000-000000000000') === null);
$allCtx = mk([], [], 'all');
t('Əhatəsiz ("Bütün müqavilələr") istifadəçi: şərt 1=1', authz_contract_scope($allCtx, 'c', 'sc')[0] === '1=1' && !authz_scoped($allCtx));

/* ---------- Zənglər (calls.php) ---------- */
t('Zənglər: ekran "calls" və hesabat "report-calls" reyestrdə', isset(perm_screens()['calls']) && isset(perm_screens()['report-calls']));
t('Zənglər: yazı hüququ — əlavə/dəyişmə "Dəyişiklik", silmə "Silmə"', authz_write_needs('contract_calls', 'POST', []) === [['screen' => 'calls', 'level' => 2]]
    && authz_write_needs('contract_calls', 'PUT', []) === [['screen' => 'calls', 'level' => 2]] && authz_write_needs('contract_calls', 'DELETE', []) === [['screen' => 'calls', 'level' => 3]]);
t('Zənglər: api.php ümumi siyahısı verilmir (oxuma yalnız calls-api.php ilə)', authz_read_tier(['role' => 'user', 'screens' => ['calls' => 3], 'extras' => [], 'scopeMode' => 'all', 'scope' => []], 'contract_calls') === null);
t('Zənglər: sistem tipləri (əlaqə nəticəsi 6, danışığın nəticəsi 6)', count(lk_system_types()['call-contact'][1]) === 6 && count(lk_system_types()['call-result'][1]) === 6);
$cz = ['zengVaxti' => '2026-10-01 10:00:00', 'vedTarix' => '2026-10-05', 'vedMeblag' => 100];
t('Vəd: aralıqda 100 ödənilib → yerinə yetirilib (zəngdən əvvəlki və vəddən sonrakı sayılmır)', call_promise_state($cz, [['2026-09-30', 500], ['2026-10-02', 60], ['2026-10-05', 40], ['2026-10-06', 9]], '2026-10-10') === ['kept', 100.0]);
t('Vəd: çatmayıb, tarix keçib → pozulub; keçməyib → gözlənilir', call_promise_state($cz, [['2026-10-02', 60]], '2026-10-06')[0] === 'broken' && call_promise_state($cz, [['2026-10-02', 60]], '2026-10-05')[0] === 'pending');
t('Gecikmə ayı (brauzerdəki monthsSince ilə eyni)', call_months_since('2026-02-10', '2026-10-15') === 8 && call_months_since('2026-02-10', '2026-10-09') === 7 && call_months_since('2026-10-20', '2026-10-15') === 0);
$me = ['id' => 'u1', 'role' => 'user'];
t('Zəng qeydini dəyişmək: yalnız yazan və yalnız həmin gün; admin — həmişə', call_edit_denied($me, ['userId' => 'u1', 'zengVaxti' => baku_today() . ' 09:00:00']) === ''
    && call_edit_denied($me, ['userId' => 'u2', 'zengVaxti' => baku_today() . ' 09:00:00']) !== '' && call_edit_denied($me, ['userId' => 'u1', 'zengVaxti' => '2020-01-01 09:00:00']) !== ''
    && call_edit_denied(['id' => 'a', 'role' => 'admin'], ['userId' => 'u2', 'zengVaxti' => '2020-01-01 09:00:00']) === '');

/* ---------- Bağlanan müqavilələr (closing.php) ---------- */
$mp = function ($y, $m0, $m1, $d = '05', $amt = 90) { $o = []; for ($m = $m0; $m <= $m1; $m++) { $o[] = [sprintf('%04d-%02d-', $y + intdiv($m - 1, 12), ($m - 1) % 12 + 1) . $d, $amt]; } return $o; };
t('Bağlanan: vaxtında ödəyən — maks. gecikmə 0', closing_max_arrears('2026-01-01', 10, 90, $mp(2026, 2, 9), '2026-10-18') == 0);
t('Bağlanan: əvvəlcədən ödəyib ara verən problemli deyil (gecikmə 0)', closing_max_arrears('2026-01-01', 10, 90, [['2026-02-15', 810]], '2026-10-18') == 0);
t('Bağlanan: 2 ay ödəməyib, sonra ödəyib — maks. gecikmə 2 (problemli)', closing_max_arrears('2026-01-01', 10, 90, array_merge([['2026-04-15', 270]], $mp(2026, 5, 9, '15')), '2026-10-18') == 2);
t('Bağlanan: cari ay yoxlanmır (ay hələ bitməyib)', closing_max_arrears('2026-08-01', 10, 90, [], '2026-09-30') == 0 && closing_max_arrears('2026-08-01', 10, 90, [], '2026-10-01') == 1);
t('Bağlanma tarixi: borcu sıfıra endirən ödəniş; çatmayıbsa boş; ödəniş tələb olunmursa müqavilə tarixi',
    closing_date('2026-01-01', 180, [['2026-03-01', 100], ['2026-02-01', 50], ['2026-04-01', 30]]) === '2026-04-01' && closing_date('2026-01-01', 180, [['2026-03-01', 100]]) === '' && closing_date('2026-01-01', 0, []) === '2026-01-01');
t('Bağlanan: hesabat reyestrdə', isset(perm_screens()['report-closing']));

/* ---------- Aylıq satış idxalı ---------- */
t('Satış idxalı: ekran reyestrdə və needs boşdur (öz API-si)', isset(perm_screens()['sales-import']) && perm_screen_needs()['sales-import'] === []);
$siNone = mk([]); $siView = mk(['sales-import' => 1]); $siWrite = mk(['sales-import' => 2]);
t('Satış idxalı: hüquqsuz — girişi yoxdur; Baxış — yoxlayır, idxal edə bilmir; Dəyişiklik — idxal edir',
    !authz_can($siNone, 'sales-import', 1) && authz_can($siView, 'sales-import', 1) && !authz_can($siView, 'sales-import', 2) && authz_can($siWrite, 'sales-import', 2));
t('Satış idxalı: əhatəsi məhdud istifadəçi bloklanır (authz_scoped), bütün müqavilələr əhatəsi — yox',
    authz_scoped(mk(['sales-import' => 2], [], 'selected', ['salespeople' => []])) && !authz_scoped($siWrite));
t('Satış idxalı: Excel üçün «Excelə export» ayrıca hüquqdur', !authz_extra($siWrite, 'export') && authz_extra(mk(['sales-import' => 1], ['export' => true]), 'export'));

/* ---------- Hesabat ayları (ayın bağlanması) ---------- */
t('Hesabat ayları: ekran reyestrdə, needs boşdur (öz API-si periods-api.php)', isset(perm_screens()['periods']) && perm_screen_needs()['periods'] === []);
t('Hesabat ayları: Baxış bağlaya bilmir, Dəyişiklik bağlayır', !authz_can(mk(['periods' => 1]), 'periods', 2) && authz_can(mk(['periods' => 2]), 'periods', 2));
t('Ayın adı təklifi: 05.10 → Oktyabr, 11.11 → Noyabr, 20.11 → Dekabr, 20.12 → növbəti ilin Yanvarı',
    period_suggest_name('2026-10-05') === '2026-Oktyabr' && period_suggest_name('2026-11-11') === '2026-Noyabr' && period_suggest_name('2026-11-20') === '2026-Dekabr' && period_suggest_name('2026-12-20') === '2027-Yanvar');
try {
    $plist = periods_all($pdo ?? get_pdo(), true);
    $okSeq = true; $open = 0;
    foreach ($plist as $i => $pp) {
        if ($pp['status'] === 'acik') { $open++; if ($pp['son'] !== null || $i !== count($plist) - 1) $okSeq = false; }
        elseif ($pp['son'] === null || $pp['son'] < $pp['baslama']) $okSeq = false;
        if ($i > 0 && $plist[$i - 1]['son'] !== null && period_next_day((string) $plist[$i - 1]['son']) !== $pp['baslama']) $okSeq = false;
    }
    t('Real bazada hesabat ayları ardıcıldır (boşluq / üst-üstə düşmə yoxdur), açıq ay ən çox biri və sonuncudur (' . count($plist) . ' ay)', $okSeq && $open <= 1 && (!$plist || $open === 1));
} catch (Throwable $e) { t('Hesabat ayları cədvəli oxundu', false, $e->getMessage()); }

/* ---------- SMS (QAYDALAR 42) ---------- */
t('SMS: ekranlar reyestrdə (şablonlar, qadağalar, hesabat) və «Uğursuz SMS-i yenidən göndərmək» hüququ', isset(perm_screens()['sms-templates'], perm_screens()['sms-bans'], perm_screens()['report-sms']) && isset(perm_extras()['sms-resend']));
t('SMS: nömrə 994 + mobil kod; şəhər nömrəsi rədd', sms_msisdn('050 123 45 67') === '994501234567' && sms_msisdn('+994 77 123 45 67') === '994771234567' && sms_msisdn('012 444 55 66') === '');
t('SMS: mətn latın hərflərinə (7-bit), 160/153 hissə', sms_translit('Əli Şərif ödəniş ₼') === 'Eli Serif odenis AZN' && sms_parts(str_repeat('a', 160)) === 1 && sms_parts(str_repeat('a', 307)) === 3);
t('Toplu SMS: ekran reyestrdə; Baxış göndərə bilmir, Dəyişiklik göndərir', isset(perm_screens()['sms-bulk']) && !authz_can(mk(['sms-bulk' => 1]), 'sms-bulk', 2) && authz_can(mk(['sms-bulk' => 2]), 'sms-bulk', 2));
/* ---------- Satış (mobil) (QAYDALAR 44) ---------- */
$spX = '11111111-2222-4333-8444-555555555555';
$spCtx = authz_build_ctx(['id' => 'selftest', 'username' => 'selftest'], ['role' => 'user', 'permissions' => json_encode(['screens' => ['sales-mobile' => 2]]), 'scope' => json_encode(['mode' => 'all']), 'salespersonId' => $spX]);
t('Satış (mobil): ekran reyestrdə; satıcıya bağlı istifadəçinin əhatəsi MƏCBURİ — yalnız öz satıcısı', isset(perm_screens()['sales-mobile']) && $spCtx['salespersonId'] === $spX && $spCtx['scopeMode'] === 'selected' && $spCtx['scope']['salespeople'] === [$spX] && !$spCtx['scope']['collectors']);
$bothCtx = authz_build_ctx(['id' => 'selftest', 'username' => 'selftest'], ['role' => 'user', 'permissions' => '{}', 'scope' => '{"mode":"all"}', 'collectorId' => $spX, 'salespersonId' => $spX]);
t('Satış (mobil): həm təhsilatçıya, həm satıcıya bağlı — ikisi də qalır, müqavilə əhatəsi təhsilatçı qaydası; admin bağlana bilməz', $bothCtx['salespersonId'] === $spX && $bothCtx['collectorId'] === $spX
    && $bothCtx['scope']['collectors'] === [$spX] && !$bothCtx['scope']['salespeople']
    && authz_build_ctx(['id' => 'a'], ['role' => 'admin', 'salespersonId' => $spX])['salespersonId'] === null);
[$fsq, $fsp] = authz_field_sale_scope($spCtx, 'fs', 'x');
t('Satış (mobil): sahə satışı əhatəsi — bağlı satıcı yalnız özününkü; məhdudiyyətsiz — hamısı; satıcı seçilməyibsə — heç nə', $fsq === 'fs.salespersonId = :xme' && $fsp === [':xme' => $spX]
    && authz_field_sale_scope($bothCtx, 'fs', 'x')[0] === 'fs.salespersonId = :xme' && authz_field_sale_scope(mk([], [], 'selected', ['salespeople' => [$spX]]), 'fs', 'x')[0] === 'fs.salespersonId IN (:x0)'
    && authz_field_sale_scope(mk([], [], 'all'), 'fs', 'x')[0] === '1=1' && authz_field_sale_scope(mk([], [], 'selected', ['collectors' => [$spX]]), 'fs', 'x')[0] === '0=1');
t('Satış (mobil): FİN 7 simvol, nömrə mobil (0 + 9 rəqəm), məbləğ 2 onluq', fs_valid_fin(fs_norm_fin(' 5abc 12x')) && !fs_valid_fin('5ABC12') && fs_norm_phone('+994 55 780 07 07') === '0557800707' && fs_norm_phone('012 444 55 66') === '' && fs_money('950,5') === 950.5 && fs_money('9.999') === null);
t('Satış SMS-i: növ «Satış», öz dəyişənləri ({fin} {mebleg} {xidmet} {cemi} {satici}); {qaliq} satış şablonunda naməlum', isset(SMS_TYPES['sale']) && sms_unknown_vars('{fin} {mebleg} {xidmet} {cemi} {satici} {tarix}', 'sale') === [] && sms_unknown_vars('{qaliq}', 'sale') === ['qaliq'] && sms_unknown_vars('{fin}', 'payment') === ['fin']);
t('Sahə satışlarının yoxlanması: ekran reyestrdə; Baxış təsdiq edə bilmir; yarımçıq müqavilə şərti (fieldSaleId + nömrə/müddət)', isset(perm_screens()['field-sales-review'])
    && !authz_can(mk(['field-sales-review' => 1]), 'field-sales-review', 2) && in_array('fieldSaleId', perm_protected_columns('contracts'), true) && in_array('fieldSaleId', perm_protected_columns('customers'), true)
    && fs_contract_incomplete(['fieldSaleId' => 'x', 'nomre' => '', 'muddet' => 10]) && fs_contract_incomplete(['fieldSaleId' => 'x', 'nomre' => 'N1', 'muddet' => 0])
    && !fs_contract_incomplete(['fieldSaleId' => 'x', 'nomre' => 'N1', 'muddet' => 10]) && !fs_contract_incomplete(['fieldSaleId' => '', 'nomre' => '', 'muddet' => 0]));
t('Bağlanmış aya yazmaq: hüquq reyestrdə; yalnız YENİ adi ödəniş (qaytarma/endirim/dəyişiklik yox)', isset(perm_extras()['period-write'])
    && period_new_payment_allowed(mk([], ['period-write' => true]), 'payments', 'POST', ['emeliyyatNovu' => 'Ödəniş'])
    && !period_new_payment_allowed(mk([], ['period-write' => true]), 'payments', 'POST', ['emeliyyatNovu' => 'Geri qaytarma'])
    && !period_new_payment_allowed(mk([], ['period-write' => true]), 'payments', 'PUT', ['emeliyyatNovu' => 'Ödəniş'])
    && !period_new_payment_allowed(mk(), 'payments', 'POST', ['emeliyyatNovu' => 'Ödəniş']));
t('OTP: növ reyestrdə, {kod} OTP-də icazəlidir, digər növlərdə yox; kod məlumata bağlıdır (dəyişəndə heş fərqli)', isset(SMS_TYPES['otp'])
    && sms_unknown_vars('{kod} {fin} {mebleg}', 'otp') === [] && sms_unknown_vars('{kod}', 'payment') === ['kod']
    && fs_otp_hash('s', ['fin' => 'A', 'phone' => '1', 'satis' => 10, 'xidmet' => 0]) !== fs_otp_hash('s', ['fin' => 'A', 'phone' => '1', 'satis' => 11, 'xidmet' => 0]));
$smsC = sms_config();
t('SMS: provayder ' . ($smsC['ok'] ? 'QURULUB (SMS_USER / SMS_PASS / SMS_NUMBER_ID var)' : 'QURULMAYIB — SMS göndərilməyəcək'), true);

/* ---------- İdarə paneli serverdə (QAYDALAR 60) — sorğu real bazada işləyir ---------- */
t('İdarə paneli: müqavilə/müştəri siyahısı və ödəniş cəmləri verilmir (kartlar report-api.php?report=dashboard-dan)',
    perm_screen_needs()['dashboard'] === ['@month' => 1] && authz_read_tier(mk(['dashboard' => 1]), 'contracts') === null
    && authz_read_tier(mk(['dashboard' => 1]), 'customers') === null && !authz_has_flag(mk(['dashboard' => 1]), '@sums'));
$dsF = date('Y-m-d', strtotime('-40 days')); $dsT = date('Y-m-d', strtotime('+1 day'));
$dsA = dash_summary($pdo, ['role' => 'admin'], $dsF, $dsT);
$dsIds = contract_status_ids($pdo); $dsB = (string) ($dsIds['bagli'] ?? '');
$dsQ = $pdo->prepare("SELECT COUNT(*) FROM contracts c WHERE COALESCE(c.statusId, '') <> ? AND " . fs_complete_sql('c')); $dsQ->execute([$dsB]);
$dsM = $pdo->prepare("SELECT COALESCE(SUM(meblag), 0) FROM payments WHERE odemeTarixi >= ? AND odemeTarixi < ? AND (emeliyyatNovu IS NULL OR emeliyyatNovu NOT IN ('Geri qaytarma', 'Endirim'))"); $dsM->execute([$dsF, $dsT]);
t('İdarə paneli (admin, son 40 gün): aktiv müqavilə sayı və «Toplanan» ayrıca sorğu ilə eyni; «Son müqavilələr» ≤ 6',
    $dsA['kpi']['active'] === (int) $dsQ->fetchColumn() && abs($dsA['kpi']['month'] - (float) $dsM->fetchColumn()) < 0.01 && count($dsA['recent']) <= 6,
    json_encode($dsA['kpi']));
t('İdarə paneli: əhatədə heç nə seçilməyib — bütün kartlar 0',
    ($e = dash_summary($pdo, mk(['dashboard' => 1], [], 'selected', ['salespeople' => [], 'collectors' => [], 'curators' => []]), $dsF, $dsT))['kpi']['active'] === 0
    && $e['kpi']['month'] == 0 && $e['ret']['count'] === 0 && $e['recent'] === []);

/* ---------- Hesabat «Ayın yekunu» (QAYDALAR 61) — real bazada işləyir ---------- */
t('Ayın yekunu: hüquq açarı reyestrdə, needs boşdur (hamısı report-api-dan); hüquqsuz girişi yoxdur',
    isset(perm_screens()['report-period-summary']) && perm_screen_needs()['report-period-summary'] === []
    && authz_can(mk(['report-period-summary' => 1]), 'report-period-summary', 1) && !authz_can(mk([]), 'report-period-summary', 1));
$psAll = periods_all($pdo, true);
if ($psAll) {
    $psP = end($psAll);
    $psR = period_month_report($pdo, ['role' => 'admin'], $psP, true);
    $psSum = function ($arr, $k) { $s = 0; foreach ($arr as $x) $s += $x[$k]; return $s; };
    t('Ayın yekunu (' . $psP['ad'] . ', admin): təhsilatçı və satıcı bölgüsünün cəmi ümumi rəqəmlərə bərabərdir',
        abs($psSum($psR['byCollector'], 'paySum') - $psR['general']['paySum']) < 0.05 && abs($psSum($psR['byCollector'], 'debt') - $psR['general']['debt']) < 0.05
        && $psSum($psR['bySalesperson'], 'newCount') == $psR['general']['newCount'] && $psSum($psR['bySalesperson'], 'active') == $psR['general']['active'],
        json_encode($psR['general']));
} else {
    t('Ayın yekunu: hesabat ayları yoxdur — real bazada yoxlanmadı', true);
}

/* ---------- Hesabat «Gündəlik ödənişlər» (QAYDALAR 63) ---------- */
t('Gündəlik ödənişlər: hüquq açarı reyestrdə, yalnız təhsilatçı adları (ref) lazımdır; hüquqsuz girişi yoxdur',
    isset(perm_screens()['report-daily-payments']) && perm_screen_needs()['report-daily-payments'] === ['collectors' => 'ref']
    && authz_can(mk(['report-daily-payments' => 1]), 'report-daily-payments', 1) && !authz_can(mk([]), 'report-daily-payments', 1));
$gdQ = $pdo->prepare("SELECT COUNT(*) FROM collectors WHERE (iseQebulTarixi IS NULL OR iseQebulTarixi <= ?) AND (isdenCixmaTarixi IS NULL OR isdenCixmaTarixi >= ?)");
$gdQ->execute([date('Y-m-d'), date('Y-m-01')]);
t('Gündəlik ödənişlər: «işləyən təhsilatçı» sorğusu real bazada işləyir (bu ay: ' . (int) $gdQ->fetchColumn() . ')', true);

/* ---------- Anbar kitabçaları (QAYDALAR 65) ---------- */
t('Anbar: 3 ekran açarı reyestrdə; Baxış ilə yazmaq olmaz, Dəyişiklik ilə olar, Silmə ayrıca; əhatə tətbiq olunmur',
    isset(perm_screens()['goods'], perm_screens()['warehouses'], perm_screens()['suppliers'])
    && authz_read_tier(mk(['goods' => 1]), 'goods') === 'full' && authz_write_denied(mk(['goods' => 1]), 'goods', 'POST', ['ad' => 'x']) !== ''
    && authz_write_denied(mk(['warehouses' => 2]), 'warehouses', 'PUT', ['ad' => 'x']) === '' && authz_write_denied(mk(['suppliers' => 2]), 'suppliers', 'DELETE', []) !== ''
    && authz_scope_write_denied($pdo, mk(['goods' => 2], [], 'selected', ['salespeople' => [], 'collectors' => [], 'curators' => []]), 'goods', 'POST', null, []) === '');
t('Anbar: başqa ekranın hüququ ilə mal/anbar/təchizatçı oxunmur; anbar ekranı satıcı adlarını (ref) alır',
    authz_read_tier(mk(['contracts' => 3, 'payments' => 3]), 'goods') === null && authz_read_tier(mk(['goods' => 3]), 'warehouses') === null
    && authz_read_tier(mk(['warehouses' => 1]), 'salespeople') === 'ref' && authz_read_tier(mk(['goods' => 1]), 'lookup_values') === 'ref');
$invOk = true; $invMsg = '';
try {
    foreach (['goods', 'warehouses', 'suppliers'] as $t_) { $pdo->query("SELECT COUNT(*) FROM `$t_`")->fetchColumn(); }
    $invMsg = 'mal: ' . (int) $pdo->query("SELECT COUNT(*) FROM goods")->fetchColumn() . ', anbar: ' . (int) $pdo->query("SELECT COUNT(*) FROM warehouses")->fetchColumn()
        . ', kateqoriya tipi: ' . (inv_category_type_id($pdo) !== '' ? 'var' : 'YOXDUR');
    if (inv_category_type_id($pdo) === '') $invOk = false;
} catch (Throwable $e) { $invOk = false; $invMsg = $e->getMessage(); }
t('Anbar sənədləri: ekran və hesabat açarları + «təsdiqi ləğv» əlavə hüququ; api.php stock_* cədvəllərini açmır (oxuma səviyyəsi yoxdur)',
    isset(perm_screens()['stock-docs'], perm_screens()['report-stock'], perm_screens()['report-stock-moves'], perm_extras()['stock-unpost'])
    && authz_read_tier(mk(['stock-docs' => 3]), 'stock_docs') === null && authz_read_tier(mk(['stock-docs' => 1]), 'goods') === 'ref' && authz_read_tier(mk(['report-stock' => 1]), 'warehouses') === 'ref');
$stOk = true; $stMsg = '';
try {
    $stMsg = 'sənəd: ' . (int) $pdo->query("SELECT COUNT(*) FROM stock_docs")->fetchColumn() . ', hərəkət: ' . (int) $pdo->query("SELECT COUNT(*) FROM stock_moves")->fetchColumn();
    $pdo->query("SELECT warehouseId, goodsId, SUM(say), SUM(maya) FROM stock_moves GROUP BY warehouseId, goodsId")->fetchAll();
    $neg = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT warehouseId, goodsId, SUM(say) s FROM stock_moves GROUP BY warehouseId, goodsId) x WHERE s < -0.0005")->fetchColumn();
    if ($neg > 0) { $stOk = false; $stMsg .= ', MƏNFİ QALIQ: ' . $neg; }
} catch (Throwable $e) { $stOk = false; $stMsg = $e->getMessage(); }
t('Anbar sənədləri: cədvəllər bazada, mənfi qalıq yoxdur (' . $stMsg . ')', $stOk);
t('Anbar: cədvəllər bazada yaradılıb, «Mal kateqoriyaları» tipi var (' . $invMsg . ')', $invOk);

/* ---------- nəticə ---------- */
$fail = 0;
foreach ($results as $r) { if (!$r[1]) $fail++; }
?><!DOCTYPE html>
<html lang="az"><head><meta charset="utf-8"><title>Səlahiyyət öz-özünə testi</title>
<style>
body{font-family:system-ui,Arial,sans-serif;background:#F5F2EA;margin:0;padding:28px;color:#241F17;}
h2{margin:0 0 6px;} .sum{font-size:16px;margin:12px 0 18px;font-weight:600;}
.ok{color:#3E7856;} .bad{color:#A9402F;font-weight:600;}
table{border-collapse:collapse;background:#fff;border-radius:8px;overflow:hidden;max-width:1100px;width:100%;}
td{padding:7px 12px;border-bottom:1px solid #E3DDCB;font-size:13.5px;vertical-align:top;} td:first-child{width:36px;}
.muted{color:#7A7263;font-size:12.5px;} a{color:#B8863B;}
</style></head><body>
<p><a href="index.php">← Proqrama qayıt</a></p>
<h2>Səlahiyyət və əhatə — öz-özünə test</h2>
<div class="muted">Yalnız oxuyur, heç nə yazmır. Bazadakı real məlumat üzərində işləyir.</div>
<div class="sum <?= $fail === 0 ? 'ok' : 'bad' ?>"><?= $fail === 0 ? '✅ Hamısı keçdi' : ('❌ ' . $fail . ' uğursuz') ?> (<?= count($results) ?> yoxlama)</div>
<table>
<?php foreach ($results as $r): ?>
<tr><td><?= $r[1] ? '✅' : '❌' ?></td><td><span class="<?= $r[1] ? '' : 'bad' ?>"><?= htmlspecialchars($r[0]) ?></span>
<?php if ($r[2] !== '' && !$r[1]): ?><div class="muted"><?= htmlspecialchars((string) $r[2]) ?></div><?php endif; ?></td></tr>
<?php endforeach; ?>
</table>
</body></html>
