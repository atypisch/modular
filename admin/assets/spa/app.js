/* ============================================================
   MODULAR · Atelier admin SPA — boot.
   - Shared API client (same-origin session + CSRF) on window.__mdlr.api.
   - Reactive hash routing, provide/inject (route/go/tweaks/ui).
   - Mounts <AppShell> with the active screen; unbuilt screens fall back
     to ScreenStub so per-phase delivery degrades gracefully.
   Ported from the prototype app.js; data is mock until each phase wires
   the matching API endpoint.
   ============================================================ */
(function () {
  const { createApp, reactive, watch } = Vue;
  const M = window.__mdlr = window.__mdlr || { comps: {} };
  const C = M.comps;
  const BOOT = window.__MDLR || {};

  /* ---- Shared API client: same-origin, cookie session + CSRF for writes ---- */
  const api = {
    base: (BOOT.apiBase || '/api/v1').replace(/\/$/, ''),
    async request(method, path, body, _retry) {
      const headers = { 'Accept': 'application/json' };
      const opts = { method, headers, credentials: 'same-origin' };
      const mutating = method !== 'GET' && method !== 'HEAD';
      if (mutating) headers['X-CSRF-TOKEN'] = BOOT.csrf || '';
      if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(body);
      }
      const res = await fetch(this.base + path, opts);
      // Session expired → pop the login modal, wait for re-auth, retry once.
      if (res.status === 401 && !_retry && path.indexOf('/auth/') !== 0) {
        await requireReauth();
        return this.request(method, path, body, true);
      }
      const text = await res.text();
      let data = null;
      try { data = text ? JSON.parse(text) : null; } catch (e) { data = { raw: text }; }
      // Stale CSRF token (session renewed elsewhere) → take the session's current one, retry once.
      if (res.status === 403 && mutating && !_retry && await refreshCsrf(data)) {
        return this.request(method, path, body, true);
      }
      if (!res.ok) throw Object.assign(new Error('API ' + res.status), { status: res.status, data });
      return data;
    },
    get(p) { return this.request('GET', p); },
    post(p, b) { return this.request('POST', p, b || {}); },
    put(p, b) { return this.request('PUT', p, b || {}); },
    del(p, b) { return this.request('DELETE', p, b); },
    async upload(path, formData, _retry) {
      const res = await fetch(this.base + path, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': BOOT.csrf || '' },
        body: formData,
      });
      if (res.status === 401 && !_retry) {
        await requireReauth();
        return this.upload(path, formData, true);
      }
      const text = await res.text();
      let data = null; try { data = text ? JSON.parse(text) : null; } catch (e) { data = { raw: text }; }
      if (res.status === 403 && !_retry && await refreshCsrf(data)) {
        return this.upload(path, formData, true);
      }
      if (!res.ok) throw Object.assign(new Error('API ' + res.status), { status: res.status, data });
      return data;
    },
  };
  M.api = api;

  async function refreshCsrf(data) {
    if (!data || !/csrf/i.test(String(data.error || ''))) return false;
    try {
      const res = await fetch(api.base + '/auth/csrf', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      const d = res.ok ? await res.json() : null;
      if (!d || !d.csrf) return false;
      BOOT.csrf = d.csrf;
      return true;
    } catch (e) { return false; }
  }
  M.boot = BOOT;

  const SCREEN = {
    dashboard: 'ScreenDashboard',
    content: 'ScreenContentList',
    editor: 'ScreenContentEditor',
    postTypes: 'ScreenPostTypes',
    taxonomies: 'ScreenTaxonomies',
    fieldBuilder: 'ScreenFieldBuilder',
    components: 'ScreenComponents',
    binding: 'ScreenBinding',
    media: 'ScreenMedia',
    forms: 'ScreenForms',
    actions: 'ScreenActions',
    users: 'ScreenUsers',
    settings: 'ScreenSettings',
    design: 'ScreenDesignSystem',
    exportImport: 'ScreenExportImport',
    profile: 'ScreenProfile',
    modules: 'ScreenModules',
    roles: 'ScreenRoles',
    analytics: 'ScreenAnalytics',
    notifications: 'ScreenNotifications',
    library: 'ScreenLibrary',
    fieldDemo: 'ScreenFieldDemo',
    modulePage: 'ScreenModulePage',
    systemUpdate: 'ScreenSystemUpdate',
  };

  C.ScreenStub = {
    name: 'ScreenStub',
    inject: ['route'],
    template: `<div class="page"><div class="empty" style="padding:64px"><Icon name="box" :size="28"/><div>Screen “{{ route.name }}” komt in een latere fase.</div></div></div>`,
  };

  const route = reactive({ name: 'dashboard', params: {} });
  const tweaks = reactive({ provStyle: 'chip', open: false });
  const ui = reactive({ focus: false, cmdk: false, sidebar: false, notif: false, acct: false, help: false, modeHelp: false, loginModal: false });

  // Session-expiry re-auth gate. When an API call 401s, requireReauth() opens the
  // login modal and returns a promise that resolves once the user logs back in;
  // all in-flight 401'd requests await the same promise and then retry, so the user
  // continues exactly where they were. reauth() is called by the modal's form.
  let _authGate = null, _authResolve = null;
  function requireReauth() {
    if (!_authGate) {
      ui.loginModal = true;
      _authGate = new Promise((resolve) => { _authResolve = resolve; });
    }
    return _authGate;
  }
  async function reauth(email, password) {
    const res = await fetch(api.base + '/auth/relogin', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ email: email, password: password }),
    });
    let data = null; try { data = await res.json(); } catch (e) {}
    if (!res.ok || !data || !data.ok) {
      throw new Error((data && (data.error || data.message)) || 'Login failed');
    }
    if (data.csrf) BOOT.csrf = data.csrf;
    if (data.user) { BOOT.user = data.user; try { window.__MDLR.user = data.user; } catch (e) {} }
    ui.loginModal = false;
    const r = _authResolve; _authGate = null; _authResolve = null;
    if (r) r();
    return data;
  }
  M.reauth = reauth;

  let popping = false;
  // Short SPA address for a module page: keep the module-page query params as REAL
  // query params on the SPA URL (not one giant encoded blob) + #modulePage. e.g.
  //   /base/admin/module-page.php?module=x&page=board&edit=9  ->  /base/admin/?module=x&page=board&edit=9#modulePage
  function szModulePageSpaUrl(u) {
    const path = location.pathname || '/';
    const qi = String(u).indexOf('?');
    const q = qi >= 0 ? String(u).slice(qi + 1) : '';
    return path + (q ? '?' + q : '') + '#modulePage';
  }
  // Rebuild the full module-page.php URL from the SPA's query params on refresh.
  function szModulePageUrlFromQuery(search) {
    const q = String(search || '').replace(/^\?/, '');
    if (!q) return '';
    return (BOOT.baseUrl || '') + '/admin/module-page.php?' + q;
  }
  // Best-effort module-page title from the admin menu (so the header isn't 'Module').
  function szModulePageTitle(mod, page) {
    const menu = BOOT.menu || [];
    for (let i = 0; i < menu.length; i++) {
      const subs = menu[i].sub || [];
      for (let j = 0; j < subs.length; j++) {
        const su = subs[j].url || '';
        if (su.indexOf('module=' + mod) >= 0 && su.indexOf('page=' + page) >= 0) return subs[j].label;
      }
      const iu = menu[i].url || '';
      if (iu.indexOf('module=' + mod) >= 0 && iu.indexOf('page=' + page) >= 0) return menu[i].label;
    }
    return '';
  }
  // Build the address-bar URL for a route. The post editor gets a real
  // ?postid=<id> (or the temporary ?postid=new while unsaved) so a refresh /
  // reload lands back on the same post instead of an empty editor.
  function urlFor(name, params) {
    params = params || {};
    const path = location.pathname || '/';
    if (name === 'editor' && params.postId != null && params.postId !== '') {
      const q = new URLSearchParams();
      q.set('postid', params.postId);
      if (params.type) q.set('type', params.type);
      return path + '?' + q.toString() + '#editor';
    }
    if (name === 'fieldBuilder' && params.group) {
      return path + '?group=' + encodeURIComponent(params.group) + '#fieldBuilder';
    }
    if (name === 'fieldBuilder' && params.type) {
      return path + '?type=' + encodeURIComponent(params.type) + '#fieldBuilder';
    }
    // Module pages keep their module-page query params on the SPA URL (short, real
    // params) so a refresh lands back on the exact sub-page (e.g. ?page=board&edit=9).
    if (name === 'modulePage' && params.url) {
      return szModulePageSpaUrl(params.url);
    }
    // Drop stale ?postid= / ?type= when leaving editor / field builder.
    return path + '#' + name;
  }
  function go(name, params) {
    route.name = name;
    route.params = params || {};
    const main = document.querySelector('.canvas');
    if (main) main.scrollTop = 0;
    if (!popping) {
      const plain = { name: name, params: JSON.parse(JSON.stringify(params || {})) };
      try { history.pushState(plain, '', urlFor(name, params)); } catch (e) {}
    }
  }

  window.addEventListener('popstate', (e) => {
    const s = e.state;
    popping = true;
    if (s && s.name) { route.name = s.name; route.params = s.params || {}; }
    else { route.name = 'dashboard'; route.params = {}; }
    const main = document.querySelector('.canvas');
    if (main) main.scrollTop = 0;
    popping = false;
  });

  // A module page (iframe) reports its current URL as the user navigates inside it
  // (e.g. opening a board item). Mirror it to the address bar + history state ONLY —
  // we deliberately do NOT touch route.params, so ScreenModulePage's iframe is never
  // re-rendered/reloaded by internal navigation (which would snap it back to the
  // overview). A refresh reads the sub-page back from the address bar in the init below.
  window.addEventListener('message', (e) => {
    if (e.origin !== location.origin) return;
    const d = e.data || {};
    if (!d.__mdModulePage || typeof d.url !== 'string' || route.name !== 'modulePage') return;
    let u;
    try { const abs = new URL(d.url, location.origin); abs.searchParams.delete('embed'); u = abs.pathname + (abs.search || ''); }
    catch (err) { return; }
    if (!u) return;
    const title = (route.params && route.params.title) || 'Module';
    try { history.replaceState({ name: 'modulePage', params: { url: u, title: title } }, '', szModulePageSpaUrl(u)); } catch (err) {}
  });

  // initial route from hash (so deep-links / refresh land on the right screen)
  const hashRoute = (location.hash || '').replace(/^#/, '');
  try {
    const qs = new URLSearchParams(location.search);
    const postId = qs.get('postid') || qs.get('edit');
    if (hashRoute && SCREEN[hashRoute]) {
      route.name = hashRoute;
      route.params = {};
      if (hashRoute === 'fieldBuilder' && qs.get('group')) route.params.group = qs.get('group');
      else if (hashRoute === 'fieldBuilder' && qs.get('type')) route.params.type = qs.get('type');
      else if (hashRoute === 'editor' && postId) {
        route.params = { postId: postId };
        const type = qs.get('type'); if (type) route.params.type = type;
      }
      else if (hashRoute === 'modulePage' && qs.get('module') && qs.get('page')) {
        const u = szModulePageUrlFromQuery(location.search);
        if (u) route.params = { url: u, title: szModulePageTitle(qs.get('module'), qs.get('page')) || 'Module' };
      }
    } else if (postId) {
      route.name = 'editor';
      const params = { postId: postId };
      const type = qs.get('type'); if (type) params.type = type;
      route.params = params;
    } else if (hashRoute && SCREEN[hashRoute]) {
      route.name = hashRoute;
    }
  } catch (e) {}

  const app = createApp({
    provide() { return { route, go, tweaks, ui, api }; },
    data() { return { route, tweaks }; },
    computed: {
      screenComp() {
        const want = SCREEN[this.route.name];
        return (want && C[want]) ? want : 'ScreenStub';
      },
    },
    methods: { openCmdK() { ui.cmdk = true; } },
    template: `<AppShell :screen="screenComp"/>`,
  });

  app.component('Icon', M.Icon);
  Object.keys(C).forEach(name => app.component(name, C[name]));

  watch(() => tweaks.provStyle, (p) => { document.documentElement.setAttribute('data-prov', p); }, { immediate: true });
  app.config.errorHandler = (err, vm, info) => { console.error('[Vue error]', err, info); };

  M.app = app;
  M.go = go;
  try { history.replaceState({ name: route.name, params: JSON.parse(JSON.stringify(route.params || {})) }, '', urlFor(route.name, route.params)); } catch (e) {}
  window.addEventListener('keydown', (e) => {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); ui.cmdk = !ui.cmdk; }
  });
  app.mount('#app');
  if (M.theme) M.theme.apply();
  // Hydrate post types / field groups / components from the API (dogfood).
  if (M.store && M.store.hydrate) M.store.hydrate();
  // Theme (design system): load persisted tokens, and persist every edit back.
  if (M.theme && M.store) {
    const _origSave = M.theme.save.bind(M.theme);
    M.theme.save = function () { _origSave(); M.store.saveTheme(); };
    M.store.loadTheme();
  }
})();
