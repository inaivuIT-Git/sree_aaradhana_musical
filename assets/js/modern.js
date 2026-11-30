'use strict';
const toggle = document.querySelector('.menu-toggle');
const nav = document.querySelector('#site-nav');
function closeMenu(){nav?.classList.remove('is-open');toggle?.setAttribute('aria-expanded','false');toggle?.setAttribute('aria-label','Open navigation');}
toggle?.addEventListener('click',()=>{const open=toggle.getAttribute('aria-expanded')!=='true';toggle.setAttribute('aria-expanded',String(open));toggle.setAttribute('aria-label',open?'Close navigation':'Open navigation');nav.classList.toggle('is-open',open);});
nav?.querySelectorAll('a').forEach(a=>a.addEventListener('click',closeMenu));
document.addEventListener('keydown',e=>{if(e.key==='Escape' && toggle?.getAttribute('aria-expanded')==='true'){closeMenu();toggle.focus();}});
const viewer=document.querySelector('#photo-viewer');
let previousOverflow='';
// One listener for every photo button, including ones the gallery adds after loading media/gallery.json.
document.addEventListener('click',e=>{const button=e.target.closest?.('[data-full-image]');if(!button||!viewer)return;viewer.querySelector('img').src=button.dataset.fullImage;viewer.querySelector('img').alt=button.dataset.caption||'';viewer.querySelector('p').textContent=button.dataset.caption||'';previousOverflow=document.body.style.overflow;document.body.style.overflow='hidden';viewer.showModal();});
viewer?.querySelector('.viewer-close').addEventListener('click',()=>viewer.close());
viewer?.addEventListener('close',()=>{document.body.style.overflow=previousOverflow;});
viewer?.addEventListener('click',e=>{if(e.target===viewer){const r=viewer.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)viewer.close();}});
const form=document.querySelector('#contactForm');
form?.addEventListener('submit',e=>{e.preventDefault();if(!form.reportValidity())return;const fields=new FormData(form);const text=`Hello Sree Aaradhana, I would like to enquire about your classes.\n\nName: ${fields.get('name')}\nCourse: ${fields.get('subject')}\nMessage: ${fields.get('message')}`;const link=document.createElement('a');link.href='https://wa.me/919514488517?text='+encodeURIComponent(text);link.target='_blank';link.rel='noopener noreferrer';link.textContent='Open your enquiry in WhatsApp ↗';const status=document.querySelector('#form-status');status.replaceChildren(document.createTextNode('Your enquiry is ready. Review it and tap Send in WhatsApp. '),link);link.click();});

const examCarousel=document.querySelector('#examCarousel');
if(examCarousel&&window.bootstrap&&matchMedia('(prefers-reduced-motion: reduce)').matches){bootstrap.Carousel.getOrCreateInstance(examCarousel).pause();}
// Launch advertisement: shown once per browser session, on whichever page the visitor opens first.
(function(){
  let seen=false;
  try{seen=sessionStorage.getItem('adSeen')==='1';}catch(e){}
  if(seen||typeof HTMLDialogElement!=='function')return;
  const ad=document.createElement('dialog');
  ad.className='launch-ad';
  ad.setAttribute('aria-label','Sound healing therapy and music classes for children');
  ad.innerHTML='<button class="viewer-close" aria-label="Close advertisement">×</button>'+
    '<img src="assets/images/sound-healing-therapy-ad.webp" width="1169" height="1280" alt="Sree Aaradhana School of Music: sound healing therapy and music training for children with autism and hyperactivity. Admissions open to train children as drummers, keyboard players, guitarists, violinists and singers. For details call +91 84897 77293.">'+
    '<div class="launch-ad-actions"><a class="button small" href="tel:+918489777293">Call +91 84897 77293</a><button class="text-link launch-ad-dismiss">Continue to site</button></div>';
  document.body.appendChild(ad);
  const close=()=>ad.close();
  ad.querySelector('.viewer-close').addEventListener('click',close);
  ad.querySelector('.launch-ad-dismiss').addEventListener('click',close);
  ad.addEventListener('click',e=>{if(e.target===ad)close();});
  ad.addEventListener('close',()=>{document.body.style.overflow='';});
  setTimeout(()=>{if(document.querySelector('dialog[open]'))return;try{sessionStorage.setItem('adSeen','1');}catch(e){}document.body.style.overflow='hidden';ad.showModal();},600);
})();

