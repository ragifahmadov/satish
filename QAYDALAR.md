# Layihə qaydaları (hər dəyişiklikdə yoxlanılmalıdır)

Bu fayl brauzerdən açılmır (`.htaccess`). Yeni ekran/hesabat/skript əlavə edəndə bu siyahıya baxın.

## Dəyişiklik logu (audit_log)

1. Məlumat dəyişən HƏR yol loga düşməlidir:
   - Müştəri / müqavilə / ödəniş / satıcı / təhsilatçı / kurator əlavə, dəyişiklik, silmə **yalnız `api.php` vasitəsilə** olmalıdır —
     orada log eyni əməliyyatda avtomatik yazılır. Başqa PHP faylından bu cədvəllərə birbaşa INSERT/UPDATE/DELETE yazmayın.
   - Başqa növ hadisələr (giriş, istifadəçi idarəsi, idxal, təmizləmə və s.) üçün `audit_event($pdo, 'ACTION', 'qısa mətn', [...])` çağırın.
2. Şifrə və ya şifrə hash-i heç vaxt loga yazılmır.
3. Toplu əməliyyatlarda (çox qeydi ardıcıl dəyişən ekran) sorğulara eyni `X-Op-Id` (+ `X-Op-Label`) başlığı göndərin —
   `apiUpdate(col, id, data, {opId, opLabel})`. Log ekranı onları bir sətirdə qruplaşdırır.
4. Çox böyük həcmli əməliyyatlarda (idxal kimi) hər qeydi ayrıca yox, **bir xülasə sətri** yazın.
5. Log yalnız oxunur: loga UPDATE/DELETE yazan heç bir kod olmamalıdır. `audit_log` cədvəli `$SCHEMA`-ya əlavə EDİLMƏMƏLİDİR
   (əks halda ümumi `api.php` onu oxuyub dəyişə bilər).
6. Log cədvəlinin strukturunu dəyişəndə `AUDIT_SCHEMA_VERSION` (audit.php) dəyişdirilməlidir.
7. Vaxtlar UTC saxlanılır, ekranda Bakı vaxtı göstərilir.

## Hesabatlar və Excel export

1. Hər hesabat səhifəsində **Excelə yüklə** düyməsi olmalıdır. Hesabatı `REPORT_EXPORTS` (app.html) siyahısında elan edin:
   sütunlar (`xl` başlıq, `type`: text/int/money/date, `width`, `val`), sətirlər, filtrlərin təsviri, cəmlər.
   Ekran cədvəlinin başlıq/xanaları də AYNI sütun elanından qurulmalıdır (ayrı-ayrı yazmayın) — ekranla Excel uyğunsuz qalmasın.
1a. **Axtar qaydası (bütün hesabatlar):** filtr dəyişəndə nəticə avtomatik yenilənmir — yalnız «Axtar» düyməsi (və ya filtr
   sahəsində Enter) ilə. Ekran açılanda nəticə yoxdur və ağır məlumat yüklənmir (`SCREEN_DEPS`-də yalnız filtr siyahıları).
   Filtr dəyişib axtarılmayıbsa "Filtrlər dəyişib" xəbərdarlığı görünür. Export yalnız axtarışdan sonra, AXTARIŞDAKI (applied)
   filtrlərlə. Hesabatı `REPORT_SEARCH`-də elan edin; düymələr `reportFilterButtonsHtml()`, xəbərdarlıq `reportDirtyHtml()`.
2. Export hadisəsi `export-log.php`-də `$REPORTS` siyahısına da əlavə olunmalıdır (siyahıda olmayan ad rədd edilir).
3. Fayl YARADILMAZDAN ƏVVƏL `export-log.php` çağırılır; loga yazılmasa fayl yaradılmır.
4. Fayl real `.xlsx`-dir (CSV yox): məbləğ rəqəm, tarix Excel tarixi, mətn (müqavilə №, telefon) mətn kimi yazılır;
   "=", "+", "@" ilə başlayan mətn düstur kimi icra olunmur.

## Performans

- Hər sorğu üçün bazaya qoşulma bir dəfə (`get_pdo()`), struktur yoxlaması konteynerdə bir dəfə.
- `api.php` cavablarında `Server-Timing` başlığı var (F12 → Network → Timing: auth / db / op / audit / total).
- Siyahılar üçün tam cədvəl yükləməkdənsə yığcam (aqreqat) sorğular üstünlük təşkil edir.

## Səlahiyyətlər və müqavilə əhatəsi

1. Nəzarət YALNIZ serverdə tətbiq olunur (`permissions.php`, `api.php`). Brauzerdə düyməni gizlətmək təhlükəsizlik deyil.
2. Müqavilə, ödəniş və müştəri məlumatı YALNIZ `authz_contract_scope()` şərtindən keçərək oxunur. Yeni hesabat/ekran/eksport üçün
   ayrıca, süzgəcsiz SQL yazmayın. Əhatə: satıcı/təhsilatçı/kurator üzrə OR, təhsilatçı/kurator üçün hazırkı aktiv təyinat
   (müqavilədə `currentCollectorId`, `currentCuratorId` — serverin özü tarixçədən hesablayır, müştəri yaza bilməz).
3. Yeni ekran/hesabat əlavə edəndə: `perm_screens()` + `perm_screen_needs()` (permissions.php), brauzerdə `SCREEN_DEPS` və `can()` gating;
   eksport varsa `REPORT_EXPORTS` + `export-log.php $REPORTS`. `SCREEN_DEPS` serverin `perm_screen_needs()` xəritəsindən kənara çıxmamalıdır.
4. Yeni yazma əməliyyatı üçün `authz_write_needs()`-də hüquq elan edin; sahə üzrə hüquq (məs. təyinat, məhkəmə qeydi) ayrıca yoxlanılır.
5. Yeni istifadəçinin hüququ boşdur (heç nəyə giriş yoxdur) — admin "Səlahiyyətlər" ekranında təyin edir. Boş/pozuq hüquq = giriş yoxdur (qapalı davranış).
6. Deploy-dan sonra `/authz-selftest.php` işlədilməlidir (hamısı ✅). Hüquq/əhatə dəyişiklikləri və icazə verilməyən cəhdlər loga düşür.
7. `users` cədvəlinin və əhatə sütunlarının strukturunu dəyişəndə `USERS_SCHEMA_VERSION` / `SCOPE_SCHEMA_VERSION` (permissions.php) artırılmalıdır.
8. Server tərəfli hesabat məlumatı `report-api.php`-dədir (hesabat açarı → ekran hüququ `$REPORT_SCREENS`). Yeni hesabat üçün orada
   ayrıca bölmə yazın; sətirlər yalnız `permissions.php`-dəki əhatə funksiyalarından keçsin.
9. Ödənişin təhsilatçısı (`payments.collectorId`) YALNIZ serverdə, ödəniş yaradılanda yazılır: müqavilənin hazırkı təhsilatçısı
   (`payment_collector_for_contract`). Təhsilatçısız müqaviləyə ödəniş/geri qaytarma qəbul edilmir; redaktədə təhsilatçı və müqavilə dəyişmir.
   Ödəniş ekranında başqa təhsilatçı seçilibsə (`reassignCollectorId`, "Təhsilatçı dəyişikliyi" → Dəyişiklik hüququ): müqavilənin
   təhsilatçısı `collector_reassign_list` ilə dəyişir (cari təyinat bu günlə bağlanır) və ödəniş BİR əməliyyatda, bir opId ilə loga düşür.
9a. Ödəniş hüquqları: qəbul = Ödənişlər → Dəyişiklik; mövcud ödənişi dəyişmək/silmək = ekrana baxış + "Ödənişi dəyişmək"/"Ödənişi silmək";
   "Geri qaytarma" sətrinə toxunmaq üçün əlavə "Mal qaytarılması" (`authz_payment_row_denied`).
10. Təhsilat hesabatında əhatə: müqavilə əhatədədir VƏ YA ödənişin təhsilatçısı əhatədədir (`authz_payment_collector_scope`).
   Bu qayda HƏLƏLİK yalnız bu hesabatdadır; digər ekranlar müqavilə əhatəsi (`authz_contract_scope`) ilə işləyir.
11. **Təhsilatçıya bağlı istifadəçi** (`users.collectorId`, Səlahiyyətlər ekranında "Bağlı təhsilatçı"): əhatə `authz_build_ctx()`-də MƏCBURİ
   təyin olunur (yalnız hazırkı təhsilatçısı özü olan müqavilələr), hesabatda yalnız öz ödənişləri; ödəniş yalnız bu günün (Bakı) tarixi ilə,
   geri qaytarma/təhsilatçı dəyişikliyi yox (`authz_collector_payment_denied`). Girişdə `tehsilat.php`-yə yönləndirilir.
12. **Mobil təhsilat** (`tehsilat.php` + `mobile-api.php`): ekran açarı `collector-mobile`. Hesablama funksiyaları (`scheduleMonths`,
   `scheduleDueCount`, `currentScheduleIndex`) app.html ilə EYNİDİR — dəyişəndə ikisini də dəyişin (test yoxlayır).
   Ödəniş göndərərkən brauzer `clientId` (uuid) verir; server eyni id-ni ikinci dəfə yazmır (mobil internetdə təkrar göndərmə).
13. **Müqavilə axtarışı** (`report-api.php?report=contracts`): bütün filtrlər serverdə, filtrlər arasında VƏ. Təhsilatçı/kurator "Ümumi"
   rejimi tarixçəyə baxır (SQL-də id mətni ilə ön-süzgəc + PHP-də JSON üzrə dəqiq yoxlama). Qrafik borcu serverdə `schedule_due_count()`
   ilə hesablanır — brauzerdəki `scheduleDueCount()` ilə EYNİ qayda (dəyişəndə ikisini də dəyişin). Təhsilatçıya bağlı istifadəçinin
   `report-api.php`-də yalnız "collections" (öz ödənişləri) hesabatına girişi var.
14. **Təhsilatçı hesabatları** (`collector_reports`, $SCHEMA-da, ekran açarı `collector-reports`): adi CRUD ekranı kimi `api.php` vasitəsilə
   (log avtomatik). Server `collector_report_prepare()`-də yoxlayır: tarix məcburi və gələcək deyil (Bakı), təhsilatçı mövcud, təhsilat məbləği
   məcburi, məbləğlər ≥0, sənəd sayı tam ədəd, bir təhsilatçı + bir gün = bir qeyd; **Göndərilən = Təhsilat − Benzin − Digər** server hesablayır,
   mənfi ola bilməz. Müqaviləyə bağlı deyil — əhatə tətbiq olunmur (yalnız ekran hüququ).
15. **Borclu müştərilərə satışlar** (`report-api.php?report=debtor-sales`, ekran `report-debtor-sales`): yeni satış anında müştərinin
   əvvəlki tarixli, BU GÜN HƏLƏ AÇIQ müqavilələri üzrə borcu (satış tarixindən əvvəlki ödəniş/qaytarmalarla) ≥ minimum hədd (defolt 60 ₼).
   Bağlanmış müqavilələr (köhnə də, yeni də) nəzərə alınmır. Hamısı əhatə daxilində. "Son ödənişdən keçən ay" brauzerdəki `monthsSince()` qaydası ilə.

