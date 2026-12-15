(function(){
var A=window.ADM||{};
function $(s){return document.querySelector(s)}
function upload(file,cb){var fd=new FormData();fd.append('file',file);fd.append('csrf',A.csrf);
  fetch('../api/upload.php',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){if(r.ok)cb(r.url);else alert(r.error||'تعذّر رفع الصورة')}).catch(function(){alert('تعذّر رفع الصورة')})}
function pick(cb){var i=document.createElement('input');i.type='file';i.accept='image/*';i.onchange=function(){if(i.files[0])upload(i.files[0],cb)};i.click()}
window.admPick=pick;
/* character counters */
document.querySelectorAll('.cnt').forEach(function(c){var f=document.getElementById(c.dataset.for),max=+c.dataset.max;if(!f)return;
  function u(){var n=(f.value||f.placeholder||'').length;c.textContent=n+' / '+max+(f.value?'':' (الأصل)');c.classList.toggle('bad',n>max||(max>100&&n<70))}f.addEventListener('input',u);u()});
/* google preview */
var st=$('#st')||$('#seo_title'),sd=$('#sd')||$('#seo_desc'),pt=$('#ptitle'),ex=document.querySelector('[name=excerpt]');
function serp(){var t=$('#serp_t'),d=$('#serp_d');if(!t)return;var D=window.SERP_DEF||{};
  var tv=(st&&st.value)||(pt&&pt.value?pt.value+' | مدونة آراس ميديا':'')||D.t||'';var dv=(sd&&sd.value)||(ex&&ex.value)||D.d||'';
  t.textContent=tv.length>62?tv.slice(0,60)+'…':tv;d.textContent=dv.length>162?dv.slice(0,158)+'…':dv}
[st,sd,pt,ex].forEach(function(f){f&&f.addEventListener('input',serp)});serp();
/* image fields */
var cu=$('#coverup');cu&&cu.addEventListener('click',function(){pick(function(u){$('#cover').value=u})});
var og=$('#ogup');og&&og.addEventListener('click',function(){pick(function(u){$('#ogimg').value=u})});
/* article editor */
var area=$('#area'),src=$('#src'),tb=$('#tb'),pf=$('#pf'),html=false;
if(area){
  tb.addEventListener('mousedown',function(e){if(e.target.closest('button'))e.preventDefault()});
  tb.addEventListener('click',function(e){var b=e.target.closest('button');if(!b)return;var c=b.dataset.c,v=b.dataset.v;
    if(c==='html'){html=!html;b.classList.toggle('on',html);if(html){src.value=area.innerHTML;area.hidden=true;src.hidden=false}else{area.innerHTML=src.value;src.hidden=true;area.hidden=false}return}
    if(html)return;area.focus();
    if(c==='link'){var u=prompt('الرابط:','https://');if(u)document.execCommand('createLink',false,u);return}
    if(c==='image'){pick(function(u){area.focus();document.execCommand('insertHTML',false,'<img src="'+u+'" alt="">')});return}
    document.execCommand(c,false,v?'<'+v+'>':null)});
  area.addEventListener('paste',function(e){var t=(e.clipboardData||window.clipboardData).getData('text/html');if(!t)return;e.preventDefault();
    var d=document.createElement('div');d.innerHTML=t;d.querySelectorAll('script,style,meta,link').forEach(function(n){n.remove()});
    d.querySelectorAll('*').forEach(function(n){['style','class','id'].forEach(function(a){n.removeAttribute(a)})});document.execCommand('insertHTML',false,d.innerHTML)});
  pf.addEventListener('submit',function(){$('#content').value=html?src.value:area.innerHTML});
  var dirty=false;area.addEventListener('input',function(){dirty=true});pf.addEventListener('submit',function(){dirty=false});
  window.addEventListener('beforeunload',function(e){if(dirty&&!window.ED_CLEAN){e.preventDefault();e.returnValue=''}});
}
})();
/* ===== CRM ===== */
(function(){
var A=window.ADM||{};
/* kanban boards: deals (stage), tasks (status), customer journey (stage). Drag on desktop, select on mobile */
document.querySelectorAll('.kb').forEach(function(kb){var dragged=null,act=kb.dataset.act||'deal_stage',fld=kb.dataset.f||'stage';
  function send(card,col,from){var fd=new FormData();fd.append('csrf',A.csrf);fd.append('a',act);fd.append('id',card.dataset.id);fd.append(fld,col.dataset.stage);fd.append('ajax','1');
    fetch('./',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){if(!r.ok)throw 0;
      [from,col].forEach(function(c){if(c)c.querySelector('header span').textContent=c.querySelectorAll('.kd').length});var ms=card.querySelector('select.kmv');if(ms)ms.value=col.dataset.stage;if(col.dataset.stage==='done'){card.classList.remove('late');card.classList.add('kdone');var lb=card.querySelector('.lbadge');if(lb)lb.remove()}}).catch(function(){alert('تعذر النقل، حدّث الصفحة');location.reload()})}
  kb.addEventListener('dragstart',function(e){var c=e.target.closest('.kd');if(!c)return;dragged=c;c.classList.add('drag');e.dataTransfer.effectAllowed='move'});
  kb.addEventListener('dragend',function(){if(dragged)dragged.classList.remove('drag');kb.querySelectorAll('.over').forEach(function(x){x.classList.remove('over')})});
  kb.querySelectorAll('.kc').forEach(function(col){
    col.addEventListener('dragover',function(e){e.preventDefault();col.classList.add('over')});
    col.addEventListener('dragleave',function(){col.classList.remove('over')});
    col.addEventListener('drop',function(e){e.preventDefault();col.classList.remove('over');if(!dragged)return;
      var from=dragged.closest('.kc');if(from===col)return;col.querySelector('.kl').prepend(dragged);send(dragged,col,from)})});
  kb.addEventListener('click',function(e){if(e.target.closest('select.kmv'))e.preventDefault()});
  kb.addEventListener('change',function(e){var s=e.target.closest('select.kmv');if(!s)return;var card=s.closest('.kd'),from=card.closest('.kc'),col=kb.querySelector('.kc[data-stage="'+s.value+'"]');if(!col||col===from)return;col.querySelector('.kl').prepend(card);send(card,col,from)});
});
/* late-task strip on the task board: done / postpone to tomorrow */
document.querySelectorAll('.lateln [data-do]').forEach(function(b){b.addEventListener('click',function(){var row=b.closest('.lrow'),fd=new FormData();fd.append('csrf',A.csrf);fd.append('ajax','1');fd.append('id',row.dataset.id);
  if(b.dataset.do==='done'){fd.append('a','task_move');fd.append('status','done')}else{fd.append('a','task_postpone');fd.append('days','1')}row.style.opacity=.4;
  fetch('./',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){if(!r.ok)throw 0;location.reload()}).catch(function(){row.style.opacity=1;alert('تعذر الحفظ، حدّث الصفحة')})})});
