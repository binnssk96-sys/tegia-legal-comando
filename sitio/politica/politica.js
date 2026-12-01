// Índice: abierto en escritorio, cerrado en celular; marca la sección visible.
(function(){
  var d=document.querySelector('.indice details'); if(!d) return;
  var mq=matchMedia('(max-width:900px)'); var ajustar=function(){d.open=!mq.matches;}; ajustar(); mq.addEventListener('change',ajustar);
  document.querySelectorAll('.indice a').forEach(function(a){a.addEventListener('click',function(){if(mq.matches)d.open=false;});});
  if(!('IntersectionObserver' in window)) return;
  var enlaces={}; document.querySelectorAll('.indice a').forEach(function(a){enlaces[a.getAttribute('href').slice(1)]=a;});
  var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){Object.values(enlaces).forEach(function(a){a.classList.remove('activo');}); var a=enlaces[e.target.id]; if(a)a.classList.add('activo');}});},{rootMargin:'-90px 0px -70% 0px'});
  document.querySelectorAll('.texto section').forEach(function(s){io.observe(s);});
})();