16. **Cari ay təhsilat planı** (`report-api.php?report=monthly-plan`, ekran `report-monthly-plan`): yalnız CARİ ay (Bakı), keçmiş ay seçilmir.
   Taksit hər ayın 1-də ödənilməli sayılır (`schedule_due_count`). Plan = bu ay daxil çatmış taksitlər − ayın 1-dək ödənilib (0 ilə ayın 1-dəki
   qalıq borc arasında); Keçmiş gecikmə = keçən ayın sonunadək çatmış hissə (plana daxildir); Yığılıb = bu ayın ödənişləri (qaytarma yox);
   Qalıq = Plan − min(Yığılıb, Plan); İcra % = Σmin(Yığılıb, Plan) / ΣPlan. Təhsilatçı = müqavilənin hazırkı təhsilatçısı (yığılan da ona yazılır).
   Məhkəməlik defolt daxildir. Hamısı əhatə daxilində. Excel 2 vərəq (Ümumiləşdirilmiş, Detallı).
17. **Menyu qrupları** (`app.html → SCREENS`): İdarə paneli · Satış · Təhsilat · Təyinatlar · Hesabatlar · Məlumat kitabçası (+ Administrasiya).
   Qrup yalnız qovluqdur — hüquq hər ekranın özündədir. Hüququ olan ekranı olmayan qrup gizlənir; qrupda bir ekran qalırsa qrupsuz göstərilir;
   açıq ekranın qrupu həmişə açıqdır, digər açıq qruplar brauzerdə (localStorage) yadda saxlanır. Yeni ekran uyğun qrupa əlavə olunur.
18. **Öz şifrəsini dəyişmək** (`password-api.php`; masaüstündə "Şifrəni dəyiş" ekranı `change-password`, mobil `sifre.php`): hər daxil olmuş
   istifadəçiyə açıqdır (ekran hüququ YOXDUR — `OPEN_SCREENS`), yalnız ÖZ hesabı (id sessiyadan). Hazırkı şifrə yoxlanır; yeni ≥6 simvol,
   təkrarı eyni, hazırkı ilə fərqli. Yalnız POST + JSON. Dəyişiklik və `USER_PASSWORD` logu bir əməliyyatda; səhv hazırkı şifrə → `PASSWORD_FAILED`.
   Şifrə/hash loga yazılmır. Başqasının şifrəsini yalnız admin (admin.php) dəyişir.
19. **Köməkçi məlumatlar və müqavilə statusu** (`lookups.php`; cədvəllər `lookup_types`, `lookup_values` — $SCHEMA-da; ekran `lookups`,
   Məlumat kitabçası altında). Tip + dəyərlər (ad, sıra, rəng, defolt, aktiv). Sistem tipi `contract-status` və sistem dəyərləri
   (normal, gecikme, mehkeme, icra, bagli) proqram tərəfindən KODLA tanınır: adı/rəngi dəyişə bilər, kodu/tipi dəyişmir, silinmir, passiv edilmir.
   Ad tip daxilində unikaldır (Azərbaycan hərfləri ilə böyük/kiçik fərqsiz); işlədilən dəyər silinmir (passiv edilir); tipdə bir defolt.
   Müqavilədə `statusId` + `statusTarix` (tarixi yalnız server yazır). Əllə dəyişmək: ayrıca hüquq `contract-status` (dəyişməyən statusId
   üçün tələb olunmur). Yeni müqavilə: hüququ yoxdursa defolt. Avtomatik (`contract_status_auto`, ödəniş əlavə/dəyiş/sil zamanı, eyni
   əməliyyatda, loga "Avtomatik (…)"): qalıq ≤ 0 → Bağlı (istənilən statusdan); Gecikmə + qrafik üzrə borc yoxdur → Normal;
   Bağlı + borc yenidən yaranıb → qrafik borcu varsa Gecikmə, yoxsa Normal. Gecikmiş borc = qrafik üzrə borc > 0 (istənilən məbləğ).
   Normal → Gecikmə avtomatikası YOXDUR (sonrakı mərhələ). Statussuz müqavilələr (deploy, idxal) whoami.php-də ilkin doldurulur (bir FIX sətri).
   Status müqavilə göstərən hər ekranda və hesabatda (Excel daxil) göstərilir; filtr: Müqavilələr siyahısı və Müqavilə axtarışı.
20. **Gecikmiş müqavilələr — tablar:** nəticə 4 tabda: Ümumi siyahı · Kurator üzrə · Təhsilatçılar üzrə · Satıcılar üzrə (müqavilənin HAZIRKI
   kuratoru/təhsilatçısı/satıcısı; sütunlar: Ad · Müqavilə sayı · Satış məbləği · Cari borc · Qrafik borcu · Orta gecikmə (ay); "Təyin olunmayıb"
   sonda, "Cəmi" sətri). Şəxs sətrinə klik → Ümumi siyahıda şəxs süzgəci (nişan ✕ ilə götürülür; əsas filtrləri dəyişmir, yeni «Axtar» təmizləyir).
   Excel: 4 vərəq + Məlumat; Ümumi siyahı vərəqində həmişə bütün axtarış nəticəsi (şəxs süzgəcindən asılı deyil).
21. **«Bağlı» müqavilə** (status kodu `bagli` — əllə, idxalla və ya avtomatik): SERVERDƏ kilidlidir — müqavilə sahələri, silmə, təyinatlar,
   məhkəmə qeydi, ödəniş qəbulu/dəyişməsi/silinməsi, mal qaytarılması → 409 (`CONTRACT_CLOSED_MSG`). Yeganə istisna: "Müqavilə statusunu
   dəyişmək" hüququ ilə YALNIZ statusu dəyişmək (müqavilə yenidən açılır). Göstərilmir: Gecikmiş, Cari ay planı, Borclu satışlar,
   mobil təhsilat, ödəniş seçimi, təyinat siyahıları, borc sorğusu, İdarə paneli cəmləri. Göstərilir: Müqavilələr və Müqavilə axtarışı
   (defolt "Bağlı xaric", filtrdə "Hamısı (Bağlı daxil)"), Təhsilat hesabatı (keçmiş ödənişlər). Yeni ekran/hesabat bu qaydaya əməl etməlidir
   (`contract_open_sql()` / brauzerdə `isClosed()`).
22. **Status/təhsilatçı idxalı** (`status-import.php`, yalnız admin, Administrasiya menyusu): xlsx (Müqavilə № + Tehsilatci + Status) + mapping
   ("fayldakı = sistemdəki ad"; sağ tərəf boş — dəyişmir; boş xana — dəyişmir). Ada görə uyğunlaşdırma (hərf fərqləri nəzərə alınmır);
   tapılmayan/təkrar ad — xəta, tətbiq bloklanır. Əvvəl önizləmə (bazaya yazılmır), sonra təsdiq: bir əməliyyat, hər müqavilə loga (bir opId) + IMPORT xülasəsi.
   Təhsilatçı "Təhsilatçı dəyişikliyi" qaydası ilə. Önizləmə tokeni 1 saat, bir dəfəlik, yalnız onu yaradan admin üçün.
23. **Şirkətin borcları** (`company-debts.php`; cədvəllər `company_debts`, `company_debt_ops` — $SCHEMA-da; ekran `company-debts`, menyu
   «Maliyyə»). Tip: birdefelik | kredit | faizli. Qalıq = başlanğıc + artım − ödəniş; "faiz" (yalnız faizli borcda) qalığı azaltmır;
   kreditdə məbləğ faiz daxil qalıqdır. Server yoxlayır: ad unikal, məbləğ > 0, tarix gələcək deyil, ödəniş/artımın silinməsi qalığı mənfi
   etməz, əməliyyatı olan borcun tipi dəyişmir və borc silinmir, ödəniş günü 1–31. Vəziyyəti (aktiv/bağlı) server qalığa görə yazır (loga
   "Avtomatik"). Bu ay: kredit/faizli + aylıq ödəniş var + ödəniş günü keçib + bu ay ödənməyib → qırmızı. Ekran hüququ, Excel (Borclar +
   Əməliyyatlar) + log. İlkin məlumat: `company-debts-seed.php` (yalnız admin, yalnız boş cədvəldə, bir dəfə; 17 borc — borclar_1.xlsx).
24. **Borc ödənişləri** (`report-api.php?report=debt-payments`, ekran `report-debt-payments`): şirkətin borcları üzrə seçilmiş dövrün
   əməliyyatları (tarix intervalı məcburi; filtrlər: borc yeri, tip, növ). Ümumiləşdirilmiş: borc yeri üzrə əsas borc ödənişi, faiz,
   cəmi ödənilib (= əsas + faiz), borc artımı (ayrıca); Detallı: hər əməliyyat. «Axtar», ayrıca hüquq (ekran hüququ kifayət deyil),
   Excel 2 vərəq + log. Əhatə yoxdur; bağlı təhsilatçının girişi yoxdur.
25. **40 gün güzəşt (ödəniş qrafiki):** müştəri ödənişə müqavilədən 40 gün sonra başlayır. 1-ci taksitin AYI = müqavilə tarixi + 40 gün
   düşən ay, sonrakılar hər növbəti ay (gün vacib deyil — taksit öz ayında ödənilir). Bir qayda: serverdə `schedule_due_count()` /
   `schedule_grace_start()` (permissions.php), brauzerdə `scheduleMonths()` (app.html və tehsilat.php — mətn EYNİ). Təsir edir: qrafik üzrə
   borc, statusların avtomatikası, Cari ay planı, ödəniş/mobil qrafik. Gecikmiş müqavilələr və Borclu satışlarda ödənişi olmayan
   müqavilədə gecikmə müqavilə tarixi + 40 gündən sayılır. Köhnə müqavilələrə də tətbiq olunur; ödənişlərdə yazılmış "qrafik ayı" dəyişmir.
26. **Menyu və ilk ekran:** girişdə ilk ekran İdarə paneli (hüququ yoxdursa — `pickInitialScreen()` sırası ilə icazəli ilk ekran, onun qrupu açıq).
   Menyu qrupları girişdə / F5-də bağlıdır; açılan qrup yalnız səhifə yenilənənə qədər açıq qalır (brauzerdə saxlanmır). Xidməti alətlər
   (`status-import.php`, `fix-qrafik.php`, `reset.php`) menyudan çıxarılıb — səhifələr qalır (yalnız admin, ünvanla). `fix-qrafik.php`
   40 gün güzəşti NƏZƏRƏ ALMIR — işlətməyin.
27. **Zənglər (ofis əməkdaşı → müştəri):** cədvəl `contract_calls`; qaydalar `calls.php`-də. Hüquq: ekran «Zənglər» (Baxış — siyahılar,
   kart, tarixçə; Dəyişiklik — zəng qeyd etmək və ÖZ qeydini YALNIZ HƏMİN GÜN dəyişmək; Silmə — qeydi silmək; admin — həmişə),
   ayrıca «Hesabat: Zənglər». Əhatə — müqavilə əhatəsi; Bağlı müqaviləyə zəng yazılmır, onun zəngləri dəyişmir (409).
   Vaxt, əməkdaş və zəng anındakı borc/gecikmə/status SERVERDƏN yazılır. Nəticələr köməkçi məlumatlardadır (sistem tipləri
   `call-contact`, `call-result`, kodla tanınır): danışıq olmayıbsa (cavabsiz/sondurulub/sehv) nəticə və vəd yazılmır; «Cavab verdi»də
   danışığın nəticəsi, «Söz verdi»/«Qismən»də vəd məbləği+tarixi məcburidir. Vəd: zəng günündən vəd tarixinədək real ödənişlər ≥ vəd
   → yerinə yetirilib; tarix keçib → pozulub; əks halda gözlənilir. «Bu gün zəng ediləcəklər» = SON zəngin növbəti zəng tarixi çatıb /
   vədi pozulub / vəd tarixi bu gündür. Oxuma yalnız `calls-api.php` və `report-api.php?report=calls` ilə (api.php siyahı vermir).
