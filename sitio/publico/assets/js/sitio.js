// Generado desde sitio/borrador/v2.html por construir-sitio.py
// world switch
function switchWorld(w){
  document.querySelectorAll('.world').forEach(el=>el.classList.remove('active'));
  document.getElementById('world-'+w).classList.add('active');
  document.querySelectorAll('.worldswitch button, .mm-switch button').forEach(b=>b.classList.toggle('on', b.dataset.world===w));
  window.scrollTo({top:0,behavior:'smooth'});
  closeMenu();
}
document.querySelectorAll('.worldswitch button, .mm-switch button').forEach(b=>{
  b.addEventListener('click',()=>switchWorld(b.dataset.world));
});

// nav shadow
const nav=document.getElementById('nav');
addEventListener('scroll',()=>nav.classList.toggle('scrolled',scrollY>10));

// mobile menu
const mm=document.getElementById('mobileMenu'), ov=document.getElementById('mmOverlay');
function openMenu(){mm.classList.add('open');ov.classList.add('open')}
function closeMenu(){mm.classList.remove('open');ov.classList.remove('open')}
document.getElementById('burger').onclick=openMenu;
document.getElementById('mmClose').onclick=closeMenu;
ov.onclick=closeMenu;
document.querySelectorAll('.mm-link').forEach(a=>a.addEventListener('click',closeMenu));

// reviews carousel: infinito
const track=document.getElementById('revTrack');
(function(){
  if(!track) return;
  const orig=[...track.querySelectorAll('.review')]; const n=orig.length; if(!n) return;
  orig.forEach(c=>{const a=c.cloneNode(true);a.setAttribute('aria-hidden','true');track.appendChild(a);});
  orig.slice().reverse().forEach(c=>{const b=c.cloneNode(true);b.setAttribute('aria-hidden','true');track.insertBefore(b,track.firstChild);});
  const cards=[...track.querySelectorAll('.review')];
  const pos=k=>cards[k].offsetLeft-cards[0].offsetLeft;
  let idx=n, moving=false;
  const jumpTo=k=>{idx=k;track.style.scrollBehavior='auto';track.scrollLeft=pos(k);void track.offsetWidth;track.style.scrollBehavior='';};
  const settle=()=>{moving=false;
    let best=0,dist=1e9;cards.forEach((c,k)=>{const d=Math.abs(pos(k)-track.scrollLeft);if(d<dist){dist=d;best=k;}});idx=best;
    if(idx<n) jumpTo(idx+n); else if(idx>=2*n) jumpTo(idx-n);};
  const go=d=>{if(moving) settle(); moving=true; idx+=d; track.scrollTo({left:pos(idx),behavior:'smooth'});};
  jumpTo(n); addEventListener('load',()=>jumpTo(idx)); addEventListener('resize',()=>jumpTo(idx));
  let t; track.addEventListener('scroll',()=>{clearTimeout(t);t=setTimeout(settle,180);});
  document.getElementById('revNext').onclick=()=>go(1);
  document.getElementById('revPrev').onclick=()=>go(-1);
  let timer=setInterval(()=>go(1),5000);
  const stop=()=>clearInterval(timer), start=()=>{stop();timer=setInterval(()=>go(1),5000);};
  const area=track.closest('.reviews-wrap')||track; area.addEventListener('mouseenter',stop); area.addEventListener('mouseleave',start); area.addEventListener('focusin',stop); area.addEventListener('touchstart',stop,{passive:true});
})();

// áreas: pestañas
document.querySelectorAll('.atab').forEach(b=>b.addEventListener('click',()=>{
  document.querySelectorAll('.atab').forEach(x=>{x.classList.toggle('on',x===b);x.setAttribute('aria-selected',x===b);});
  document.querySelectorAll('.apanel').forEach(p=>p.hidden=p.id!==b.getAttribute('aria-controls'));
}));

// anclas: llevar la sección justo bajo el menú, centrada cuando cabe
function focusEl(t){
  if(t.id==='inicio') return null;
  if(t.id==='diagnostico') return t.querySelector('.diag')||t;
  if(t.tagName==='FOOTER') return t;
  if(t.classList.contains('section')) return t.querySelector('.wrap')||t;
  return t;
}
document.querySelectorAll('a[href^="#"]').forEach(a=>a.addEventListener('click',e=>{
  const id=a.getAttribute('href'); if(id.length<2) return;
  const t=document.querySelector(id); if(!t) return;
  e.preventDefault(); closeMenu();
  const el=focusEl(t); if(!el){scrollTo({top:0,behavior:'smooth'});return;}
  const navH=document.getElementById('nav').offsetHeight, avail=innerHeight-navH;
  const r=el.getBoundingClientRect(); let y=r.top+scrollY-navH-24;
  if(r.height<avail-48) y=r.top+scrollY-navH-(avail-r.height)/2;
  scrollTo({top:Math.max(0,y),behavior:'smooth'});
}));


// v4: preseleccionar el área del formulario desde las tarjetas
document.querySelectorAll('[data-area]').forEach(a=>a.addEventListener('click',()=>{const sel=document.getElementById('d-area');if(sel){const o=[...sel.options].find(x=>x.text===a.dataset.area);if(o)sel.value=o.text;}}));

