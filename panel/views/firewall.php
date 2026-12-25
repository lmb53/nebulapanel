<?php require_once APP_ROOT.'/lib/mod_firewall.php';require_once APP_ROOT.'/lib/mod_fail2ban.php';require_once APP_ROOT.'/lib/mod_modsecurity.php';$modsec=modsec_status();$modsecOn=$modsec['installed']&&$modsec['enabled']&&$modsec['mode']==='On';$available=fw_available();$status=$available?fw_status():['ok'=>false,'active'=>false,'rules'=>[]];$f2b=f2b_status();$f2bActive=$f2b['installed']&&$f2b['active']==='active';$score=$status['active']?min(96,78+count($status['rules'])*2):35;if($f2bActive)$score=min(99,$score+4);if($modsecOn)$score=min(99,$score+3);$auditTail=is_readable(DATA_DIR.'/audit.log')?file_tail(DATA_DIR.'/audit.log',80):'';$audit=$auditTail===''?[]:array_reverse(explode("\n",$auditTail)); ?>
<div class="page-header"><div><h1 class="page-title">Security</h1><p class="page-subtitle">Firewall, brute-force protection, web application firewall and audit log</p></div><?php if($available): ?><div class="page-actions"><button class="btn btn-primary" id="fwAddOpen"><i data-lucide="plus"></i>Add firewall rule</button></div><?php endif; ?></div>
<?php $fwOk=$available&&!empty($status['ok']);$msModeLabel=static fn(string $m): string=>['On'=>'Blocking','DetectionOnly'=>'Detection only','Off'=>'Off'][$m]??'Unknown'; ?>
<div class="card security-score" style="margin-bottom:16px"><div class="card-pad"><div class="score-ring" style="--score:<?= $score ?>;--score-color:<?= $score>=85?'var(--emerald-500)':($score>=60?'var(--orange-500)':'var(--red-500)') ?>" role="img" aria-label="Security score <?= $score ?> out of 100"><strong><?= $score ?></strong><span>/ 100</span></div><div><h3><?= $score>=85?'Good security posture':($score>=60?'Review recommended':'Security needs attention') ?></h3><p><?= !$available?'UFW is not installed, so no host firewall is filtering traffic.':($fwOk?($status['active']?'UFW is active and enforcing '.count($status['rules']).' configured rules.':'UFW is installed but not currently enforcing rules.'):'The firewall status could not be read.') ?></p></div><div class="security-checks"><span class="<?= $status['active']?'':'check-bad' ?>"><i data-lucide="<?= $status['active']?'circle-check':'triangle-alert' ?>"></i>Firewall <?= !$available?'not installed':($status['active']?'active':'inactive') ?></span><span><i data-lucide="list-checks"></i><?= count($status['rules']) ?> explicit rule<?= count($status['rules'])===1?'':'s' ?></span><span><i data-lucide="file-clock"></i><?= count($audit) ?> recent audit event<?= count($audit)===1?'':'s' ?></span><span class="<?= $f2bActive?'':'check-bad' ?>"><i data-lucide="<?= $f2bActive?'shield-ban':'shield-off' ?>"></i>Fail2Ban <?= $f2b['installed']?($f2bActive?(int)$f2b['totals']['banned'].' IP'.((int)$f2b['totals']['banned']===1?'':'s').' banned':'stopped'):'not installed' ?></span><span class="<?= $modsecOn?'':'check-bad' ?>"><i data-lucide="<?= $modsecOn?'shield-check':'shield-off' ?>"></i>ModSecurity <?= $modsec['installed']?($modsec['enabled']?strtolower($modsec['mode']==='DetectionOnly'?'detection only':$modsec['mode']):'disabled'):'not installed' ?></span></div><?php if($fwOk): ?><button class="btn <?= $status['active']?'btn-danger':'btn-primary' ?>" type="button" data-fw="<?= $status['active']?'disable':'enable' ?>"><i data-lucide="power"></i><?= $status['active']?'Disable UFW':'Enable UFW' ?></button><?php elseif(!$available && role_route_allowed('apps')): ?><a class="btn btn-primary" href="<?= e(url('apps')) ?>"><i data-lucide="package-plus"></i>Install software</a><?php endif; ?></div></div>
<div class="tabs page-tabs" id="securityTabs"><button class="tab active" type="button" data-tab-target="securityFirewall" data-tab-hash="firewall"><i data-lucide="shield"></i>Firewall (UFW)</button><button class="tab" type="button" data-tab-target="securityFail2ban" data-tab-hash="fail2ban"><i data-lucide="shield-ban"></i>Fail2Ban<?php if($f2bActive&&$f2b['totals']['banned']): ?> <span class="badge badge-red"><?= (int)$f2b['totals']['banned'] ?></span><?php endif; ?></button><button class="tab" type="button" data-tab-target="securityModsec" data-tab-hash="modsecurity"><i data-lucide="shield-alert"></i>ModSecurity<?php if($modsecOn): ?> <span class="badge badge-emerald">On</span><?php endif; ?></button><button class="tab" type="button" data-tab-target="securityAudit" data-tab-hash="audit"><i data-lucide="file-clock"></i>Audit log</button></div>
<div data-tab-panels>
<section data-tab-panel id="securityFirewall"><?php if(!$fwOk): ?><?= requirement_missing('shield-off', $available?'Could not read the firewall status':'UFW is not installed', $available?e((string)($status['error']??'The ufw command failed.')):'Install UFW to manage host firewall rules. Fail2Ban, ModSecurity and the audit log remain available in the other tabs.', $available?[]:[['label'=>'Open Diagnostics','href'=>url('diagnostics'),'icon'=>'stethoscope']]) ?><?php else: ?><div class="card"><div class="card-header"><h3>Firewall rules (UFW)</h3><span class="badge <?= $status['active']?'badge-emerald':'badge-slate' ?>"><span class="bdot"></span><?= $status['active']?'Active':'Inactive' ?></span></div><div class="table-wrap"><table class="data-table"><thead><tr><th class="num" style="width:56px">#</th><th>Port or service</th><th>Action</th><th>From / to</th><th>Note</th><th class="actions-col"><span class="sr-only">Actions</span></th></tr></thead><tbody><?php foreach($status['rules'] as $rule): $p=fw_rule_parts($rule['raw']); ?><tr><td class="mono num"><?= (int)$rule['num'] ?></td><td class="mono"><?= e($p['port']) ?></td><td><span class="badge <?= ['allow'=>'badge-emerald','limit'=>'badge-orange','deny'=>'badge-red','reject'=>'badge-red'][$p['action']]??'badge-slate' ?>"><?= e($p['label']) ?></span></td><td class="mono text-tertiary"><?= e($p['peer']) ?></td><td class="text-tertiary"><?= e($p['comment']!==''?$p['comment']:'—') ?></td><td class="actions-col"><button class="icon-btn danger" type="button" data-fw-del="<?= (int)$rule['num'] ?>" data-fw-raw="<?= e($raw) ?>" title="Delete rule <?= (int)$rule['num'] ?>"><i data-lucide="trash-2"></i></button></td></tr><?php endforeach; ?><?php if(!$status['rules']): ?><tr class="empty-row"><td colspan="6">No firewall rules yet.</td></tr><?php endif; ?></tbody></table></div></div><?php endif; ?></section>
<section data-tab-panel id="securityFail2ban" class="hidden">
<?php if(!$f2b['installed']): ?>
  <div class="card"><div class="empty-state"><div class="es-icon"><i data-lucide="shield-off"></i></div><div class="es-title">Fail2Ban is not installed</div><div class="es-body">Install it from <a href="<?= e(url('apps')) ?>">Install Apps</a> to block brute-force attacks on SSH, mail and the panel.</div></div></div>
