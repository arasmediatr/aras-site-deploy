/* Notes & note cards: side panel, floating resizable windows (on every admin page), board (p=notes). Server: notes.php */
(function(){
var A=window.ADM||{};if(!document.querySelector('.topbar'))return;
var COLORS=[['white','أبيض'],['yellow','أصفر'],['blue','أزرق'],['green','أخضر'],['pink','وردي'],['purple','بنفسجي'],['orange','برتقالي'],['navy','كحلي']];
var SIZES={s:[240,200],m:[300,260],l:[400,340],w:[560,260],t:[300,440]};
var N={},loaded=null,arch=[],wins={},zTop=125,LS=window.localStorage;
function el(t,c,h){var e=document.createElement(t);if(c)e.className=c;if(h!=null)e.innerHTML=h;return e}
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]})}
function lsGet(k,d){try{return JSON.parse(LS.getItem(k))||d}catch(e){return d}}
function lsSet(k,v){try{LS.setItem(k,JSON.stringify(v))}catch(e){}}
function post(a,data){var fd=new FormData();fd.append('csrf',A.csrf);fd.append('a',a);fd.append('ajax','1');for(var k in data)if(data[k]!=null)fd.append(k,data[k]);
  return fetch('./',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.text()}).then(function(t){var j;try{j=JSON.parse(t)}catch(e){throw new Error('انتهت الجلسة، حدّث الصفحة')}if(!j.ok)throw new Error(j.error||'تعذر الحفظ');return j})}
function plain(html){var d=el('div');d.innerHTML=html||'';d.querySelectorAll('li,div,p,br,h2,h3,h4').forEach(function(x){x.insertAdjacentText('afterend',' ')});return d.textContent.replace(/\s+/g,' ').trim()}
function ago(s){if(!s)return'';var t=new Date(s.replace(' ','T')),m=Math.round((Date.now()-t)/60000);if(isNaN(m))return'';if(m<1)return'الآن';if(m<60)return'منذ '+m+' د';var h=Math.round(m/60);if(h<24)return'منذ '+h+' س';var d=Math.round(h/24);return d<30?'منذ '+d+' يوم':s.slice(0,10)}
function load(){if(!loaded)loaded=post('note_list',{}).then(function(r){r.notes.forEach(function(n){N[n.id]=n});return N}).catch(function(e){loaded=null;throw e});return loaded}
function list(){return Object.keys(N).map(function(k){return N[k]}).filter(function(n){return !n.archived})}
function changed(n,from){if(n){if(n.archived)delete N[n.id];else N[n.id]=n}fillCats();
  renderPanel();if(board)renderBoard();Object.keys(wins).forEach(function(k){var w=wins[k];if(w!==from&&w.id&&N[w.id])w.sync(N[w.id])})}

/* ---------- side panel ---------- */
var panel=null;
function buildPanel(){panel=el('aside','npanel');panel.setAttribute('aria-label','الملاحظات');
  panel.innerHTML='<div class="nph2"><b>📝 الملاحظات</b><a href="?p=notes">فتح اللوحة ←</a><button type="button" class="x" aria-label="إغلاق">×</button></div><div class="npsr"><input type="search" placeholder="بحث…" aria-label="بحث في الملاحظات"><button type="button" class="btn sm">+ جديدة</button></div><div class="nplist"><p class="empty">جارٍ التحميل…</p></div><div class="npfoot">اختصارات: <kbd>Alt</kbd>+<kbd>N</kbd> فتح القائمة · <kbd>Alt</kbd>+<kbd>Shift</kbd>+<kbd>N</kbd> ملاحظة جديدة · <kbd>- </kbd> نقاط · <kbd>1. </kbd> ترقيم · <kbd>[] </kbd> قائمة مهام</div>';
  document.body.appendChild(panel);
  panel.querySelector('.x').onclick=togglePanel;panel.querySelector('.npsr .btn').onclick=function(){openWin(null)};
  panel.querySelector('input').oninput=renderPanel;}
function togglePanel(force){if(!panel)buildPanel();var on=typeof force==='boolean'?force:!document.body.classList.contains('npon');document.body.classList.toggle('npon',on);
  if(on){load().then(renderPanel).catch(function(e){panel.querySelector('.nplist').innerHTML='<p class="empty">'+esc(e.message)+'</p>'});setTimeout(function(){panel.querySelector('input').focus()},200)}}
