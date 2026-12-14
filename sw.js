const CACHE='rayan-market-php-v2';
const STATIC=['/assets/style.css','/assets/app.js','/assets/icon.svg','/assets/fonts/Vazirmatn-Variable.woff2','/offline.html','/manifest.webmanifest'];
self.addEventListener('install',event=>event.waitUntil(caches.open(CACHE).then(c=>c.addAll(STATIC)).then(()=>self.skipWaiting())));
self.addEventListener('activate',event=>event.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>k!==CACHE).map(k=>caches.delete(k)))).then(()=>self.clients.claim())));
self.addEventListener('fetch',event=>{
 const req=event.request; if(req.method!=='GET') return;
 const url=new URL(req.url); if(url.origin!==self.location.origin) return;
 if(/^\/(admin|checkout|cart|track|api|install)(\/|$)/.test(url.pathname)) return;
 if(url.pathname.startsWith('/assets/')||url.pathname==='/manifest.webmanifest'){
   event.respondWith(caches.match(req).then(hit=>hit||fetch(req).then(res=>{const copy=res.clone();caches.open(CACHE).then(c=>c.put(req,copy));return res;})));return;
 }
 if(req.mode==='navigate') event.respondWith(fetch(req).catch(()=>caches.match('/offline.html')));
});