28. **Bağlanan müqavilələr (hesabat):** qaydalar `closing.php`-də; bir sorğu iki siyahı qaytarır. «Bağlanmasına az qalanlar» —
   bağlı olmayan, qalan taksit = ⌈qalıq ÷ aylıq taksit⌉ ≤ N (N 1–24, defolt 2). «Yaxın vaxtda bağlananlar» — borcu ödənişlərlə tam
   bağlanmış, bağlanma tarixi (borcu sıfıra endirən ödəniş) son N ay içində; «Bağlı» statuslu, amma borcu qalan müqavilə göstərilmir.
   Bu hesabat «Bağlı xaric» qaydasına istisnadır. «Problemsiz»: status Normal və qrafik borcu yoxdur (1-ci siyahı) + müqavilə boyu
   heç bir TAM ayın sonunda qrafik üzrə gecikmə 2 aylıq taksitə çatmayıb (əvvəlcədən ödəyib ara verən problemli sayılmır).
   «Digər açıq borc» — müştərinin əhatədəki digər bağlı olmayan, borclu müqavilələri (cəm, say, gecikmə var/yox).
29. **Təhsilat hesabatı — çoxseçim və ilkin ödəniş:** təhsilatçı filtri çoxseçimlidir (`collector` = vergüllə id-lər və/və ya
   `__none__`; boş = hamısı; aralarında VƏ YA). Ödəniş sətirlərində təhsilatçı = ödənişin özünə yazılmış təhsilatçı (əvvəlki kimi).
   «İlkin ödəniş / çatdırılma xidməti» ayrıca iki tabda (ümumiləşdirilmiş — satıcı üzrə; detallı — müqavilə üzrə): müqavilə tarixi
   dövrdə olan, ilkin ödənişi > 0 müqavilələr (bağlılar da); ödənişə yazılmış təhsilatçı olmadığı üçün təhsilatçı filtri müqavilənin
   HAZIRKI təhsilatçısına tətbiq olunur; əhatə — müqavilə əhatəsi; mobil «Mənim ödənişlərim»də yoxdur. Excel 4 vərəq + Məlumat.
30. **«Təhsilatçılar üzrə» tabı (Təhsilatçı hesabatları):** yalnız cari ay; hüquq — «Təhsilatçı hesabatları» Baxış
   (`report-api.php?report=collector-plan`). Plan — Cari ay planı ilə EYNİ funksiya (`mp_contract_plans`: əhatə + Bağlı xaric, hazırkı
   təhsilatçı): Keçmişdən qalan borc + Cari ayda yığmalı = Cəmi plan. Yığılıb — təhsilatçının bu ay yazdığı gündəlik hesabatlardakı
   «Təhsilat məbləği» (əhatəsiz); Xərclər — benzin + digər. İcra % (cari ay) = yığılıb ÷ cari ayda yığmalı; İcra % (ümumi) = yığılıb ÷
   cəmi plan; rəng <50 qırmızı, 50–80 sarı, ≥80 yaşıl. Excel + log.
31. **Ödənişlər — «Bağlanmış müqavilələrdə də axtar»:** defolt söndürülüb, ekran menyudan hər açılanda söndürülür; seçiləndə bağlı
   müqavilələr də tapılır («Bağlı», «yalnız baxış» nişanı), açılanda yalnız baxış (qəbul forması, dəyiş/sil yoxdur; server 409).
32. **Məhkəmə qeydi → status «Məhkəmə»:** müqaviləyə məhkəmə qeydi ƏLAVƏ olunanda (qeyd sayı artanda) server statusu avtomatik
   «Məhkəmə» edir (`contract_status_court`, eyni əməliyyatda, loga «Avtomatik (məhkəmə qeydi)», status tarixi — bu gün; «Müqavilə
   statusunu dəyişmək» hüququ tələb olunmur). İstisna: status artıq Məhkəmə və ya İcradır (geri salınmır), Bağlıdır (dəyişmir).
   Qeyd silinəndə status dəyişmir. Mövcud qeydli müqavilələrə geriyə tətbiq olunmur.
33. **Məhkəmə statusu düzəlişi (bir dəfəlik, yalnız admin):** `court-status-fix.php` (Administrasiya menyusunda). Məhkəmə qeydi olan,
   statusu Məhkəmə/İcra/Bağlı olmayan müqavilələr; önizləmə — hazırkı status üzrə qruplar (defolt seçilir: Normal, Gecikmə, statussuz;
   öz statusları admin özü seçir); tətbiq hissə-hissə (50), eyni opId, sonda FIX xülasə; təkrar işlədilsə artıq Məhkəmə olanlara toxunmur.
34. **Zənglər → Gecikmiş müqavilələr:** gecikmə ayı intervalla süzülür — «ən azı» (boş = 2, 2-dən az olmur) və «ən çox» (boş = həddsiz);
   «ən çox» < «ən az» olarsa server 400, brauzer sorğu göndərmir.
35. **İdarə paneli — «Bu ay bağlanan müqavilələr»:** statusu «Bağlı» və status tarixi cari aya (Bakı) düşən müqavilələrin sayı
   (tam ödənişlə avtomatik və ya əllə/idxalla bağlanma); əhatə — istifadəçinin müqavilə əhatəsi (brauzerdəki siyahı serverdən süzülüb gəlir).
36. **İdarə paneli — «Geri qaytarmalar»:** ümumi say və cəm (müsbət), altında bu ayın sayı/cəmi; serverdə aqreqat
   (`api.php?col=payments&agg=ret&ym=YYYY-MM`, bayraq `@month` — İdarə paneli hüququ), əhatə daxilində; bütün görünən müqavilələr (bağlılar da).
37. **İdarə panelinin hesabat dövrü:** «Toplanan», «Bağlanan müqavilələr» və «Geri qaytarmalar»ın dövr hissəsi — keçmiş ayın 5-dən
   (daxil) cari ayın 5-dək (daxil deyil, yəni 4-ü daxil), Bakı tarixi ilə (`dashPeriod()`, `DASH_PERIOD_DAY=5`). Server aqreqatları
   `agg=month` / `agg=ret` `from`+`to` (to daxil deyil) qəbul edir; `ym` köhnə uyğunluq üçün qalır. Dövr başlıqda və kart adlarında yazılır.
38. **Endirim / borcun silinməsi** (`payments.emeliyyatNovu = 'Endirim'`, müsbət məbləğ): borcu və qrafik borcunu ödəniş kimi azaldır,
   tam silinəndə müqavilə avtomatik «Bağlı» olur; amma **pul deyil** — Təhsilat hesabatına, İdarə panelinin «Toplanan» / «Toplanmış məbləğ»inə,
   aylıq plandakı «yığılıb»a, son ödəniş tarixinə (gecikmə) və zəng vədinin icrasına düşmür. Bu ayın endirimi aylıq planda yığılmalı məbləği
   azaldır (əvvəl gecikmədən, sonra cari aydan). Hüquq: əlavə hüquq «Endirim / borcun silinməsi» + Ödənişlər ekranı (Baxış kifayətdir);
   təsdiq yoxdur, hədd yoxdur. Server yoxlayır: səbəb (qeyd) məcburi, məbləğ > 0 və qalıq borcdan çox deyil (redaktədə köhnə məbləğ nəzərə
   alınır), tarix düzgün və gələcək deyil, bağlı müqavilədə 409; təhsilatçı yazılmır (null), mobil təhsilatçı endirim edə bilməz; növ redaktədə
   dəyişmir. Dəyişmək/silmək üçün əlavə olaraq «Ödənişi dəyişmək/silmək». Hesabat «Endirimlər» (`report-discounts`, Excel + log):
   əməkdaş = logda sətrin CREATE yazısının istifadəçisi. İdarə panelində «Endirimlər» kartı (dövr + ümumi).
39. **Aylıq satış idxalı** (`sales-import.php` + `sales-import-api.php` + `lib_sales_import.php`, ekran açarı `sales-import`): ayın satış siyahısı
   (.xlsx, ilk vərəq, sütunlar BAŞLIĞA görə: TARIX, SENED NO, AAS, ILKIN ODENIS, DEYERI, AYLIQ ODENIS, FIN KOD, TEL NO, adres, SATİCİ).
   Hüquq: Baxış = «Əvvəlcədən yoxla» (bazaya heç nə yazılmır); Dəyişiklik = «İdxal et»; Excel — ayrıca «Excelə export». Əhatəsi məhdud
   istifadəçi işlədə bilməz. Eyni təhlil həm yoxlamada, həm idxalda SERVERDƏ yenidən aparılır (brauzerin göndərdiyi nəticəyə etibar yoxdur;
   brauzer yalnız seçilmiş sətir nömrələrini və satıcı uyğunluğunu göndərir, xətalı sətir heç vaxt yazılmır). Xəta: təkrar/boş/bazada olan №,
   ad boş, tarix gələcək, məbləğ düzgün deyil, nağd satış, satıcı tanınmayıb, eyni FIN-də fərqli ad, bazada birmənalı olmayan müştəri.
   Xəbərdarlıq: FIN yox/səhv, telefon, tam olmayan ad, müddət > 12 ay, ehtimal olunan təkrar (defolt seçilmir). Müştəri: FIN → ad üzrə mövcud
   tapılır, yoxsa yeni (mövcud müştəri DƏYİŞDİRİLMİR — yeganə istisna: ad üzrə tapılan müştərinin FIN-i bazada BOŞDURSA və fayldakı
   düzgün FIN bazada başqa müştəridə yoxdursa, idxalda bu FIN müştəriyə yazılır; yoxlamada xəbərdarlıq kimi göstərilir, logda müştərinin
   «Dəyişiklik»i + xülasədə say; eyni FIN-siz müştəriyə faylda fərqli FIN-lər düşürsə — xəta; dolu FIN heç vaxt üzərinə yazılmır). Müddət = ⌈(dəyər − ilkin) ÷ aylıq − 0,05⌉; faylın aylığı sistemdəkindən >0,5 ₼ fərqlənirsə
   müqavilənin qeydinə yazılır. Yazma: 30 sətirlik dəstələr, hər dəstə bir tranzaksiya; hər müştəri/müqavilə `audit_log_create` ilə eyni
   tranzaksiyada, eyni opId ilə loga düşür + sonda bir xülasə (IMPORT). Təkrar işə salmaq təhlükəsizdir (№ bazada varsa keçilir). Satıcı
   uyğunluğu (`sales_import_aliases`, $SCHEMA-da deyil) yalnız idxal tamamlananda yazılır. Təhsilatçı TƏYİN OLUNMUR (faylda yoxdur) —
   «Təhsilatçı dəyişikliyi» ilə təyin edilir. Excel (yoxlama nəticəsi) server tərəfdə yaradılır: əvvəl STRİKT log, sonra fayl.
