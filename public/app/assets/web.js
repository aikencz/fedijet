/* Fedijet web client: session, profile settings and administration.
   No framework, no external dependencies; everything comes from this server. */

'use strict';

const $ = (id) => document.getElementById(id);

/* Two-level navigation: primary tabs switch views (user / admin),
   each view holds its own secondary tablist. */
const primary = [
  { id: 'user', tab: $('ptab-user'), view: $('view-user') },
  { id: 'admin', tab: $('ptab-admin'), view: $('view-admin') },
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
  $('view-user').classList.toggle('hidden', isLogin);
  $('view-admin').classList.toggle('hidden', isLogin);
  $('primary-tabs').hidden = isLogin;
  $('logout-btn').classList.toggle('hidden', isLogin);
  if (!isLogin) {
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
  const tab = $('ptab-admin');
  if (profile.role === 'user') {
    tab.hidden = true;
    return;
  }
  tab.hidden = false;
  showTab('admin', 'config');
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
    renderProfile(profile);
    renderAdmin(profile);
    show('user');
    showTab('user', 'profile');
  } catch (err) {
    if (err.status === 401) {
      $('login-domain').textContent = location.host;
      show('login');
    } else {
      announce(err.message, 'error');
      $('login-domain').textContent = location.host;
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
    renderProfile(profile);
    renderAdmin(profile);
    show('user');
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