function renderPanel(){if(!panel||!loaded)return;var q=panel.querySelector('input').value.trim().toLowerCase(),box=panel.querySelector('.nplist');
  var L=list().filter(function(n){return !q||(n.title+' '+plain(n.body)+' '+n.cat).toLowerCase().indexOf(q)>=0}).sort(function(a,b){return b.pinned-a.pinned||(b.updated>a.updated?1:-1)});
  box.innerHTML=L.length?'':'<p class="empty">'+(q?'لا نتائج.':'لا توجد ملاحظات بعد. اضغط «+ جديدة».')+'</p>';
  L.forEach(function(n){var b=el('button','npi nc-'+n.color);b.type='button';b.innerHTML='<b>'+(n.pinned?'📌 ':'')+esc(n.title)+'</b><span>'+esc(plain(n.body).slice(0,160))+'</span><small>'+(n.cat?esc(n.cat)+' · ':'')+(n.shared?'👥 مشتركة · ':'')+ago(n.updated)+'</small>';b.onclick=function(){openWin(n.id)};box.appendChild(b)})}

/* ---------- editor helpers ---------- */
function blockOf(node,root){while(node&&node!==root){if(node.nodeType===1&&/^(DIV|P|LI|H2|H3|H4|BLOCKQUOTE)$/.test(node.nodeName))return node;node=node.parentNode}return null}
function closestIn(node,sel,root){while(node&&node!==root){if(node.nodeType===1&&node.matches(sel))return node;node=node.parentNode}return null}
function toggleCheck(ed){var s=getSelection();if(!s.rangeCount)return;var ul=closestIn(s.anchorNode,'ul',ed);
  if(ul){if(ul.classList.contains('chk'))ul.classList.remove('chk');else ul.classList.add('chk');return}
  document.execCommand('insertUnorderedList');ul=closestIn(getSelection().anchorNode,'ul',ed);if(ul)ul.classList.add('chk')}
function chkClick(e,root,cb){var li=e.target.closest&&e.target.closest('ul.chk>li');if(!li||!root.contains(li))return false;var r=li.getBoundingClientRect(),rtl=getComputedStyle(li).direction==='rtl',x=rtl?r.right-e.clientX:e.clientX-r.left;
  if(x<0||x>28)return false;e.preventDefault();e.stopPropagation();if(li.getAttribute('data-c')==='1')li.removeAttribute('data-c');else li.setAttribute('data-c','1');cb&&cb();return true}