40. **Hesabat ayları və ayın bağlanması** (`periods.php` qaydalar, `periods-api.php` server, cədvəllər `report_periods`, `period_snapshots` —
   $SCHEMA-da deyil, avtomatik yaranır; ekran açarı `periods`): ay = ad + başlanğıc + son; üst-üstə düşmə və boşluq yoxdur; yalnız bir açıq
   (cari) ay (son = boş, «bu günə qədər»). İlk ay əl ilə yaradılır; ayı bağlayanda son tarix seçilir (≥ başlanğıc, **≤ dünən**, Bakı) və növbəti
   ay ertəsi gündən avtomatik açılır (ad təklifi: başlanğıc ayın 1–15-dədirsə həmin ay, yoxsa növbəti — «2026-Oktyabr», dəyişmək olar).
   Hüquq: Baxış — siyahı və yekun önizləməsi; Dəyişiklik — ilk ay, bağlamaq, ad; **yenidən açmaq — yalnız admin, səbəb məcburi, yalnız son
   bağlı ay** (açıq ay silinir, günləri birləşir, şəkil silinir). Bağlananda bir tranzaksiyada: status, şəkil (hər müqavilə: son tarixə
   görə xalis satış, ilkin, ödənilib, endirim, qaytarma, qalıq, bağlı/bağlanma tarixi), növbəti ay və log (PERIOD_CLOSE + PERIOD_CREATE eyni
   opId). **Kilid** (`period_write_check`, api.php POST/PUT/DELETE): tarixi bağlı aya düşən ödəniş / geri qaytarma / endirim (köhnə və yeni
   tarix), müqavilənin maliyyə sahələri (tarix, məbləğ, ilkin, müddət — dəyişibsə; digər sahələr olar), təhsilatçı hesabatı → 409, admin
   də. İlk aydan əvvəlki tarixlər — yalnız admin. Ay yoxdursa kilid işləmir. İdxal (satış idxalı): bağlı aya düşən sətir — xəta, admin
   üçün — keçir. Kilidlənmir: zənglər, statuslar, məhkəmə qeydləri, təyinatlar. İdarə paneli: dövr = seçilmiş hesabat ayı (defolt cari
   açıq ay); bağlı ay seçiləndə «Aktiv / Ümumi satış / Toplanmış / Qalıq borc / Bağlanan» — şəkildən (əhatə müqavilənin bugünkü təyinatı
   ilə), «Toplanan / Qaytarma / Endirim» — dövr üzrə (məlumat kilidli olduğu üçün dəyişmir). Ay yoxdursa köhnə «5-dən 5-dək» qaydası.
   Menyu: «Hesabat ayları» və «Aylıq satış idxalı» — «Administrasiya» qrupunda (qrup admin və bu iki hüquqdan biri olana görünür).
41. **Cari ay təhsilat planı və «Təhsilatçılar üzrə» — dövr seçimi** (`report-api.php` → `mp_period`, `mp_contract_plans`): iki rejim —
   **Hesabat ayı** (siyahıda yalnız hesabat ayları; defolt cari açıq ay; açıq ayın sonu = başlanğıc + 1 ay − 1 gün; bağlı ay — başlanğıc–son;
   hesabat ayı yoxdursa — cari təqvim ayı) və **Tarix intervalı** (`pmode=interval&from&to`, from ≤ to, ən çox 12 ay; server 400).
   Hesab: **taksitin son günü = ayın son günü**; gecikmə = son günü dövrün başlanğıcından əvvəl olan taksitlər − başlanğıcadək ödənilən;
   dövrün taksiti = son günü dövrə düşən taksitlər; plan = gecikmə + dövrün taksiti (qalıq borcdan çox deyil); dövrdəki endirim planı
   azaldır (əvvəl gecikmədən). «Yığılıb»: plan hesabatında — dövrdəki ödənişlər (qaytarma və endirim xaric); «Təhsilatçılar üzrə»də —
   tarixi dövrə düşən gündəlik hesabatların «Təhsilat məbləği», xərclər də dövr üzrə. Bağlı müqavilə yalnız dövrün başlanğıcından ƏVVƏL
   bağlanıbsa (status tarixi < başlanğıc) çıxarılır; dövrdə / sonra bağlananlar planda qalır. Seçilmiş dövr cavabda (`period`) qayıdır,
   ekranda və Excel-in «Məlumat» vərəqində («Dövr») yazılır. «Axtar» qaydası hər iki ekranda; hüquqlar dəyişmir.
   Tarix xanaları dd.mm.yyyy formatındadır (mətn xanası + təqvim düyməsi, `dmyInputHtml`; brauzerin dilindən asılı deyil; filtrdə ISO, səhv tarix «Axtar»da xəta).
   Ekranda defolt: rejim «Tarix intervalı», hər iki tarix — bu gün (Bakı); «Filtrləri təmizlə» də buna qaytarır (server defoltu — parametrsiz sorğu — hesabat ayıdır).
42. **SMS (SmileSMS) — 1-ci mərhələ** (`sms.php` qaydalar və göndərmə, `sms-api.php`, `report-api.php?report=sms`; cədvəllər `sms_templates`,
   `sms_bans`, `sms_log` — $SCHEMA-da deyil, avtomatik yaranır). Provayder: HTTP POST JSON `webSmppBulk.jsp`, başlıqlar X-Username / X-Password /
   X-Number-Id; giriş məlumatları YALNIZ mühit dəyişənlərində `SMS_USER`, `SMS_PASS`, `SMS_NUMBER_ID` (koda, sənədə, loga yazılmır; boşdursa
   SMS göndərilmir — «Provayder qurulmayıb»). Mətn MƏCBURİ latın hərflərinə çevrilir (hərfli göndərən adı yalnız 7-bit), ≤ 612, 160/153 hissə.
   Nömrə — müştərinin «Əlaqə nömrəsi 1» → 994 + 9 rəqəm, yalnız mobil kod (10, 50, 51, 55, 60, 70, 77, 99). **Şablonlar** (ekran
   `sms-templates`: Baxış / Dəyişiklik / Silmə): növlər Ödəniş (yalnız bir aktiv), Gecikmə, Reklam; dəyişənlər {ad} {soyad} {tam_ad}
   {muqavile} {tarix} {mebleg} {qaliq} {qrafik_borc} {gecikme_ay} — naməlum dəyişən → 400. **Qadağalar** (ekran `sms-bans`) növ üzrə:
   ümumi, müştəri üzrə, təhsilatçı üzrə (həmin təhsilatçının QƏBUL ETDİYİ ödəniş); eyni hədəfə bir sətir. **Ödəniş SMS-i**: YALNIZ mobil ekran
   (`viaMobile` + «Təhsilat (mobil)» → Dəyişiklik, adi ödəniş), ödəniş yazılıb commit olandan SONRA, provayder gözləməsi ≤ 5 san.; ödəniş
   həmişə qalır; cavabda `_sms` (göndərildi / göndərilmədi / keçildi + səbəb); eyni ödənişə ikinci SMS yoxdur (clientId təkrarında əvvəlki
   nəticə). Hər cəhd `sms_log`-a və dəyişiklik loguna (`SMS`); şablon/qadağa dəyişiklikləri — eyni tranzaksiyada log. **Hesabat «SMS-lər»**
   (`report-sms`, Excel + log, əhatə — müqavilə; tarix xanaları dd.mm.yyyy — `dmyInputHtml`): sütunlar «Təhsilatçı» — SMS göndəriləndə yadda saxlanan (`sms_log.collectorId`: ödəniş — qəbul edən, toplu — müqavilənin o
   andakı təhsilatçısı; sonradan dəyişmir; köhnə SMS-lərdə hazırkı, «(hazırkı)» işarəsi) və «Satıcı», filtr «Təhsilatçı» (+ «Təyin olunmayıb»);
   göndərilməmiş SMS-i yenidən göndərmək — əlavə hüquq `sms-resend` (bir dəfə uğurla; qadağa
   yenidən yoxlanır). Toplu göndərmə (Gecikmə / Reklam) — 2-ci mərhələ (`claude/PLAN-SMS.md`).
43. **Toplu SMS (SMS 2-ci mərhələ)** (`sms-bulk-api.php`, `sms.php` → `sms_bulk_*`; ekran `sms-bulk`: Baxış — axtarış, Dəyişiklik — göndərmə;
   bağlı təhsilatçı istifadəçisinin girişi yoxdur). Şablon — aktiv «Gecikmə» və ya «Reklam». Axtarış müqavilə əhatəsindən keçir; filtrlər:
   status, gecikmə ayı, qalıq borc, qrafik borcu, son ödəniş, müqavilə tarixi, təhsilatçı / satıcı / kurator, problemsiz (Bağlanan
   müqavilələr qaydası), bağlılar daxil/xaric. Gecikmə — hər müqavilə bir SMS; Reklam — hər müştəri bir SMS (ilk uyğun müqavilənin
   məlumatı). Toplu SMS-də {mebleg} = qrafik borcu, {tarix} = bu gün. Qadağa (növ üzrə: ümumi və müştəri) və mobil olmayan nömrə —
   seçilə bilmir; son N gündə (defolt 7) eyni növ SMS almışlar işarələnir və defolt seçilmir. Göndərmədən əvvəl təsdiq (alıcı, SMS sayı,
   çıxarılanlar); hissə-hissə (brauzer 20, server ≤ 50), eyni `opId`; server hər alıcını YENİDƏN yoxlayır (əhatə, qadağa, nömrə, mətn) və
   eyni opId daxilində təkrar göndərmir; hamıya aid provayder xətası (login, balans, qurulmayıb) olanda qalanları dayandırılır. Hər SMS
   `sms_log`-da (opId ilə), dəyişiklik loguna hər hissə üçün bir `SMS_BULK` xülasəsi (eyni opId — logda bir əməliyyat). Alıcılar siyahısı
   Excel-ə (export açarı `sms-bulk`).
