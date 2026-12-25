<?php
require_once APP_ROOT . '/lib/mod_users.php';
$systemUsers = system_users();
?>
<div class="page-header">
  <div><h1 class="page-title">Users</h1><p class="page-subtitle">Control-panel accounts, roles and local system accounts</p></div>
  <div class="page-actions"><button class="btn btn-primary" type="button" id="panelUserNew"><i data-lucide="user-plus"></i>Add panel user</button></div>
</div>

<div class="grid grid-4" style="margin-bottom:16px">
  <div class="stat-card"><div class="stat-top"><div class="stat-icon" style="background:color-mix(in srgb,var(--accent) 12%,transparent)"><i data-lucide="users" style="color:var(--blue-400)"></i></div></div><div class="stat-val" id="puTotal">–</div><div class="stat-label">Panel users</div></div>
  <div class="stat-card"><div class="stat-top"><div class="stat-icon" style="background:color-mix(in srgb,var(--ok) 12%,transparent)"><i data-lucide="shield-check" style="color:var(--emerald-400)"></i></div></div><div class="stat-val" id="puAdmins">–</div><div class="stat-label">Administrators</div></div>
  <div class="stat-card"><div class="stat-top"><div class="stat-icon" style="background:color-mix(in srgb,var(--violet) 12%,transparent)"><i data-lucide="key-round" style="color:var(--purple-400)"></i></div></div><div class="stat-val">4</div><div class="stat-label">Built-in roles</div></div>
  <div class="stat-card"><div class="stat-top"><div class="stat-icon" style="background:color-mix(in srgb,var(--warn) 12%,transparent)"><i data-lucide="user-cog" style="color:var(--orange-400)"></i></div></div><div class="stat-val"><?= count(array_filter($systemUsers, fn($u) => $u['human'])) ?></div><div class="stat-label">Linux login accounts</div></div>
</div>

<div class="tabs page-tabs" id="userTabs">
  <button class="tab active" type="button" data-tab-target="panelUsers" data-tab-hash="panel"><i data-lucide="shield-user"></i>Panel users</button>
  <button class="tab" type="button" data-tab-target="roleGuide" data-tab-hash="roles"><i data-lucide="key-square"></i>Role guide</button>
  <button class="tab" type="button" data-tab-target="systemUsers" data-tab-hash="system"><i data-lucide="server"></i>System accounts</button>
</div>
<div data-tab-panels>

<section class="card" data-tab-panel id="panelUsers">
  <div class="card-header"><div><h3>Control-panel access</h3><span class="muted">Accounts that can sign in to Nebula Panel</span></div></div>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>User</th><th>Role</th><th>Status</th><th>Last sign-in</th><th>Created</th><th class="actions-col"><span class="sr-only">Actions</span></th></tr></thead><tbody id="panelUserBody"><tr class="empty-row"><td colspan="6">Loading…</td></tr></tbody></table></div>
</section>

<section class="hidden" data-tab-panel id="roleGuide">
  <div class="grid grid-2" id="roleCards"></div>
</section>

<section class="card hidden" data-tab-panel id="systemUsers">
  <div class="card-header"><div><h3>Linux accounts</h3><span class="muted">Read-only operating-system account inventory</span></div>
    <div class="flex items-center gap-2" style="flex-wrap:wrap">
      <input class="input input-sm" id="sysUserFilter" type="search" placeholder="Filter accounts…" aria-label="Filter Linux accounts" style="width:200px">
      <div class="flex gap-1" role="group" aria-label="Account type"><button type="button" class="chip active" aria-pressed="true" data-sys-type="all">All</button><button type="button" class="chip" aria-pressed="false" data-sys-type="human">Login</button><button type="button" class="chip" aria-pressed="false" data-sys-type="system">System</button></div>
    </div></div>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Name</th><th>UID</th><th>Home</th><th>Shell</th><th>Groups</th><th>Type</th></tr></thead><tbody>
    <?php if (!$systemUsers): ?><tr class="empty-row"><td colspan="6">No account data (/etc/passwd is not readable).</td></tr><?php endif; ?>
    <?php foreach ($systemUsers as $u): ?><tr data-sys-user="<?= e($u['name']) ?>" data-sys-kind="<?= $u['human'] ? 'human' : 'system' ?>"><td style="font-weight:600"><?= e($u['name']) ?></td><td class="mono"><?= e($u['uid']) ?></td><td class="mono text-tertiary"><?= e($u['home']) ?></td><td class="mono text-tertiary"><?= e($u['shell']) ?></td><td><?php $groups = $u['human'] ? user_groups($u['name']) : []; if ($groups): ?><div class="port-list"><?php foreach ($groups as $g): ?><span class="badge badge-slate"><?= e($g) ?></span><?php endforeach; ?></div><?php else: ?>–<?php endif; ?></td><td><span class="badge <?= $u['human'] ? 'badge-blue' : 'badge-slate' ?>"><?= $u['human'] ? 'Login' : 'System' ?></span></td></tr><?php endforeach; ?>
  <tr class="empty-row hidden" id="sysUserNoMatch"><td colspan="6">No accounts match the filter.</td></tr>
  </tbody></table></div>