/* ---------- floating windows ---------- */
var dock=null;
function renderDock(){if(!dock){dock=el('div','ndock');document.body.appendChild(dock)}dock.innerHTML='';Object.keys(wins).forEach(function(k){var w=wins[k];if(!w.min)return;var b=el('button');b.type='button';b.textContent=w.title.value||'ملاحظة';b.title='استعادة';b.onclick=function(){w.setMin(false)};dock.appendChild(b)})}
function saveOpen(){lsSet('nwopen',Object.keys(wins).map(function(k){return wins[k]}).filter(function(w){return w.id}).map(function(w){return{id:w.id,min:w.min?1:0}}))}
function geo(id,g){var all=lsGet('nwgeo',{});if(g===undefined)return all[id];all[id]=g;lsSet('nwgeo',all)}
var seq=0;
function openWin(id,opt){opt=opt||{};if(!loaded)return load().then(function(){openWin(id,opt)}).catch(function(e){alertMsg(e.message)});
  if(id&&!N[id])return;if(id&&wins[id]){wins[id].setMin(false);wins[id].focus(true);return wins[id]}
  togglePanel(false);
  var n=id?N[id]:{id:0,title:'',body:'',color:'yellow',cat:'',shared:0,pinned:0,mine:true},key=id||('new'+(++seq));
  var w={id:n.id,min:false,key:key},box=el('section','nwin nc-'+n.color);box.setAttribute('role','dialog');box.setAttribute('aria-label','ملاحظة');
  box.innerHTML='<div class="nwh"><input class="nti" placeholder="عنوان الملاحظة" maxlength="200"><button type="button" data-w="pin" title="تثبيت">📌</button><button type="button" data-w="more" title="خيارات">⋯</button><button type="button" data-w="min" title="تصغير">–</button><button type="button" data-w="max" title="تكبير">▢</button><button type="button" data-w="close" title="إغلاق">×</button></div>'
   +'<div class="ntb" role="toolbar" aria-label="تنسيق">'
   +'<button type="button" data-c="bold" title="عريض (Ctrl+B)"><b>B</b></button><button type="button" data-c="italic" title="مائل (Ctrl+I)"><i style="font-family:serif">I</i></button><button type="button" data-c="underline" title="تسطير (Ctrl+U)"><u>U</u></button><button type="button" data-c="strikeThrough" title="يتوسطه خط"><s>S</s></button><i></i>'
   +'<button type="button" data-c="h" title="عنوان فرعي">H</button><button type="button" data-c="insertUnorderedList" title="نقاط"><svg viewBox="0 0 24 24"><path d="M10 6h10M10 12h10M10 18h10"/><circle cx="5" cy="6" r="1.3"/><circle cx="5" cy="12" r="1.3"/><circle cx="5" cy="18" r="1.3"/></svg></button><button type="button" data-c="insertOrderedList" title="ترقيم"><svg viewBox="0 0 24 24"><path d="M10 6h10M10 12h10M10 18h10M4 4.5l1.5-1V9M3.6 13.2c.4-.8 2.4-1 2.4.4 0 1-2.4 2-2.4 3.4h2.6"/></svg></button><button type="button" data-c="chk" title="قائمة مهام ☑"><svg viewBox="0 0 24 24"><path d="M3 5h5v5H3zM4.5 7.5l1 1 2-2M3 14h5v5H3zM11 7.5h10M11 16.5h10"/></svg></button><button type="button" data-c="quote" title="اقتباس"><svg viewBox="0 0 24 24"><path d="M4 6v12M9 8h11M9 12h11M9 16h7"/></svg></button><i></i>'
   +'<button type="button" data-c="mark" title="تظليل"><svg viewBox="0 0 24 24"><path d="M5 19h14" stroke="#E8B500" stroke-width="3.2"/><path d="M8 15l7-9 3 2.5-7 9H8z"/></svg></button><span class="tcol"><button type="button" data-c="color" title="لون الخط"><span style="border-bottom:3px solid #E5484D;line-height:1">A</span></button></span><button type="button" data-c="hr" title="خط فاصل">—</button><button type="button" data-c="removeFormat" title="مسح التنسيق"><svg viewBox="0 0 24 24"><path d="M6 5h12M12 5l-3 14M4 20L20 4"/></svg></button><i></i>'
   +'<button type="button" data-c="undo" title="تراجع (Ctrl+Z)">↶</button><button type="button" data-c="redo" title="إعادة">↷</button></div>'
   +'<div class="ned nrt" contenteditable="true" data-ph="اكتب ملاحظتك… ابدأ السطر بـ «- » للنقاط أو «1. » للترقيم أو «[] » لقائمة مهام" spellcheck="true"></div>'
   +'<div class="nwf"><input class="ncatin" list="ncatlist" placeholder="التصنيف" maxlength="40" aria-label="التصنيف"><span class="dots"></span><label class="shr" title="تظهر لكل أعضاء الفريق ويمكنهم تعديلها"><input type="checkbox" class="nshr"> 👥 مشتركة مع الفريق</label><span class="nst"></span></div>';
  document.body.appendChild(box);
  var ti=box.querySelector('.nti'),ed=box.querySelector('.ned'),cat=box.querySelector('.ncatin'),shr=box.querySelector('.nshr'),st=box.querySelector('.nst'),dots=box.querySelector('.dots'),pinB=box.querySelector('[data-w=pin]');
  w.box=box;w.title=ti;w.ed=ed;w.color=n.color;
  ti.value=n.title;ed.innerHTML=n.body;cat.value=n.cat;shr.checked=!!+n.shared;
  if(n.id&&!n.mine){shr.disabled=true;shr.parentNode.title='يغيّرها صاحب الملاحظة ('+(n.owner||'')+')'}
  COLORS.forEach(function(c){var d=el('button','ndot nc-'+c[0]+(c[0]===n.color?' on':''));d.type='button';d.title=c[1];d.dataset.col=c[0];dots.appendChild(d)});
  function paintPin(){pinB.style.opacity=w.id&&N[w.id]&&N[w.id].pinned?1:.4}paintPin();
  function setColor(c){box.className=box.className.replace(/nc-\w+/,'nc-'+c);w.color=c;dots.querySelectorAll('.ndot').forEach(function(d){d.classList.toggle('on',d.dataset.col===c)})}
  /* geometry */
  var g=(n.id&&geo(n.id))||opt.geo,vw=innerWidth,vh=innerHeight,cnt=Object.keys(wins).length;
  if(!g)g={w:Math.min(490,vw-24),h:Math.min(460,vh-40),x:Math.max(12,Math.round(vw*.30)-220+cnt*28),y:Math.max(12,90+cnt*28)};
  function place(){var W=Math.min(g.w,innerWidth-8),H=Math.min(g.h,innerHeight-8);box.style.width=W+'px';box.style.height=H+'px';box.style.left=Math.max(4,Math.min(g.x,innerWidth-W-4))+'px';box.style.top=Math.max(4,Math.min(g.y,innerHeight-H-4))+'px'}
  place();
  function keepGeo(){if(box.classList.contains('max')||innerWidth<=700)return;var r=box.getBoundingClientRect();g={x:Math.round(r.left),y:Math.round(r.top),w:Math.round(r.width),h:Math.round(r.height)};if(w.id)geo(w.id,g)}
  var gt;if(window.ResizeObserver)new ResizeObserver(function(){clearTimeout(gt);gt=setTimeout(keepGeo,400)}).observe(box);
  /* drag */
  var hd=box.querySelector('.nwh');
  hd.addEventListener('pointerdown',function(e){if(e.target.closest('input,button')||innerWidth<=700||box.classList.contains('max'))return;w.focus();var r=box.getBoundingClientRect(),dx=e.clientX-r.left,dy=e.clientY-r.top;hd.setPointerCapture(e.pointerId);
    function mv(ev){box.style.left=Math.max(-r.width+80,Math.min(innerWidth-80,ev.clientX-dx))+'px';box.style.top=Math.max(0,Math.min(innerHeight-40,ev.clientY-dy))+'px'}
    function up(){hd.removeEventListener('pointermove',mv);hd.removeEventListener('pointerup',up);keepGeo()}hd.addEventListener('pointermove',mv);hd.addEventListener('pointerup',up)});
  hd.addEventListener('dblclick',function(e){if(!e.target.closest('input,button'))box.classList.toggle('max')});
  w.focus=function(ed2){wins&&Object.keys(wins).forEach(function(k){wins[k].box.classList.remove('top')});box.style.zIndex=++zTop;box.classList.add('top');if(ed2===true)setTimeout(function(){(ti.value?ed:ti).focus()},30)};
  box.addEventListener('pointerdown',function(){w.focus()},true);
  w.setMin=function(m){w.min=m;box.classList.toggle('min',m);renderDock();saveOpen();if(!m)w.focus()};
  /* save */
  var timer=null,busy=false,again=false;
  function status(t,err){st.textContent=t;st.classList.toggle('err',!!err)}
  function payload(){return{id:w.id||'',title:ti.value,body:ed.innerHTML,color:w.color,cat:cat.value,shared:shr.checked?1:0}}
  function save(){clearTimeout(timer);timer=null;if(busy){again=true;return}busy=true;status('جارٍ الحفظ…');
    var first=!w.id;post('note_save',payload()).then(function(r){var nn=r.note;if(first){delete wins[w.key];w.id=nn.id;w.key=nn.id;wins[nn.id]=w;keepGeo();saveOpen()}N[nn.id]=nn;w.mine=nn.mine;status('تم الحفظ ✓ '+new Date().toTimeString().slice(0,5));changed(nn,w);paintPin()})
      .catch(function(e){status('⚠ '+e.message,true)}).finally(function(){busy=false;if(again){again=false;save()}})}
  function soon(){status('…');clearTimeout(timer);timer=setTimeout(save,700)}
  w.flush=function(beacon){if(!timer)return;clearTimeout(timer);timer=null;if(beacon&&navigator.sendBeacon&&w.id){var fd=new FormData(),p=payload();fd.append('csrf',A.csrf);fd.append('a','note_save');fd.append('ajax','1');for(var k in p)fd.append(k,p[k]);navigator.sendBeacon('./',fd)}else save()};
  w.sync=function(nn){if(document.activeElement&&box.contains(document.activeElement))return;if(ti.value!==nn.title)ti.value=nn.title;if(ed.innerHTML!==nn.body)ed.innerHTML=nn.body;cat.value=nn.cat;shr.checked=!!+nn.shared;if(nn.color!==w.color)setColor(nn.color);paintPin()};
  ti.addEventListener('input',function(){soon();renderDock()});cat.addEventListener('input',soon);shr.addEventListener('change',save);
  ti.addEventListener('keydown',function(e){if(e.key==='Enter'){e.preventDefault();ed.focus()}});
  ed.addEventListener('input',function(e){
    if(e.inputType==='insertText'&&e.data===' '){var s=getSelection(),nd=s.anchorNode;if(nd&&nd.nodeType===3){var t=nd.textContent.slice(0,s.anchorOffset).replace(/ /g,' '),b=blockOf(nd,ed),first=b?b.firstChild===nd||(b.textContent.replace(/ /g,' ').indexOf(t)===0):!nd.previousSibling||nd.previousSibling.nodeName==='BR';
      var cmd=t==='- '||t==='* '||t==='• '?'insertUnorderedList':t==='1. '||t==='1- '?'insertOrderedList':t==='[] '||t==='[ ] '?'chk':null;
      if(cmd&&first&&!closestIn(nd,'li',ed)){nd.deleteData(0,t.length);var r=document.createRange();if(!nd.length){var br=el('br');nd.parentNode.replaceChild(br,nd);r.setStartBefore(br)}else r.setStart(nd,0);r.collapse(true);s.removeAllRanges();s.addRange(r);if(cmd==='chk')toggleCheck(ed);else document.execCommand(cmd)}}}
    soon()});
  ed.addEventListener('paste',function(e){var t=(e.clipboardData||window.clipboardData).getData('text/plain');if(t==null)return;e.preventDefault();document.execCommand('insertText',false,t)});
  ed.addEventListener('click',function(e){if(chkClick(e,ed,soon))return;var a=e.target.closest('a');if(a&&(e.ctrlKey||e.metaKey))window.open(a.href,'_blank','noopener')});
  ed.addEventListener('keydown',function(e){if((e.ctrlKey||e.metaKey)&&e.key==='s'){e.preventDefault();save()}if(e.key==='Escape')ed.blur();
    if(e.key==='Enter'&&!e.shiftKey){var s=getSelection(),hb=closestIn(s.anchorNode,'h2,h3,h4',ed);if(hb&&s.isCollapsed){var r=document.createRange();r.selectNodeContents(hb);r.setStart(s.anchorNode,s.anchorOffset);if(!r.toString().trim()){e.preventDefault();var d=el('div');d.appendChild(el('br'));hb.after(d);var r2=document.createRange();r2.setStart(d,0);r2.collapse(true);s.removeAllRanges();s.addRange(r2);soon()}}}});
  /* toolbar */
  var tb=box.querySelector('.ntb');
  function refresh(){if(!box.contains(getSelection().anchorNode))return;tb.querySelectorAll('[data-c]').forEach(function(b){var c=b.dataset.c,on=false;try{if(/^(bold|italic|underline|strikeThrough|insertUnorderedList|insertOrderedList)$/.test(c))on=document.queryCommandState(c)}catch(x){}
    if(c==='chk'){on=!!closestIn(getSelection().anchorNode,'ul.chk',ed)}if(c==='insertUnorderedList'&&closestIn(getSelection().anchorNode,'ul.chk',ed))on=false;b.classList.toggle('on',on)})}
  document.addEventListener('selectionchange',refresh);
  tb.addEventListener('mousedown',function(e){if(e.target.closest('button'))e.preventDefault()});
  tb.addEventListener('click',function(e){var b=e.target.closest('button');if(!b)return;var c=b.dataset.c;if(!c&&b.dataset.fc==null)return;
    if(!box.contains(getSelection().anchorNode))ed.focus();
    try{document.execCommand('styleWithCSS',false,c==='mark'||c==='color'||b.dataset.fc!=null)}catch(x){}
    if(b.dataset.fc!=null){document.execCommand('foreColor',false,b.dataset.fc);b.closest('.tpop').remove();soon();return}
    if(c==='chk')toggleCheck(ed);
    else if(c==='h'){var bl=blockOf(getSelection().anchorNode,ed);document.execCommand('formatBlock',false,bl&&/^H/.test(bl.nodeName)?'div':'h3')}
    else if(c==='quote'){var bq=closestIn(getSelection().anchorNode,'blockquote',ed);document.execCommand('formatBlock',false,bq?'div':'blockquote')}
    else if(c==='mark'){var cur='';try{cur=document.queryCommandValue('hiliteColor')||document.queryCommandValue('backColor')}catch(x){}document.execCommand('hiliteColor',false,/255,\s*227,\s*110|ffe36e/i.test(cur)?'transparent':'#FFE36E')}
    else if(c==='color'){var old=tb.querySelector('.tpop');if(old){old.remove();return}var pp=el('span','tpop');['#E5484D','#1D5FB8','#19A974','#C9762B','#7B61C9','#050742'].forEach(function(col){var x=el('button');x.type='button';x.style.background=col;x.dataset.fc=col;x.title=col;pp.appendChild(x)});b.parentNode.appendChild(pp);return}
    else if(c==='hr')document.execCommand('insertHorizontalRule');
    else document.execCommand(c);
    refresh();soon()});
  /* header buttons */
  hd.addEventListener('click',function(e){var b=e.target.closest('[data-w]');if(!b)return;var k=b.dataset.w;
    if(k==='close')w.close();else if(k==='min')w.setMin(true);else if(k==='max')box.classList.toggle('max');
    else if(k==='pin'){if(!w.id){save();return}post('note_pin',{id:w.id}).then(function(r){N[w.id]=r.note;changed(r.note);paintPin()}).catch(function(x){status('⚠ '+x.message,true)})}
    else if(k==='more')showMenu(b,w.id?N[w.id]:null,box,w)});
  dots.addEventListener('click',function(e){var d=e.target.closest('.ndot');if(!d)return;setColor(d.dataset.col);save()});
  w.close=function(){w.flush();box.remove();delete wins[w.key];renderDock();saveOpen()};
  wins[key]=w;w.focus(!opt.noFocus);if(opt.min)w.setMin(true);saveOpen();
  return w}