44. **Satış (mobil) — 1-ci mərhələ** (`satis.php`, `satis-api.php`, qaydalar `field_sales.php`; cədvəllər `field_sales`, `field_sale_photos` —
   $SCHEMA-da deyil, avtomatik yaranır; plan `claude/PLAN-SATIS-MOBIL.md`). Ekran `sales-mobile`: Baxış — ekran və FİN yoxlaması, Dəyişiklik —
   satışı yazmaq. Yazmaq üçün istifadəçi SATICIYA BAĞLI olmalıdır (`users.salespersonId`, «Səlahiyyətlər» → «Bağlı satıcı»): satıcı
   brauzerdən gəlmir, kontekstdən götürülür; bağlı istifadəçinin əhatəsi MƏCBURİDİR (yalnız öz satıcısı), girişdə birbaşa `satis.php`-yə
   keçir. Eyni istifadəçi həm təhsilatçıya, həm satıcıya bağlana bilər: onda girişdə `tehsilat.php` açılır (başlıqda «Satış» keçidi,
   `satis.php`-də «Təhsilat»), müqavilə əhatəsi TƏHSİLATÇI qaydasıdır (mobil təhsilat qaydaları dəyişmir), satışlar isə bağlı satıcının
   adına yazılır; sahə satışlarından bağlı satıcı yalnız öz satışlarını görür (`authz_field_sale_scope`). Sahələr: FİN (7 simvol), mobil nömrə (994 + mobil kod; `0XXXXXXXXX`
   kimi saxlanır), satış > 0, xidmət/çatdırılma ≥ 0, vəsiqənin ÖN tərəfinin şəkli (JPEG/PNG ≤ 3 MB, brauzerdə ≤ 1600 px-ə kiçildilir), malın şəkli
   (1–3, 1-ci məcburi; `field_sale_photos.kind` product1..3; təsdiq ekranında və ofis kartında görünür, kartda kliklə böyüyür) və
   konum (GPS) — MƏCBURİ; tarix — həmişə bu gün (Bakı); təsdiq ekranından sonra yazılır; `clientId` ilə təkrar yazılmır. FİN üzrə
   yoxlama (`op=lookup`) — bazadakı müştərinin adı, gecikmiş (qrafik) borcu, nömrə fərqi — YALNIZ xəbərdarlıq; bu, müqavilə əhatəsinə
   şüurlu istisnadır (dəqiq FİN ilə yalnız bu yığcam məlumat, siyahı/axtarış yoxdur). Yazı və log (`FIELD_SALE`, şəkilsiz) eyni
   tranzaksiyada; şəkil ayrıca cədvəldə, açıq link yoxdur. Sahə satışı (status `new`) müqavilə DEYİL — heç bir hesabata düşmür; ofis
   yoxlaması, müştəri/müqavilənin yaradılması (məbləğ = satış + xidmət, ilkin ödəniş = xidmət, borc = satış) — 2-ci mərhələ.
   **Satış SMS-i** — SMS növü `sale` (yalnız bir aktiv şablon; dəyişənlər {fin} {tarix} {mebleg}=satış {xidmet} {cemi} {satici}), satış commit
   olandan SONRA daxil edilmiş nömrəyə; qadağa növü «Satış» (ümumi və müştəri üzrə); `sms_log.fieldSaleId`; «SMS-lər» hesabatında satış
   SMS-i sahə satışının əhatəsi (satıcı) ilə görünür.
45. **Satış (mobil) — 2-ci mərhələ: sahə satışlarının yoxlanması** (`field-sales-api.php`, qaydalar `field_sales.php` → `fs_review_*`,
   `fs_approve`, `fs_reject`; ekran `field-sales-review`: Baxış — siyahı («Axtar», Excel `field-sales` + log), kart (vəsiqə şəkli — baxış
   loga YAZILMIR, konum xəritə linki, FİN üzrə xəbərdarlıqlar); Dəyişiklik — təsdiq / rədd; əhatə — sahə satışının satıcısı
   (`authz_field_sale_scope`)). Yalnız «Yoxlanılmayıb» (`new`) satış yoxlanır (təkrar → 409). **Rədd**: səbəb məcburi; log
   `FIELD_SALE_REJECT`. **Təsdiq** (BİR tranzaksiya, bir opId «Sahə satışının təsdiqi»): yoxlayıcı FİN-i düzəldə bilər (logda köhnə → yeni);
   FİN bazada varsa müqavilə həmin müştəriyə, nömrə fərqlidirsə yeni → «Əlaqə nömrəsi 1», köhnə → «Əlaqə nömrəsi 2» (dolu olsa da;
   müştərinin UPDATE logu); yoxdursa YARIMÇIQ müştəri (FİN + nömrə, `customers.fieldSaleId`, CREATE logu). Müqavilə (CREATE logu):
   nömrəsiz, müddət 0, tarix = satış günü, satıcı, məbləğ = satış + xidmət, ilkin ödəniş = xidmət (borc = satış), status Normal,
   `contracts.fieldSaleId`. Satış tarixi bağlanmış hesabat ayındadırsa da təsdiq olunur (logda qeyd). Log `FIELD_SALE_APPROVE`.
   **Yarımçıq müqavilə** = `fieldSaleId` var VƏ (nömrə boş VƏ YA müddət ≤ 0) — `fs_complete_sql()` / brauzerdə `isIncomplete()`:
   Müqavilələr və Müştərilər ekranlarında «Yarımçıq» nişanı; hesabatlara DÜŞMÜR (İdarə paneli, Gecikmiş, Müqavilə axtarışı,
   Borclu satışlar, Cari ay planı / Təhsilatçılar üzrə, Bağlanan müqavilələr, Təhsilat hesabatının ilkin ödəniş tabları, Toplu SMS,
   hesabat ayının şəkli). Yeni hesabat yazanda bu şərt əlavə olunmalıdır. Nömrə və müddət yazılanda adi müqaviləyə çevrilir; bağlanmış
   ayda yarımçıq müqavilənin YALNIZ müddətini yazmaq kilidə düşmür (`period_write_check`). Sütunlar `contracts.fieldSaleId`,
   `customers.fieldSaleId` — `perm_protected_columns` + `ensure_scope_columns` (SCOPE_SCHEMA_VERSION scope-v7); siyahıda `_fs` bayrağı.
46. **Bağlanmış hesabat ayına yeni yazı** (plan `claude/PLAN-BAGLI-AYA-YAZI.md`). Əlavə hüquq `period-write` («Bağlanmış aya yazmaq»; admin
   bərabərdir): (0) Müqavilələr ekranında bağlanmış ayın tarixi ilə YENİ müqavilə (loga `PERIOD_WRITE`); (1) Ödənişlər ekranında bağlanmış ayın (və ya ilk hesabat ayından əvvəlki) tarixi ilə YENİ adi ödəniş (`period_new_payment_allowed`;
   geri qaytarma, endirim, mövcud ödənişi dəyişmək/silmək və müqavilənin maliyyə sahələri kilidli qalır); (2) «Aylıq satış idxalı»nda bağlanmış
   ayın tarixli satışlar (`period_import_locked`; yoxlama səhifəsində hüququn olub-olmadığı yazılır; xəta mətnində hüquq adı). Səbəb soruşulmur. Loga: ödənişdə əlavə `PERIOD_WRITE` sətri (ayın adı), idxalın IMPORT
   xülasəsində «Bağlanmış aya yazılan müqavilə» sayı. Bağlanmış ayın yekunu (şəkil) avtomatik dəyişmir — «Hesabat ayları» ekranında yalnız
   admin «Yekunu yenidən hesabla» (`periods-api.php?op=resnap`, log `PERIOD_RESNAP` köhnə → yeni). Mobil təhsilat dəyişmir (yalnız bu gün).
47. **Satış (mobil): müştərinin OTP təsdiqi** (`field_sales.php` → `fs_otp_*`, `satis-api.php?op=otp-send`; cədvəl `field_sale_otps`,
   `field_sales.otpStatus/otpId/otpVerifiedAt/otpSkipReason` — avtomatik). Satış YALNIZ müştərinin təsdiq kodu ilə yazılır: kodu SERVER
   yaradır (6 rəqəm, `random_int`), daxil edilmiş nömrəyə SMS (növ `otp`, şablonda `{kod}` MƏCBURİ, bir aktiv şablon, qadağa tətbiq olunmur);
   5 dəq. keçərli, 3 səhv cəhd, yenidən göndərmə ≥ 60 san., satışa ən çox 3 göndərmə. Kod satışın məlumatına bağlıdır (FİN, nömrə,
   satış, xidmət, satıcı — sha256); dəyişsə kod etibarsızdır. Kod HEÇ YERDƏ açıq saxlanmır: `password_hash`, `sms_log` və OTP sətrində
   gizlədilmiş mətn + tam mətnin sha256-ı, provayder ID-si (sübut üçün). SMS gəlməsə — «OTP-siz» (səbəb MƏCBURİ), ofisdə «OTP-siz»
   nişanı və filtr. Logda `FIELD_SALE` → «OTP» (təsdiqləndi / OTP-siz + səbəb, göndərmə sayı, provayder ID, sha256). OTP SMS-ləri satış
   yazılanda `fieldSaleId` ilə bağlanır («SMS-lər» hesabatında satıcı əhatəsi); yenidən göndərilmir. Satış SMS-i (`sale`) artıq göndərilmir.
48. **Silinmiş qeydin bərpası** (`restore-deleted.php`, yalnız admin; Administrasiya menyusu). Satıcı, təhsilatçı, kurator Dəyişiklik
   logundakı son DELETE yazısından (sahələr `changes[].o`) EYNİ ID ilə yenidən yaradılır (`createdAt` — ilk CREATE logu, yoxdursa indi);
   müqavilə, təyinat tarixçəsi, ödəniş, hesabat, istifadəçi bağlantıları ID ilə saxlandığı üçün öz-özünə bağlanır. Eyni ID varsa — bərpa
   yoxdur. Siyahıda hər qeyd üçün istinad sayları. Log `RESTORE` (bərpa ilə eyni tranzaksiyada, silinmə logunun nömrəsi ilə).
49. **Zəng tarixçəsinin cədvəli** (Zənglər → «Zəng tarixçəsi», Hesabat «Zənglər» → «Detallı»): ekranda yığcam 7 sütun (`CL_HISTORY_SCREEN`:
   vaxt + əməkdaş, № + müştəri, kimə, nəticə (əlaqə + danışıq), vəd, növbəti zəng, qeyd — 2 sətir, klik/üzərinə gəlmə ilə tam), sabit en yoxdur,
   ≤ 1180 px-də kiçik şrift — kiçik monitorda yana sürüşmədən sığır. Excel dəyişmir (`CL_HISTORY_COLS`, bütün sütunlar ayrıca).
50. **İdarə paneli: «Yeni müqavilələr»** kartı — müqavilə tarixi hesabat dövrünə (`inDashPeriod`) düşən müqavilələrin sayı və satış məbləği
   (yarımçıq müqavilələr sayılmır, sonradan bağlananlar sayılır; əhatə — brauzerdəki siyahı serverdən süzülüb gəlir). Bağlı ay seçiləndə də
   müqavilə tarixinə görə hesablanır.
51. **Cari ay təhsilat planı: «Sətirlər»** (`report-api.php?report=monthly-plan`, `planOnly`): '' — **Bütün açıq müqavilələr** (defolt):
   seçilmiş təhsilatçının (əhatə daxilində) bütün açıq müqavilələri, planı 0 və dövrdə ödənişi olmasa da; Bağlı müqavilə yalnız dövrdə
   planı və ya ödənişi varsa görünür; 'pp' — planı və ya dövrdə ödənişi olanlar (köhnə defolt); '1' — yalnız planı olanlar;
   'pay' — **yalnız dövrdə ödəniş edilənlər** (Yığılıb > 0; endirim/geri qaytarma sayılmır; dövrdə bağlananlar da) — bu seçimdə **İcra % göstərilmir**
   (ekranın xülasəsi, Ümumiləşdirilmiş tab, Excel: ödəniş etməyənlərin planı cəmdən düşdüyü üçün faiz yanıltıcı olardı); başqa dəyər 400.
   Planı 0 olan sətirdə səbəb (`why`, server hesablayır): «Borc yoxdur» / «Qrafik yoxdur» / «Ödəniş vaxtı çatmayıb» / «Endirim edilib» /
   «Qabaqcadan ödənib» — ekranda Plan xanasında, Excel-də ayrıca «Planın qeydi» sütunu. Cəmlər dəyişmir (planı 0), say artır.
   «Təhsilatçılar üzrə» tabının «Müqavilə sayı» eyni qaydadır (planı, dövrdə ödənişi olan və ya açıq). Yarımçıq və dövrdən əvvəl bağlanmış — yoxdur.