</section>
</div>

<div class="drawer-overlay hidden" id="panelUserDrawer"><div class="drawer">
  <div class="drawer-header"><div><strong id="puDrawerTitle">Add panel user</strong><div class="muted" id="puDrawerHint">Create an account that can sign in to the panel.</div></div><button class="icon-btn" type="button" data-close-user-drawer aria-label="Close" title="Close"><i data-lucide="x"></i></button></div>
  <div class="drawer-body">
    <form class="form-stack" id="puForm" novalidate>
    <input type="hidden" id="puId">
    <div><label class="field-label" for="puUsername">Username<span class="req" aria-hidden="true">*</span></label><input class="input" id="puUsername" required minlength="3" maxlength="64" pattern="[A-Za-z0-9_.\-]+" data-pattern-message="Use letters, numbers, dots, dashes or underscores." autocomplete="off"></div>
    <div><label class="field-label" for="puRole">Role</label><select class="select" id="puRole"></select><div class="field-help" id="puRoleHelp"></div></div>
    <div><label class="field-label" for="puPassword">Password<span class="req" aria-hidden="true" id="puPasswordReq">*</span> <span class="text-tertiary" style="font-weight:400" id="puPasswordHint"></span></label><input class="input" id="puPassword" type="password" minlength="12" maxlength="1024" autocomplete="new-password" aria-describedby="puPasswordHelp"><div class="field-help" id="puPasswordHelp">At least 12 characters.</div></div>
    <label class="flex items-center gap-2" style="font-size:13px"><input type="checkbox" id="puEnabled" checked>Allow this user to sign in</label>
    </form>
  </div>
  <div class="drawer-footer"><button class="btn btn-secondary" type="button" data-close-user-drawer>Cancel</button><button class="btn btn-primary" type="button" id="puSave"><i data-lucide="save"></i>Save user</button></div>
</div></div>