function alertMsg(t){var f=el('div','flash');f.textContent=t;document.body.appendChild(f);setTimeout(function(){f.remove()},4000)}

/* ---------- shared menu (card + window) ---------- */
function showMenu(anchor,n,host,w){var old=document.querySelector('.nmenu');if(old){old.remove();if(old._a===anchor)return}
  var m=el('div','nmenu');m._a=anchor;
  if(n){m.innerHTML=(host.classList.contains('ncard')?'<small>حجم البطاقة</small><div class="mrow"><button type="button" class="sz" data-s="s">صغير</button><button type="button" class="sz" data-s="m">متوسط</button><button type="button" class="sz" data-s="l">كبير</button><button type="button" class="sz" data-s="w">عريض</button><button type="button" class="sz" data-s="t">طويل</button></div>':'')
   +(!w?'<small>اللون</small><div class="mrow">'+COLORS.map(function(c){return'<button type="button" class="ndot nc-'+c[0]+(c[0]===n.color?' on':'')+'" data-col="'+c[0]+'" title="'+c[1]+'"></button>'}).join('')+'</div>':'')
   +(!w?'<button type="button" class="mi" data-m="open">↗ فتح في نافذة منبثقة</button>':'<button type="button" class="mi" data-m="board">🗂 عرض في لوحة الملاحظات</button>')
   +'<button type="button" class="mi" data-m="pin">'+(n.pinned?'إلغاء التثبيت':'📌 تثبيت في الأعلى')+'</button><button type="button" class="mi" data-m="dup">⧉ نسخ الملاحظة</button><button type="button" class="mi" data-m="copy">📋 نسخ النص</button><button type="button" class="mi" data-m="arch">'+(n.archived?'↩ استعادة من الأرشيف':'🗄 أرشفة')+'</button>'
   +(n.mine?'<button type="button" class="mi r" data-m="del">🗑 حذف نهائي</button>':'<small>صاحبها: '+esc(n.owner)+(n.by&&n.by!==n.owner?' · آخر تعديل: '+esc(n.by):'')+'</small>')}
  else m.innerHTML='<small>اكتب شيئاً لحفظ الملاحظة أولاً.</small>';
  document.body.appendChild(m);var ar=anchor.getBoundingClientRect(),mw=m.offsetWidth,mh=m.offsetHeight;m.style.left=Math.max(8,Math.min(innerWidth-mw-8,ar.right-mw))+'px';m.style.top=(ar.bottom+6+mh>innerHeight?Math.max(8,ar.top-mh-6):ar.bottom+6)+'px';
  var off=function(e){if(!m.contains(e.target)&&e.target!==anchor){m.remove();document.removeEventListener('pointerdown',off,true)}};document.addEventListener('pointerdown',off,true);
  m.addEventListener('click',function(e){var b=e.target.closest('button');if(!b||!n)return;var id=n.id;m.remove();
    if(b.dataset.s){var s=SIZES[b.dataset.s];host.style.width=s[0]+'px';host.style.height=s[1]+'px';sizeSave(id,s[0],s[1]);return}
    if(b.dataset.col){act('note_color',{id:id,color:b.dataset.col});return}
    var k=b.dataset.m;
    if(k==='open')openWin(id);else if(k==='board')location.href='?p=notes#n'+id;
    else if(k==='pin')act('note_pin',{id:id});
    else if(k==='dup')act('note_dup',{id:id},function(r){openWin(r.note.id)});
    else if(k==='copy'){var t=plain(n.body);(navigator.clipboard?navigator.clipboard.writeText((n.title?n.title+'\n':'')+t):Promise.reject()).then(function(){alertMsg('تم نسخ النص')}).catch(function(){})}
    else if(k==='arch')act('note_arch',{id:id},function(r){if(wins[id])wins[id].close();if(r.note.archived)alertMsg('تمت أرشفة الملاحظة')});
    else if(k==='del'){if(!confirm('حذف الملاحظة نهائياً؟ لا يمكن التراجع.'))return;post('note_del',{id:id}).then(function(){delete N[id];arch=arch.filter(function(x){return x.id!==id});if(wins[id]){wins[id].flush=function(){};wins[id].close()}changed(null)}).catch(function(x){alertMsg(x.message)})}})}