52. **Hesabatlardan müqavilə kartı və pəncərələr** (`app.html`: `ctLinkHtml`, `ctBtnHtml`, `ctOpen`, `rwOpenPayments`, `rwRefreshReport`).
   Hesabatdan başqa ekrana KEÇİD YOXDUR — hər şey hesabatın üstündə açılır, «Bağla»-dan sonra hesabat eyni filtr/nəticə/tab/səhifə ilə qalır.
   • Müqavilə № → **müqavilə kartı** (yalnız baxış): №, tarix, status, satıcı, məbləğ, geri qaytarma, ilkin, müddət, aylıq; qalıq, qrafik borcu,
     gecikmə (ay), ödənilib, endirim, son ödəniş; müştəri SAA, FİN, telefonlar, ünvan (serverin verdiyi səviyyədə); hazırkı təhsilatçı/kurator
     + əvvəlkilər; ödənişlər (yalnız «Ödənişlər» Baxış), məhkəmə qeydləri, zənglər (yalnız «Zənglər» Baxış). Hüquq — «Müqavilələr» Baxış;
     yoxdursa № adi mətndir. Dəyişiklik hüququ varsa kartda «Dəyiş» (Bağlıda — status hüququ ilə «Statusu dəyiş») → adi redaktə forması.
   • № → kart: Müqavilə axtarışı, Gecikmiş, Cari ay planı (Detallı), Borclu satışlar, Təhsilat hesabatı (Detallı + İlkin ödəniş — detallı),
     Endirimlər, SMS-lər. Bağlanan müqavilələr və Zənglər (Hesabat: Zənglər → Detallı, Zənglər → tarixçə): № əvvəlki kimi zəng kartı,
     müqavilə kartı — yanında ayrıca «Kart» düyməsi. Yeni hesabatda müqavilə № sütunu `ctLinkHtml(id, nomre)` ilə yazılır.
   • Sətirdəki «Müqavilə»: dəyişiklik hüququ → redaktə forması, yalnız Baxış → kart. «Ödənişlər»: Ödənişlər ekranı böyük pəncərədə
     (`#rw-root`, ekran `#rw-content`-ə çəkilir — `contentTargetId`), tam funksiya, hüquqlara görə.
   • Pəncərədə api yazısı olubsa (`apiAdd/apiUpdate/apiDelete` → `rw.changed`), bağlananda hesabat AVTOMATİK yenilənir: tətbiq olunmuş
     (applied) filtrlərlə, tab və səhifə saxlanır, formada dəyişdirilmiş amma «Axtar» basılmamış filtrlər də yerində qalır (xəbərdarlıq ilə).
     Yeni hesabat bu imkanı istəsə — `RW_REPORTS`-a əlavə olunur. Pəncərə açıq ikən altdakı hesabatın `renderScreen()` ilə yenidən çəkilməsi buraxılır.
   • Yalnız brauzer dəyişikliyidir: məlumat mövcud API-lərdən (api.php, calls-api.php) — əhatə, hüquq və log serverdə əvvəlki kimi.
53. **Hesabat cədvəllərinin çərçivəsi** (`.rep-frame`, `fitReportFrames`): hesabat nəticə cədvəlləri (Gecikmiş, Təhsilat, Müqavilə axtarışı,
   Borclu satışlar, Cari ay planı, Təhsilatçılar üzrə, Borc ödənişləri, Zənglər, Hesabat: Zənglər, Bağlanan, Endirimlər, SMS-lər, Toplu SMS,
   Sahə satışlarının yoxlanması) çərçivədədir: hündürlüyü ekranın qalan hissəsi qədər, sətirlər içində sürüşür — yana sürüşdürmə zolağı ekranın
   aşağısında görünür (Shift + təkər ilə də); başlıq yuxarıda, 1-ci sütun (№/ad) solda sabit qalır. Təkər: çərçivə ekrana tam sığmayıbsa əvvəlcə
   səhifə sürüşür, sonra sətirlər. Qısa cədvəldə daxili sürüşmə yoxdur. Sütunlar və en dəyişməyib (Detallı tabın yığcam variantı istifadəçi
   tərəfindən rədd edildi). Yeni hesabat cədvəlində `class="table-scroll rep-frame"` yazılır.
54. **«Təhsilatçı hesabatları» ekranı LƏĞV EDİLİB** (istifadəçi qərarı 2026-12-12): menyu, ekran açarı `collector-reports`, export «Təhsilatçı hesabatları»
   yoxdur (`perm_screens`-də yoxdur — köhnə saxlanmış hüquq nəzərə alınmır; adi istifadəçi `collector_reports`-u oxuya/yaza bilmir, 403).
   Cədvəl `collector_reports` və köhnə qeydlər bazada QALIR ($SCHEMA, `collector_report_prepare`, log etiketləri — yalnız admin API ilə).
   Onun 3-cü tabı ayrıca hesabata köçdü: **Hesabatlar → «Təhsilatçılar üzrə plan»** (ekran `report-collector-plan`, hüquq «Hesabat: Təhsilatçılar üzrə plan»,
   report-api `collector-plan`, export `collector-plan`): dövr seçimi (41), plan sütunları əvvəlki kimi; **Yığılıb = Cari ay planının «Yığılıb»-ı**
   (dövrün real ödənişləri, endirim/geri qaytarma xaric, müqavilənin hazırkı təhsilatçısına — `mp_contract_plans` `_coll`); «Xərclər» sütunu yoxdur;
   əhatə tətbiq olunur; bağlı təhsilatçı 403; «Axtar» qaydası (açılanda nəticə yoxdur). Yeni hüquq defolt 0 — admin verməlidir.
55. **İşə qəbul / işdən çıxma tarixi — satıcı, təhsilatçı, kurator** (`$SCHEMA`: `iseQebulTarixi`, `isdenCixmaTarixi`; server `permissions.php` → `person_*`).
   İşləyir = çıxma tarixi boşdur və ya gün ≤ çıxma tarixi (çıxma günü hələ işləyir; gələcək tarix olar). Server: tarix formatı, çıxma ≥ qəbul (400).
   • Müqavilə (yeni və ya satıcı/tarix dəyişəndə): satıcı müqavilə tarixində işləməlidir (400). Qəbul tarixindən əvvəlki müqavilə — yalnız brauzerdə xəbərdarlıq.
   • Təhsilatçı/kurator: YENİ və ya DƏYİŞƏN təyinatın başlanğıcında işləməlidir (400; Təhsilatçı/Kurator dəyişikliyi, müqavilə forması, ödəniş ekranında
     təhsilatçı dəyişikliyi). Köhnə, dəyişməyən təyinatlar yoxlanmır. Hazırkı təhsilatçısı işdən çıxmış müqaviləyə ödəniş qəbul olunur.
   • Çıxma tarixi yazılanda açıq (Bağlı olmayan) müqavilələri varsa — yazı dayanmır, cavabda `_openContracts`, brauzer xəbərdarlıq + «Təhsilatçı/Kurator
     dəyişikliyi» ekranına keçid təklifi (istifadəçi qərarı a).
   • Satış idxalı: çıxmadan sonrakı tarixli sətir — xəta. Bağlı istifadəçi: təhsilatçısı/satıcısı işdən çıxıbsa (bu gün > çıxma) mobil ekran hüququ sıfırlanır.
   • İstifadə olunan satıcı/təhsilatçı/kuratoru silmək olmaz (409, istinadların sayı ilə) — çıxma tarixi yazılır. İstifadə olunmayan silinir.
   • Siyahılar: «İşə qəbul», «İşdən çıxma» sütunları, filtr İşləyənlər (defolt) / İşdən çıxanlar / Hamısı; yeni seçim siyahılarında (müqavilə satıcısı,
     təyinat, ödəniş ekranı) işləməyənlər yoxdur (seçilmiş qalırsa — «(işdən çıxıb)»). Hesabat filtrlərində hamı qalır. Log: sahələr adla.
56. **Cari ay planı → Detallı: müqavilə tarixi** — ekranda № ilə eyni xanada, altında (dd.mm.yyyy); Excel «Detallı» vərəqində ayrıca «Müqavilə tarixi» sütunu (real tarix, №-dən sonra).
57. **Təhlükəsizlik** (`security.php`; `auth.php`, `login.php`, `admin.php`, `password-api.php`):
   • Sessiya cookie-si HttpOnly + SameSite=Lax + (HTTPS-də) Secure, strict mode; girişdən sonra `session_regenerate_id`.
   • Hərəkətsizlik: ofis 8 saat, bağlı təhsilatçı/satıcı 12 saat → sessiya bağlanır (`la` sessiyada, 5 dəqiqədə bir yenilənir).
   • Şifrə dəyişəndə (özü və ya admin) `users.sessVer` artır → həmin istifadəçinin digər sessiyaları bitir; dəyişən sessiya qalır.
   • Giriş limiti: istifadəçi adı VƏ YA IP üzrə 15 dəqiqədə 5 uğursuz cəhd → 15 dəqiqəlik blok (`login_throttle`); blok zamanı şifrə
     yoxlanmır, cəhd sayılmır; loga yazılır; admin.php-də «Giriş bloku» nişanı və «Giriş blokunu aç».
   • CSRF: GET olmayan hər sorğu (`require_login`, login formu) yalnız öz saytından — Sec-Fetch-Site / Origin / Referer; rədd → 403 +
     ACCESS_DENIED logu. Fövqəladə halda Railway `CSRF_CHECK=off`. Yeni API — `require_login`/`require_admin` ilə (yoxlama avtomatikdir).
   • Başlıqlar: X-Frame-Options DENY, nosniff, Referrer-Policy same-origin, Permissions-Policy, HSTS (HTTPS).
   • Server xətası istifadəçiyə «Server xətası (kod XXXXXX)» — detal server logunda (Railway → Logs, kodla axtarılır) və yalnız admin-ə.
   • login.php?err= yalnız sistemin öz mesajlarını göstərir. Koddakı defolt admin parolu silinib (`ADMIN_INIT_PASSWORD` — yalnız admin yoxdursa).
   • Admin.php-də də şifrə ≥ 6 simvol. Əhatəli istifadəçi müqavilənin satıcısını yalnız öz əhatəsindəki satıcıya dəyişə bilər (4b).
   • `migrate.php`, `fix-qrafik*.php` silinib.
58. **Mobil satış qaydaları** (`field_sales.php` → `fs_sale_block`, `fs_block_or_fail`; `satis-api.php`; `satis.php`): FİN-ə görə bazadakı BÜTÜN müştərilərin müqavilələri:
   • statusu HAZIRDA «Məhkəmə» və ya «İcra» olan müqavilə varsa — satış OLMAZ (keçmişdə olub, indi Bağlı/başqa — sayılmır);
   • açıq (Bağlı olmayan) müqavilədə 4-dən çox taksit ödənilməyibsə (qrafik borcu ÷ aylıq taksit > 4, bu günə görə) — satış OLMAZ (düz 4 — olar; yarımçıq/müddətsiz sayılmır);
   • yoxlama: FİN yazılanda (lookup → `blocked`), OTP göndərilməzdən əvvəl (SMS getmir) və yazı anında; satıcıya ÜMUMİ mesaj «Bu müştəriyə satış etmək olmaz —
     ofislə əlaqə saxlayın» (ad və səbəb göstərilmir), səbəb — logda `FIELD_SALE_BLOCKED` (№ ilə) və ofis kartında (`blockReasons`);
   • satış + xidmət/çatdırılma > 800 AZN (`FS_WARN_AMOUNT`) — yalnız XƏBƏRDARLIQ: telefonda təsdiq ekranında, ofisdə siyahıda «800+» nişanı və kartda.
   • Yalnız mobil satışa aiddir (ofisdə əl ilə müqavilə yaradılmasına təsir etmir).