// v11: flechas en las pestañas de áreas (celular) y enlaces del pie a cada área
(function(){
  const list=document.querySelector('.atab-list'); if(!list) return;
  const prev=document.querySelector('.atab-prev'), next=document.querySelector('.atab-next');
  const update=()=>{ if(!prev||!next) return; const max=list.scrollWidth-list.clientWidth;
    prev.hidden=list.scrollLeft<4; next.hidden=max<=4||list.scrollLeft>=max-4; };
  list.addEventListener('scroll',update,{passive:true}); addEventListener('resize',update); addEventListener('load',update); update();
  if(next) next.addEventListener('click',()=>list.scrollBy({left:list.clientWidth*.7}));
  if(prev) prev.addEventListener('click',()=>list.scrollBy({left:-list.clientWidth*.7}));
  document.querySelectorAll('.atab').forEach(b=>b.addEventListener('click',()=>{
    if(list.scrollWidth>list.clientWidth) list.scrollTo({left:b.offsetLeft-list.offsetLeft-24});
  }));
  document.querySelectorAll('[data-atab]').forEach(a=>a.addEventListener('click',()=>{
    const b=document.getElementById(a.dataset.atab); if(b) b.click();
  }));
})();

// v12: la tarjeta "¿Por qué Tegia Legal?" se ubica sobre el rostro de la mujer de la foto en cualquier pantalla de escritorio,
// y el texto empieza después del rostro del hombre de la izquierda para que siempre se vea
(function(){
  const fondo=document.querySelector('.hx .hero-bg'), card=document.querySelector('.hx-card'), img=fondo&&fondo.querySelector('img');
  if(!card||!img) return;
  // La tarjeta se alinea a un margen fijo del borde derecho (4% del ancho) y baja hasta la frente:
  // tapa el rostro sin parecer puesta encima a propósito; se ve algo del pelo arriba y a la derecha.
  const ROSTRO={izq:.80, der:.888, frente:.19}; // caja del rostro como fracción de la foto
  const HOMBRE_DERECHA=.19;           // borde derecho del rostro del hombre, como fracción del ancho de la foto
  const copy=document.querySelector('.hx-copy'), wrap=document.querySelector('.hx-wrap');
  function ubicar(){
    copy.style.marginLeft=''; copy.style.maxWidth='';
    if(innerWidth<=1100||!img.naturalWidth){card.classList.remove('ubicada');card.style.left=card.style.top='';return;}
    const W=fondo.clientWidth,H=fondo.clientHeight,s=Math.max(W/img.naturalWidth,H/img.naturalHeight);
    const dw=img.naturalWidth*s,dh=img.naturalHeight*s;
    const pos=getComputedStyle(img).objectPosition.split(' ').map(v=>parseFloat(v)/100);
    const ox=(W-dw)*(isNaN(pos[0])?.5:pos[0]), oy=(H-dh)*(isNaN(pos[1])?.5:pos[1]);
    const cw=card.offsetWidth,ch=card.offsetHeight;
    let left=W*.96-cw;                                   // margen derecho fijo
    const caraIzq=ox+ROSTRO.izq*dw-8, caraDer=ox+ROSTRO.der*dw+8;
    if(left>caraIzq) left=caraIzq; if(left+cw<caraDer) left=caraDer-cw; // si no alcanza a tapar, se corre lo mínimo
    left=Math.min(Math.max(left,W*.55),W-cw-16);
    const top=Math.min(Math.max(oy+ROSTRO.frente*dh-10,16),H-ch-16);
    card.style.left=left+'px'; card.style.top=top+'px'; card.classList.add('ubicada');
    const copyLeft=wrap.offsetLeft+copy.offsetLeft, hombre=ox+HOMBRE_DERECHA*dw+12;
    const corrimiento=Math.max(0,hombre-copyLeft); copy.style.marginLeft=corrimiento+'px';
    const disponible=left-32-(copyLeft+corrimiento); if(copy.offsetWidth>disponible) copy.style.maxWidth=disponible+'px';
  }
  if(img.complete) ubicar(); else img.addEventListener('load',ubicar);
  addEventListener('resize',ubicar); addEventListener('load',ubicar);
})();

// v13: el recuadro "3C" de Nosotros sube hasta tapar la parte baja del rostro de la mujer de la foto (deja ver los ojos)
(function(){
  const box=document.querySelector('.about-media'), img=box&&box.querySelector('img'), chip=box&&box.querySelector('.chip');
  if(!img||!chip) return;
  const CARA={arriba:.485, abajo:.565};  // frente y mentón de la mujer, como fracción del alto de la foto (medido en pantalla)
  function ubicar(){
    if(!img.naturalWidth) return;
    const W=img.clientWidth,H=img.clientHeight,s=Math.max(W/img.naturalWidth,H/img.naturalHeight);
    const dh=img.naturalHeight*s, py=parseFloat(getComputedStyle(img).objectPosition.split(' ')[1])/100;
    const oy=(H-dh)*(isNaN(py)?.5:py);
    const desde=oy+(CARA.arriba+(CARA.abajo-CARA.arriba)*.5)*dh;   // desde la nariz hacia abajo
    chip.style.top=Math.min(Math.max(desde,H*.35),H-24)+'px'; chip.style.bottom='auto';
  }
  if(img.complete) ubicar(); else img.addEventListener('load',ubicar);
  addEventListener('resize',ubicar); addEventListener('load',ubicar);
})();