<?php else: ?>
  <?php if(!empty($f2b['error'])): ?><div class="notice notice-warning" style="margin-bottom:14px"><i data-lucide="triangle-alert"></i><div><strong>Fail2Ban status unavailable</strong><div><?= e($f2b['error']) ?></div></div></div><?php endif; ?>
  <div class="grid grid-4" style="margin-bottom:16px">
    <div class="stat-card"><div class="stat-val" id="f2bBanned"><?= (int)$f2b['totals']['banned'] ?></div><div class="stat-label">Currently banned</div></div>
    <div class="stat-card"><div class="stat-val" id="f2bTotalBanned"><?= number_format((int)$f2b['totals']['total_banned']) ?></div><div class="stat-label">Bans since restart</div></div>
    <div class="stat-card"><div class="stat-val" id="f2bFailed"><?= number_format((int)$f2b['totals']['total_failed']) ?></div><div class="stat-label">Failed attempts</div></div>
    <div class="stat-card"><div class="stat-val" id="f2bJails"><?= count($f2b['jails']) ?></div><div class="stat-label">Active jails</div></div>
  </div>
  <div class="card" style="margin-bottom:16px"><div class="card-header"><h3>Jails</h3><div class="flex items-center gap-2"><span class="badge <?= $f2bActive?'badge-emerald':'badge-orange' ?>"><span class="bdot"></span><?= $f2bActive?'Running':ucfirst((string)$f2b['active']) ?></span><?php if(!empty($f2b['version'])): ?><span class="muted" style="font-size:12px">v<?= e((string)$f2b['version']) ?></span><?php endif; ?><button class="btn btn-secondary btn-sm" id="f2bRefresh"><i data-lucide="refresh-cw"></i>Refresh</button></div></div>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>Jail</th><th class="num">Banned now</th><th class="num">Total banned</th><th class="num">Failing now</th><th class="num">Total failed</th><th>Watching</th></tr></thead><tbody id="f2bJailRows"></tbody></table></div></div>
  <div class="card" style="margin-bottom:16px"><div class="card-header"><h3>Banned IP addresses</h3><span class="muted">Unban releases the address immediately</span></div>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>IP address</th><th>Jail</th><th class="actions-col"><span class="sr-only">Actions</span></th></tr></thead><tbody id="f2bBanRows"></tbody></table></div>
    <div class="card-pad" style="border-top:1px solid var(--border-subtle);display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <label class="sr-only" for="f2bBanJail">Jail</label><select class="select input-sm" id="f2bBanJail" style="width:auto"></select>
      <label class="sr-only" for="f2bBanIp">IP address to ban</label><input class="input input-sm mono" id="f2bBanIp" placeholder="203.0.113.10" style="max-width:220px">
      <button class="btn btn-danger btn-sm" id="f2bBanAdd"><i data-lucide="ban"></i>Ban IP</button>
    </div></div>
  <div class="card"><div class="card-header"><h3>Recent activity</h3><button class="btn btn-secondary btn-sm" id="f2bLogLoad"><i data-lucide="scroll-text"></i>Load log</button></div>
    <pre class="mono log-pre" id="f2bLog">Load the log to see recent bans, unbans and detections.</pre></div>