59. **FİN-siz müştəri: oxşar müştərilər, bağlama, təsdiqdə qadağa və istisna, «FİN-siz riskli müştərilər»** (`field_sales.php` → `fs_contract_risk`,
   `fs_block_for_customers`, `fs_similar`, `fs_link`, `fs_approve`; `field-sales-api.php` op `similar` / `link` / `approve`; `report-api.php?report=risky-nofin`):
   • Qayda (58) bir funksiyadadır (`fs_contract_risk`) — mobil satış, ofis təsdiqi və hesabat eyni qaydanı işlədir.
   • Ofis kartı (FİN bazada yoxdursa): oxşar müştərilər — satışın nömrəsi ilə (son 9 rəqəm, avtomatik) və soyad + ad (+ ata adının başlanğıcı) ilə
     (hərf ölçüsü fərqsiz). Yalnız istifadəçinin ƏHATƏSİNDƏKİ müştərilər göstərilir (`authz_customer_visible`), kənardakıların yalnız sayı.
     Hər biri üçün qadağa səbəbləri; FİN-i başqa olan müştəri — «başqa şəxs», bağlanmır.
   • «Bu müştəriyə bağla» (field-sales-review → Dəyişiklik): FİN-i boş müştərinin kartına satışın FİN-i yazılır, satış ona bağlanır
     (`field_sales.customerId`). Rədd: əhatədən kənar (404), FİN-i fərqli, FİN artıq başqa müştəridə, satış artıq bağlanıb/yoxlanılıb (409).
     Log: müştəri dəyişikliyi (FİN) + `FIELD_SALE_LINK`. Təsdiqdə bağlanmış müştəri götürülür; FİN-i dəyişmək olmaz (409).
   • Təsdiq anında qadağa YENİDƏN yoxlanır (FİN üzrə, bağlanmış müştəri daxil). Qadağa varsa adi təsdiq 409 «Rəhbərlə əlaqə saxlayın» (+ `FIELD_SALE_BLOCKED`).
     İstisna: ayrıca hüquq **«Bloklu mobil satışı təsdiq (istisna)»** (`fs-block-approve`, standart olaraq yalnız admin) VƏ səbəb (≥ 5 simvol) —
     hüquqsuz 403 + ACCESS_DENIED. Səbəb `field_sales.blockOverride`-da, logda `FIELD_SALE_APPROVE` (dəyişikliklərdə «Qadağa istisnası») + `FIELD_SALE_OVERRIDE`.
     Brauzerdə: hüquq yoxdursa «Təsdiq et» gizlidir (yalnız rahatlıq — nəzarət serverdədir).
   • Hesabat **«FİN-siz riskli müştərilər»** (ekran açarı `report-risky-nofin`, öz hüququ): FİN-i boş, əhatədəki müqaviləsi qaydaya düşən müştərilər
     (sətir = müştəri; filtr: təhsilatçı, səbəb). Müqavilələr sütunu — müştərinin BÜTÜN açıq (Bağlı olmayan, əhatədəki) müqavilələri qalığı ilə,
     qaydaya düşənlər ⛔ ilə; «Qalıq borc (cəmi)» — onların qalıqlarının cəmi (qalıq = satış − qaytarma − ilkin − ödənişlər/endirim, ≥ 0).
     Ofis kartında: FİN üzrə bütün müştərilərin ümumi qalıq borcu (`fs_fin_debt`) və hər oxşar müştərinin ümumi qalıq borcu (`fs_customer_debt`). «Axtar» qaydası, Excel export + log. «FİN yaz» — müştəri forması hesabatın üstündə (52),
     saxlayandan sonra hesabat yenilənir. Qeyd: telefonla oxşar, amma bağlanmamış müştərinin qadağası təsdiqi BLOKLAMIR (yalnız kartda göstərilir) — bağlamaq ofisin qərarıdır.
60. **İdarə paneli serverdə — server tərəfli səhifələmənin 1-ci mərhələsi** (`report-api.php?report=dashboard`, hesab `periods.php` → `dash_summary`; brauzer `renderDashboard`):
   • Panel müqavilə/müştəri siyahısını və ödəniş cəmlərini YÜKLƏMİR: `SCREEN_DEPS.dashboard = ['periods','dash']`, server `perm_screen_needs()['dashboard'] = ['@month' => 1]`
     (yalnız panel hüququ olan istifadəçi `api.php?col=contracts|customers` və `agg=sum`-u artıq ala bilmir — 403). Köhnə `agg=month|ret` uyğunluq üçün qalır.
   • Bir sorğu, bir cavab: kartlar (`kpi`), geri qaytarma/endirim (`ret`), «Son müqavilələr» (`recent`, 6 sətir, ad + borc serverdə), bağlanmış ay seçilibsə `snapshot`
     (`period_snapshot_summary`, periods-api `op=dash` ilə eyni). Parametrlər: `from`, `to` (to daxil DEYİL — brauzerdəki `dashPeriod()`), istəyə görə `pid`; ≤ 400 gün.
   • Hesab qaydası köhnə brauzer hesabı ilə EYNİDİR: açıq = Bağlı deyil VƏ yarımçıq deyil; Ümumi satış = Σ(məbləğ − qaytarma); Toplanmış = Σ(ödəniş − endirim + ilkin);
     Qalan borc = Σ(xalis − ilkin − ödəniş/endirim); Toplanan = dövrdə ödəniş (qaytarma/endirim xaric); Bağlanan = Bağlı, status tarixi dövrdə;
     Yeni = yarımçıq olmayan, tarixi dövrdə, satış = ümumi məbləğ; Geri qaytarma/Endirim — bağlılar da. Dəyişəndə phpit [AQ] (köhnə ↔ yeni tutuşdurma) yenilənməlidir.
   • Əhatə — `authz_contract_scope`; admin/əhatəsiz üçün əlavə şərt yoxdur. Bağlı təhsilatçı (mobil) — 403.
   • Panel hər açılanda (və ay seçiləndə) təzə sorğu göndərir — yerli sayğac artırılması (köhnə `dashMonthTotal`, `dashRet`) yoxdur.
61. **Ay bağlanması — 2-ci mərhələ: «Ay» seçimi + hesabat «Ayın yekunu»** (`periods.php` → `period_month_report`, `period_snapshot_write`, `period_snapshot_cols`; `report-api.php?report=period-summary`; brauzer `periodFillHtml`, `renderReportPeriodSummary`):
   • «Ay» seçimi 8 yerdə: Təhsilat hesabatı, Borclu müştərilərə satışlar, Borc ödənişləri, Hesabat: Zənglər, Endirimlər, SMS-lər, Zəng tarixçəsi, Sahə satışlarının yoxlanması.
     Ayı seçəndə mövcud «dan/dək» xanaları doldurulur (açıq ayın sonu — bu gün) və onların öz «change» hadisəsi işləyir; xanalar əl ilə dəyişdirilə bilər, server dəyişmir.
     Yeni tarix intervallı hesabata da `periodFillHtml(attr, fromKey, toKey)` əlavə edin və SCREEN_DEPS-ə `periods` yazın.
   • Hesabat «Ayın yekunu» (ekran `report-period-summary`, öz hüququ — defolt 0; needs boş, adlar serverdən): bir ay + 12-yə qədər ayın müqayisəsi (`cmp`), tablar Ümumi / Təhsilatçılar üzrə / Satıcılar üzrə / Ayların müqayisəsi, «Axtar», Excel (4 vərəq + Məlumat) + log.
     Açıq ay — bu günə qədər (canlı, `period_summary(başlanğıc, bu gün)` ilə eyni); bağlı ay — «vəziyyət» (aktiv, satış, toplanmış, borc, bağlanan) ŞƏKİLDƏN, «dövr» (ödəniş, qaytarma, endirim, yeni müqavilə) — canlı.
     Toplanan/qaytarma — ödənişi QƏBUL EDƏN təhsilatçıya (`payments.collectorId`); aktiv/satış/borc — müqavilənin təhsilatçısı/satıcısı (bağlı ayda şəkildəki); yeni müqavilə — satıcıya.
     Əhatə hamısında `authz_contract_scope` — cəmlər bölgülərin cəminə bərabərdir (phpit [AR]).
   • Şəkil (`period_snapshots`) indi `collectorId`, `salespersonId` saxlayır (sütunlar avtomatik — `period_snapshot_cols`, ALTER olduğu üçün tranzaksiyadan ƏVVƏL). Köhnə bağlanmış aylarda boşdur →
     hesabatda xəbərdarlıq (`legacySnapshot`); admin «Yekunu yenidən hesabla» ilə doldurur (bugünkü təyinatla).
62. **Cari ay planı və «Təhsilatçılar üzrə plan»: «Qrafik üzrə qalıq» + «Müqavilə qalığı»** (QAYDALAR 51-ə əlavə):
   • Köhnə «Qalıq» sütunu → «Qrafik üzrə qalıq (dövrün sonuna)» — hesab dəyişməyib: plan − min(yığılıb, plan). Başqa hesabatlardakı «Qrafik borcu» BU GÜNƏ görədir — fərqli ola bilər.
   • Yeni sütun «Müqavilə qalığı (bu günə)» — Cari ay planında (Detallı, Ümumiləşdirilmiş, xülasə, Excel): xalis satış − ilkin − ödənişlər (endirim daxil), Müqavilə axtarışının «Cari borc»u ilə EYNİ (phpit [AS]).
     Server `mp_contract_plans` → `_debt`, cavabda `debt`. Keçmiş dövr seçilsə də bu günə görədir. «Təhsilatçılar üzrə plan»da yalnız ad dəyişib.
   • (2026-12-16) Cari ay planında «Yığılıb» → «Ödənilib» (Detallı, Ümumiləşdirilmiş, xülasə, Excel; hesab dəyişməyib — dövrün ödənişləri, endirim/geri qaytarma xaric).
     «Təhsilatçılar üzrə plan»da «Yığılıb» qalır. Müqavilə axtarışında: «Qalıq borc» → «Müqavilə üzrə qalıq (bu günə)», «Qrafik borcu» → «Qrafik üzrə qalıq (bu günə)» (sütun, filtr, Excel, xülasə).
     Müqavilə axtarışında dövr yoxdur — qrafik qalığı BU GÜNƏ görədir («dövrün sonuna» yazılmır; istifadəçi təsdiqlədi).
