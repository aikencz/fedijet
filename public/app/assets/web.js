/* Fedijet web client: session, profile settings and administration.
   No framework, no external dependencies; everything comes from this server. */

'use strict';

const $ = (id) => document.getElementById(id);

/* Three-level navigation: primary tabs in the top bar switch main views
   (home timeline / settings); settings holds a section tablist
   (user settings / administration) and each section its own tablist. */
const primary = [
  { id: 'home', tab: $('ptab-home'), view: $('view-timeline') },
  { id: 'settings', tab: $('ptab-settings'), view: $('view-settings') },
];

const sections = [
  { id: 'user', tab: $('stab-user'), panel: $('settings-user') },
  { id: 'admin', tab: $('stab-admin'), panel: $('settings-admin') },
];

const tabGroups = {
  user: [
    { id: 'profile', tab: $('tab-profile'), panel: $('panel-profile') },
    { id: 'password', tab: $('tab-password'), panel: $('panel-password') },
  ],
  admin: [
    { id: 'config', tab: $('tab-config'), panel: $('panel-config') },
    { id: 'domains', tab: $('tab-domains'), panel: $('panel-domains') },
    { id: 'users', tab: $('tab-users'), panel: $('panel-users') },
  ],
};

function showPrimary(name) {
  for (const { id, tab, view } of primary) {
    if (tab.hidden) continue;
    const active = id === name;
    tab.setAttribute('aria-selected', String(active));
    tab.tabIndex = active ? 0 : -1;
    view.classList.toggle('hidden', !active);
  }
}

function showSection(name) {
  for (const { id, tab, panel } of sections) {
    const active = id === name;
    tab.setAttribute('aria-selected', String(active));
    tab.tabIndex = active ? 0 : -1;
    panel.classList.toggle('hidden', !active);
  }
  // Keep a selected tab inside the shown section.
  const selected = tabGroups[name].some((t) => t.tab.getAttribute('aria-selected') === 'true');
  if (!selected) {
    showTab(name, tabGroups[name][0].id);
  }
}

function showTab(group, name) {
  for (const { id, tab, panel } of tabGroups[group]) {
    const active = id === name;
    tab.setAttribute('aria-selected', String(active));
    tab.tabIndex = active ? 0 : -1;
    panel.classList.toggle('hidden', !active);
  }
}

for (const { id, tab } of primary) {
  tab.addEventListener('click', () => showPrimary(id));
  tab.addEventListener('keydown', (event) => {
    if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
    const visible = primary.filter((t) => !t.tab.hidden);
    const index = visible.findIndex((t) => t.tab === tab);
    const next = event.key === 'ArrowRight'
      ? visible[(index + 1) % visible.length]
      : visible[(index - 1 + visible.length) % visible.length];
    showPrimary(next.id);
    next.tab.focus();
    event.preventDefault();
  });
}

for (const { id, tab } of sections) {
  tab.addEventListener('click', () => showSection(id));
  tab.addEventListener('keydown', (event) => {
    if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
    const visible = sections.filter((s) => !s.tab.hidden);
    const index = visible.findIndex((s) => s.tab === tab);
    const next = event.key === 'ArrowRight'
      ? visible[(index + 1) % visible.length]
      : visible[(index - 1 + visible.length) % visible.length];
    showSection(next.id);
    next.tab.focus();
    event.preventDefault();
  });
}

for (const [group, tabs] of Object.entries(tabGroups)) {
  for (const { id, tab } of tabs) {
    tab.addEventListener('click', () => showTab(group, id));
    tab.addEventListener('keydown', (event) => {
      if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
      const index = tabs.findIndex((t) => t.tab === tab);
      const next = event.key === 'ArrowRight'
        ? tabs[(index + 1) % tabs.length]
        : tabs[(index - 1 + tabs.length) % tabs.length];
      showTab(group, next.id);
      next.tab.focus();
      event.preventDefault();
    });
  }
}

/* Login view is separate; shows without the primary strip. */
function show(viewName) {
  const isLogin = viewName === 'login';
  $('view-login').classList.toggle('hidden', !isLogin);
  $('view-timeline').classList.toggle('hidden', isLogin || viewName !== 'home');
  $('view-thread').classList.toggle('hidden', isLogin || viewName !== 'thread');
  $('view-profile').classList.toggle('hidden', isLogin || viewName !== 'profile');
  $('view-tag').classList.toggle('hidden', isLogin || viewName !== 'tag');
  $('view-settings').classList.toggle('hidden', isLogin || viewName !== 'settings');
  $('primary-tabs').hidden = isLogin;
  $('logout-btn').classList.toggle('hidden', isLogin);
  if (!isLogin && (viewName === 'home' || viewName === 'settings')) {
    showPrimary(viewName);
  }
  const firstInput = isLogin
    ? $('view-login').querySelector('input:not([type="file"]):not([type="hidden"]), select, textarea')
    : document.querySelector('#primary-tabs button:not([hidden])');
  if (firstInput) firstInput.focus();
}

const statusEl = $('status');
let statusTimer = 0;

function announce(message, kind = 'success') {
  clearTimeout(statusTimer);
  statusEl.textContent = message;
  statusEl.dataset.kind = kind;
  statusTimer = setTimeout(() => {
    statusEl.textContent = '';
    delete statusEl.dataset.kind;
  }, 6000);
}

async function api(path, options = {}) {
  const headers = { ...(options.headers || {}) };
  if (!(options.body instanceof FormData)) {
    headers['Content-Type'] = 'application/json';
  }
  const res = await fetch(path, { credentials: 'same-origin', ...options, headers });
  let data = null;
  try { data = await res.json(); } catch (e) { /* non-JSON error body */ }
  if (!res.ok) {
    const err = new Error((data && data.error) || 'Něco se nepovedlo, zkuste to znovu.');
    err.status = res.status;
    if (data && data.confirm) err.confirm = data.confirm;
    throw err;
  }
  return data;
}

