// جدول دوامي: يعمل بدون إنترنت ويعرض تنبيه الاستلام القادم.
const C='duty-v2', SHELL=['./','index.html','manifest.json','icon-192.png'];
self.addEventListener('install',e=>{e.waitUntil(caches.open(C).then(c=>c.addAll(SHELL)).then(()=>self.skipWaiting()))});
self.addEventListener('activate',e=>{e.waitUntil(caches.keys().then(ks=>Promise.all(ks.filter(k=>k!==C).map(k=>caches.delete(k)))).then(()=>self.clients.claim()))});
self.addEventListener('fetch',e=>{
  const u=new URL(e.request.url);
  if(e.request.method!=='GET'||u.origin!==location.origin||u.pathname.endsWith('.php'))return;
  e.respondWith(fetch(e.request).then(r=>{if(r.ok){const cp=r.clone();caches.open(C).then(c=>c.put(e.request,cp))}return r})
    .catch(()=>caches.match(e.request).then(r=>r||caches.match('index.html'))));
});
self.addEventListener('push',e=>{
  e.waitUntil(fetch('api.php?a=notice',{credentials:'include',cache:'no-store'}).then(r=>r.json())
    .catch(()=>({title:'جدول دوامي',body:'عندك استلام قريب. افتح جدولك للتفاصيل.'}))
    .then(d=>self.registration.showNotification(d.title,{body:d.body,icon:'icon-192.png',badge:'icon-192.png',lang:'ar',dir:'rtl',tag:'next-shift'})));
});
self.addEventListener('notificationclick',e=>{e.notification.close();
  e.waitUntil(self.clients.matchAll({type:'window'}).then(ws=>{for(const w of ws)if('focus' in w)return w.focus();return self.clients.openWindow('./')}));
});