63. **Hesabat «Gündəlik ödənişlər» (təhsilatçılar üzrə)** (ekran `report-daily-payments`, öz hüququ — defolt 0; report-api `daily-payments`; brauzer `renderReportDailyPayments`, Excel `gdSheet`):
   • Sətir = dövrün HƏR günü, sütun = təhsilatçı, xana = həmin gün QƏBUL ETDİYİ ödənişlər (`payments.collectorId`); «Yekun» (gün) və «Cəmi:» (təhsilatçı).
     Məbləğ = Təhsilat hesabatının «Toplanmış»ı: geri qaytarma və endirim xaric, ilkin ödəniş daxil deyil. Əhatə — `authz_payment_collector_scope` (Təhsilat hesabatı ilə eyni, phpit [AT]).
   • Sütunlar: dövrdə işləyən təhsilatçılar (işə qəbul ≤ son, işdən çıxma boş və ya ≥ başlanğıc; əhatəli istifadəçidə — əhatədəkilər), ödənişi olmayanlar boş sütunla;
     dövrdə ödənişi olan, amma işləməyən — «işdən çıxıb» qeydi ilə (cəm itmir); «Təyin olunmayıb» — yalnız elə ödəniş varsa. Filtr: tarix (≤ 1 il), «Ay» seçimi, bir təhsilatçı / Təyin olunmayıb.
   • Excel istifadəçinin nümunəsi formasında: başlıq sətri, birləşdirilmiş «Tarix» / «Təhsilatçı» / «Yekun», günlər real tarix, məbləğlər rəqəm, cəmlər hesablanmış rəqəm (düstur yox).
     Excel yazıcısı indi birləşdirilmiş xanaları dəstəkləyir: vərəqdə `raw:{rows, widths, merges}` (exportReport) → `merges` (xlSheetXml).
64. **«Gündəlik / aylıq ödənişlər» — bölgü: Gün / Təqvim ayı / Hesabat ayı** (QAYDALAR 63-ün davamı; eyni hesabat və hüquq; report-api `daily-payments&group=day|cal|per`):
   • `cal`: `mfrom`, `mto` (İİİİ-AA, ≤ 12 ay) — hər təqvim ayı bir sətir, gələcək aylar boş sətir. `per`: `pfrom`, `pto` (hesabat ayı id-ləri, sıra ilə, ≤ 12) — açıq ay bu günə; gələcək hesabat ayı olmur.
   • Xanalar gün üzrə yığılıb ay sətirlərinə toplanır — hər ay = həmin günlərin cəmi (phpit [AU]); sütun qaydası (işləyən təhsilatçılar) bütün dövrə görə.
   • Excel: başlıq «Mart 2026-Dekabr 2026-cı il tarixlərində aylıq ödənişlər (manatla)», 1-ci sütun ayın adı (mətn), vərəq «Aylıq ödənişlər», fayl `Ayliq_odenisler_…`.
   • (2026-12-17) Sütun sırası (istifadəçi istəyi): dövrün cəminə görə çoxdan aza (soldan sağa); ödənişsizlər sonda; bərabərlər və ödənişsizlər — əlifba; «Təyin olunmayıb» həmişə ən axırda.
     Brauzerdə (`gdMatrix`) — ekran və Excel eyni sıra; bütün bölgülərdə (gün / təqvim ayı / hesabat ayı).
   • **Plan sətirləri (2026-12-27, istifadəçinin nümunəsi `Gundelik_odenisler_01.12_-26.12_2026.xlsx`):** cədvəlin altında, nümunədəki ad və sıra ilə: Plan · Gecikmə · Cəmi borc öhdəliyi ·
     Plan ödənişi · Gecikmə ödənişi · Cəmi ödənilib: · İcra faizi; birinci sütunun başlığı «Tarix və Plan» («Ay və Plan»). Plan/Gecikmə — Cari ay planının hesabı (`mp_contract_plans`),
     müqavilənin HAZIRKI təhsilatçısına, seçilən bütün dövr üçün: başlanğıc — `from`, son — son tarixin ayının sonu (hesabat ayında — son ayın sonu; açıq ay: başlanğıc + 1 ay − 1 gün),
     yəni son ayın taksiti daxildir. Ödənişlər QƏBUL EDƏN təhsilatçıya; hər müqavilədə dövrün ödənişləri tarix sırası ilə ƏVVƏL dövrün taksitinə, SONRA gecikməyə (istifadəçi qərarı),
     planı aşan hissə «Plan ödənişi»-nə — Plan ödənişi + Gecikmə ödənişi = Cəmi ödənilib. İcra faizi = Cəmi ödənilib ÷ Cəmi borc öhdəliyi (Excel-də % formatı). Planı olan, ödənişi olmayan
     təhsilatçı da sütun alır. Excel yazıcısına `pct` tipi əlavə olundu.
   • **Müqavilə sayları (2026-12-29):** plan sətirlərinin üstündə — Normal müqavilələr · Gecikən müqavilələr · Məhkəmə / İcra · Cəmi müqavilə (hazırkı təhsilatçıya). Dəst — plan
     hesabındakı müqavilələr (dövrün əvvəlində açıq, dövrdə bağlananlar da); Məhkəmə / İcra — HAZIRKI statusa görə ayrıca; qalanlarda Gecikən — dövrün əvvəlinə qrafik borcu (Gecikmə) > 0
     (statusa görə deyil — Normal→Gecikmə statusu avtomatik dəyişmir), Normal — qalanı. Normal + Gecikən + Məhkəmə / İcra = Cəmi müqavilə (istifadəçi qərarları).
65. **Anbar — 1-ci mərhələ: kitabçalar (Mallar, Anbarlar, Təchizatçılar) + 1C-dən idxal** (`anbar.php`, `goods-import-api.php`; plan `claude/PLAN-ANBAR-1-KITABCALAR.md`):
   • Qərar B (2026-12-17): anbar uçotu bu sistemə keçir; hər satıcının öz anbarı ola bilər (əl ilə yaradılır); maya — orta çəkili; IMEI/seriya heç bir malda məcburi deyil.
     Bu mərhələdə mal hərəkəti, qalıq, maya və müqavilə malları YOXDUR (2–3-cü mərhələlər).
   • Cədvəllər `$SCHEMA`-da (`goods`, `warehouses`, `suppliers`) — yazı ümumi `api.php` ilə (hüquq + log orada), yoxlama `inv_prepare`:
     kod unikal (boş ola bilər); anbar və təchizatçı adı unikal, MAL ADI unikal DEYİL (1C-də eyni adlı mallar var); satıcı anbarında satıcı məcburidir, bir satıcının ən çox BİR aktiv anbarı;
     kateqoriya — köməkçi məlumatın sistem tipi «Mal kateqoriyaları» (`goods-category`); VÖEN 10 rəqəm; satış qiyməti ≥ 0 (müqavilədə avtomatik dolacaq, dəyişmək olar).
   • Ekranlar menyuda «Anbar» qrupunda, hər birinin öz hüququ (`goods`, `warehouses`, `suppliers`, defolt 0); əhatə tətbiq olunmur (müqavilə məlumatı yoxdur). Excel export + log hər üçündə.
   • Silmə: anbarı olan satıcı silinmir; mallarda istifadə olunan kateqoriya silinmir (passiv edilir). 2-ci mərhələdə sənəddə istifadə olunan mal/anbar/təchizatçı silinməyəcək (`inv_delete_denied`).
   • 1C idxalı — YALNIZ admin, iki addım: önizləmə (bazaya heç nə yazılmır) → «İdxal et» (hesab serverdə yenidən, bir tranzaksiya, hər sətir loga bir opId ilə + IMPORT xülasəsi).
     Başlıqlar adla tanınır (Код, Наименование/Номенклатура, Группа/Категория, Ед.изм, Штрихкод/Артикул, Цена; «Это группа» = Да sətirləri buraxılır).
     Uyğunlaşdırma: kod → (kod yoxdursa) ad; kodsuz təkrar ad və bazada eyni adlı bir neçə sətir — buraxılır (səbəb göstərilir). Mövcud sətir silinmir;
     satış qiyməti yalnız boş olanda doldurulur; IMEI / xidmət / aktiv / qeyd üzərinə yazılmır; yeni kateqoriyalar avtomatik yaradılır. Anbar idxalında hamısı «Əsas anbar» növü ilə yaranır.
66. **Anbar — 2-ci mərhələ: sənədlər, qalıq, orta çəkili maya** (`stock.php`, `stock-api.php`; hesabatlar report-api `stock-balance`, `stock-moves`; plan `claude/PLAN-ANBAR-2-HEREKET.md`):
   • Sənədlər: İlkin qalıq (`İ-`), Mədaxil (`M-`, təchizatçı məcburi), Köçürmə (`K-`, anbarlar fərqli). Qaralama qalığa təsir etmir; «Təsdiqlə» → reyestr `stock_moves`; təsdiqlənmiş sənəd
     dəyişmir/silinmir — əvvəl «Təsdiqi ləğv et» (əlavə hüquq `stock-unpost`). Hamısı bir tranzaksiyada, log: CREATE/UPDATE/DELETE (sətirlər mətn kimi), `STOCK_POST`, `STOCK_UNPOST`.
     `stock_*` cədvəlləri $SCHEMA-dadır, amma `api.php` onlara GİRİŞİ BAĞLAYIR (403) — yalnız `stock-api.php` (və 1C ilkin qalıq idxalı).
   • Mənfi qalıq qadağandır: hər (anbar, mal) üçün günün sonundakı qalıq heç bir tarixdə < 0 ola bilməz (sonrakı günlər də) — köçürmənin təsdiqi və mədaxilin təsdiqinin ləğvində yoxlanır.
   • Orta çəkili maya MAL ÜZRƏ BİR (bütün anbarlar; istifadəçi qərarı): ilkin/mədaxil mayanı dəyişir, köçürmə malı həmin andakı orta maya ilə aparır.
     Hər təsdiq/ləğvdən sonra həmin malların bütün tarixçəsi yenidən hesablanır (`stock_recalc_goods`; sıra: tarix → əvvəl giriş → seq) — keçmiş tarixli sənəd də düzgün olur.
   • Bağlanmış hesabat ayına sənəd təsdiqlənmir və təsdiqi ləğv edilmir (`period_date_locked`; «Bağlanmış aya yazmaq» anbara şamil OLUNMUR — istifadəçi qərarı). Gələcək tarix olmaz.
   • Xidmət və passiv mal, passiv anbar/təchizatçı sənədə yazılmır; sənəddə istifadə olunan mal/anbar/təchizatçı silinmir, mal xidmətə çevrilmir.
   • Hüquqlar (defolt 0): «Anbar: Sənədlər» (Baxış / Dəyişiklik — yaratmaq, dəyişmək, təsdiq / Silmə — qaralamanı silmək), «Hesabat: Anbar qalıqları», «Hesabat: Mal hərəkəti»,
     əlavə «Anbar sənədinin təsdiqini ləğv etmək». Əhatə tətbiq olunmur (müqavilə məlumatı yoxdur); bağlı təhsilatçı istifadəçisinin girişi yoxdur.
   • Hesabatlar «Axtar» qaydası ilə, Excel + log: «Anbar qalıqları» (günün sonuna; Mallar üzrə / Anbarlar üzrə; dəyər = say × orta maya), «Mal hərəkəti» (≤ 1 il; Xülasə — əvvələ/giriş/çıxış/sona,
     say və maya; Hərəkətlər — sənədlərlə, ≤ 5000). Sənəd siyahısı və tək sənəd (sətirlər) də Excel-ə.
   • 1C ilkin qalıq idxalı (admin, `goods-import-api.php kind=balances`): «Себестоимость остатков» (Склад sütunu və ya anbar başlıqlı sətirlər; Номенклатура/Код, Количество, Сумма) →
     önizləmə → hər anbar üçün QARALAMA «İlkin qalıq» (təsdiq əl ilə). Buraxılır: tapılmayan anbar/mal, xidmət/passiv, say ≤ 0, mənfi maya, artıq ilkin qalığı olan anbar; maya 0 — xəbərdarlıq.
   • Say `DECIMAL(14,3)` (yeni sxem tipi `qty`; Excel-də ümumi rəqəm formatı).
