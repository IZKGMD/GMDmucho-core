const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.join(__dirname,'../..');
const read=p=>fs.readFileSync(path.join(root,p),'utf8');

test('bilingual product uses its standalone v3 layout, no legacy CSS overlay',()=>{
 for(const p of ['public/muchocore/index.html','public/muchocore/ru/index.html']) {
   assert.match(read(p),/<body class="mc-core-site mc-editorial">/);
   assert.ok(read(p).includes('/assets/mucho-product-v3.css?v=2'));
   assert.ok(!read(p).includes('/assets/mucho-design-system.css?v=2'));
 }
});

test('operator and player workspaces keep shared foundation and dedicated rebuilt surfaces',()=>{
 for(const p of ['public/index.html','public/dashboard/index.php','public/dashboard/clans.php','public/admin/index.php'])
   assert.ok(read(p).includes('/assets/mucho-design-system.css?v=2'),p);
 assert.match(read('public/admin/index.php'),/\/admin\/mucho-console-v3\.css\?v=\d+/);
 assert.ok(read('public/admin/index.php').includes('/admin/admin-unified.css?v=2'));

 assert.ok(read('public/install/index.html').includes('/assets/mucho-install-v3.css?v=1'));
 for(const p of ['public/muchocore/about/index.html','public/muchocore/compatibility/index.html']) {
   assert.match(read(p),/\/muchocore\/discovery\.css\?v=\d+/);
   assert.ok(!read(p).includes('/assets/mucho-design-system.css'));
 }
 for(const p of ['public/dashboard/index.php','public/dashboard/clans.php'])
   assert.ok(read(p).includes('/assets/mucho-portal-v3.css?v=2'),p);
});

test('new and legacy surfaces support reduced motion, keyboard focus and independent tokens',()=>{
 for(const p of ['public/assets/mucho-design-system.css','public/assets/mucho-product-v3.css','public/admin/mucho-console-v3.css','public/assets/mucho-portal-v3.css','public/assets/mucho-install-v3.css','public/muchocore/discovery.css']) {
   const css=read(p);
   assert.ok(css.includes('prefers-reduced-motion'),p);
   assert.ok(!css.includes('@import'),p);
 }
 assert.ok(read('public/assets/mucho-product-v3.css').includes(':focus-visible'));
 assert.ok(read('public/assets/mucho-design-system.css').includes('html[data-theme="light"]'));
});

test('MuchoCore product keeps its logo palette while admin uses neutral graphite surfaces',()=>{
 const css=read('public/assets/mucho-product-v3.css');
 for(const token of ['--mc-paper:#101017','--mc-deep:#21192e','--mc-brand:#ba9cee','color-scheme:dark']) assert.ok(css.includes(token),token);
 const admin=read('public/admin/mucho-console-v3.css');
 for(const token of ['--mc-bg:#101218','--mc-surface:#191c26','--mc-accent:#b4a2e8'])
   assert.ok(admin.includes(token),token);
 assert.ok(read('public/assets/mucho-portal-v3.css').includes('#ba9cee'));
 assert.ok(read('public/muchocore/discovery.css').includes('color-scheme:dark'));
});

test('all key admin modules use the same accessible controls and compact surface layer',()=>{
 const unified=read('public/admin/admin-unified.css');
 for(const selector of [
  '.mc-work-filter','.admin-record>summary','.admin-stats-grid',
  '.rating-layout','.rating-savebar','.mc-plugins-overview',
  '.mc-news-workspace','.mc-settings-preview','.mc-role-permission',
  '.mc-contentpack-slots','.admin-pagination','.mc-table-tools',
  'body.mc-admin.mc-compact','@media(max-width:650px)','prefers-reduced-motion'
 ]) assert.ok(unified.includes(selector),selector);
 const modules=[
  'public/admin/pages/players.php',
  'public/admin/pages/levels-moderation.php',
  'public/admin/pages/songs.php'
 ];
 for(const p of modules){
  const page=read(p);
  assert.ok(page.includes('mc-work-filter'),p);
  assert.ok(page.includes('mc-work-toolbar'),p);
  assert.ok(page.includes('adminListPager('),p);
 }
 assert.ok(read('public/admin/pages/news.php').includes('mc-news-workspace'));
 assert.ok(!read('public/admin/pages/news.php').includes('<style>'));
 assert.ok(read('public/admin/pages/plugins.php').includes('mc-plugins-overview'));
 assert.ok(read('public/admin/pages/contentpacks.php').includes('mc-contentpack-slots'));
 assert.ok(read('public/admin/index.php').includes('mc-role-permission'));
 assert.ok(read('public/admin/index.php').includes('mc-page-description'));
 assert.ok(read('public/admin/pages/songs.php').includes('data-confirm='));
});

test('admin light scheme is a deliberate single palette with prepaint preference',()=>{
 const admin=read('public/admin/index.php');
 const light=read('public/admin/admin-light.css');
 const init=read('public/admin/admin-theme-bootstrap.js');
 const lightLinks=[...admin.matchAll(/\/admin\/admin-light\.css\?v=\d+/g)];
 assert.equal(lightLinks.length,1,'operator shell loads the light theme once');
 const access=read('public/admin/access.css');
 assert.match(access,/html\[data-theme=light\] #access\{/,'login has a dedicated light palette');
 assert.match(admin,/\/admin\/access\.css\?v=\d+/);
 assert.ok(admin.indexOf('/admin/access.css')<admin.indexOf('<body class="admin-login'));
 assert.equal(admin.split('/admin/admin-theme-bootstrap.js?v=1').length-1,2,'login + operator shell should bootstrap before paint');
 assert.ok(admin.lastIndexOf('/admin/admin-theme-bootstrap.js?v=1')<lightLinks[0].index,'operator theme prepaint');
 assert.ok(admin.indexOf('/admin/admin-theme-bootstrap.js?v=1')<admin.indexOf('/admin/access.css'),'login theme prepaint');
 for(const color of ['#f8f9fb','#ffffff','#f5f6f8','#222733','#61517e','#e3e6eb'])
   assert.ok(light.includes(color),color);
 for(const component of [
   '.shell>aside','.shell>main','.admin-nav a.on','.head .global-search',
   '.mc-ops-summary-item','.mc-ops-review .mc-ops-attention',
   '.table th','.admin-record>summary','.rating-row.on',
   '.rating-stars-pick button.on','.mc-role-permission','.admin-auth-card'
 ]) assert.ok(light.includes(component),component);
 assert.ok(init.includes("localStorage.getItem('mucho.theme')"));
 assert.ok(light.includes('html[data-theme="light"]'));
 const gradientRules=[...light.matchAll(/([^{}]+)\{([^{}]*linear-gradient\([^{}]*)\}/g)];
 assert.ok(gradientRules.length>0,'ambient background remains present');
 for(const rule of gradientRules) assert.match(rule[1].trim().split('\n').pop(),/^body\.(?:mc-admin|admin-login\.mc-workspace)\s*$/,'gradients belong to the background, not cards or controls');
 assert.match(light,/@media\(prefers-reduced-motion:reduce\)\{body\.mc-admin\{animation:none!important/);
});

test('mobile login sizing is covered by the dedicated access stylesheet', () => {
  const css = read('public/admin/access.css');
  assert.ok(css.includes('#access *{box-sizing:border-box}'));
  assert.ok(css.includes('@media(max-width:820px)'));
  assert.match(css,/#access main\.admin-auth-card\{display:flex;[^}]*width:100%;overflow-x:clip\}/);
});