async function renderAdmin(profile) {
  const isAdmin = profile.role !== 'user';
  $('stab-admin').hidden = !isAdmin;
  if (!isAdmin) {
    return;
  }
  renderDomains();
  renderUsers();
  let data;
  try {
    data = await api('/web/admin/settings');
  } catch (err) {
    announce(err.message, 'error');
    return;
  }
  const groups = $('admin-groups');
  groups.replaceChildren();
  for (const group of data.groups) {
    if (group.settings.length === 0) continue;
    const card = document.createElement('div');
    card.className = 'admin-group';
    const heading = document.createElement('h3');
    heading.textContent = group.title;
    card.append(heading);
    const inputs = [];
    for (const setting of group.settings) {
      const field = document.createElement('div');
      field.className = 'field';
      const label = document.createElement('label');
      label.textContent = setting.label;
      label.htmlFor = `admin-${setting.key}`;
      let input;
      if (setting.type === 'lines' || setting.type === 'hostmap') {
        input = document.createElement('textarea');
        input.rows = setting.type === 'hostmap' ? 4 : 5;
      } else {
        input = document.createElement('input');
        input.type = setting.type === 'int' ? 'number' : 'text';
        input.inputMode = setting.type === 'int' ? 'numeric' : undefined;
        if (setting.type === 'int') { input.min = '0'; input.step = '1'; }
      }
      input.id = `admin-${setting.key}`;
      input.value = setting.value;
      field.append(label, input);
      card.append(field);
      inputs.push({ setting, input });
    }
    const save = document.createElement('button');
    save.className = 'btn btn-primary';
    save.type = 'button';
    save.textContent = 'Uložit';
    save.addEventListener('click', async () => {
      save.disabled = true;
      let saved = 0;
      try {
        for (const { setting, input } of inputs) {
          const res = await api('/web/admin/settings', {
            method: 'POST',
            body: JSON.stringify({
              key: setting.key,
              scope: setting.scope,
              domain_id: group.domain_id ?? null,
              value: input.value,
            }),
          });
          input.value = res.value;
          saved++;
        }
        announce(`Uloženo (${saved} ${saved === 1 ? 'nastavení' : 'nastavení'}).`);
      } catch (err) {
        announce(err.message, 'error');
      } finally {
        save.disabled = false;
      }
    });
    card.append(save);
    groups.append(card);
  }
}

async function renderDomains() {
  let data;
  try {
    data = await api('/web/admin/domains');
  } catch (err) {
    announce(err.message, 'error');
    return;
  }
  const list = $('domain-list');
  list.replaceChildren();
  for (const domain of data.domains) {
    const row = document.createElement('div');
    row.className = 'domain-row';
    const head = document.createElement('div');
    head.className = 'domain-head';
    const name = document.createElement('strong');
    name.textContent = domain.host;
    head.append(name);
    if (domain.is_default) {
      const badge = document.createElement('span');
      badge.className = 'badge';
      badge.textContent = 'výchozí';
      head.append(badge);
    }
    const users = document.createElement('span');
    users.className = 'domain-users';
    users.textContent = `${domain.users} ${domain.users === 1 ? 'uživatel' : (domain.users < 5 ? 'uživatelé' : 'uživatelů')}`;
    head.append(users);
    row.append(head);

    if (domain.can_edit) {
      const wrap = document.createElement('div');
      wrap.className = 'domain-edit';
      const input = document.createElement('input');
      input.type = 'url';
      input.value = domain.base_url || '';
      input.placeholder = 'https://…';
      input.setAttribute('aria-label', `Základní URL domény ${domain.host}`);
      const save = document.createElement('button');
      save.className = 'btn';
      save.type = 'button';
      save.textContent = 'Uložit URL';
      save.addEventListener('click', async () => {
        save.disabled = true;
        try {
          const res = await api('/web/admin/domains/settings', {
            method: 'POST',
            body: JSON.stringify({ domain_id: domain.id, base_url: input.value }),
          });
          input.value = res.base_url;
          announce(`URL domény ${domain.host} uloženo.`);
        } catch (err) {
          announce(err.message, 'error');
        } finally {
          save.disabled = false;
        }
      });
      wrap.append(input, save);
      row.append(wrap);
    } else {
      const muted = document.createElement('p');
      muted.className = 'hint';
      muted.textContent = domain.base_url ? domain.base_url : 'bez nastaveného URL';
      row.append(muted);
    }
    list.append(row);
  }
  $('domain-add-form').classList.toggle('hidden', !data.domains.some((d) => d.can_add));
}

async function renderUsers(domainId) {
  const picker = $('users-domain');
  const list = $('users-list');
  let domains = [];
  if (domainId === undefined) {
    try {
      const d = await api('/web/admin/domains');
      domains = d.domains;
    } catch (err) {
      announce(err.message, 'error');
      return;
    }
    if (picker.options.length !== domains.length) {
      picker.replaceChildren(...domains.map((d) => new Option(d.host, String(d.id))));
    }
    domainId = picker.value || (domains[0] && domains[0].id);
    picker.onchange = () => renderUsers(Number(picker.value));
  }
  picker.parentElement.classList.toggle('hidden', picker.options.length < 2);
  let data;
  try {
    data = await api(`/web/admin/users?domain_id=${domainId}`);
  } catch (err) {
    announce(err.message, 'error');
    return;
  }
  list.replaceChildren();
  for (const user of data.users) {
    const row = document.createElement('div');
    row.className = 'domain-row';
    const head = document.createElement('div');
    head.className = 'domain-head';
    const name = document.createElement('strong');
    name.textContent = user.is_self ? `${user.username} (vy)` : user.username;
    head.append(name);
    if (user.role !== 'user') {
      const badge = document.createElement('span');
      badge.className = 'badge';
      badge.textContent = user.role === 'superadmin' ? 'super admin' : 'doménový admin';
      head.append(badge);
    }
    if (user.disabled) {
      const badge = document.createElement('span');
      badge.className = 'badge badge-muted';
      badge.textContent = 'zakázán';
      head.append(badge);
    }
    if (user.email) {
      const mail = document.createElement('span');
      mail.className = 'domain-users';
      mail.textContent = user.email;
      head.append(mail);
    }
    row.append(head);

    if (!user.is_self) {
      const actions = document.createElement('div');
      actions.className = 'domain-edit';

      if (data.can_manage_roles) {
        const role = document.createElement('select');
        role.setAttribute('aria-label', `Role uživatele ${user.username}`);
        for (const [value, label] of [['user', 'uživatel'], ['domain_admin', 'doménový admin'], ['superadmin', 'super admin']]) {
          role.append(new Option(label, value, false, user.role === value));
        }
        role.addEventListener('change', async () => {
          try {
            await api('/web/admin/users/role', {
              method: 'POST',
              body: JSON.stringify({ user_id: user.id, role: role.value }),
            });
            announce(`Role ${user.username} změněna.`);
          } catch (err) {
            announce(err.message, 'error');
          }
          renderUsers(Number(domainId));
        });
        actions.append(role);
      }

      const pass = document.createElement('input');
      pass.type = 'password';
      pass.placeholder = 'nové heslo';
      pass.setAttribute('aria-label', `Nové heslo pro ${user.username}`);
      const passBtn = document.createElement('button');
      passBtn.className = 'btn';
      passBtn.type = 'button';
      passBtn.textContent = 'Nastavit heslo';
      passBtn.addEventListener('click', async () => {
        if (pass.value.length < 8) {
          announce('Heslo musí mít alespoň 8 znaků.', 'error');
          return;
        }
        try {
          await api('/web/admin/users/password', {
            method: 'POST',
            body: JSON.stringify({ user_id: user.id, password: pass.value }),
          });
          pass.value = '';
          announce(`Heslo ${user.username} nastaveno.`);
        } catch (err) {
          announce(err.message, 'error');
        }
      });
      actions.append(pass, passBtn);

      const toggle = document.createElement('button');
      toggle.className = 'btn btn-ghost';
      toggle.type = 'button';
      toggle.textContent = user.disabled ? 'Povolit' : 'Zakázat';
      toggle.addEventListener('click', async () => {
        try {
          await api('/web/admin/users/disabled', {
            method: 'POST',
            body: JSON.stringify({ user_id: user.id, disabled: user.disabled ? 'false' : 'true' }),
          });
          announce(`${user.username} ${user.disabled ? 'povolen' : 'zakázán'}.`);
        } catch (err) {
          announce(err.message, 'error');
        }
        renderUsers(Number(domainId));
      });
      actions.append(toggle);
      row.append(actions);
    }
    list.append(row);
  }
}