function act(a,data,cb){post(a,data).then(function(r){var n=r.note;if(n){if(n.archived){delete N[n.id];arch=arch.filter(function(x){return x.id!==n.id});arch.unshift(n)}else{N[n.id]=n;arch=arch.filter(function(x){return x.id!==n.id})}}changed(n);cb&&cb(r)}).catch(function(x){alertMsg(x.message)})}
var szT={};function sizeSave(id,w,h){var n=N[id]||arch.find(function(x){return x.id===id});if(n){n.w=w;n.h=h}clearTimeout(szT[id]);szT[id]=setTimeout(function(){post('note_size',{id:id,w:w,h:h}).catch(function(){})},500)}

/* ---------- board (p=notes) ---------- */
var board=document.getElementById('nboard'),view='all',catF='',q='';
function renderBoard(){if(!board||!loaded)return;
  var src=view==='arch'?arch:list(),qq=q.toLowerCase();
  var cats={};src.forEach(function(n){if(n.cat)cats[n.cat]=(cats[n.cat]||0)+1});
  var cb=document.getElementById('ncats');cb.innerHTML='';var ks=Object.keys(cats).sort();if(catF&&!cats[catF])catF='';
  if(ks.length){var all=el('button',catF?'':'on','كل التصنيفات');all.type='button';all.onclick=function(){catF='';renderBoard()};cb.appendChild(all);
    ks.forEach(function(k){var b=el('button',catF===k?'on':'',esc(k)+'<i>'+cats[k]+'</i>');b.type='button';b.onclick=function(){catF=catF===k?'':k;renderBoard()};cb.appendChild(b)})}
  var dl=document.getElementById('ncatlist');if(dl)dl.innerHTML=ks.map(function(k){return'<option value="'+esc(k)+'">'}).join('');
  var L=src.filter(function(n){if(view==='pin'&&!n.pinned)return false;if(view==='mine'&&!n.mine)return false;if(view==='shared'&&!+n.shared)return false;if(catF&&n.cat!==catF)return false;return!qq||(n.title+' '+plain(n.body)+' '+n.cat).toLowerCase().indexOf(qq)>=0});
  if(view!=='arch')L.sort(function(a,b){return b.pinned-a.pinned||a.sort-b.sort||(b.updated>a.updated?1:-1)});
  board.innerHTML='';
  if(!L.length){board.innerHTML='<p class="empty">'+(view==='arch'?'الأرشيف فارغ.':q||catF?'لا توجد ملاحظات مطابقة.':'لا توجد ملاحظات بعد. اضغط «+ ملاحظة جديدة» لتبدأ.')+'</p>';return}
  var pins=L.some(function(n){return n.pinned})&&view==='all',sec=null;
  L.forEach(function(n){if(pins){var s=n.pinned?'📌 المثبتة':'الملاحظات';if(s!==sec){sec=s;board.appendChild(el('div','nsec',s))}}board.appendChild(card(n))});
  if(location.hash.indexOf('#n')===0){var t=document.getElementById(location.hash.slice(1));if(t){t.scrollIntoView({block:'center'});t.animate&&t.animate([{transform:'scale(1.04)'},{transform:'none'}],{duration:600})}history.replaceState(null,'',location.pathname+location.search)}}
