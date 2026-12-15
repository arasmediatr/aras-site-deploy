/* Article editor: WordPress-like toolbar, word count, draft autosave, live SEO/GEO score. Loaded on ?p=post only. */
(function(){
var E=window.ED||{},A=window.ADM||{},pf=document.getElementById('pf'),area=document.getElementById('area'),src=document.getElementById('src'),tb=document.getElementById('tb'),ed=document.getElementById('ed');
if(!pf||!area||!tb)return;
var idIn=pf.querySelector('[name=id]');
function isHtml(){return !src.hidden}
function content(){return isHtml()?src.value:area.innerHTML}
try{document.execCommand('defaultParagraphSeparator',false,'p')}catch(e){}

/* ---------- toolbar ---------- */
var saved=null;
function keep(){var s=window.getSelection();if(s.rangeCount&&area.contains(s.anchorNode))saved=s.getRangeAt(0).cloneRange()}
function back(){area.focus();if(saved){var s=window.getSelection();s.removeAllRanges();s.addRange(saved)}}
['keyup','mouseup','input'].forEach(function(ev){area.addEventListener(ev,keep)});
function cmd(c,v,css){if(isHtml())return;back();try{document.execCommand('styleWithCSS',false,!!css)}catch(e){}document.execCommand(c,false,v==null?null:v);keep();changed()}
function insert(h){if(isHtml())return;back();document.execCommand('insertHTML',false,h);keep();changed()}
function wrapSel(tag,style){back();var s=window.getSelection();if(!s.rangeCount||s.isCollapsed)return false;var r=s.getRangeAt(0),el=document.createElement(tag);
  Object.keys(style).forEach(function(k){el.style[k]=style[k]});try{el.appendChild(r.extractContents());r.insertNode(el);s.removeAllRanges();var nr=document.createRange();nr.selectNodeContents(el);s.addRange(nr);keep();changed();return true}catch(e){return false}}
tb.addEventListener('click',function(e){var b=e.target.closest('button[data-x]');if(!b)return;var x=b.dataset.x;
  if(x==='more'){tb.classList.toggle('open');b.classList.toggle('on',tb.classList.contains('open'));try{localStorage.setItem('edmore',tb.classList.contains('open')?'1':'')}catch(e){}return}
  if(x==='full'){ed.classList.toggle('full');document.body.classList.toggle('edfull',ed.classList.contains('full'));b.classList.toggle('on');return}
  if(x==='table'){var r=parseInt(prompt('عدد الصفوف؟','3'),10)||3,c=parseInt(prompt('عدد الأعمدة؟','3'),10)||3,h='<table><thead><tr>';for(var i=0;i<c;i++)h+='<th>عنوان</th>';h+='</tr></thead><tbody>';
    for(var j=0;j<r;j++){h+='<tr>';for(var k=0;k<c;k++)h+='<td>&nbsp;</td>';h+='</tr>'}insert(h+'</tbody></table><p><br></p>');return}
  if(x==='hr'){insert('<hr><p><br></p>');return}
  if(x==='cta'){var t=prompt('نص الزر:','احجز استشارة مجانية');if(!t)return;var u=prompt('رابط الزر:','https://aras-tr.com/contact.html');if(!u)return;
    insert('<p class="cta-btn"><a href="'+u.replace(/"/g,'&quot;')+'" class="btn">'+t.replace(/</g,'&lt;')+'</a></p>');return}
  if(x==='box'){var sel=window.getSelection().toString()||'اكتب الملاحظة هنا';insert('<div class="note-box"><p>💡 '+sel.replace(/</g,'&lt;')+'</p></div><p><br></p>');return}
  if(x==='unlink'||x==='undo'||x==='redo'||x==='indent'||x==='outdent'||x==='superscript'||x==='subscript'){cmd(x);return}
  if(x==='underline'||x==='strikeThrough'){cmd(x);return}
  if(/^justify/.test(x)){cmd(x,null,true);return}
});
tb.addEventListener('mousedown',function(e){if(e.target.closest('button'))e.preventDefault()});
tb.addEventListener('change',function(e){var t=e.target,x=t.dataset.x;if(!x)return;
  if(x==='block'){cmd('formatBlock','<'+t.value+'>');return}
  if(x==='font'){if(t.value)cmd('fontName',t.value,true);else wrapSel('span',{fontFamily:'inherit'});t.value='';return}
  if(x==='size'){if(t.value&&!wrapSel('span',{fontSize:t.value+'px'}))alert('حدّد النص أولاً ثم اختر الحجم');t.value='';return}
  if(x==='foreColor'||x==='hiliteColor'){cmd(x,t.value,true);var sp=t.parentNode.querySelector('span');if(sp)sp.style[x==='foreColor'?'borderColor':'background']=t.value;return}
});
tb.addEventListener('input',function(e){var t=e.target;if(t.type==='color'){var sp=t.parentNode.querySelector('span');if(sp)sp.style[t.dataset.x==='foreColor'?'borderColor':'background']=t.value}});
try{if(localStorage.getItem('edmore')){tb.classList.add('open');tb.querySelector('[data-x=more]').classList.add('on')}}catch(e){}
/* active state of buttons + block select */
var bs=tb.querySelector('select[data-x=block]');
function state(){if(isHtml())return;['bold','italic','underline','strikeThrough','insertUnorderedList','insertOrderedList','justifyRight','justifyCenter','justifyLeft','justifyFull'].forEach(function(c){var b=tb.querySelector('[data-c="'+c+'"],[data-x="'+c+'"]');if(b)try{b.classList.toggle('on',document.queryCommandState(c))}catch(e){}});
  try{var v=String(document.queryCommandValue('formatBlock')||'p').toLowerCase().replace(/[<>]/g,'');bs.value=['h2','h3','h4','blockquote','pre'].indexOf(v)>=0?v:'p'}catch(e){}}
document.addEventListener('selectionchange',function(){if(area.contains(document.activeElement)||document.activeElement===area)state()});
area.addEventListener('keydown',function(e){if((e.ctrlKey||e.metaKey)&&!e.shiftKey){var k=e.key.toLowerCase();if(k==='u'){e.preventDefault();cmd('underline')}else if(k==='k'){e.preventDefault();var u=prompt('الرابط:','https://');if(u)cmd('createLink',u)}else if(k==='s'){e.preventDefault();autosave(true)}}});

/* ---------- word count ---------- */
var wc=document.getElementById('wc');
function count(){var t=(isHtml()?src.value.replace(/<[^>]+>/g,' '):area.innerText)||'';var n=(t.match(/[\p{L}\p{N}]+/gu)||[]).length;wc.textContent=n+' كلمة · قراءة '+Math.max(1,Math.round(n/200))+' د'}
count();

/* ---------- autosave ---------- */
var asv=document.getElementById('asv'),asv2=document.getElementById('asv2'),dirty=false,busy=false,submitting=false;
function msg(t,cls){asv.textContent=t;asv.className=cls||'muted';if(asv2)asv2.textContent=t}
function changed(){dirty=true;window.ED_CLEAN=false;count();seoSoon()}
pf.addEventListener('input',changed);pf.addEventListener('change',changed);area.addEventListener('input',changed);src.addEventListener('input',changed);
pf.addEventListener('submit',function(){submitting=true});
function form(a){var fd=new FormData(pf);fd.set('a',a);fd.set('content',content());if(A.csrf)fd.set('csrf',A.csrf);return fd}
function autosave(now){if(busy||submitting||(!dirty&&!now))return;var t=pf.querySelector('[name=title]').value.trim();if(!t&&(area.innerText||'').trim().length<20)return;
  busy=true;msg('جارٍ الحفظ التلقائي…');var was=dirty;dirty=false;
  fetch('./',{method:'POST',body:form('post_autosave'),credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){busy=false;if(!r.ok){dirty=was;msg(r.error==='empty'?'':'تعذّر الحفظ التلقائي','bad');return}
    if(r.id&&idIn.value!==String(r.id)){idIn.value=r.id;E.id=r.id;try{history.replaceState(null,'','?p=post&id='+r.id)}catch(e){}}
    if(r.mode==='draft'){window.ED_CLEAN=!dirty;msg('✓ حُفظت المسودة تلقائياً '+r.at,'ok')}else msg('✓ حُفظت نسخة تلقائية '+r.at+' (المقال المنشور لا يتغير حتى تضغط حفظ)','ok')})
  .catch(function(){busy=false;dirty=was;msg('تعذّر الحفظ التلقائي، تحقق من الاتصال','bad')})}
setInterval(autosave,20000);
document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden')autosave()});
/* restore a newer autosaved copy of a published article */
if(E.auto&&E.auto.data){var d=E.auto.data,bar=document.createElement('div');bar.className='asbar';
  bar.innerHTML='<span>'+(d.src==='mcp'?'🤖 توجد تعديلات من ChatGPT بانتظار موافقتك (':'📝 توجد نسخة محفوظة تلقائياً أحدث من المنشورة (')+String(E.auto.saved).slice(0,16)+').</span><button type="button" class="btn sm">استعادة النسخة</button><button type="button" class="btn sm l">تجاهل</button>';
  pf.parentNode.insertBefore(bar,pf);var bt=bar.querySelectorAll('button');
  bt[0].addEventListener('click',function(){['title','excerpt','cover','seo_title','seo_desc','keywords','tags','date','cat','canonical','robots','cover_alt','faq_text','schema_type'].forEach(function(k){var f=pf.querySelector('[name='+k+']');if(f&&d[k]!=null)f.value=d[k]});
    if(d.slug!=null)pf.querySelector('[name=slug]').value=d.slug;area.innerHTML=d.content||'';if(isHtml())src.value=d.content||'';bar.remove();changed();msg('تمت الاستعادة. اضغط «حفظ المقال» لتطبيقها على المنشور.','ok')});
  bt[1].addEventListener('click',function(){bar.remove()})}

/* ---------- live SEO / GEO ---------- */
var st=null,seq=0,fg=document.getElementById('lsfg'),num=document.getElementById('lsn'),sub=document.getElementById('lssub'),box=document.getElementById('lsdb'),ring=document.getElementById('lseo');
var GN={google:'جوجل',tech:'التقنية',ai:'الذكاء الاصطناعي'};
function seoSoon(){clearTimeout(st);st=setTimeout(seo,1600)}
function cls(v){return v>=80?'good':v>=50?'mid':'low'}
function seo(){var my=++seq;ring.classList.add('busy');
  fetch('./',{method:'POST',body:form('post_audit'),credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){if(my!==seq)return;ring.classList.remove('busy');if(!r.ok)return;
    num.textContent=r.score+'%';fg.setAttribute('stroke-dasharray',r.score+' 100');ring.className='lseo '+cls(r.score);
    var h='';Object.keys(r.sub||{}).forEach(function(k){h+='<div><span>'+(GN[k]||k)+'</span><i style="--v:'+r.sub[k]+'%" class="'+cls(r.sub[k])+'"></i><em>'+r.sub[k]+'%</em></div>'});
    sub.innerHTML=h+(r.issues?'<small class="bad">'+r.issues+' نقطة تحتاج تحسين</small>':'<small class="ok">ممتاز، لا توجد أخطاء</small>');box.innerHTML=r.html})
  .catch(function(){ring.classList.remove('busy')})}
seo();
})();