// Gallery: every photo and video comes from media/gallery.json, which the admin panel publishes.
// Until the first publish on a server, it falls back to assets/data/gallery-seed.json (the original gallery).
(function(){
  const root=document.querySelector('#gallery-groups');
  if(!root)return;
  const el=(tag,cls,text)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(text!=null)n.textContent=text;return n;};
  const safePath=p=>typeof p==='string'&&/^(media|assets)\/[A-Za-z0-9_.\/-]+$/.test(p)&&!p.includes('..');
  const load=url=>fetch(url,{cache:'no-cache'}).then(r=>r.ok?r.json():Promise.reject(r.status));
  load('media/gallery.json').catch(()=>load('assets/data/gallery-seed.json')).then(data=>{
    const items=Array.isArray(data?.items)?data.items:[];
    const byEvent=new Map();
    for(const item of items){const key=(item.event||'').trim();if(!byEvent.has(key))byEvent.set(key,[]);byEvent.get(key).push(item);}
    let n=0;
    for(const [event,list] of byEvent){
      const videos=list.filter(i=>(i.type==='youtube'&&/^[A-Za-z0-9_-]{11}$/.test(i.youtube||''))||(i.type==='videofile'&&safePath(i.video)));
      const photos=list.filter(i=>i.type==='photo'&&safePath(i.full));
      if(!videos.length&&!photos.length)continue;
      n++;
      const section=el('section','section shell gallery-group');
      const headingId='gallery-group-'+n;section.setAttribute('aria-labelledby',headingId);
      const head=el('div','section-heading');const inner=el('div');
      inner.append(el('p','eyebrow',videos.length&&!photos.length?'Watch & listen':'In pictures'));
      const h2=el('h2',null,event||'Recent moments');h2.id=headingId;inner.append(h2);head.append(inner);section.append(head);
      if(videos.length){
        const grid=el('div','video-grid');
        for(const v of videos){
          const card=el('article','media-card');const frame=el('div','video-frame');
          if(v.type==='youtube'){
            const iframe=document.createElement('iframe');
            iframe.src='https://www.youtube-nocookie.com/embed/'+v.youtube;iframe.title=v.caption||event||'Sree Aaradhana video';
            iframe.loading='lazy';iframe.allow='accelerometer; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';iframe.allowFullscreen=true;
            frame.append(iframe);
          }else{
            const video=document.createElement('video');video.controls=true;video.playsInline=true;video.preload='none';
            video.setAttribute('aria-label',v.caption||event||'Sree Aaradhana video');
            const source=document.createElement('source');source.src=v.video;source.type='video/mp4';video.append(source);
            frame.append(video);
          }
          card.append(frame);
          if(v.caption){const cap=el('div','media-caption');cap.append(el('h3',null,v.caption));card.append(cap);}
          grid.append(card);
        }
        section.append(grid);
      }
      if(photos.length){
        const grid=el('div','photo-grid');
        for(const p of photos){
          const label=p.caption||event||'Sree Aaradhana photograph';
          const button=el('button','photo-card');
          button.type='button';button.dataset.fullImage=p.full;button.dataset.caption=label;button.setAttribute('aria-label','View '+label);
          const img=document.createElement('img');img.src=safePath(p.thumb)?p.thumb:p.full;img.alt=label;img.loading='lazy';
          if(p.width&&p.height){img.width=600;img.height=Math.round(600*p.height/p.width);}
          button.append(img);
          if(p.caption)button.append(el('span',null,p.caption+' ↗'));
          grid.append(button);
        }
        section.append(grid);
      }
      root.append(section);
    }
  }).catch(()=>{root.append(el('p','shell','Our gallery could not be loaded. Please try again later.'));});
})();