var ptr=false;document.addEventListener('pointerdown',function(){ptr=true},true);document.addEventListener('pointerup',function(){setTimeout(function(){ptr=false},50)},true);
var ro=window.ResizeObserver?new ResizeObserver(function(es){es.forEach(function(e){var c=e.target,n=c._n;if(!n||!ptr||innerWidth<=700)return;var r=c.getBoundingClientRect(),w=Math.round(r.width),h=Math.round(r.height);if(Math.abs(w-n.w)>3||Math.abs(h-n.h)>3)sizeSave(n.id,w,h)})}):null;
function card(n){var c=el('article','ncard nc-'+n.color);c.id='n'+n.id;c._n=n;c.style.width=(n.w||280)+'px';c.style.height=(n.h||240)+'px';
  c.innerHTML='<div class="nch" title="اسحب لإعادة الترتيب">'+(n.pinned?'<span class="npin">📌</span>':'')+'<h3>'+esc(n.title)+'</h3></div><div class="ncb nrt">'+n.body+'</div><div class="ncf">'+(n.cat?'<span class="ncat">'+esc(n.cat)+'</span>':'')+(+n.shared?'<span title="مشتركة مع الفريق">👥 '+(n.mine?'مشتركة':esc(n.owner))+'</span>':'')+'<time title="'+esc(n.updated)+'">'+ago(n.updated)+'</time></div>'
   +'<div class="nact"><button type="button" data-k="open" title="فتح في نافذة منبثقة">↗</button><button type="button" data-k="pin" title="'+(n.pinned?'إلغاء التثبيت':'تثبيت')+'">📌</button><button type="button" data-k="more" title="المزيد">⋯</button></div>';
  c.querySelector('.ncb').addEventListener('click',function(e){if(chkClick(e,this,function(){var b=c.querySelector('.ncb').innerHTML;post('note_save',{id:n.id,title:n.title,body:b,color:n.color,cat:n.cat,shared:n.shared}).then(function(r){N[n.id]=r.note;n.body=r.note.body;Object.keys(wins).forEach(function(k){if(wins[k].id===n.id)wins[k].sync(r.note)});renderPanel()}).catch(function(x){alertMsg(x.message)})}))return;if(e.target.closest('a'))return;openWin(n.id)});
  c.querySelector('h3').addEventListener('click',function(){openWin(n.id)});
  c.querySelector('.nact').addEventListener('click',function(e){var b=e.target.closest('button');if(!b)return;var k=b.dataset.k;if(k==='open')openWin(n.id);else if(k==='pin')act('note_pin',{id:n.id});else showMenu(b,n,c)});
  /* drag to reorder (from the header) */
  var hd=c.querySelector('.nch');hd.addEventListener('pointerdown',function(){if(view!=='arch')c.draggable=true});
  c.addEventListener('dragstart',function(e){dragEl=c;c.classList.add('drag');e.dataTransfer.effectAllowed='move';try{e.dataTransfer.setData('text/plain',n.id)}catch(x){}});
  c.addEventListener('dragend',function(){c.draggable=false;c.classList.remove('drag');board.querySelectorAll('.over').forEach(function(x){x.classList.remove('over')});if(dragEl){dragEl=null;saveOrder()}});
  c.addEventListener('dragover',function(e){if(!dragEl||dragEl===c||dragEl._n.pinned!==n.pinned)return;e.preventDefault();var r=c.getBoundingClientRect(),before=(getComputedStyle(board).direction==='rtl')?e.clientX>r.left+r.width/2:e.clientX<r.left+r.width/2;board.insertBefore(dragEl,before?c:c.nextSibling)});
  if(ro)ro.observe(c);return c}