/* ---------- Home timeline and conversations ---------- */

const timelineList = $('timeline-list');
const timelineHint = $('timeline-hint');
const timelineSentinel = $('timeline-sentinel');
let timelineLoading = false;
let timelineExhausted = false;

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;

  return node;
}

function formatTime(iso) {
  const date = new Date(iso);

  return Number.isNaN(date.getTime()) ? '' : date.toLocaleString('cs-CZ', { dateStyle: 'medium', timeStyle: 'short' });
}

/* Server content is HTML (own renderer or federated ActivityPub payloads);
   strip scripts, event handlers and javascript: URLs before inserting. */
function safeContent(html) {
  const doc = new DOMParser().parseFromString(html || '', 'text/html');
  for (const node of [...doc.body.querySelectorAll('script, style, iframe, object, embed, link, meta')]) {
    node.remove();
  }
  for (const node of [...doc.body.querySelectorAll('*')]) {
    for (const attr of [...node.attributes]) {
      const value = (attr.value || '').trim().toLowerCase();
      if (/^on/i.test(attr.name) || (attr.name === 'href' && value.startsWith('javascript:'))) {
        node.removeAttribute(attr.name);
      }
    }
  }

  return doc.body;
}

function nameOf(account) {
  if (!account) return '';

  return account.display_name || account.username;
}

/* Other cards in the same list may show the same status (the original
   plus boost wrappers); keep their action buttons in sync. */
function syncStatusButtons(list, originalId, updated, exceptNode) {
  if (!list) return;
  for (const node of [...list.querySelectorAll('.post')]) {
    if (node === exceptNode) continue;
    const refers = node.dataset.statusId === String(originalId) || node.dataset.boostOf === String(originalId);
    if (!refers) continue;
    // Keep the node's live data in sync too, so the next click acts on
    // the current state instead of the stale one.
    if (node.statusData) {
      const target = node.statusData.reblog || node.statusData;
      target.favourited = !!updated.favourited;
      target.favourites_count = updated.favourites_count ?? target.favourites_count;
      target.reblogged = !!updated.reblogged;
      target.reblogs_count = updated.reblogs_count ?? target.reblogs_count;
    }
    const fav = [...node.querySelectorAll('.post-action')].find((b) => b.textContent.includes('Oblíbit'));
    if (fav) {
      fav.textContent = `${updated.favourited ? '★' : '☆'} Oblíbit${updated.favourites_count ? ` (${updated.favourites_count})` : ''}`;
      fav.classList.toggle('post-action-active', !!updated.favourited);
    }
    const boost = [...node.querySelectorAll('.post-action')].find((b) => b.textContent.includes('Boostovat'));
    if (boost) {
      boost.textContent = `${updated.reblogged ? '⇈' : '↻'} Boostovat${updated.reblogs_count ? ` (${updated.reblogs_count})` : ''}`;
      boost.classList.toggle('post-action-active', !!updated.reblogged);
    }
  }
}

async function toggleFavourite(article) {
  const status = article.statusData;
  const shown = status.reblog || status;
  try {
    const updated = await api(`/web/statuses/${status.id}/${shown.favourited ? 'unfavourite' : 'favourite'}`, { method: 'POST' });
    applyStatusUpdate(article, status, updated, 'favourite');
    syncStatusButtons(article.closest('.timeline'), shown.id, updated.reblog || updated, article);
  } catch (err) {
    announce(err.message, 'error');
  }
}

/* Boost/unboost; unboosting removes the viewer's own boost wrapper from
   the list so the timeline reflects the change immediately. */
async function toggleBoost(article) {
  const status = article.statusData;
  const shown = status.reblog || status;
  const wasBoosted = !!shown.reblogged;
  try {
    const updated = await api(`/web/statuses/${status.id}/${wasBoosted ? 'unreblog' : 'reblog'}`, { method: 'POST' });
    if (!wasBoosted) {
      applyStatusUpdate(article, status, updated, 'reblog');

      return;
    }
    // The unboost invalidates the viewer's boost wrappers of this
    // original anywhere in the current list (the timeline shows the boost
    // as its own card), not only the node the button lives on.
    const list = article.closest('.timeline');
    if (list) {
      for (const node of [...list.querySelectorAll('.post')]) {
        if (node.dataset.boostOf === String(shown.id)
          && node.dataset.boostAuthor === String(viewer ? viewer.accountId : '')) {
          node.remove();
        }
      }
    }
    syncStatusButtons(list, shown.id, updated.reblog || updated, article);
    if (status.reblog !== null && article.isConnected === false) {
      announce('Boost zrušen.');

      return;
    }
    applyStatusUpdate(article, status, updated, 'reblog');
    announce('Boost zrušen.');
  } catch (err) {
    announce(err.message, 'error');
  }
}