<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', () => {
  const { apiGet, apiPost, toast } = window.Nebula; let data = {users:[],roles:{},current_id:0};
  const make=(tag,cls,text)=>{const e=document.createElement(tag);if(cls)e.className=cls;if(text!==undefined)e.textContent=text;return e;};
  const drawer=document.getElementById('panelUserDrawer');
  const close=()=>drawer.classList.add('hidden');
  document.querySelectorAll('[data-close-user-drawer]').forEach(b=>b.addEventListener('click',close));
  // System account filter (text + login/system).
  let sysKind='all';const sysFilter=document.getElementById('sysUserFilter');
  const applySys=()=>{const q=(sysFilter?.value||'').trim().toLowerCase();let shown=0;document.querySelectorAll('[data-sys-user]').forEach(tr=>{const ok=(!q||tr.dataset.sysUser.toLowerCase().includes(q))&&(sysKind==='all'||tr.dataset.sysKind===sysKind);tr.classList.toggle('hidden',!ok);if(ok)shown++;});document.getElementById('sysUserNoMatch')?.classList.toggle('hidden',shown>0||!document.querySelector('[data-sys-user]'));};
  sysFilter?.addEventListener('input',applySys);
  document.querySelectorAll('[data-sys-type]').forEach(b=>b.addEventListener('click',()=>{sysKind=b.dataset.sysType;document.querySelectorAll('[data-sys-type]').forEach(x=>{x.classList.toggle('active',x===b);x.setAttribute('aria-pressed',x===b?'true':'false');});applySys();}));
  function open(user=null){document.getElementById('puDrawerTitle').textContent=user?'Edit panel user':'Add panel user';document.getElementById('puId').value=user?.id||'';document.getElementById('puUsername').value=user?.username||'';document.getElementById('puUsername').disabled=!!user;document.getElementById('puRole').value=user?.role||'auditor';document.getElementById('puPassword').value='';document.getElementById('puPasswordHint').textContent=user?'(leave blank to keep the current one)':'';const pw=document.getElementById('puPassword');pw.required=!user;document.getElementById('puPasswordReq').classList.toggle('hidden',!!user);document.getElementById('puDrawerHint').textContent=user?'Role and access changes apply on the user’s next request.':'Create an account that can sign in to the panel.';document.getElementById('puEnabled').checked=user?user.enabled:true;document.querySelectorAll('#puForm .field-error').forEach(e=>e.remove());document.querySelectorAll('#puForm [aria-invalid]').forEach(e=>e.removeAttribute('aria-invalid'));syncRoleHelp();drawer.classList.remove('hidden');}
  const syncRoleHelp=()=>{const r=data.roles[document.getElementById('puRole').value];document.getElementById('puRoleHelp').textContent=r?.description||'';};
  document.getElementById('puRole').addEventListener('change',syncRoleHelp);
  document.getElementById('panelUserNew').addEventListener('click',()=>open());
  function render(){
    document.getElementById('puTotal').textContent=data.users.length;document.getElementById('puAdmins').textContent=data.users.filter(u=>u.role==='admin'&&u.enabled).length;
    const roleSelect=document.getElementById('puRole');roleSelect.innerHTML='';Object.entries(data.roles).forEach(([key,r])=>{const o=make('option','',r.assignable===false?r.label+' (not available yet)':r.label);o.value=key;o.disabled=r.assignable===false;roleSelect.appendChild(o);});
    const cards=document.getElementById('roleCards');cards.innerHTML='';Object.entries(data.roles).forEach(([key,r])=>{const c=make('div','card card-pad');c.innerHTML=`<div class="flex items-center gap-3"><span class="modal-icon"><i data-lucide="${key==='admin'?'shield-check':key==='operator'?'wrench':key==='developer'?'code-2':'eye'}"></i></span><div><strong>${r.label}</strong><div class="muted" style="font-size:12px;margin-top:4px">${r.description}</div></div></div>`;cards.appendChild(c);});
    const body=document.getElementById('panelUserBody');body.innerHTML='';data.users.forEach(u=>{const tr=make('tr');const name=make('td');name.innerHTML=`<div style="font-weight:700">${u.username}</div><div class="muted" style="font-size:12px">${u.id===data.current_id?'You · ':''}ID ${u.id}</div>`;tr.append(name);tr.append(make('td','',''));tr.lastChild.append(make('span','badge badge-blue',data.roles[u.role]?.label||u.role));tr.append(make('td','',''));tr.lastChild.append(make('span',`badge ${u.enabled?'badge-emerald':'badge-slate'}`,u.enabled?'Enabled':'Disabled'));if(u.mfa){tr.lastChild.append(' ',make('span','badge badge-purple','2FA'));}tr.append(make('td','text-tertiary nowrap',u.last_login?window.Nebula.fmtDate(u.last_login):'Never'));tr.append(make('td','text-tertiary nowrap',u.created?window.Nebula.fmtDate(u.created,false):'—'));const actions=make('td','actions-col');const edit=make('button','icon-btn');edit.type='button';edit.title='Edit user';edit.setAttribute('aria-label','Edit '+u.username);edit.innerHTML='<i data-lucide="pencil"></i>';edit.addEventListener('click',()=>open(u));actions.append(edit);if(u.mfa&&u.id!==data.current_id){const rm=make('button','icon-btn');rm.title='Reset two-factor sign-in';rm.setAttribute('aria-label','Reset two-factor sign-in for '+u.username);rm.innerHTML='<i data-lucide="shield-off"></i>';rm.addEventListener('click',async()=>{if(!await window.Nebula.confirm({title:`Reset two-factor sign-in for "${u.username}"?`,message:'Use this when they lost their phone and recovery codes. Their sessions end and they sign in with only a password until they set it up again.',danger:true,confirmLabel:'Reset 2FA'}))return;const r=await apiPost('users',{action:'reset-mfa',id:u.id});toast(r.ok?'Two-factor sign-in reset':(r.error||'Reset failed'),r.ok?'success':'error');if(r.ok)load();});actions.append(rm);}if(u.id!==data.current_id){const del=make('button','icon-btn');del.title='Delete user';del.style.color='var(--red-400)';del.innerHTML='<i data-lucide="trash-2"></i>';del.addEventListener('click',async()=>{if(!await window.Nebula.confirm({title:`Delete panel user "${u.username}"?`,message:'Their sessions end immediately.',danger:true}))return;const r=await apiPost('users',{action:'delete',id:u.id});toast(r.ok?'Panel user deleted':(r.error||'Delete failed'),r.ok?'success':'error');if(r.ok)load();});actions.append(del);}tr.append(actions);body.append(tr);});if(!data.users.length){const tr=make('tr');const td=make('td','text-tertiary','No panel users.');td.colSpan=6;td.style.cssText='text-align:center;padding:28px';tr.append(td);body.append(tr);}if(window.lucide)lucide.createIcons();
  }
  async function load(){try{data=await apiGet('users');render();}catch(e){toast(e.message||'Could not load users','error');}}
  // Enter in the form saves (and never falls back to a native GET submit,
  // which would navigate away and drop the edit).
  document.getElementById('puForm').addEventListener('submit',(e)=>{e.preventDefault();document.getElementById('puSave').click();});
  document.getElementById('puSave').addEventListener('click',async()=>{const id=+document.getElementById('puId').value;if(!window.Nebula.validateForm(document.getElementById('puForm')))return;const payload={action:id?'update':'create',id,username:document.getElementById('puUsername').value.trim(),role:document.getElementById('puRole').value,password:document.getElementById('puPassword').value,enabled:document.getElementById('puEnabled').checked};const btn=document.getElementById('puSave');if(btn.disabled)return;window.Nebula.setBusy(btn,true);const r=await apiPost('users',payload);window.Nebula.setBusy(btn,false);toast(r.ok?'Panel user saved':(r.error||'Save failed'),r.ok?'success':'error');if(r.ok){close();load();}});
  load();
});
</script>