var dragEl=null;
function saveOrder(){var ids=[].map.call(board.querySelectorAll('.ncard'),function(c){return c._n.id});ids.forEach(function(id,i){if(N[id])N[id].sort=i});post('note_order',{ids:ids.join(',')}).catch(function(x){alertMsg(x.message)})}
if(board){
  var dl=el('datalist');dl.id='ncatlist';document.body.appendChild(dl);
  load().then(renderBoard).catch(function(e){board.innerHTML='<p class="empty">'+esc(e.message)+'</p>'});
  document.getElementById('nq').addEventListener('input',function(){q=this.value.trim();renderBoard()});
  document.getElementById('ntabs').addEventListener('click',function(e){var b=e.target.closest('button');if(!b)return;view=b.dataset.v;this.querySelectorAll('button').forEach(function(x){x.classList.toggle('on',x===b)});
    if(view==='arch'){board.innerHTML='<p class="empty">جارٍ التحميل…</p>';post('note_list',{arch:1}).then(function(r){arch=r.notes;renderBoard()}).catch(function(x){board.innerHTML='<p class="empty">'+esc(x.message)+'</p>'})}else renderBoard()});
  document.querySelector('.nsz').addEventListener('click',function(e){var b=e.target.closest('[data-all]');if(!b)return;var s=SIZES[b.dataset.all];board.querySelectorAll('.ncard').forEach(function(c){c.style.width=s[0]+'px';c.style.height=s[1]+'px';sizeSave(c._n.id,s[0],s[1])})});
} else if(!document.getElementById('ncatlist')){var dl2=el('datalist');dl2.id='ncatlist';document.body.appendChild(dl2)}
function fillCats(){var dl=document.getElementById('ncatlist');if(!dl||board)return;var s={};list().forEach(function(n){if(n.cat)s[n.cat]=1});dl.innerHTML=Object.keys(s).map(function(k){return'<option value="'+esc(k)+'">'}).join('')}