/* quote editor */
var qe=document.getElementById('qe');
if(qe){var box=document.getElementById('qi'),tpl=document.getElementById('qi-t'),C=window.QCUR||{};
  function fmt(v){var c=document.getElementById('qcur').value,s=C[c]||c,n=(Math.round(v*100)/100).toLocaleString('en-US');return c==='USD'?s+n:n+' '+s}
  function calc(){var sub=0;box.querySelectorAll('.qi').forEach(function(r){var l=(+r.querySelector('.q').value||0)*(+r.querySelector('.pr').value||0);sub+=l;r.querySelector('.lt').textContent=l?fmt(l):'—'});
    var d=Math.min(sub,+document.getElementById('qdisc').value||0),v=Math.round((sub-d)*(+document.getElementById('qvat').value||0))/100;
    document.getElementById('tsub').textContent=fmt(sub);document.getElementById('tdisc').textContent=d?'- '+fmt(d):'—';document.getElementById('tvat').textContent=v?fmt(v):'—';document.getElementById('ttot').textContent=fmt(sub-d+v)}
  function add(n,d,u,p,k){var f=tpl.content.cloneNode(true),r=f.querySelector('.qi');r.querySelector('[name="it_name[]"]').value=n||'';r.querySelector('textarea').value=d||'';r.querySelector('[name="it_unit[]"]').value=u||'';r.querySelector('.pr').value=p||0;var ks=r.querySelector('[name="it_kind[]"]');if(ks)ks.value=k||'service';box.appendChild(f);calc();return r}
  qe.addEventListener('input',calc);qe.addEventListener('change',calc);
  box.addEventListener('click',function(e){if(e.target.classList.contains('rm')){e.target.closest('.qi').remove();calc()}});
  document.getElementById('addrow').addEventListener('click',function(){add().querySelector('input').focus()});
  document.getElementById('catpick').addEventListener('change',function(){var o=this.selectedOptions[0];if(o&&o.dataset.n){var fx=(window.QFX||{})[document.getElementById('qcur').value],pp=+o.dataset.p||0;if(pp&&fx&&fx!==1)pp=pp*fx>=100?Math.round(pp*fx):Math.round(pp*fx*100)/100;add(o.dataset.n,o.dataset.d,o.dataset.u,pp,o.dataset.k);document.dispatchEvent(new CustomEvent('catpick',{detail:{n:o.dataset.n,l:o.dataset.l||''}}))}this.value=''});
  calc()}