/* The signed-in viewer: account id and role drive the post menu items. */
let viewer = null;

/* May the viewer delete this status? Own post always; a local post for
   superadmins and for domain admins on their own domain. */
function canDeleteStatus(status) {
  if (!viewer) return false;
  const account = (status.reblog || status).account;
  if (!account) return false;
  if (String(account.id) === String(viewer.accountId)) return true;
  if (account.is_remote) return false;
  if (viewer.role === 'superadmin') return true;
  if (viewer.role === 'domain_admin') {
    // Local authors from another domain carry "@host" in acct.
    return !String(account.acct || account.username).includes('@');
  }

  return false;
}

function openPostMenu(anchorBtn, article, status, { inThread }) {
  const shown = status.reblog || status;
  const items = [];
  items.push({
    label: `${shown.favourited ? '★ Zrušit oblíbení' : '☆ Oblíbit'}${shown.favourites_count ? ` (${shown.favourites_count})` : ''}`,
    run: () => toggleFavourite(article),
  });
  items.push({
    label: `${shown.reblogged ? '⇈ Zrušit boost' : '↻ Boostovat'}${shown.reblogs_count ? ` (${shown.reblogs_count})` : ''}`,
    run: () => toggleBoost(article),
  });
  items.push({
    label: `💬 Otevřít konverzaci${shown.replies_count ? ` (${shown.replies_count})` : ''}`,
    run: () => openThread(shown.id),
  });
  if (canDeleteStatus(status)) {
    items.push({
      label: '🗑 Smazat',
      danger: true,
      run: async () => {
        await api(`/web/statuses/${status.id}`, { method: 'DELETE' });
        article.remove();
        announce('Příspěvek smazán.');
      },
    });
  }
  openActionMenu(anchorBtn, items);
}

/* Hashtag links inside post content: local posts open the in-app tag page
   directly; remote posts open a small menu (local page vs their instance). */
function closeTagMenu() {
  document.getElementById('tag-menu')?.remove();
}

/* A small popover menu anchored to the given element; the shared machinery
   behind the hashtag menu and the post action menu. */
function openActionMenu(anchor, items) {
  closeTagMenu();
  const menu = el('div', 'tag-menu');
  menu.id = 'tag-menu';
  menu.setAttribute('role', 'menu');
  for (const item of items) {
    const btn = el('button', item.danger ? 'tag-menu-item tag-menu-item-danger' : 'tag-menu-item');
    btn.type = 'button';
    btn.setAttribute('role', 'menuitem');
    btn.textContent = item.label;
    btn.addEventListener('click', (event) => {
      event.stopPropagation();
      closeTagMenu();
      item.run();
    });
    menu.append(btn);
  }
  const rect = anchor.getBoundingClientRect();
  document.body.append(menu);
  // Keep the menu inside the viewport; flip above the anchor when needed.
  const left = Math.max(8, Math.min(rect.left, window.innerWidth - menu.offsetWidth - 8));
  const top = rect.bottom + 4 + menu.offsetHeight > window.innerHeight
    ? Math.max(8, rect.top - menu.offsetHeight - 4)
    : rect.bottom + 4;
  menu.style.left = `${left}px`;
  menu.style.top = `${top}px`;
  setTimeout(() => document.addEventListener('click', closeTagMenu, { once: true }), 0);
}

function openTagMenu(link, tag, remoteHost) {
  const items = [
    { label: 'Místní stránka hashtagu', run: () => openTag(tag, { push: true }) },
  ];
  if (remoteHost) {
    items.push({
      label: 'Vzdálená stránka hashtagu',
      run: () => window.open(`https://${remoteHost}/tags/${encodeURIComponent(tag)}`, '_blank', 'noopener'),
    });
  }
  openActionMenu(link, items);
}

function linkifyHashtags(container, isRemote, remoteHost) {
  const walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT);
  const textNodes = [];
  while (walker.nextNode()) {
    if (!walker.currentNode.parentElement?.closest('a')) {
      textNodes.push(walker.currentNode);
    }
  }
  const pattern = /(^|[\s.,;:!?()\[\]"'<>])#([\p{L}\p{N}_]{1,64})/gu;
  for (const node of textNodes) {
    const text = node.nodeValue;
    if (!text.includes('#')) continue;
    const fragment = document.createDocumentFragment();
    let last = 0;
    let match;
    let found = false;
    while ((match = pattern.exec(text)) !== null) {
      const start = match.index + match[1].length;
      const tag = match[2];
      fragment.append(text.slice(last, start));
      const link = el('a', 'tag-link');
      link.textContent = `#${tag}`;
      link.href = `/tags/${encodeURIComponent(tag)}`;
      link.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopPropagation();
        if (isRemote) {
          openTagMenu(link, tag, remoteHost);
        } else {
          openTag(tag, { push: true });
        }
      });
      fragment.append(link);
      last = start + match[0].length - match[1].length;
      found = true;
    }
    if (found) {
      fragment.append(text.slice(last));
      node.replaceWith(fragment);
    }
  }
}

