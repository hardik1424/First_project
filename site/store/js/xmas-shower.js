(function(){
  var sc=document.currentScript,m=sc&&sc.getAttribute('data-mode');
  if(m==='demo'&&!/[?&]xmas=1(&|$)/.test(location.search)&&!document.documentElement.classList.contains('tm-staff'))return;
  var H=document.documentElement; if(H.classList.contains('xsg')) return; H.classList.add('xsg');
  if(window.matchMedia&&matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var n=window.innerWidth<700?26:46, box=document.createElement('div'); box.className='xsg-snow'; box.setAttribute('aria-hidden','true');
  for(var i=0;i<n;i++){var f=document.createElement('i'),s=2+Math.random()*4;
    f.style.cssText='left:'+(Math.random()*100)+'%;width:'+s+'px;height:'+s+'px;opacity:'+(.45+Math.random()*.5)+';animation-duration:'+(9+Math.random()*10)+'s;animation-delay:'+(-Math.random()*16)+'s;--dx:'+((Math.random()*80)-40)+'px';
    box.appendChild(f);}
  document.body.appendChild(box);
  document.addEventListener('visibilitychange',function(){box.style.display=document.hidden?'none':'';});
})();