/* agent: show waiting state */
var af=document.getElementById('agentf');if(af)af.addEventListener('submit',function(){var b=document.getElementById('agentgo');b.textContent='… يحلل الوكيل النص';b.setAttribute('disabled','');document.getElementById('agentwait').hidden=false});
/* chat: scroll to last message, show chosen attachment */
document.querySelectorAll('.chat').forEach(function(c){c.scrollTop=c.scrollHeight});
document.querySelectorAll('.att input').forEach(function(i){i.addEventListener('change',function(){i.parentNode.title=i.files[0]?i.files[0].name:'';i.parentNode.style.color=i.files[0]?'#3D8FE9':''})});
})();
/* ---------- notifications bell ---------- */
(function(){
var A=window.ADM||{},bell=document.getElementById('bell');if(!bell)return;
var btn=document.getElementById('bellBtn'),pan=document.getElementById('bpanel'),list=document.getElementById('blist'),nb=document.getElementById('bellN'),desk=document.getElementById('bdesk');
var last=+(localStorage.getItem('aras_nmax')||0),t0=document.title;
function esc(s){var d=document.createElement('div');d.textContent=s==null?'':s;return d.innerHTML}
function badge(n){nb.hidden=!n;nb.textContent=n>99?'99+':n;document.title=(n?'('+n+') ':'')+t0}
var grp='',tabs=document.getElementById('btabs');
if(tabs)tabs.addEventListener('click',function(e){var b=e.target.closest('button');if(!b)return;e.stopPropagation();grp=b.getAttribute('data-g');[].forEach.call(tabs.children,function(x){x.classList.toggle('on',x===b)});if(window._nlast)render(window._nlast)});
function render(r){if(tabs&&r.groups)[].forEach.call(tabs.querySelectorAll('[data-g] i'),function(x){var n=r.groups[x.parentNode.getAttribute('data-g')]||0;x.textContent=n?n:''});
  var items=r.items.filter(function(i){return !grp||i.g===grp}).slice(0,15);
  if(!items.length){list.innerHTML='<p class="empty">لا توجد إشعارات'+(grp?' في هذا القسم':'')+' بعد.</p>';return}
  list.innerHTML=items.map(function(i){var tag=i.link?'a href="'+esc(i.link)+'"'+(i.link.indexOf('../')===0?' target="_blank"':''):'div';
    return '<'+tag+' class="nitem'+(i.new?' new':'')+'"><span class="nic">'+i.icon+'</span><span class="nt"><b>'+esc(i.title)+'</b>'+(i.body?'<small>'+esc(i.body)+'</small>':'')+'<em>'+esc(i.at.slice(5,16).replace('-','/'))+(i.actor?' · '+esc(i.actor):'')+' · '+(i.g==='crm'?'CRM':'الموقع')+'</em></span></'+tag.split(' ')[0]+'>'}).join('')+'<a class="nmore" href="?p=notifs'+(grp?'&g='+grp:'')+'">عرض كل '+(grp==='crm'?'إشعارات CRM':grp==='site'?'إشعارات الموقع':'الإشعارات')+' ←</a>'}
function toast(i){var t=document.createElement('div');t.className='toastn';t.innerHTML=i.icon+' <b>'+esc(i.title)+'</b>'+(i.body?'<small>'+esc(i.body)+'</small>':'');if(i.link){t.style.cursor='pointer';t.onclick=function(){location=i.link}}document.body.appendChild(t);setTimeout(function(){t.remove()},7000)}
function poll(first){fetch('?p=notifs&json=1',{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){
  badge(r.unseen);if(!pan.hidden)render(r);
  var fresh=r.items.filter(function(i){return i.id>last&&i.new});
  if(!first&&fresh.length){bell.classList.remove('ring');void bell.offsetWidth;bell.classList.add('ring');toast(fresh[0]);
    if(window.Notification&&Notification.permission==='granted'){fresh.slice(0,3).forEach(function(i){try{var n=new Notification(i.title,{body:i.body||i.kind,icon:'../assets/img/icon.svg',tag:'aras'+i.id});n.onclick=function(){window.focus();if(i.link)location=i.link}}catch(e){}})}}
  if(r.max>last){last=r.max;localStorage.setItem('aras_nmax',last)}
  window._nlast=r}).catch(function(){})}
btn.onclick=function(e){e.stopPropagation();pan.hidden=!pan.hidden;if(!pan.hidden){if(window._nlast)render(window._nlast);poll(true);
  if(window.Notification&&Notification.permission==='default')desk.hidden=false;
  fetch('?p=notifs',{method:'POST',credentials:'same-origin',body:new URLSearchParams({a:'notif_seen',csrf:A.csrf})}).then(function(){badge(0)})}};
desk.onclick=function(){Notification.requestPermission().then(function(p){desk.hidden=true;if(p==='granted')new Notification('تم تفعيل تنبيهات آراس',{body:'ستصلك الطلبات والتحديثات الجديدة هنا.'})})};
document.addEventListener('click',function(e){if(!bell.contains(e.target))pan.hidden=true});
poll(true);setInterval(function(){if(!document.hidden)poll(false)},30000);document.addEventListener('visibilitychange',function(){if(!document.hidden)poll(false)});
})();
/* ---------- smart assistant: chat + voice ---------- */
(function(){
var A=window.ADM||{},form=document.getElementById('asForm');if(!form)return;
var log=document.getElementById('asLog'),tx=document.getElementById('asText'),mic=document.getElementById('asMic'),send=document.getElementById('asSend'),sp=document.getElementById('asSpeak'),lg=document.getElementById('asLang'),hint=document.getElementById('asHint');
sp.checked=localStorage.getItem('aras_speak')==='1';sp.onchange=function(){localStorage.setItem('aras_speak',sp.checked?'1':'0');if(!sp.checked&&window.speechSynthesis)speechSynthesis.cancel()};
lg.value=localStorage.getItem('aras_lang')||'ar-SA';lg.onchange=function(){localStorage.setItem('aras_lang',lg.value)};
function esc(s){var d=document.createElement('div');d.textContent=s;return d.innerHTML.replace(/\n/g,'<br>')}
function add(who,text,acts){var d=document.createElement('div');d.className='asmsg '+who;d.innerHTML='<p>'+esc(text)+'</p>'+(acts&&acts.length?'<div class="asacts">'+acts.map(function(a){return '<a href="'+esc(a.url)+'"'+(a.url.indexOf('qprint')>-1?' target="_blank"':'')+'>'+esc(a.label)+' ←</a>'}).join('')+'</div>':'');log.appendChild(d);log.scrollTop=log.scrollHeight;return d}
function speak(t){if(!sp.checked||!window.speechSynthesis)return;speechSynthesis.cancel();var u=new SpeechSynthesisUtterance(t.replace(/[#*_`>]/g,'').slice(0,1200));u.lang=lg.value;var v=speechSynthesis.getVoices().filter(function(x){return x.lang&&x.lang.slice(0,2)===lg.value.slice(0,2)})[0];if(v)u.voice=v;speechSynthesis.speak(u)}
var busy=false;
function go(text){text=(text||'').trim();if(!text||busy)return;busy=true;send.disabled=true;add('me',text);tx.value='';fit();var w=add('bot wait','يعمل المساعد');
  fetch('?p=assist_api',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({text:text,csrf:A.csrf})}).then(function(r){return r.json()}).then(function(r){w.remove();add('bot',r.reply||'تعذر الرد.',r.actions||[]);speak(r.reply||'')}).catch(function(){w.remove();add('bot','تعذر الاتصال، حاول مرة أخرى.')}).finally(function(){busy=false;send.disabled=false;tx.focus()})}
form.onsubmit=function(e){e.preventDefault();go(tx.value)};
tx.addEventListener('keydown',function(e){if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();go(tx.value)}});
function fit(){tx.style.height='auto';tx.style.height=Math.min(160,tx.scrollHeight)+'px'}tx.addEventListener('input',fit);
log.addEventListener('click',function(e){var b=e.target.closest('.assugg button');if(b)go(b.textContent)});
document.getElementById('asReset').onclick=function(){fetch('?p=assist_api',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({reset:1,text:'-',csrf:A.csrf})}).then(function(){location.reload()})};
var SR=window.SpeechRecognition||window.webkitSpeechRecognition,rec=null,on=false,base='';
if(!SR){mic.title='المتصفح لا يدعم التحويل الصوتي، استخدم Chrome أو Edge';mic.style.opacity=.45;mic.onclick=function(){hint.textContent='هذا المتصفح لا يدعم إدخال الصوت. استخدم Chrome أو Edge أو Safari الحديث.'};return}
mic.onclick=function(){if(on){rec.stop();return}
  rec=new SR();rec.lang=lg.value;rec.interimResults=true;rec.continuous=true;base=tx.value?tx.value+' ':'';
  rec.onresult=function(e){var fin='',tmp='';for(var i=0;i<e.results.length;i++){if(e.results[i].isFinal)fin+=e.results[i][0].transcript;else tmp+=e.results[i][0].transcript}tx.value=base+fin+tmp;fit()};
  rec.onstart=function(){on=true;mic.classList.add('on');hint.textContent='🎙 أستمع… تحدث ثم اضغط الميكروفون مرة أخرى للإرسال.';if(window.speechSynthesis)speechSynthesis.cancel()};
  rec.onerror=function(e){hint.textContent=e.error==='not-allowed'?'اسمح للمتصفح باستخدام الميكروفون من أيقونة القفل بجانب الرابط.':'تعذر التقاط الصوت ('+e.error+').'};
  rec.onend=function(){on=false;mic.classList.remove('on');hint.textContent='يمكنك تعديل النص قبل الإرسال، أو سيُرسل تلقائياً.';if(tx.value.trim()&&tx.value.trim()!==base.trim())go(tx.value)};
  rec.start()};
})();
/* ---------- post editor: keyword check (is the main keyword in title, SEO title, description, content?) ---------- */
(function(){
var kw=document.getElementById('kw'),box=document.getElementById('kwcheck');if(!kw||!box)return;
function val(id){var e=document.getElementById(id);return e?(e.value||''):''}
function run(){var k=(kw.value.split(/[,،;]/)[0]||'').trim();if(!k){box.innerHTML='';return}
  var area=document.getElementById('area'),text=(area?area.innerText:'').toLowerCase(),kl=k.toLowerCase();
  var checks=[['العنوان',val('ptitle')],['عنوان السيو',val('seo_title')||val('ptitle')],['وصف السيو',val('seo_desc')],['المحتوى',text]];
  var n=text?(text.split(kl).length-1):0;
  box.innerHTML='<span>الكلمة الرئيسية: <b></b></span>'+checks.map(function(c){var ok=c[1].toLowerCase().indexOf(kl)>-1;return '<span class="'+(ok?'ok':'no')+'">'+(ok?'✓ ':'✗ ')+c[0]+'</span>'}).join('')+'<span>تكررت '+n+' مرة</span>';
  box.querySelector('b').textContent=k}
['input','keyup'].forEach(function(ev){document.addEventListener(ev,function(e){if(e.target&&(e.target===kw||e.target.id==='ptitle'||e.target.id==='seo_title'||e.target.id==='seo_desc'||e.target.id==='area'))run()})});run();
})();
/* upload buttons: data-up="#input" sets the url, data-upadd="#textarea" appends a line */
(function(){
  document.querySelectorAll('[data-up]').forEach(function(b){b.addEventListener('click',function(){window.admPick(function(u){document.querySelector(b.dataset.up).value=u})})});
  document.querySelectorAll('[data-upadd]').forEach(function(b){b.addEventListener('click',function(){window.admPick(function(u){var t=document.querySelector(b.dataset.upadd);t.value=(t.value.trim()?t.value.trim()+'\n':'')+u})})});
  /* SEO scores: fill in missing / stale ones in the background */
  var q=[].slice.call(document.querySelectorAll('.sc[data-k]')),busy=0;
  function next(){if(!q.length||busy>=3)return;var el=q.shift();busy++;el.classList.add('ld');
    fetch('?p=audit&k='+encodeURIComponent(el.dataset.k),{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){if(r.ok){el.textContent=r.score+'%';el.className='sc '+r.cls}}).catch(function(){}).then(function(){busy--;next()});next()}
  next();next();next();
  var rs=document.getElementById('rescan');rs&&rs.addEventListener('click',function(){
    document.querySelectorAll('tr[onclick]').forEach(function(tr){var m=(tr.getAttribute('onclick')||'').match(/path=([^']+)'/);var s=tr.querySelector('.sc');if(m&&s){s.dataset.k='page:'+decodeURIComponent(m[1]);s.textContent='…';s.className='sc'}});
    q=[].slice.call(document.querySelectorAll('.sc[data-k]'));next();next();next()});
})();
/* ===== task alerts: popup + sound + browser notification at reminder time and at the task hour ===== */
(function(){
var A=window.ADM||{};if(!document.querySelector('.topbar'))return;
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
var box=null,queue=[],shown={},KEY='arasTaskAlerts';
function store(){try{localStorage.setItem(KEY,JSON.stringify(queue.concat(cur())))}catch(e){}}
try{(JSON.parse(localStorage.getItem(KEY)||'[]')||[]).forEach(function(a){if(a&&a.id&&!shown[a.id+a.kind]){shown[a.id+a.kind]=1;queue.push(a)}})}catch(e){}
function beep(){try{var C=window.AudioContext||window.webkitAudioContext;if(!C)return;var c=new C(),t=c.currentTime;[0,0.25].forEach(function(d,i){var o=c.createOscillator(),g=c.createGain();o.type='sine';o.frequency.value=i?1046:784;g.gain.setValueAtTime(0.0001,t+d);g.gain.exponentialRampToValueAtTime(0.25,t+d+0.02);g.gain.exponentialRampToValueAtTime(0.0001,t+d+0.22);o.connect(g);g.connect(c.destination);o.start(t+d);o.stop(t+d+0.25)})}catch(e){}}
function post(a,data){var fd=new FormData();fd.append('csrf',A.csrf);fd.append('a',a);fd.append('ajax','1');for(var k in data)fd.append(k,data[k]);return fetch('./',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()})}
var stack=null,MAX=3;function live(){return stack?stack.querySelectorAll('.tcard').length:0}
var HEAD={remind:['🔔','تذكير بمهمة قادمة'],due:['⏰','حان موعد المهمة'],over:['⚠','مهمة متأخرة']};
function next(){while(queue.length&&live()<MAX)show(queue.shift());store()}
function show(al){
  if(!stack){stack=document.createElement('div');stack.className='tstack';stack.setAttribute('aria-live','polite');document.body.appendChild(stack)}
  var h=HEAD[al.kind]||HEAD.due,c=document.createElement('div');c.al=al;c.className='tcard k-'+esc(al.kind)+(al.urgent?' urg':'');c.setAttribute('role','alert');
  c.innerHTML='<div class="tci">'+h[0]+'</div><div class="tcb"><div class="tch"><span>'+h[1]+'</span>'+(al.prio&&al.urgent?'<em>'+esc(al.prio)+'</em>':'')+(al.internal?'<em class="in">داخلية</em>':'')+'<button type="button" class="x" data-x="close" aria-label="إغلاق">×</button></div><a class="tct" href="'+esc(al.link)+'">'+esc(al.title)+'</a><p>'+esc(al.when)+(al.left?' · <b>'+esc(al.left)+'</b>':'')+(al.ctx?' · '+esc(al.ctx):'')+'</p><div class="tca"><button type="button" class="btn g sm" data-x="done">✓ تم الإنجاز</button>'+(al.kind==='over'?'<button type="button" class="btn l sm" data-x="tom">تأجيل للغد</button>':'<button type="button" class="btn l sm" data-x="snooze">تأجيل 10 د</button>')+'<a class="btn l sm" href="'+esc(al.link)+'">فتح</a></div></div>';
  stack.appendChild(c);requestAnimationFrame(function(){c.classList.add('in')});beep();
  c.addEventListener('click',function(e){var b=e.target.closest('[data-x]');if(!b)return;var x=b.dataset.x;
    var p=x==='done'?post('task_move',{id:al.id,status:'done'}):x==='snooze'?post('task_snooze',{id:al.id,min:10}):x==='tom'?post('task_postpone',{id:al.id,days:1}):Promise.resolve();
    c.classList.add('out');p.catch(function(){}).then(function(){setTimeout(function(){c.remove();store();next()},200)})});
  c.querySelectorAll('a').forEach(function(a){a.addEventListener('click',function(){c.al=null;store()})});
  if(window.Notification&&Notification.permission==='granted'){try{var n=new Notification(h[0]+' '+al.title,{body:h[1]+' · '+al.when+(al.ctx?' · '+al.ctx:''),icon:'../assets/img/icon.svg',tag:'task'+al.id+al.kind,requireInteraction:al.kind!=='remind'});n.onclick=function(){window.focus();location=al.link}}catch(e){}}}
function cur(){return stack?[].map.call(stack.querySelectorAll('.tcard'),function(c){return c.al}).filter(Boolean):[]}
function poll(){fetch('?p=alerts&json=1',{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){
  (r.alerts||[]).forEach(function(a){var k=a.id+a.kind;if(shown[k])return;shown[k]=1;queue.push(a)});next();store();
  var tb=document.getElementById('tbTimer');
  if(r.timer){if(!tb){tb=document.createElement('a');tb.id='tbTimer';tb.className='tb-tm';tb.href='?p=time';var bell=document.getElementById('bell');bell.parentNode.insertBefore(tb,bell)}tb.dataset.since=r.timer.since;tb.title=r.timer.task||'مؤقت يعمل'}else if(tb)tb.remove();
}).catch(function(){})}
poll();setInterval(poll,30000);
/* running timers */
function pad(n){return n<10?'0'+n:n}
setInterval(function(){document.querySelectorAll('[data-since]').forEach(function(e){var s=Math.max(0,Math.floor(Date.now()/1000)-(+e.dataset.since));e.textContent='⏱ '+Math.floor(s/3600)+':'+pad(Math.floor(s%3600/60))+':'+pad(s%60)})},1000);
})();
/* ===== site admin: bulk selection, "show more" rows, full-site SEO analysis ===== */
(function(){
  document.querySelectorAll('form[data-bulk]').forEach(function(f){
    var bar=f.querySelector('.bulkbar'),n=f.querySelector('[data-n]'),op=f.querySelector('[data-op]'),cat=f.querySelector('[data-cat]');
    function boxes(){return [].slice.call(f.querySelectorAll('input[type=checkbox][name$="[]"]'))}
    function upd(){var c=boxes().filter(function(b){return b.checked}).length;n.textContent=c;bar.hidden=!c;f.querySelectorAll('[data-all]').forEach(function(a){a.checked=c&&c===boxes().length})}
    f.addEventListener('change',function(e){if(e.target.matches('[data-all]')){var on=e.target.checked;boxes().forEach(function(b){b.checked=on&&!b.closest('tr[hidden]')})}upd()});
    f.querySelectorAll('[data-clear]').forEach(function(b){b.addEventListener('click',function(){boxes().forEach(function(x){x.checked=false});upd()})});
    function when(){f.querySelectorAll('[data-when]').forEach(function(x){x.hidden=x.dataset.when.split(',').indexOf(op.value)<0})}
    op&&op.addEventListener('change',function(){if(cat)cat.hidden=op.value!=='cat';when()});if(op)when();
    f.addEventListener('submit',function(e){
      if(!op.value){e.preventDefault();op.focus();return}
      var c=n.textContent,keep=boxes().some(function(b){return b.checked&&b.hasAttribute('data-keep')});
      var msg=op.value==='delete'?'تأكيد الحذف لـ '+c+' عنصر؟'+(keep?'\n(الصفحة الرئيسية وصفحة المدونة وصفحة التواصل لن تُحذف)':''):'تطبيق «'+op.options[op.selectedIndex].text+'» على '+c+' عنصر؟';
      if(!confirm(msg))e.preventDefault()});
    upd();
  });
  document.querySelectorAll('[data-more]').forEach(function(b){b.addEventListener('click',function(){
    var box=b.closest('section,.card')||document,rows=[].slice.call(box.querySelectorAll('tr.hid')),k=+b.dataset.more||20;
    rows.slice(0,k).forEach(function(r){r.classList.remove('hid')});
    var left=rows.length-k;if(left<=0)b.remove();else{var s=b.querySelector('small');if(s)s.textContent='('+left+' أخرى)'}})});
  var run=document.getElementById('seoRun');
  run&&run.addEventListener('click',function(){
    var keys=JSON.parse(run.dataset.keys||'[]'),tot=keys.length,done=0,busy=0,msg=document.getElementById('seoRunMsg');run.disabled=true;
    function show(){msg.textContent='جارٍ التحليل… '+done+' من '+tot+' (لا تغلق الصفحة)'}
    function next(){if(!keys.length){if(!busy){msg.textContent='اكتمل التحليل. جارٍ تحديث الصفحة…';location.reload()}return}
      var k=keys.shift();busy++;
      fetch('?p=audit&lazy=1&k='+encodeURIComponent(k),{credentials:'same-origin'}).catch(function(){}).then(function(){busy--;done++;show();next()})}
    show();for(var i=0;i<4;i++)next()});
})();
/* sidebar groups: collapse/expand, remembered; the group of the current page stays open */
(function(){var K='navc',c;try{c=JSON.parse(localStorage.getItem(K)||'null')}catch(e){c=null}
 var G=document.querySelectorAll('.side .ngrp');if(!G.length)return;
 if(c===null){c=[];G.forEach(function(g){if(!g.classList.contains('cur'))c.push(g.dataset.g)})}
 G.forEach(function(g){if(c.indexOf(g.dataset.g)>-1&&!g.classList.contains('cur'))g.classList.add('closed');
  g.querySelector('.ngh').addEventListener('click',function(){g.classList.toggle('closed');var n=[];G.forEach(function(x){if(x.classList.contains('closed'))n.push(x.dataset.g)});localStorage.setItem(K,JSON.stringify(n))})})})();

/* ===== services & prices: dialogs, filters, currency switch ===== */
(function(){
  document.addEventListener('click',function(e){var o=e.target.closest('[data-dlg]');if(o){e.preventDefault();var d=document.getElementById(o.dataset.dlg);if(d&&d.showModal)d.showModal()}
    var c=e.target.closest('[data-close]');if(c){var dd=c.closest('dialog');if(dd)dd.close()}
    if(e.target.tagName==='DIALOG'&&e.target.classList.contains('cdlg')){var r=e.target.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)e.target.close()}});
  var bulk=document.getElementById('catbulk');if(!bulk)return;
  var FX=window.CATFX||{r:{USD:1},s:{USD:'$'}},cur='USD';try{cur=localStorage.getItem('catcur')||'USD'}catch(e){}if(!FX.r[cur])cur='USD';
  function fmt(v,c){var x=v*(FX.r[c]||1),n=Math.abs(x)>=100?Math.round(x):Math.round(x*100)/100,t=Math.abs(n).toLocaleString('en-US');return (n<0?'-':'')+(c==='USD'?'$'+t:t+' '+FX.s[c])}
  function money(){document.querySelectorAll('.mny[data-usd]').forEach(function(e){e.textContent=fmt(+e.dataset.usd,cur)});
    document.querySelectorAll('.curseg [data-cur]').forEach(function(b){b.classList.toggle('on',b.dataset.cur===cur)})}
  document.querySelectorAll('.curseg [data-cur]').forEach(function(b){b.addEventListener('click',function(){cur=b.dataset.cur;try{localStorage.setItem('catcur',cur)}catch(e){}money()})});
  money();
  var ids=['q','cat','kind','av','st','prov'],el={};ids.forEach(function(k){el[k]=document.getElementById('cf_'+k)});
  try{var sv=JSON.parse(sessionStorage.getItem('catf')||'{}');ids.forEach(function(k){if(sv[k]!=null&&el[k])el[k].value=sv[k]})}catch(e){}
  function apply(){var v={},n=0,rows=bulk.querySelectorAll('tbody tr');ids.forEach(function(k){v[k]=el[k].value});
    var q=v.q.trim().toLowerCase();
    rows.forEach(function(r){var d=r.dataset,ok=(!q||d.q.indexOf(q)>=0)&&(!v.cat||d.cat===v.cat)&&(!v.kind||d.kind===v.kind)&&(!v.av||d.av===v.av)&&(!v.st||(v.st==='sale'?d.sale==='1':d.st===v.st))&&(!v.prov||d.prov===v.prov);
      r.hidden=!ok;if(!ok){var cb=r.querySelector('input[type=checkbox]');if(cb&&cb.checked){cb.checked=false;cb.dispatchEvent(new Event('change',{bubbles:true}))}}else n++});
    document.getElementById('cf_n').textContent=n+' من '+rows.length;document.getElementById('cf_empty').hidden=n>0;
    try{sessionStorage.setItem('catf',JSON.stringify(v))}catch(e){}}
  ids.forEach(function(k){el[k].addEventListener(k==='q'?'input':'change',apply)});
  document.getElementById('cf_reset').addEventListener('click',function(){ids.forEach(function(k){el[k].value=''});apply()});
  document.querySelectorAll('[data-qf]').forEach(function(a){a.addEventListener('click',function(e){e.preventDefault();ids.forEach(function(k){el[k].value=''});var f=a.dataset.qf;
    if(f==='monthly')el.kind.value='monthly';if(f==='sale')el.st.value='sale';if(f==='ext')el.av.value='0';apply()})});
  apply();
  document.querySelectorAll('.cdlg .catx').forEach(function(f){var out=f.querySelector('.cprof');if(!out)return;
    function prof(){var p=+f.querySelector('.cp').value||0,s=+f.querySelector('.cs').value||0,pp=+f.querySelector('.cpp').value||0,e=s>0&&(p<=0||s<p)?s:p;
      if(s>0&&p>0&&s>=p){out.innerHTML='<span class="neg">سعر الخصم يجب أن يكون أقل من السعر</span>';return}
      out.innerHTML=(s>0&&p>0?'<span>خصم '+Math.round((1-s/p)*100)+'%</span>':'')+(pp>0&&e>0?'<span class="'+(e-pp<0?'neg':'pos')+'">الربح المتوقع: '+fmt(e-pp,'USD')+' ('+Math.round((e-pp)/e*100)+'%)</span>':'')}
    f.addEventListener('input',prof);prof()});
  if(window.CATOPEN){var d=document.getElementById(window.CATOPEN);if(d&&d.showModal)d.showModal()}
  var hl=bulk.querySelector('tr.hl');if(hl){hl.hidden=false;hl.scrollIntoView({block:'center'})}
})();
(function(){var P=document.getElementById('appl'),B=document.getElementById('aplBtn');if(!P)return;
function set(o){P.hidden=!o;B&&B.classList.toggle('on',o)}
document.querySelectorAll('[data-apps]').forEach(function(b){b.addEventListener('click',function(e){e.stopPropagation();set(P.hidden)})});
document.addEventListener('click',function(e){if(!P.hidden&&!P.contains(e.target))set(false)});
document.addEventListener('keydown',function(e){if(e.key==='Escape')set(false)})})();