<?php endif; ?>
</section>
<section data-tab-panel id="securityModsec" class="hidden">
<?php if(!$modsec['installed']): ?>
  <div class="card"><div class="empty-state"><div class="es-icon"><i data-lucide="shield-off"></i></div><div class="es-title">ModSecurity is not installed</div><div class="es-body">Install it from <a href="<?= e(url('apps')) ?>">Install Apps</a> to run the OWASP Core Rule Set in front of every nginx site.<?= $modsec['error']?' ':'' ?><?= e($modsec['error']) ?></div></div></div>
<?php else: ?>
  <?php if(!empty($modsec['error'])): ?><div class="notice notice-warning" style="margin-bottom:14px"><i data-lucide="triangle-alert"></i><div><strong>ModSecurity status unavailable</strong><div><?= e($modsec['error']) ?></div></div></div><?php endif; ?>
  <?php if(!$modsec['enabled']): ?><div class="notice notice-warning" style="margin-bottom:14px"><i data-lucide="triangle-alert"></i><div><strong>The module is installed but not enabled in nginx</strong><div>Re-install ModSecurity from <a href="<?= e(url('apps')) ?>">Install Apps</a> to rewrite the nginx configuration.</div></div></div><?php endif; ?>
  <div class="grid grid-4" style="margin-bottom:16px">
    <div class="stat-card"><div class="stat-val text" id="msMode"><?= e($msModeLabel($modsec['mode'])) ?></div><div class="stat-label">Rule engine</div></div>
    <div class="stat-card"><div class="stat-val text" id="msCrs"><?= $modsec['crs']?'Yes':'No' ?></div><div class="stat-label">OWASP CRS rules</div></div>
    <div class="stat-card"><div class="stat-val" id="msDenied"><?= (int)$modsec['denied_recent'] ?></div><div class="stat-label">Requests denied (recent)</div></div>
    <div class="stat-card"><div class="stat-val" id="msEvents"><?= (int)$modsec['audit_events'] ?></div><div class="stat-label">Audit log entries</div></div>
  </div>
  <div class="card" style="margin-bottom:16px"><div class="card-header"><h3>Web application firewall</h3><div class="flex items-center gap-2"><span class="badge <?= $modsecOn?'badge-emerald':($modsec['mode']==='DetectionOnly'?'badge-orange':'badge-slate') ?>" id="msBadge"><span class="bdot"></span><?= e($msModeLabel($modsec['mode'])) ?></span><button class="btn btn-secondary btn-sm" id="msRefresh"><i data-lucide="refresh-cw"></i>Refresh</button></div></div>
    <div class="card-pad">
      <div class="field-label">Rule engine mode</div>
      <div class="flex gap-2" style="flex-wrap:wrap;margin-bottom:10px">
        <button class="btn <?= $modsec['mode']==='On'?'btn-primary':'btn-secondary' ?> btn-sm" data-ms-mode="On"><i data-lucide="shield-check"></i>Blocking</button>
        <button class="btn <?= $modsec['mode']==='DetectionOnly'?'btn-primary':'btn-secondary' ?> btn-sm" data-ms-mode="DetectionOnly"><i data-lucide="eye"></i>Detection only</button>
        <button class="btn <?= $modsec['mode']==='Off'?'btn-primary':'btn-secondary' ?> btn-sm" data-ms-mode="Off"><i data-lucide="power-off"></i>Off</button>
      </div>
      <div class="field-help">Blocking rejects matching requests; detection only logs them. Changes are validated with <span class="mono">nginx -t</span> and reload nginx — a rejected config is rolled back automatically.</div>
      <div style="margin-top:14px;display:grid;gap:6px;font-size:12px">
        <div><span class="text-tertiary">Rules file</span> <span class="mono" id="msRules"><?= e($modsec['rules_file']?:'—') ?></span></div>
        <div><span class="text-tertiary">Base config</span> <span class="mono" id="msConfig"><?= e($modsec['config_file']?:'—') ?></span></div>
        <div><span class="text-tertiary">Audit log</span> <span class="mono" id="msAudit"><?= e($modsec['audit_log']?:'—') ?></span></div>
      </div>
    </div></div>
  <div class="card"><div class="card-header"><h3>Recent findings</h3><button class="btn btn-secondary btn-sm" id="msLogLoad"><i data-lucide="scroll-text"></i>Load log</button></div>
    <pre class="mono log-pre" id="msLog">Load the log to see recent rule matches and blocked requests.</pre></div>