/* ---------- global wiring ---------- */
document.addEventListener('click',function(e){var t=e.target.closest('[data-npanel]');if(t){e.preventDefault();togglePanel()}var nn=e.target.closest('[data-nnew]');if(nn){e.preventDefault();openWin(null)}});
document.addEventListener('keydown',function(e){if(e.altKey&&(e.code==='KeyN'||e.key==='n'||e.key==='N')){e.preventDefault();if(e.shiftKey)openWin(null);else togglePanel()}
  if(e.key==='Escape'&&document.body.classList.contains('npon'))togglePanel(false)});
window.addEventListener('pagehide',function(){Object.keys(wins).forEach(function(k){wins[k].flush(true)})});
window.addEventListener('resize',function(){Object.keys(wins).forEach(function(k){var b=wins[k].box,r=b.getBoundingClientRect();if(r.left>innerWidth-60)b.style.left=Math.max(4,innerWidth-r.width-4)+'px';if(r.top>innerHeight-40)b.style.top=Math.max(4,innerHeight-r.height-4)+'px'})});
/* reopen windows that were open on the previous page */
var reopen=lsGet('nwopen',[]);if(reopen.length)load().then(function(){fillCats();reopen.forEach(function(o){if(N[o.id])openWin(o.id,{noFocus:true,min:!!o.min})})}).catch(function(){});
})();