function renderStatusNode(status, { inThread = false } = {}) {
  const shown = status.reblog || status;
  const article = el('article', 'post');
  article.dataset.statusId = status.id;
  article.statusData = status;
  if (status.reblog) {
    article.dataset.boostOf = String((status.reblog).id);
    article.dataset.boostAuthor = String(status.account ? status.account.id : '');
    article.append(el('p', 'post-boost', `${nameOf(status.account)} boostoval(a)`));
  }
  const head = el('div', 'post-head');
  const avatar = el('img', 'post-avatar');
  avatar.src = (shown.account && shown.account.avatar) || '/media/default_avatar.png';
  avatar.alt = 'Avatar';
  avatar.loading = 'lazy';
  // Remote accounts link out to their profile on their home instance;
  // local profiles get their own page in a later step.
  const account = shown.account;
  const remoteProfile = account && account.is_remote && account.url ? account.url : null;
  const meta = el('div', 'post-meta');
  if (remoteProfile) {
    const profileLink = el('a', 'post-profile');
    profileLink.href = remoteProfile;
    profileLink.target = '_blank';
    profileLink.rel = 'noopener noreferrer';
    profileLink.append(
      el('strong', 'post-author', nameOf(account)),
      el('span', 'post-acct', `@${account.acct || account.username}`)
    );
    profileLink.addEventListener('click', (event) => event.stopPropagation());
    meta.append(profileLink);
    const avatarLink = el('a', 'post-avatar-link');
    avatarLink.href = remoteProfile;
    avatarLink.target = '_blank';
    avatarLink.rel = 'noopener noreferrer';
    avatarLink.append(avatar);
    avatarLink.addEventListener('click', (event) => event.stopPropagation());
    head.append(avatarLink, meta);
  } else {
    // Local accounts open the in-app profile page.
    const openLocal = (ev) => {
      ev.stopPropagation();
      openProfile(account.username, { push: true });
    };
    if (account) {
      const profileLink = el('button', 'post-profile post-profile-local');
      profileLink.type = 'button';
      profileLink.append(
        el('strong', 'post-author', nameOf(account)),
        el('span', 'post-acct', `@${account.acct || account.username}`)
      );
      profileLink.addEventListener('click', openLocal);
      meta.append(profileLink);
      const avatarBtn = el('button', 'post-avatar-link post-profile-local');
      avatarBtn.type = 'button';
      avatarBtn.append(avatar);
      avatarBtn.addEventListener('click', openLocal);
      head.append(avatarBtn, meta);
    } else {
      meta.append(el('strong', 'post-author', nameOf(account)));
      meta.append(el('span', 'post-acct', ''));
      head.append(avatar, meta);
    }
  }
  const time = el('time', 'post-time', formatTime(shown.created_at));
  time.dateTime = shown.created_at;
  meta.append(time);
  article.append(head);
  const content = el('div', 'post-content');
  content.append(safeContent(shown.content));
  article.append(content);
  const remoteHost = account && account.is_remote && account.url
    ? new URL(account.url).host
    : null;
  if (account && account.is_remote) {
    linkifyHashtags(content, true, remoteHost);
    // Federated content arrives as HTML whose hashtags are already links to
    // the remote instance; intercept them and offer the tag menu instead of
    // navigating away.
    content.addEventListener('click', (event) => {
      const link = event.target.closest('a[href]');
      if (!link || link.classList.contains('tag-link')) return;
      let href = link.getAttribute('href') || '';
      try {
        href = decodeURIComponent(href);
      } catch (e) { /* keep raw */ }
      let tag = null;
      const match = href.match(/\/tags\/([\p{L}\p{N}_]{1,64})/u);
      if (match) {
        tag = match[1];
      } else if (link.getAttribute('rel') === 'tag' || link.classList.contains('hashtag')) {
        tag = (link.textContent || '').replace(/^#/, '').trim();
      }
      if (!tag || !/^[\p{L}\p{N}_]{1,64}$/u.test(tag)) return;
      event.preventDefault();
      event.stopPropagation();
      openTagMenu(link, tag, remoteHost);
    });
  } else {
    linkifyHashtags(content, false, null);
  }

  const media = shown.media_attachments || [];
  if (media.length > 0) {
    const wrap = el('div', 'post-media');
    for (const att of media) {
      if (att.type === 'image') {
        const img = el('img', 'post-media-img');
        img.src = att.preview_url || att.url;
        img.alt = att.description || 'Obrázek v příspěvku';
        img.loading = 'lazy';
        img.addEventListener('click', (event) => {
          event.stopPropagation();
          openLightbox(att.url, img.alt);
        });
        wrap.append(img);
      } else {
        const link = el('a', 'post-media-link', att.type === 'video' ? '▶ video' : '♪ audio');
        link.href = att.url;
        link.target = '_blank';
        link.rel = 'noopener';
        wrap.append(link);
      }
    }
    article.append(wrap);
  }

  if (viewer !== null) {
    const actions = el('div', 'post-actions');
    const favBtn = el('button', 'btn btn-ghost post-action');
    favBtn.type = 'button';
    favBtn.textContent = `${shown.favourited ? '★' : '☆'} Oblíbit${shown.favourites_count ? ` (${shown.favourites_count})` : ''}`;
    favBtn.classList.toggle('post-action-active', !!shown.favourited);
    favBtn.addEventListener('click', (event) => {
      event.stopPropagation();
      toggleFavourite(article);
    });
    actions.append(favBtn);

    const boostBtn = el('button', 'btn btn-ghost post-action');
    boostBtn.type = 'button';
    boostBtn.textContent = `${shown.reblogged ? '⇈' : '↻'} Boostovat${shown.reblogs_count ? ` (${shown.reblogs_count})` : ''}`;
    boostBtn.classList.toggle('post-action-active', !!shown.reblogged);
    boostBtn.addEventListener('click', (event) => {
      event.stopPropagation();
      toggleBoost(article);
    });
    actions.append(boostBtn);

    if (!inThread && (shown.replies_count || 0) > 0) {
      const convBtn = el('button', 'btn btn-ghost post-action');
      convBtn.type = 'button';
      convBtn.textContent = `💬 Konverzace (${shown.replies_count})`;
      convBtn.addEventListener('click', (event) => {
        event.stopPropagation();
        openThread(shown.id);
      });
      actions.append(convBtn);
    }

    const menuBtn = el('button', 'btn btn-ghost post-action post-menu-btn');
    menuBtn.type = 'button';
    menuBtn.setAttribute('aria-label', 'Akce s příspěvkem');
    menuBtn.setAttribute('aria-haspopup', 'menu');
    menuBtn.append(document.createTextNode('⋯'), el('span', 'post-menu-label', ' Akce'));
    menuBtn.addEventListener('click', (event) => {
      event.stopPropagation();
      openPostMenu(menuBtn, article, status, { inThread });
    });
    actions.append(menuBtn);
    article.append(actions);
  }

  if (!inThread) {
    article.addEventListener('click', () => openThread(shown.id));
    article.classList.add('post-clickable');
  }

  return article;
}

/* Merge the server's post-action response into the node's status and re-render. */
function applyStatusUpdate(article, status, updated, kind) {
  if (status.reblog) {
    const target = updated.reblog || updated;
    status.reblog = { ...status.reblog };
    if (kind === 'favourite') {
      status.reblog.favourited = updated.favourited;
      status.reblog.favourites_count = updated.favourites_count;
    } else {
      status.reblog.reblogged = target.reblogged;
      status.reblog.reblogs_count = Math.max(0, (target.reblogs_count ?? status.reblog.reblogs_count));
      status.reblogged = !!target.reblogged;
    }
  } else if (kind === 'favourite') {
    status.favourited = updated.favourited;
    status.favourites_count = updated.favourites_count;
  } else {
    const target = updated.reblog || updated;
    status.reblogged = !!updated.reblogged;
    status.reblogs_count = Math.max(0, target.reblogs_count ?? status.reblogs_count);
  }
  article.replaceWith(renderStatusNode(status, { inThread: article.closest('#thread-list') !== null }));
}

async function loadTimeline() {
  if (timelineLoading || timelineExhausted) return;
  timelineLoading = true;
  const last = timelineList.lastElementChild;
  const maxId = last ? last.dataset.statusId : null;
  try {
    const data = await api(`/web/timeline${maxId ? `?max_id=${maxId}` : ''}`);
    const statuses = data.statuses || [];
    for (const status of statuses) {
      timelineList.append(renderStatusNode(status));
    }
    if (statuses.length === 0) {
      timelineExhausted = true;
      timelineHint.textContent = maxId ? 'Starší příspěvky už nejsou.' : 'Žádné příspěvky — sledujte ostatní účty, aby se tu něco objevilo.';
      timelineHint.hidden = false;
    }
  } catch (err) {
    announce(err.message, 'error');
  } finally {
    timelineLoading = false;
  }
}

function resetTimeline() {
  timelineList.replaceChildren();
  timelineHint.hidden = true;
  timelineExhausted = false;
  timelineLoading = false;
  loadTimeline();
}

new IntersectionObserver((entries) => {
  if (entries.some((entry) => entry.isIntersecting)) loadTimeline();
}, { rootMargin: '300px' }).observe(timelineSentinel);

/* Image lightbox: shows the full image at most as large as the window
   (natural size when it fits). Closes on click anywhere or Escape. */
function openLightbox(src, alt) {
  $('lightbox-img').src = src;
  $('lightbox-img').alt = alt || '';
  $('lightbox').classList.remove('hidden');
}

function closeLightbox() {
  $('lightbox').classList.add('hidden');
  $('lightbox-img').removeAttribute('src');
}

$('lightbox').addEventListener('click', closeLightbox);
document.addEventListener('keydown', (event) => {
  if (event.key === 'Escape' && !$('lightbox').classList.contains('hidden')) {
    closeLightbox();
  }
});

async function openThread(id) {
  try {
    const data = await api(`/web/thread/${id}`);
    const list = $('thread-list');
    list.replaceChildren();
    for (const status of [...(data.ancestors || []), data.status, ...(data.descendants || [])]) {
      list.append(renderStatusNode(status, { inThread: true }));
    }
    show('thread');
    window.scrollTo(0, 0);
  } catch (err) {
    announce(err.message, 'error');
  }
}

$('thread-back').addEventListener('click', () => {
  show('home');
});

/* ---------- Local profile page (card and /@username URL) ---------- */

let signedIn = false;
let profileState = { username: null, loading: false, exhausted: false };

/* Client-side routes: /@username (local profile), /tags/name (hashtag). */
function currentRoute() {
  let path = location.pathname;
  try {
    path = decodeURIComponent(path);
  } catch (e) { /* keep raw */ }
  let match = path.match(/^\/@([A-Za-z0-9_.\-]+)/);
  if (match) {
    return { type: 'profile', name: match[1] };
  }
  match = path.match(/^\/tags\/([\p{L}\p{N}_]{1,64})/u);
  if (match) {
    return { type: 'tag', name: match[1] };
  }

  return null;
}

function openRoute(route) {
  if (route === null) {
    show(signedIn ? 'home' : 'login');

    return;
  }
  if (route.type === 'profile') {
    openProfile(route.name);
  } else {
    openTag(route.name);
  }
}

async function openProfile(username, { push = false } = {}) {
  // Capture the scroll position before any view switch shrinks the page
  // (scroll anchoring would otherwise move it first).
  const savedScroll = window.scrollY;
  if (push) {
    history.replaceState({ scroll: savedScroll }, '', location.href);
    history.pushState({ fedijetProfile: username }, '', `/@${encodeURIComponent(username)}`);
  }
  try {
    const data = await api(`/web/profile/${encodeURIComponent(username)}`);
    profileState = { username, loading: false, exhausted: false };
    renderProfileView(data);
    show('profile');
    window.scrollTo(0, 0);
  } catch (err) {
    announce(err.message, 'error');
  }
}

function renderProfileView(data) {
  const a = data.account || {};
  $('profile-header').src = a.header || '/media/default_header.png';
  $('profile-avatar').src = a.avatar || '/media/default_avatar.png';
  $('profile-name').textContent = a.display_name || a.username || '';
  $('profile-acct').textContent = `@${a.acct || a.username || ''}`;
  $('profile-year').textContent = a.created_at ? new Date(a.created_at).getFullYear() : '';
  $('profile-counts').replaceChildren();
  for (const [label, value] of [['Příspěvky', a.statuses_count ?? 0], ['Sledující', a.followers_count ?? 0], ['Sledovaní', a.following_count ?? 0]]) {
    const item = el('span', 'profile-count');
    item.append(el('strong', '', String(value)), ` ${label}`);
    $('profile-counts').append(item);
  }
  const note = $('profile-note');
  note.replaceChildren(safeContent(a.note || ''));
  const list = $('profile-list');
  list.replaceChildren();
  for (const status of data.statuses || []) {
    list.append(renderStatusNode(status, { inThread: !signedIn }));
  }
  if ((data.statuses || []).length === 0) {
    profileState.exhausted = true;
    $('profile-hint').textContent = 'Žádné příspěvky.';
    $('profile-hint').hidden = false;
  } else {
    $('profile-hint').hidden = true;
  }
}

async function loadMoreProfile() {
  if (profileState.loading || profileState.exhausted || !profileState.username) return;
  profileState.loading = true;
  const last = $('profile-list').lastElementChild;
  const maxId = last ? last.dataset.statusId : null;
  try {
    const data = await api(`/web/profile/${encodeURIComponent(profileState.username)}${maxId ? `?max_id=${maxId}` : ''}`);
    for (const status of data.statuses || []) {
      $('profile-list').append(renderStatusNode(status, { inThread: !signedIn }));
    }
    if ((data.statuses || []).length === 0) {
      profileState.exhausted = true;
      $('profile-hint').textContent = 'Starší příspěvky už nejsou.';
      $('profile-hint').hidden = false;
    }
  } catch (err) {
    announce(err.message, 'error');
  } finally {
    profileState.loading = false;
  }
}

new IntersectionObserver((entries) => {
  if (entries.some((entry) => entry.isIntersecting)) loadMoreProfile();
}, { rootMargin: '300px' }).observe($('profile-sentinel'));

$('profile-back').addEventListener('click', () => {
  if (history.state && history.state.fedijetProfile) {
    history.back();
  } else {
    if (location.pathname !== '/') history.pushState({}, '', '/');
    show(signedIn ? 'home' : 'login');
  }
});

/* ---------- Hashtag page (card and /tags/name URL) ---------- */

let tagState = { name: null, loading: false, exhausted: false };

async function openTag(name, { push = false } = {}) {
  const savedScroll = window.scrollY;
  if (push) {
    history.replaceState({ scroll: savedScroll }, '', location.href);
    history.pushState({ fedijetTag: name }, '', `/tags/${encodeURIComponent(name)}`);
  }
  try {
    const data = await api(`/web/tags/${encodeURIComponent(name)}`);
    tagState = { name, loading: false, exhausted: false };
    $('tag-name').textContent = `#${data.tag || name}`;
    const list = $('tag-list');
    list.replaceChildren();
    for (const status of data.statuses || []) {
      list.append(renderStatusNode(status, { inThread: !signedIn }));
    }
    if ((data.statuses || []).length === 0) {
      tagState.exhausted = true;
      $('tag-hint').textContent = 'Žádné příspěvky s tímto hashtagem.';
      $('tag-hint').hidden = false;
    } else {
      $('tag-hint').hidden = true;
    }
    show('tag');
    window.scrollTo(0, 0);
  } catch (err) {
    announce(err.message, 'error');
  }
}

async function loadMoreTag() {
  if (tagState.loading || tagState.exhausted || !tagState.name) return;
  tagState.loading = true;
  const last = $('tag-list').lastElementChild;
  const maxId = last ? last.dataset.statusId : null;
  try {
    const data = await api(`/web/tags/${encodeURIComponent(tagState.name)}${maxId ? `?max_id=${maxId}` : ''}`);
    for (const status of data.statuses || []) {
      $('tag-list').append(renderStatusNode(status, { inThread: !signedIn }));
    }
    if ((data.statuses || []).length === 0) {
      tagState.exhausted = true;
      $('tag-hint').textContent = 'Starší příspěvky už nejsou.';
      $('tag-hint').hidden = false;
    }
  } catch (err) {
    announce(err.message, 'error');
  } finally {
    tagState.loading = false;
  }
}

new IntersectionObserver((entries) => {
  if (entries.some((entry) => entry.isIntersecting)) loadMoreTag();
}, { rootMargin: '300px' }).observe($('tag-sentinel'));

$('tag-back').addEventListener('click', () => {
  if (history.state && history.state.fedijetTag) {
    history.back();
  } else {
    if (location.pathname !== '/') history.pushState({}, '', '/');
    show(signedIn ? 'home' : 'login');
  }
});

/* Anonymous visitors on a profile page get a sign-in shortcut. */
$('login-nav-btn').addEventListener('click', () => {
  if (location.pathname !== '/') history.pushState({}, '', '/');
  show('login');
});

window.addEventListener('popstate', (event) => {
  openRoute(currentRoute());
  if (event.state && typeof event.state.scroll === 'number') {
    window.scrollTo(0, event.state.scroll);
  }
});

function renderProfile(profile) {
  // textContent everywhere — no HTML injection from server data.
  $('settings-who').textContent = `@${profile.username}@${profile.domain}`;
  $('profile-display-name').value = profile.display_name || '';
  $('profile-note').value = profile.note || '';
  $('profile-locked').checked = !!profile.locked;
  $('profile-bot').checked = !!profile.bot;
  $('profile-language').value = profile.default_language || '';
  $('profile-email').value = profile.email || '';
  if (profile.avatar) {
    $('avatar-preview').src = profile.avatar;
    $('avatar-remove').hidden = false;
  } else {
    $('avatar-preview').src = '/media/default_avatar.png';
    $('avatar-remove').hidden = true;
  }
  if (profile.header) {
    $('header-preview').src = profile.header;
    $('header-remove').hidden = false;
  } else {
    $('header-preview').src = '/media/default_header.png';
    $('header-remove').hidden = true;
  }
}

async function boot() {
  if (new URLSearchParams(location.search).get('reset') === 'invalid') {
    history.replaceState(null, '', location.pathname);
    announce('Odkaz pro přihlášení není platný nebo již vypršel.', 'error');
  }
  try {
    const profile = await api('/web/session');
    signedIn = true;
    viewer = { accountId: profile.account_id, role: profile.role };
    renderProfile(profile);
    renderAdmin(profile);
    resetTimeline();
    showSection('user');
    showTab('user', 'profile');
    const route = currentRoute();
    if (route !== null) {
      openRoute(route);
    } else {
      show('home');
    }
  } catch (err) {
    signedIn = false;
    viewer = null;
    if (err.status !== 401) {
      announce(err.message, 'error');
    }
    $('login-domain').textContent = location.host;
    const route = currentRoute();
    if (route !== null) {
      $('login-nav-btn').classList.remove('hidden');
      openRoute(route);
    } else {
      show('login');
    }
  }
}

$('login-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const button = $('login-submit');
  button.disabled = true;
  try {
    const profile = await api('/web/login', {
      method: 'POST',
      body: JSON.stringify({
        username: $('login-username').value,
        password: $('login-password').value,
      }),
    });
    $('login-password').value = '';
    signedIn = true;
    viewer = { accountId: profile.account_id, role: profile.role };
    $('login-nav-btn').classList.add('hidden');
    renderProfile(profile);
    renderAdmin(profile);
    resetTimeline();
    show('home');
    showSection('user');
    showTab('user', 'profile');
    announce(`Přihlášeno jako @${profile.username}.`);
  } catch (err) {
    announce(err.message, 'error');
    $('login-password').focus();
  } finally {
    button.disabled = false;
  }
});

