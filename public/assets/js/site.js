(() => {
 'use strict';
 const root=document.documentElement;root.classList.add('js');
 const menuButton=document.querySelector('[data-menu-toggle]');
 const navigation=document.querySelector('#primary-navigation');
 const closeMenu=()=>{if(!menuButton||!navigation)return;menuButton.setAttribute('aria-expanded','false');navigation.classList.remove('is-open');};
 if(menuButton&&navigation){
  menuButton.addEventListener('click',()=>{const expanded=menuButton.getAttribute('aria-expanded')==='true';menuButton.setAttribute('aria-expanded',String(!expanded));navigation.classList.toggle('is-open',!expanded);});
  navigation.addEventListener('click',(event)=>{if(event.target instanceof Element&&event.target.closest('a'))closeMenu();});
  document.addEventListener('keydown',(event)=>{if(event.key==='Escape')closeMenu();});
 }
 const header=document.querySelector('[data-site-header]');
 if(header){const updateHeader=()=>header.classList.toggle('is-scrolled',window.scrollY>12);window.addEventListener('scroll',updateHeader,{passive:true});updateHeader();}
 const revealItems=document.querySelectorAll('[data-reveal]');
 const reducedMotion=window.matchMedia('(prefers-reduced-motion: reduce)').matches;
 if(!reducedMotion&&'IntersectionObserver' in window){
  const observer=new IntersectionObserver((entries,activeObserver)=>{entries.forEach((entry)=>{if(entry.isIntersecting){entry.target.classList.add('is-visible');activeObserver.unobserve(entry.target);}});},{threshold:.12});
  revealItems.forEach((item)=>observer.observe(item));
 }else{revealItems.forEach((item)=>item.classList.add('is-visible'));}
})();