<?php endif; ?>
</section>
<section data-tab-panel id="securityAudit" class="card hidden">
  <div class="card-header"><div><h3>Admin action audit log</h3><span class="muted" id="auditSummary">Loading…</span></div>
    <div class="flex gap-2" style="flex-wrap:wrap"><a class="btn btn-secondary btn-sm" id="auditCsv" href="#"><i data-lucide="file-spreadsheet"></i>Export CSV</a><a class="btn btn-secondary btn-sm" id="auditJson" href="#"><i data-lucide="file-json"></i>Export JSON</a></div></div>
  <form class="audit-filters" id="auditForm" role="search" aria-label="Filter audit events">
    <input class="input input-sm" id="auditQ" type="search" placeholder="Search text…" aria-label="Search text">
    <select class="select input-sm" id="auditActor" aria-label="User"><option value="">All users</option></select>
    <select class="select input-sm" id="auditAction" aria-label="Action"><option value="">All actions</option></select>
    <input class="input input-sm" id="auditFrom" type="date" aria-label="From date">
    <input class="input input-sm" id="auditTo" type="date" aria-label="To date">
    <button class="btn btn-ghost btn-sm" type="reset" id="auditReset">Clear</button>
  </form>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Time</th><th>Who</th><th>Action</th><th>Detail</th><th>IP address</th></tr></thead><tbody id="auditRows"><tr class="empty-row"><td colspan="5">Loading…</td></tr></tbody></table></div>
  <div class="card-pad hidden" id="auditMoreWrap" style="text-align:center"><button class="btn btn-secondary btn-sm" type="button" id="auditMore">Load more</button></div>