function showResetForm(show) {
  $('login-form').classList.toggle('hidden', show);
  $('reset-form').classList.toggle('hidden', !show);
  (show ? $('reset-email') : $('login-username')).focus();
}

$('login-forgot').addEventListener('click', () => showResetForm(true));
$('reset-back').addEventListener('click', () => showResetForm(false));

$('reset-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const username = $('reset-username').value.trim();
  const email = $('reset-email').value.trim();
  if (!username || !email) {
    announce('Zadejte uživatelské jméno i e-mailovou adresu.', 'error');
    return;
  }
  const button = $('reset-submit');
  button.disabled = true;
  try {
    await api('/web/password/forgot', {
      method: 'POST',
      body: JSON.stringify({ username, email }),
    });
    announce('Pokud je adresa u účtu nastavená, poslali jsme na ni odkaz pro přihlášení.');
    showResetForm(false);
  } catch (err) {
    announce(err.message, 'error');
  } finally {
    button.disabled = false;
  }
});

$('profile-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const button = event.submitter || event.target.querySelector('button[type=submit]');
  button.disabled = true;
  const payload = () => JSON.stringify({
    display_name: $('profile-display-name').value,
    note: $('profile-note').value,
    locked: $('profile-locked').checked ? 'true' : 'false',
    bot: $('profile-bot').checked ? 'true' : 'false',
    default_language: $('profile-language').value,
    email: $('profile-email').value.trim(),
    email_confirmed: 'false',
  });
  try {
    let profile;
    try {
      profile = await api('/web/settings', { method: 'POST', body: payload() });
    } catch (err) {
      if (err.confirm) {
        const ok = window.confirm(`${err.message}\n\nOK = použít „${err.confirm.typed}“ přesně tak, jak je zadané.`);
        if (!ok) {
          if (err.confirm.suggestion && $('profile-email').value.trim().toLowerCase().endsWith('@' + err.confirm.typed)) {
            $('profile-email').value = $('profile-email').value.trim().slice(0, -(err.confirm.typed.length)) + err.confirm.suggestion;
          }
          announce('E-mailová adresa nebyla uložena.', 'error');
          return;
        }
        profile = await api('/web/settings', {
          method: 'POST',
          body: payload().replace('"email_confirmed":"false"', '"email_confirmed":"true"'),
        });
      } else {
        throw err;
      }
    }
    renderProfile(profile);
    announce('Profil uložen.');
  } catch (err) {
    announce(err.message, 'error');
  } finally {
    button.disabled = false;
  }
});

