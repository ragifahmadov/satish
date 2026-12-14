<?php
// Mobil satış ekranı (satıcılar üçün; QAYDALAR 44): FİN, mobil nömrə, satış məbləği, xidmət/çatdırılma, vəsiqənin ön tərəfinin şəkli (kamera),
// malın şəkli (1–3, 1-ci məcburi),
// konum (GPS) → təsdiq ekranı → müştəriyə OTP (təsdiq kodu, QAYDALAR 47; SMS gəlməsə — səbəb ilə OTP-siz). İstifadəçi həm təhsilatçıya bağlıdırsa başlıqda «Təhsilat» keçidi → yazı (satis-api.php) → satış SMS-i. Yüngül səhifədir: ümumi siyahılar yüklənmir.
// Bütün yoxlamalar serverdə təkrarlanır; brauzer yalnız rahatlıq üçün yoxlayır.
require_once __DIR__ . '/auth.php';
require_login(false);
$u = current_user();
$canView = authz_can($u, 'sales-mobile', 1);
$canSave = authz_can($u, 'sales-mobile', 2);
$spName = '';
if (!empty($u['salespersonId'])) {
    $st = get_pdo()->prepare("SELECT soyad, ad, ataAdi FROM salespeople WHERE id = ?"); $st->execute([$u['salespersonId']]);
    if ($r = $st->fetch()) $spName = audit_full_name($r);
}
header('Content-Type: text/html; charset=utf-8');
?><!DOCTYPE html>
<html lang="az">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#141B22">
<title>Satış</title>
<style>
  :root{--bg:#F5F2EA;--card:#fff;--border:#E3DDCB;--text:#241F17;--muted:#7A7263;--accent:#B8863B;--accent-d:#8A6530;--dark:#141B22;
    --red:#A9402F;--red-bg:#F5E4DF;--green:#3E7856;--green-bg:#E4EEE7;}
  *{box-sizing:border-box;-webkit-tap-highlight-color:transparent;}
  html,body{margin:0;background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;font-size:16px;}
  header{position:sticky;top:0;z-index:5;background:var(--dark);color:#F3EFE4;padding:12px 16px;display:flex;justify-content:space-between;align-items:center;}
  header .who{font-size:13px;color:#AEB7C0;} header b{font-size:16px;color:#F3EFE4;display:block;}
  header a{color:#F3EFE4;text-decoration:none;font-size:14px;border:1px solid #3a4652;padding:7px 12px;border-radius:8px;}
  main{padding:14px 14px 40px;max-width:640px;margin:0 auto;}
  .card{background:var(--card);border:1px solid var(--border);border-radius:14px;padding:14px;margin-bottom:12px;}
  label.f{display:block;font-size:13px;color:var(--muted);margin:0 0 5px 2px;}
  input.in{width:100%;font-size:19px;padding:13px 14px;border:1.5px solid var(--border);border-radius:12px;background:#fff;font-family:inherit;color:var(--text);}
  input.in:focus{outline:none;border-color:var(--accent);}
  input.fin{text-transform:uppercase;letter-spacing:3px;font-weight:700;}
  .fld{margin-bottom:12px;}
  .btn{display:block;width:100%;padding:16px;border:none;border-radius:12px;font-size:17px;font-weight:700;font-family:inherit;cursor:pointer;}
  .btn-primary{background:var(--accent);color:#2A1D08;} .btn-primary:active{background:var(--accent-d);}
  .btn-ghost{background:transparent;border:1.5px solid var(--border);color:var(--text);}
  .btn-sm{padding:10px 12px;font-size:15px;width:auto;display:inline-block;}
  .btn:disabled{opacity:.5;}
  .row{display:flex;gap:10px;} .row>*{flex:1;min-width:0;}
  .err{background:var(--red-bg);color:var(--red);padding:12px 14px;border-radius:12px;margin:10px 0;font-size:15px;}
  .warn{background:#FBEFD5;color:#7A5410;padding:12px 14px;border-radius:12px;margin:8px 0;font-size:15px;line-height:1.4;}
  .okb{background:var(--green-bg);color:var(--green);padding:12px 14px;border-radius:12px;margin:8px 0;font-size:15px;}
  .muted{color:var(--muted);font-size:14px;}
  .photo{display:flex;gap:12px;align-items:center;}
  .photo img{width:110px;height:72px;object-fit:cover;border-radius:10px;border:1px solid var(--border);}
  .prods{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-start;}
  .prod{position:relative;} .prod img{width:96px;height:96px;object-fit:cover;border-radius:10px;border:1px solid var(--border);display:block;}
  .prod button{position:absolute;top:-8px;right:-8px;width:28px;height:28px;border-radius:50%;border:none;background:var(--red);color:#fff;font-size:16px;line-height:28px;padding:0;}
  .prod-add{width:96px;height:96px;border:1.5px dashed var(--border);border-radius:10px;background:#fff;font-size:13px;color:var(--muted);font-family:inherit;}
  .kv{display:grid;grid-template-columns:auto 1fr;gap:8px 14px;font-size:16px;} .kv span{color:var(--muted);} .kv b{text-align:right;}
  .big{font-size:36px;font-weight:800;text-align:center;margin:6px 0;}
  .ok-ico{width:72px;height:72px;border-radius:50%;background:var(--green);color:#fff;font-size:42px;display:flex;align-items:center;justify-content:center;margin:10px auto;}
  .tag{display:inline-block;padding:4px 9px;border-radius:10px;font-size:13px;font-weight:600;white-space:normal;}
  .t-ok{background:var(--green-bg);color:var(--green);} .t-warn{background:#FFF1D0;color:#8A5A00;}
  .gap{height:10px;}
  .lnk{background:none;border:none;color:var(--accent-d);font-size:15px;font-weight:600;padding:10px 0 0;font-family:inherit;text-decoration:underline;}
  input.otp{font-size:28px;letter-spacing:8px;text-align:center;font-weight:700;}
  textarea.in{width:100%;font-size:16px;padding:12px;border:1.5px solid var(--border);border-radius:12px;font-family:inherit;}
  .loc{font-size:14px;display:flex;justify-content:space-between;align-items:center;gap:8px;}
</style>
</head>
<body>
<header><div><span class="who">Satış</span><b id="me"><?= htmlspecialchars($spName !== '' ? $spName : ($u['username'] ?? '')) ?></b></div><div style="display:flex;gap:8px;"><?php if (!empty($u['collectorId']) && authz_can($u, 'collector-mobile', 1)): ?><a href="tehsilat.php" id="to-coll">Təhsilat</a><?php endif; ?><a href="sifre.php">Şifrə</a><a href="logout.php">Çıxış</a></div></header>
<?php if (!$canView): ?>
  <main><div class="err"><?php if (!empty($u['linkedLeft']['salesperson'])): ?>Satıcı kimi işdən çıxma tarixiniz (<?= htmlspecialchars(person_fmt($u['linkedLeft']['salesperson'])) ?>) keçib — mobil ekran bağlanıb. Admin ilə əlaqə saxlayın.<?php else: ?>Bu ekrana girişiniz yoxdur. Admin ilə əlaqə saxlayın.<?php endif; ?></div></main>
</body></html>
<?php exit; endif; ?>
<main id="app"></main>
<input type="file" id="cam" accept="image/*" capture="environment" style="display:none">
<script>
const CAN_SAVE=<?= $canSave ? 'true' : 'false' ?>, BOUND=<?= $spName !== '' ? 'true' : 'false' ?>;
function esc(s){ return (s??'').toString().replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function fmtMoney(n){ n=Number(n)||0; return n.toLocaleString('az-AZ',{minimumFractionDigits:2,maximumFractionDigits:2})+' ₼'; }
function fmtDate(iso){ const m=/^(\d{4})-(\d{2})-(\d{2})/.exec(iso||''); return m?(m[3]+'.'+m[2]+'.'+m[1]):'—'; }
function uuid(){
  if(window.crypto && crypto.randomUUID) return crypto.randomUUID();
  const b=new Uint8Array(16); (window.crypto||{}).getRandomValues ? crypto.getRandomValues(b) : b.forEach((_,i)=>b[i]=Math.random()*256|0);
  b[6]=b[6]&15|64; b[8]=b[8]&63|128; const h=[...b].map(x=>x.toString(16).padStart(2,'0')).join('');
  return h.slice(0,8)+'-'+h.slice(8,12)+'-'+h.slice(12,16)+'-'+h.slice(16,20)+'-'+h.slice(20);
}
async function getJson(url, opts){
  let r;
  try{ r=await fetch(url, opts); }catch(e){ throw new Error('İnternet bağlantısı yoxdur və ya server cavab vermir.'); }
  let j=null; try{ j=await r.json(); }catch(e){}
  if(r.status===401){ location.href='login.php'; throw new Error('Sessiya bitib.'); }
  if(!r.ok) throw new Error((j&&j.error)||('Server xətası ('+r.status+')'));
  return j;
}
// Serverdəki qaydalarla eyni (field_sales.php): FİN 7 simvol, mobil nömrə, məbləğ 2 onluq
function normFin(v){ return String(v||'').replace(/\s+/g,'').toUpperCase(); }
function finOk(v){ return /^[0-9A-Z]{7}$/.test(v); }
function phoneDigits(v){ let d=String(v||'').replace(/\D+/g,''); if(d.length===12&&d.startsWith('994')) d=d.slice(3); else if(d.length===10&&d[0]==='0') d=d.slice(1); return d; }
function phoneOk(v){ const d=phoneDigits(v); return d.length===9 && ['10','50','51','55','60','70','77','99'].includes(d.slice(0,2)); }
function fmtPhone(v){ const d=phoneDigits(v); return d.length===9?('0'+d.slice(0,2)+' '+d.slice(2,5)+' '+d.slice(5,7)+' '+d.slice(7)):v; }
function parseAmount(v){ v=String(v||'').replace(/\s/g,'').replace(',','.'); if(!/^\d+(\.\d{1,2})?$/.test(v)) return NaN; return Number(v); }

const PROD_MAX=3;   // malın şəkli: ən az 1, ən çox 3 (serverdə də yoxlanır)
const S={view:'form', fin:'', phone:'', satis:'', xidmet:'', photo:null, photoInfo:'', products:[], camFor:'front', loc:null, locErr:'', locBusy:false,
  look:null, lookFor:'', lookErr:'', formErr:'', pend:null, sending:false, sendErr:'', done:null};
const app=document.getElementById('app');
let lookTimer=null, lookReq=0;

const WARN_AMOUNT=800;   // satış + xidmət bundan çoxdursa — xəbərdarlıq (serverdə FS_WARN_AMOUNT; QAYDALAR 58)
// Qadağa (məhkəmə/İcra statusu və ya 4-dən çox ödənilməmiş taksit) — səbəbi satıcıya göstərilmir; server də yoxlayır
function isBlocked(){ return !!(S.look && S.look.blocked && S.lookFor.split('|')[0]===normFin(S.fin)); }
function warningsHtml(){
  const L=S.look; if(!L) return S.lookErr?`<div class="err">${esc(S.lookErr)}</div>`:'';
  if(isBlocked()) return `<div class="err" id="w-blocked">⛔ ${esc(L.msg||'Bu müştəriyə satış etmək olmaz — ofislə əlaqə saxlayın.')}</div>`;
  if(!L.found) return `<div class="okb">Bu FİN bazada yoxdur — yeni müştəri.</div>`;
  let h=`<div class="okb">Bazada: <b>${esc(L.name)}</b>${L.many?' <span class="muted">(bu FİN ilə bir neçə müştəri var)</span>':''}</div>`;
  if(L.overdue>0.009) h+=`<div class="warn" id="w-overdue">⚠ Müştərinin gecikmiş borcu var: <b>${fmtMoney(L.overdue)}</b> (${L.overdueContracts} müqavilə).</div>`;
  if(L.phoneDiff) h+=`<div class="warn" id="w-phone">⚠ Daxil edilən nömrə müştərinin bazadakı nömrəsindən (${esc(L.phoneMasked)}) fərqlidir — təsdiqdən sonra yenilənəcək.</div>`;
  return h;
}
function locHtml(){
  if(S.loc) return `<div class="loc" id="loc-ok"><span>📍 Konum alındı <span class="muted">(±${Math.round(S.loc.acc||0)} m)</span></span><button class="btn btn-ghost btn-sm" data-act="loc">Yenilə</button></div>`;
  if(S.locBusy) return `<div class="loc"><span class="muted">📍 Konum alınır…</span></div>`;
  return `<div class="loc"><span style="color:var(--red);">📍 ${esc(S.locErr||'Konum alınmayıb')}</span><button class="btn btn-ghost btn-sm" data-act="loc">Yenidən cəhd</button></div>`;
}
function render(){
  if(S.view==='confirm') return renderConfirm();
  if(S.view==='done') return renderDone();
  renderForm();
}
function renderForm(){
  if(!BOUND || !CAN_SAVE){
    app.innerHTML=`<div class="err">${!CAN_SAVE?'Satışı yazmaq üçün «Satış (mobil)» ekranında «Dəyişiklik» hüququ lazımdır.':'İstifadəçiniz satıcıya bağlı deyil — admin «Səlahiyyətlər» ekranında «Bağlı satıcı» seçməlidir.'}</div>`;
    return;
  }
  app.innerHTML=`<div class="card">
      <div class="fld"><label class="f" for="fin">FİN (şəxsiyyət vəsiqəsindəki 7 simvol)</label><input class="in fin" id="fin" maxlength="7" autocomplete="off" autocapitalize="characters" spellcheck="false" value="${esc(S.fin)}"></div>
      <div class="fld"><label class="f" for="phone">Mobil nömrə (SMS bu nömrəyə gedəcək)</label><input class="in" id="phone" type="tel" inputmode="tel" placeholder="055 780 07 07" autocomplete="off" value="${esc(S.phone)}"></div>
      <div id="warns">${warningsHtml()}</div>
      <div class="row"><div class="fld"><label class="f" for="satis">Satış məbləği, ₼</label><input class="in" id="satis" inputmode="decimal" placeholder="0,00" autocomplete="off" value="${esc(S.satis)}"></div>
        <div class="fld"><label class="f" for="xidmet">Xidmət/çatdırılma, ₼</label><input class="in" id="xidmet" inputmode="decimal" placeholder="0,00" autocomplete="off" value="${esc(S.xidmet)}"></div></div>
    </div>
    <div class="card"><div style="font-weight:600;margin-bottom:8px;">Şəxsiyyət vəsiqəsinin ön tərəfi</div>
      ${S.photo?`<div class="photo"><img id="photo-thumb" src="${S.photo}" alt=""><div><div class="muted">${esc(S.photoInfo)}</div><div class="gap"></div><button class="btn btn-ghost btn-sm" data-act="cam">Yenidən çək</button></div></div>`
        :`<button class="btn btn-ghost" id="cam-btn" data-act="cam">📷 Şəkil çək</button>`}
    </div>
    <div class="card"><div style="font-weight:600;margin-bottom:8px;">Malın şəkli <span class="muted" style="font-weight:400;">(${S.products.length}/${PROD_MAX}, ən az 1)</span></div>
      <div class="prods" id="prods">${S.products.map((src,i)=>`<div class="prod"><img src="${src}" alt="" data-prod="${i}"><button type="button" data-act="prod-del" data-i="${i}" aria-label="Sil">×</button></div>`).join('')}
        ${S.products.length<PROD_MAX?`<button type="button" class="prod-add" id="prod-btn" data-act="cam-prod">📷<br>${S.products.length?'Daha bir':'Şəkil çək'}</button>`:''}</div>
    </div>
    <div class="card" id="loc">${locHtml()}</div>
    ${S.formErr?`<div class="err" id="form-err">${esc(S.formErr)}</div>`:''}
    <button class="btn btn-primary" id="next-btn" data-act="to-confirm">Davam et</button>`;
}
function refreshWarns(){ if(S.view==='confirm'){ render(); return; } const w=document.getElementById('warns'); if(w) w.innerHTML=warningsHtml(); }
function refreshLoc(){ const l=document.getElementById('loc'); if(l) l.innerHTML=locHtml(); }
async function lookup(){
  const fin=normFin(S.fin);
  if(!finOk(fin)){ S.look=null; S.lookErr=''; S.lookFor=''; refreshWarns(); return; }
  const key=fin+'|'+(phoneOk(S.phone)?phoneDigits(S.phone):'');
  if(key===S.lookFor && S.look) return;
  const my=++lookReq;
  try{
    const j=await getJson('satis-api.php?op=lookup&fin='+encodeURIComponent(fin)+'&phone='+encodeURIComponent(phoneOk(S.phone)?S.phone:''));
    if(my!==lookReq) return;
    S.look=j; S.lookFor=key; S.lookErr='';
  }catch(e){ if(my!==lookReq) return; S.look=null; S.lookFor=''; S.lookErr='FİN yoxlanmadı: '+e.message; }
  refreshWarns();
}
function getLoc(){
  if(!navigator.geolocation){ S.locErr='Bu cihazda konum dəstəklənmir'; S.locBusy=false; refreshLoc(); return; }
  S.locBusy=true; S.locErr=''; refreshLoc();
  navigator.geolocation.getCurrentPosition(p=>{
    S.loc={lat:p.coords.latitude, lng:p.coords.longitude, acc:p.coords.accuracy}; S.locBusy=false; S.locErr=''; if(S.view==='form') refreshLoc();
  }, e=>{
    S.locBusy=false; S.loc=null;
    S.locErr=e.code===1?'Konuma icazə verilməyib — brauzerdə bu sayt üçün konumu açın':'Konum alınmadı — GPS-i açıb yenidən cəhd edin';
    if(S.view==='form') refreshLoc();
  }, {enableHighAccuracy:true, timeout:20000, maximumAge:60000});
}
// Şəkil kiçildilir (uzun tərəf ≤ 1600 px, JPEG) — trafik və baza üçün
function loadPhoto(file){
  if(!file) return;
  const url=URL.createObjectURL(file), img=new Image();
  img.onload=()=>{
    const k=Math.min(1, 1600/Math.max(img.naturalWidth, img.naturalHeight));
    const w=Math.round(img.naturalWidth*k), h=Math.round(img.naturalHeight*k);
    const cv=document.createElement('canvas'); cv.width=w; cv.height=h; cv.getContext('2d').drawImage(img,0,0,w,h);
    const data=cv.toDataURL('image/jpeg',0.85); URL.revokeObjectURL(url);
    if(S.camFor==='product'){ if(S.products.length<PROD_MAX) S.products.push(data); }
    else { S.photo=data; S.photoInfo=w+'×'+h+' · '+Math.round(data.length*0.75/1024)+' KB'; }
    S.formErr=''; render();
  };
  img.onerror=()=>{ URL.revokeObjectURL(url); S.formErr='Şəkil oxunmadı — yenidən çəkin.'; render(); };
  img.src=url;
}
function readForm(){
  const g=id=>{ const el=document.getElementById(id); return el?el.value:''; };
  if(document.getElementById('fin')){ S.fin=normFin(g('fin')); S.phone=g('phone'); S.satis=g('satis'); S.xidmet=g('xidmet'); }
}
function toConfirm(){
  readForm();
  const satis=parseAmount(S.satis), xidmet=S.xidmet.trim()===''?0:parseAmount(S.xidmet);
  let e='';
  if(!finOk(S.fin)) e='FİN 7 simvol olmalıdır (latın hərfləri və rəqəmlər).';
  else if(!phoneOk(S.phone)) e='Mobil nömrəni düzgün daxil edin (məs. 055 780 07 07).';
  else if(!(satis>0)) e='Satış məbləğini düzgün daxil edin (məs. 950 və ya 950,50).';
  else if(!(xidmet>=0)) e='Xidmət/çatdırılma məbləğini düzgün daxil edin (0 ola bilər).';
  else if(!S.photo) e='Şəxsiyyət vəsiqəsinin ön tərəfinin şəklini çəkin.';
  else if(!S.products.length) e='Malın şəklini çəkin (ən az 1).';
  else if(!S.loc) e='Konum alınmayıb — telefonda konumu açın və «Yenidən cəhd» basın.';
  else if(isBlocked()) e=S.look.msg||'Bu müştəriyə satış etmək olmaz — ofislə əlaqə saxlayın.';
  if(e){ S.formErr=e; render(); return; }
  S.formErr=''; S.sendErr='';
  // clientId: məlumat dəyişməyibsə eyni qalır (göndərilmiş OTP keçərli qalır); dəyişibsə — yeni satış, yeni kod lazımdır
  const key=[S.fin,phoneDigits(S.phone),satis.toFixed(2),xidmet.toFixed(2)].join('|');
  if(!S.pend || S.pend.key!==key){ S.pend={clientId:uuid(), key, fin:S.fin, phone:S.phone, satis, xidmet}; S.otp=otpFresh(); }
  S.view='confirm'; render(); lookup();
}
function renderConfirm(){
  const p=S.pend;
  app.innerHTML=`<div class="card" style="text-align:center;"><div class="muted">Satışı təsdiq edin</div>
      <div class="big" id="c-total">${fmtMoney(p.satis+p.xidmet)}</div><div class="muted">satış + xidmət/çatdırılma</div></div>
    <div class="card"><div class="kv">
      <span>FİN</span><b id="c-fin">${esc(p.fin)}</b>
      <span>Mobil nömrə</span><b>${esc(fmtPhone(p.phone))}</b>
      <span>Satış məbləği</span><b>${fmtMoney(p.satis)}</b>
      <span>Xidmət/çatdırılma</span><b>${fmtMoney(p.xidmet)}</b>
      <span>Konum</span><b>±${Math.round(S.loc.acc||0)} m</b></div>
      <div class="gap"></div><div class="photo"><img src="${S.photo}" alt=""><div class="muted">Vəsiqənin ön tərəfi</div></div>
      <div class="gap"></div><div class="muted" style="margin-bottom:6px;">Malın şəkli (${S.products.length})</div><div class="prods" id="c-prods">${S.products.map(src=>`<div class="prod"><img src="${src}" alt=""></div>`).join('')}</div></div>
    ${p.satis+p.xidmet>WARN_AMOUNT?`<div class="warn" id="w-amount">⚠ Məbləğ ${WARN_AMOUNT} AZN-dən çoxdur (${fmtMoney(p.satis+p.xidmet)}). Satış ofisdə xüsusi yoxlanacaq.</div>`:''}
    <div id="warns">${warningsHtml()}</div>
    ${isBlocked()?'':`${otpHtml()}
    <div class="warn" style="background:var(--bg);color:var(--muted);">Təsdiqdən sonra satışı dəyişmək mümkün olmayacaq. Satışı ofis yoxlayacaq.</div>
    ${S.sendErr?`<div class="err" id="send-err">${esc(S.sendErr)}</div>`:''}
    <button class="btn btn-primary" id="confirm-btn" data-act="send"${S.sending||!otpReady()?' disabled':''}>${S.sending?'Göndərilir…':(S.otp.skip?'OTP-siz təsdiq et':'Təsdiq et')}</button>`}
    <div class="gap"></div><button class="btn btn-ghost" data-act="back"${S.sending?' disabled':''}>Geri</button>`;
}
/* ---- OTP: müştərinin təsdiq kodu (kodu server yaradır və göndərir; satıcı kodu görmür) ---- */
function otpFresh(){ return {sent:false, to:'', resendAt:0, sendsLeft:3, err:'', busy:false, code:'', skip:false, reason:''}; }
S.otp=otpFresh();
let otpTimer=null;
function otpReady(){ const o=S.otp; return o.skip ? o.reason.trim().length>0 : (o.sent && /^\d{6}$/.test(o.code)); }
function otpWait(){ return Math.max(0, Math.ceil((S.otp.resendAt-Date.now())/1000)); }
function otpHtml(){
  const o=S.otp, p=S.pend;
  if(o.skip) return `<div class="card" id="otp-card"><div style="font-weight:600;margin-bottom:6px;">OTP-siz yazmaq</div>
      <div class="muted" style="margin-bottom:8px;">Müştəriyə kod gəlmirsə, səbəbi yazın. Satış ofisdə «OTP-siz» nişanı ilə görünəcək.</div>
      <textarea class="in" id="otp-reason" rows="2" maxlength="250" placeholder="Səbəb (məs. SMS gəlmədi, şəbəkə yoxdur)">${esc(o.reason)}</textarea>
      <button class="lnk" data-act="otp-unskip">‹ Kodla təsdiqə qayıt</button></div>`;
  const w=otpWait();
  return `<div class="card" id="otp-card"><div style="font-weight:600;margin-bottom:6px;">Müştərinin təsdiqi (OTP)</div>
    ${o.sent?`<div class="okb" id="otp-sent">Kod göndərildi: ${esc(o.to)}. Müştəridən 6 rəqəmli kodu soruşun.</div>
      <input class="in otp" id="otp-code" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="••••••" value="${esc(o.code)}">
      <div class="gap"></div><button class="btn btn-ghost btn-sm" id="otp-resend" data-act="otp-send"${w>0||o.busy||o.sendsLeft<=0?' disabled':''}>${o.sendsLeft<=0?'Göndərmə limiti bitib':(w>0?'Yenidən göndər ('+w+')':'Yenidən göndər')}</button>`
      :`<div class="muted" style="margin-bottom:10px;">Müştərinin nömrəsinə (${esc(fmtPhone(p.phone))}) satışın məlumatı ilə təsdiq kodu göndəriləcək. Müştəri kodu sizə deyir, siz daxil edirsiniz.</div>
      <button class="btn btn-primary" id="otp-send" data-act="otp-send"${o.busy?' disabled':''}>${o.busy?'Göndərilir…':'Müştəriyə kod göndər'}</button>`}
    ${o.err?`<div class="err" id="otp-err">${esc(o.err)}</div>`:''}
    <button class="lnk" data-act="otp-skip" id="otp-skip">SMS gəlmir — OTP-siz yaz</button></div>`;
}
async function otpSend(){
  const o=S.otp, p=S.pend; if(o.busy) return;
  o.busy=true; o.err=''; render();
  try{
    const j=await getJson('satis-api.php?op=otp-send',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({clientId:p.clientId, fin:p.fin, phone:p.phone, satis:p.satis, xidmet:p.xidmet})});
    o.sent=true; o.to=j.to; o.resendAt=Date.now()+j.resendIn*1000; o.sendsLeft=j.sendsLeft; o.code='';
  }catch(e){ o.err=e.message; }
  o.busy=false; render();
  clearInterval(otpTimer); otpTimer=setInterval(()=>{ const b=document.getElementById('otp-resend'); if(!b){ clearInterval(otpTimer); return; }
    const w=otpWait(); if(S.otp.sendsLeft>0){ b.textContent=w>0?'Yenidən göndər ('+w+')':'Yenidən göndər'; b.disabled=w>0||S.otp.busy; } if(w<=0) clearInterval(otpTimer); },1000);
}
function refreshConfirmBtn(){ const b=document.getElementById('confirm-btn'); if(b) b.disabled=S.sending||!otpReady(); }
async function send(){
  if(S.sending || !otpReady()) return;
  const p=S.pend, o=S.otp;
  S.sending=true; S.sendErr=''; render();
  try{
    const saved=await getJson('satis-api.php?op=save',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(Object.assign({
      clientId:p.clientId, fin:p.fin, phone:p.phone, satis:p.satis, xidmet:p.xidmet, photo:S.photo, products:S.products, lat:S.loc.lat, lng:S.loc.lng, acc:S.loc.acc},
      o.skip?{otpSkip:true, otpSkipReason:o.reason.trim()}:{otpCode:o.code}))});
    S.done={fin:saved.fin, satis:saved.satis, xidmet:saved.xidmet, cemi:saved.cemi, tarix:saved.tarix, at:new Date(), otp:saved.otp||'', otpSkipReason:saved.otpSkipReason||''};
    S.pend=null; S.view='done';
  }catch(e){ S.sendErr=/kod|Kod|OTP/.test(e.message)?e.message:('Göndərilmədi: '+e.message+' Satış yazılmayıbsa yenidən cəhd edin — təkrar yazılmayacaq.'); if(/Kod səhvdir/.test(e.message)) S.otp.code=''; }
  S.sending=false; render();
}
function renderDone(){
  const x=S.done;
  app.innerHTML=`<div class="card" style="text-align:center;padding:24px 14px;"><div class="ok-ico">✓</div><div style="font-size:20px;font-weight:700;">Satış qeydə alındı</div>
      <div class="big">${fmtMoney(x.cemi)}</div><div>FİN <b>${esc(x.fin)}</b></div>
      <div class="muted" style="margin-top:4px;">satış ${fmtMoney(x.satis)} · xidmət/çatdırılma ${fmtMoney(x.xidmet)}</div>
      <div class="muted" style="margin-top:6px;">${fmtDate(x.tarix)} · ${String(x.at.getHours()).padStart(2,'0')}:${String(x.at.getMinutes()).padStart(2,'0')} · ofis yoxlamasını gözləyir</div>
      <div id="otp-result" class="tag ${x.otp==='verified'?'t-ok':'t-warn'}" style="margin-top:10px;">${x.otp==='verified'?'Müştəri OTP ilə təsdiqlədi':'OTP-siz yazıldı: '+esc(x.otpSkipReason)}</div></div>
    <button class="btn btn-primary" data-act="new">Yeni satış</button>`;
}

document.addEventListener('input', e=>{
  const id=e.target.id;
  if(id==='fin'){ const v=normFin(e.target.value); if(v!==e.target.value) e.target.value=v; S.fin=v; clearTimeout(lookTimer); lookTimer=setTimeout(lookup,300); }
  else if(id==='phone'){ S.phone=e.target.value; if(phoneOk(S.phone)){ clearTimeout(lookTimer); lookTimer=setTimeout(lookup,400); } }
  else if(id==='satis') S.satis=e.target.value;
  else if(id==='xidmet') S.xidmet=e.target.value;
  else if(id==='otp-code'){ const v=e.target.value.replace(/\D/g,'').slice(0,6); if(v!==e.target.value) e.target.value=v; S.otp.code=v; refreshConfirmBtn(); }
  else if(id==='otp-reason'){ S.otp.reason=e.target.value; refreshConfirmBtn(); }
});
document.getElementById('cam').addEventListener('change', e=>{ readForm(); loadPhoto(e.target.files&&e.target.files[0]); e.target.value=''; });
document.addEventListener('click', e=>{
  const t=e.target.closest('[data-act]'); if(!t) return;
  const a=t.dataset.act;
  if(a==='cam'){ readForm(); S.camFor='front'; document.getElementById('cam').click(); }
  else if(a==='cam-prod'){ readForm(); S.camFor='product'; document.getElementById('cam').click(); }
  else if(a==='otp-send') otpSend();
  else if(a==='otp-skip'){ S.otp.skip=true; S.sendErr=''; render(); const r=document.getElementById('otp-reason'); if(r) r.focus(); }
  else if(a==='otp-unskip'){ S.otp.skip=false; S.sendErr=''; render(); }
  else if(a==='prod-del'){ readForm(); S.products.splice(Number(t.dataset.i),1); render(); }
  else if(a==='loc') getLoc();
  else if(a==='to-confirm') toConfirm();
  else if(a==='send') send();
  else if(a==='back'){ S.view='form'; S.sendErr=''; render(); }
  else if(a==='new'){ Object.assign(S,{view:'form', fin:'', phone:'', satis:'', xidmet:'', photo:null, photoInfo:'', products:[], pend:null, otp:otpFresh(), look:null, lookFor:'', lookErr:'', formErr:'', done:null}); render(); getLoc(); const f=document.getElementById('fin'); if(f) f.focus(); }
});
render();
if(BOUND && CAN_SAVE) getLoc();
</script>
</body>
</html>