</section>
<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', () => {
  const { apiGet, api, fmtDate } = window.Nebula;
  const $ = (id) => document.getElementById(id);
  const rows = $('auditRows');
  let offset = 0, loaded = false, timer = null;
  const params = () => {
    const p = new URLSearchParams();
    [['q', 'auditQ'], ['actor', 'auditActor'], ['action', 'auditAction'], ['from', 'auditFrom'], ['to', 'auditTo']].forEach(([k, id]) => { const v = $(id).value.trim(); if (v) p.set(k, v); });
    return p;
  };
  const fill = (select, values, label) => {
    const current = select.value;
    if (select.options.length - 1 === values.length) return;
    select.replaceChildren(new Option(label, ''));
    values.forEach((v) => select.add(new Option(v, v)));
    select.value = current;
  };
  const cell = (text, cls) => { const td = document.createElement('td'); if (cls) td.className = cls; td.textContent = text; return td; };
  async function load(append = false) {
    if (!append) offset = 0;
    const p = params(); p.set('limit', '100'); p.set('offset', String(offset));
    let res;
    try { res = await apiGet('audit&' + p.toString()); } catch (e) { $('auditSummary').textContent = e.message; return; }
    loaded = true;
    if (!append) rows.replaceChildren();
    res.events.forEach((ev) => {
      const tr = document.createElement('tr');
      tr.append(cell(ev.time ? fmtDate(ev.time) : '—', 'text-tertiary'));
      tr.lastChild.style.whiteSpace = 'nowrap';
      const who = cell(ev.actor || '—');
      if (ev.role) { const r = document.createElement('span'); r.className = 'text-tertiary'; r.style.fontSize = '12px'; r.textContent = ` (${ev.role})`; who.appendChild(r); }
      const act = document.createElement('td'); const b = document.createElement('span'); b.className = 'badge badge-slate mono'; b.textContent = ev.action || 'event'; act.appendChild(b);
      act.style.cursor = 'pointer'; act.title = 'Show only this action';
      act.addEventListener('click', () => { if (ev.action) { const sel = $('auditAction'); if (![...sel.options].some((o) => o.value === ev.action)) sel.add(new Option(ev.action, ev.action)); sel.value = ev.action; load(); } });
      const detail = cell(ev.detail || ''); detail.style.maxWidth = '420px'; detail.style.wordBreak = 'break-word';
      tr.append(who, act, detail, cell(ev.ip || '', 'mono text-tertiary'));
      rows.appendChild(tr);
    });
    offset += res.events.length;
    if (!rows.children.length) { const tr = document.createElement('tr'); tr.className = 'empty-row'; const td = cell(res.scanned ? 'No events match these filters.' : 'No audit entries yet.'); td.colSpan = 5; tr.appendChild(td); rows.appendChild(tr); }
    $('auditSummary').textContent = `${res.total.toLocaleString()} matching of ${res.scanned.toLocaleString()} events · newest first`;
    $('auditMoreWrap').classList.toggle('hidden', !res.more);
    fill($('auditActor'), res.actors, 'All users');
    fill($('auditAction'), res.actions, 'All actions');
    const exportParams = params();
    exportParams.set('format', 'csv'); $('auditCsv').href = api('audit&' + exportParams.toString());
    exportParams.set('format', 'json'); $('auditJson').href = api('audit&' + exportParams.toString());
  }
  $('auditForm').addEventListener('input', (e) => { clearTimeout(timer); timer = setTimeout(() => load(), e.target.id === 'auditQ' ? 300 : 0); });
  $('auditForm').addEventListener('submit', (e) => { e.preventDefault(); load(); });
  $('auditForm').addEventListener('reset', () => setTimeout(() => load(), 0));
  $('auditMore').addEventListener('click', () => load(true));
  // Load when the tab is first shown (or immediately when opened via #audit).
  const panel = $('securityAudit');
  new MutationObserver(() => { if (!loaded && !panel.classList.contains('hidden')) load(); }).observe(panel, { attributes: true, attributeFilter: ['class'] });
  if (!panel.classList.contains('hidden') || location.hash === '#audit') load();
});
</script>
</div>
<div class="drawer-overlay hidden" id="fwDrawer"><div class="drawer"><div class="drawer-header"><div><strong>Add firewall rule</strong><div class="muted">Create a scoped UFW allow or block rule</div></div><button class="icon-btn" type="button" data-close-fw aria-label="Close" title="Close"><i data-lucide="x"></i></button></div><div class="drawer-body"><div class="form-stack"><div><label class="field-label" for="fwAction">Action</label><select class="select" id="fwAction"><option value="allow">Allow</option><option value="deny">Deny</option><option value="reject">Reject</option></select></div><div><label class="field-label" for="fwPort">Port, range or service</label><input class="input mono" id="fwPort" placeholder="22, 8000:8100, http"><div class="field-help">A range needs TCP or UDP.</div></div><div><label class="field-label" for="fwFrom">Only from <span class="text-tertiary">(optional)</span></label><input class="input mono" id="fwFrom" placeholder="203.0.113.7 or 203.0.113.0/24" autocomplete="off"><div class="field-help">Leave empty to apply to everyone.</div></div><div><label class="field-label" for="fwProto">Protocol</label><select class="select" id="fwProto"><option value="tcp">TCP</option><option value="udp">UDP</option><option value="any">Any</option></select></div><div><label class="field-label">Common services</label><div class="flex gap-2" style="flex-wrap:wrap"><?php foreach(['22'=>'SSH','80'=>'HTTP','443'=>'HTTPS','53'=>'DNS','3306'=>'MySQL'] as $port=>$name): ?><button class="chip" type="button" data-fw-port="<?= e($port) ?>"><?= e($name) ?></button><?php endforeach; ?></div></div></div></div><div class="drawer-footer"><button class="btn btn-secondary" type="button" data-close-fw>Cancel</button><button class="btn btn-primary" type="button" id="fwAdd"><i data-lucide="plus"></i>Add rule</button></div></div></div>
<script nonce="<?= e(csp_nonce()) ?>">document.addEventListener('DOMContentLoaded',()=>{const{apiPost,toast}=window.Nebula,drawer=document.getElementById('fwDrawer');const addOpen=document.getElementById('fwAddOpen');if(addOpen)addOpen.onclick=()=>drawer.classList.remove('hidden');const auditFilter=document.getElementById('auditFilter');auditFilter?.addEventListener('input',()=>{const q=auditFilter.value.trim().toLowerCase();let n=0;document.querySelectorAll('[data-audit-text]').forEach(tr=>{const ok=!q||tr.dataset.auditText.includes(q);tr.classList.toggle('hidden',!ok);if(ok)n++;});document.getElementById('auditNoMatch')?.classList.toggle('hidden',n>0||!document.querySelector('[data-audit-text]'));});document.querySelectorAll('[data-close-fw]').forEach(b=>b.onclick=()=>drawer.classList.add('hidden'));document.querySelectorAll('[data-fw-port]').forEach(b=>b.onclick=()=>document.getElementById('fwPort').value=b.dataset.fwPort);document.querySelectorAll('[data-fw]').forEach(b=>b.onclick=async()=>{if(b.dataset.fw==='disable'&&!await window.Nebula.confirm({title:'Disable the firewall?',message:'All ports become reachable until it is enabled again.',danger:true,confirmLabel:'Disable firewall'}))return;const r=await apiPost('firewall',{action:b.dataset.fw});toast(r.ok?('Firewall updated'+((r.safeguards||[]).length?' — kept '+r.safeguards.join(', ')+' open so SSH and the panel stay reachable':'')):(r.error||'Failed'),r.ok?'success':'error');if(r.ok)setTimeout(()=>location.reload(),400);});document.getElementById('fwAdd').onclick=async()=>{const r=await apiPost('firewall',{action:'add',ufwAction:document.getElementById('fwAction').value,port:document.getElementById('fwPort').value,proto:document.getElementById('fwProto').value,from:document.getElementById('fwFrom').value});toast(r.ok?'Firewall rule added':(r.error||'Failed'),r.ok?'success':'error');if(r.ok)setTimeout(()=>location.reload(),350);};document.querySelectorAll('[data-fw-del]').forEach(b=>b.onclick=async()=>{if(!await window.Nebula.confirm({title:'Delete this firewall rule?',danger:true}))return;let r=await apiPost('firewall',{action:'delete',num:+b.dataset.fwDel,expect:b.dataset.fwRaw||''});if(!r.ok&&r.needs_force){if(!await window.Nebula.confirm({title:'This rule keeps you connected',message:r.error+' Delete it only if another rule (for example one limited to your address) still allows SSH and the panel.',danger:true,confirmLabel:'Delete anyway'}))return;r=await apiPost('firewall',{action:'delete',num:+b.dataset.fwDel,expect:b.dataset.fwRaw||'',force:true});}toast(r.ok?'Firewall rule deleted':(r.error||'Failed'),r.ok?'success':'error');if(r.ok)setTimeout(()=>location.reload(),300);});});</script>
<?php if($f2b['installed']): ?>
<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded',()=>{const{apiGet,apiPost,toast}=window.Nebula;let f2b=null;
 const $=id=>document.getElementById(id);
 const mk=(tag,cls,text)=>{const e=document.createElement(tag);if(cls)e.className=cls;if(text!==undefined)e.textContent=text;return e;};
 const empty=(body,cols,text)=>{const tr=mk('tr'),td=mk('td','text-tertiary',text);td.colSpan=cols;td.style.cssText='text-align:center;padding:24px';tr.append(td);body.append(tr);};
 function render(){if(!f2b)return;
  $('f2bBanned').textContent=f2b.totals.banned;$('f2bTotalBanned').textContent=f2b.totals.total_banned.toLocaleString('en');
  $('f2bFailed').textContent=f2b.totals.total_failed.toLocaleString('en');$('f2bJails').textContent=f2b.jails.length;
  const jr=$('f2bJailRows');jr.innerHTML='';
  f2b.jails.forEach(j=>{const tr=mk('tr');const nm=mk('td');nm.append(mk('span','badge badge-blue',j.name));
   const cb=mk('td','num');cb.append(mk('span',`badge ${j.currently_banned?'badge-red':'badge-slate'}`,String(j.currently_banned)));
   tr.append(nm,cb,mk('td','num',j.total_banned.toLocaleString('en')),mk('td','num',j.currently_failed.toLocaleString('en')),mk('td','num',j.total_failed.toLocaleString('en')),mk('td','mono text-tertiary',j.logfiles||'—'));
   jr.append(tr);});
  if(!f2b.jails.length)empty(jr,6,f2b.active==='active'?'No jails are enabled. Configure them in /etc/fail2ban/jail.local.':'Fail2Ban is installed but not running.');
  const br=$('f2bBanRows');br.innerHTML='';let bans=0;
  f2b.jails.forEach(j=>j.banned_ips.forEach(ip=>{bans++;const tr=mk('tr');tr.append(mk('td','mono',ip),mk('td','',j.name));
   const td=mk('td','actions-col');const b=mk('button','btn btn-secondary btn-sm');b.innerHTML='<i data-lucide="shield-check"></i>Unban';
   b.onclick=async()=>{if(!await window.Nebula.confirm({title:`Unban ${ip}?`,message:`The address is released from the ${j.name} jail immediately.`,warning:true,icon:'shield-check',confirmLabel:'Unban'}))return;b.disabled=true;const r=await apiPost('fail2ban',{action:'unban',jail:j.name,ip});
    toast(r.ok?`${ip} unbanned`:(r.error||'Unban failed'),r.ok?'success':'error');load();};
   td.append(b);tr.append(td);br.append(tr);}));
  if(!bans)empty(br,3,'No addresses are currently banned.');
  const sel=$('f2bBanJail');const prev=sel.value;sel.innerHTML='';
  f2b.jails.forEach(j=>{const o=document.createElement('option');o.value=j.name;o.textContent=j.name;sel.append(o);});
  if(prev)sel.value=prev;
  if(window.lucide)lucide.createIcons();}
 async function load(){try{f2b=await apiGet('fail2ban');}catch(e){toast('Could not read Fail2Ban status','error');return;}render();}
 $('f2bRefresh')?.addEventListener('click',load);
 $('f2bBanAdd')?.addEventListener('click',async()=>{const jail=$('f2bBanJail').value,ip=$('f2bBanIp').value.trim();
  if(!jail){toast('No jail available to ban in','warning');return;}
  if(!ip){toast('Enter an IP address','warning');return;}
  const r=await apiPost('fail2ban',{action:'ban',jail,ip});
  toast(r.ok?`${ip} banned in ${jail}`:(r.error||'Ban failed'),r.ok?'success':'error');if(r.ok){$('f2bBanIp').value='';load();}});
 $('f2bLogLoad')?.addEventListener('click',async(e)=>{const btn=e.currentTarget,out=$('f2bLog');out.textContent='Loading…';btn.disabled=true;
  const r=await apiPost('fail2ban',{action:'log',lines:300});
  out.textContent=r.ok?((r.log||'').trim()||'(no recent activity)'):(r.error||'Could not read the log');
  out.scrollTop=out.scrollHeight;btn.disabled=false;});
 // Only hit the API once the tab is opened — status costs a fail2ban-client call.
 let loaded=false;document.querySelector('[data-tab-target="securityFail2ban"]')?.addEventListener('click',()=>{if(!loaded){loaded=true;load();}});
});
</script>
<?php endif; ?>
<?php if($modsec['installed']): ?>
<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded',()=>{const{apiGet,apiPost,toast}=window.Nebula;
 const $=id=>document.getElementById(id);
 function render(m){if(!m)return;
  const modeLabel={On:'Blocking',DetectionOnly:'Detection only',Off:'Off'}[m.mode]||'Unknown';$('msMode').textContent=modeLabel;
  $('msCrs').textContent=m.crs?'Yes':'No';
  $('msDenied').textContent=m.denied_recent.toLocaleString('en');$('msEvents').textContent=m.audit_events.toLocaleString('en');
  $('msRules').textContent=m.rules_file||'—';$('msConfig').textContent=m.config_file||'—';$('msAudit').textContent=m.audit_log||'—';
  const badge=$('msBadge');badge.className=`badge ${m.mode==='On'?'badge-emerald':(m.mode==='DetectionOnly'?'badge-orange':'badge-slate')}`;
  badge.innerHTML='<span class="bdot"></span>';badge.append(modeLabel);
  document.querySelectorAll('[data-ms-mode]').forEach(b=>b.classList.toggle('btn-primary',b.dataset.msMode===m.mode));
  document.querySelectorAll('[data-ms-mode]').forEach(b=>b.classList.toggle('btn-secondary',b.dataset.msMode!==m.mode));
  if(window.lucide)lucide.createIcons();}
 async function load(){try{render(await apiGet('modsecurity'));}catch(e){toast('Could not read ModSecurity status','error');}}
 $('msRefresh')?.addEventListener('click',load);
 document.querySelectorAll('[data-ms-mode]').forEach(b=>b.addEventListener('click',async()=>{
  const mode=b.dataset.msMode;
  if(mode==='On'&&!await window.Nebula.confirm({title:'Switch to blocking mode?',message:'Requests matching a rule will be rejected. Check the findings log for false positives first.',warning:true,icon:'shield-check',confirmLabel:'Enable blocking'}))return;
  if(mode==='Off'&&!await window.Nebula.confirm({title:'Turn the web application firewall off?',message:'Requests will no longer be inspected or logged.',danger:true,confirmLabel:'Turn off'}))return;
  b.disabled=true;const r=await apiPost('modsecurity',{action:'mode',mode});b.disabled=false;
  toast(r.ok?`ModSecurity set to ${{On:'blocking',DetectionOnly:'detection only',Off:'off'}[mode]}`:(r.error||'Could not change the mode'),r.ok?'success':'error');if(r.ok)load();}));
 $('msLogLoad')?.addEventListener('click',async(e)=>{const btn=e.currentTarget,out=$('msLog');out.textContent='Loading…';btn.disabled=true;
  const r=await apiPost('modsecurity',{action:'log',lines:300});
  out.textContent=r.ok?((r.log||'').trim()||'(no recent findings)'):(r.error||'Could not read the log');
  out.scrollTop=out.scrollHeight;btn.disabled=false;});
 // Status costs a helper call — only refresh once the tab is actually opened.
 let msLoaded=false;document.querySelector('[data-tab-target="securityModsec"]')?.addEventListener('click',()=>{if(!msLoaded){msLoaded=true;load();}});
});
</script>
<?php endif; ?>