$('password-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const next = $('password-next').value;
  const confirm = $('password-confirm').value;
  for (const id of ['password-current', 'password-next', 'password-confirm']) {
    $(id).removeAttribute('aria-invalid');
  }
  if (next !== confirm) {
    $('password-confirm').setAttribute('aria-invalid', 'true');
    announce('Nová hesla se neshodují.', 'error');
    $('password-confirm').focus();
    return;
  }
  if (next.length < 8) {
    $('password-next').setAttribute('aria-invalid', 'true');
    announce('Nové heslo musí mít alespoň 8 znaků.', 'error');
    $('password-next').focus();
    return;
  }
  const button = event.submitter || event.target.querySelector('button[type=submit]');
  button.disabled = true;
  try {
    await api('/web/password', {
      method: 'POST',
      body: JSON.stringify({
        current: $('password-current').value,
        next,
        next_confirm: confirm,
      }),
    });
    $('password-current').value = '';
    $('password-next').value = '';
    $('password-confirm').value = '';
    announce('Heslo bylo změněno.');
  } catch (err) {
    if (err.status === 422) $('password-current').setAttribute('aria-invalid', 'true');
    announce(err.message, 'error');
  } finally {
    button.disabled = false;
  }
});

function wireProfileImage(kind) {
  const input = $(`${kind}-input`);
  const remove = $(`${kind}-remove`);
  input.addEventListener('change', async () => {
    const file = input.files && input.files[0];
    input.value = '';
    if (!file) return;
    if (!file.type.startsWith('image/')) {
      announce('Soubor není obrázek.', 'error');
      return;
    }
    const body = new FormData();
    body.append('file', file);
    try {
      const res = await api(`/web/${kind}`, { method: 'POST', body });
      $(`${kind}-preview`).src = res.url;
      remove.hidden = false;
      announce(kind === 'avatar' ? 'Avatar byl nahrán.' : 'Úvodní obrázek byl nahrán.');
    } catch (err) {
      announce(err.message, 'error');
    }
  });
  remove.addEventListener('click', async () => {
    try {
      await api(`/web/${kind}`, { method: 'DELETE' });
      $(`${kind}-preview`).src = `/media/default_${kind}.png`;
      remove.hidden = true;
      announce(kind === 'avatar' ? 'Avatar byl odstraněn.' : 'Úvodní obrázek byl odstraněn.');
    } catch (err) {
      announce(err.message, 'error');
    }
  });
}
wireProfileImage('avatar');
wireProfileImage('header');

$('user-add-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const domainId = $('users-domain').value;
  const username = $('user-add-name').value.trim();
  const password = $('user-add-password').value;
  const button = event.submitter || event.target.querySelector('button[type=submit]');
  button.disabled = true;
  try {
    await api('/web/admin/users', {
      method: 'POST',
      body: JSON.stringify({ domain_id: Number(domainId), username, password }),
    });
    $('user-add-name').value = '';
    $('user-add-password').value = '';
    announce(`Uživatel ${username} vytvořen.`);
    renderUsers(Number(domainId));
  } catch (err) {
    announce(err.message, 'error');
  } finally {
    button.disabled = false;
  }
});

$('domain-add-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const input = $('domain-add-host');
  const button = event.submitter || event.target.querySelector('button[type=submit]');
  button.disabled = true;
  try {
    await api('/web/admin/domains', {
      method: 'POST',
      body: JSON.stringify({ host: input.value.trim() }),
    });
    input.value = '';
    announce('Doména přidána.');
    renderDomains();
  } catch (err) {
    announce(err.message, 'error');
  } finally {
    button.disabled = false;
  }
});

$('logout-btn').addEventListener('click', async () => {
  try {
    await api('/web/logout', { method: 'POST' });
  } catch (err) { /* even on failure, drop to the login view */ }
  signedIn = false;
  viewer = null;
  if (location.pathname !== '/') history.pushState({}, '', '/');
  show('login');
  announce('Odhlášeno.');
});

$('theme-toggle').addEventListener('click', () => {
  const html = document.documentElement;
  const next = html.dataset.theme === 'light' ? 'dark' : 'light';
  html.dataset.theme = next;
  try { localStorage.setItem('fedijet-theme', next); } catch (e) {}
});

boot();
