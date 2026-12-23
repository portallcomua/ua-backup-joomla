<?php
declare(strict_types=1);

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Session\Session;
use UAServer\Component\UABackup\Administrator\Model\I18n;
use UAServer\Component\UABackup\Administrator\Model\PayBoxLicense;

HTMLHelper::_('bootstrap.tab');
$uk = I18n::isUk();
$t = static fn (string $k): string => I18n::t($k);
$token = Session::getFormToken();
$esc = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<style>
  .uab-tabs { max-width: 1180px; color: #1d2327; }
  .uab-tabs .tab-pane { display: none; }
  .uab-tabs .tab-pane.active { display: block; }
  .uab-tabs .nav-link { cursor: pointer; font-weight: 600; color: #2271b1; }
  .uab-tabs .nav-tabs { border-bottom: 1px solid #c3c4c7; gap: 4px; }
  .uab-tabs .nav-tabs .nav-link { border-radius: 6px 6px 0 0; padding: 10px 15px; }
  .uab-tabs .nav-tabs .nav-link.active { color: #1d2327; background: #fff; border-color: #c3c4c7 #c3c4c7 #fff; }
  .uab-tabs .tab-content { border-color: #c3c4c7 !important; border-radius: 0 0 10px 10px; }
  .uab-tabs .card { border: 1px solid #dcdcde; border-radius: 12px; box-shadow: 0 1px 2px #0000000a; overflow: hidden; }
  .uab-tabs .card-header { padding: 13px 18px; background: #fff; border-bottom: 1px solid #dcdcde; }
  .uab-tabs .card-body { padding: 20px; }
  .uab-tabs .btn { border-radius: 6px; font-weight: 600; }
  .uab-tabs .btn-primary { background: #2271b1; border-color: #2271b1; }
  .uab-tabs .btn-primary:hover { background: #135e96; border-color: #135e96; }
  .uab-tabs .table { --bs-table-striped-bg: #f6f7f7; }
  .uab-tabs .table th { color: #50575e; font-weight: 600; }
  .uab-tabs .progress { border-radius: 20px; overflow: hidden; }
  .uab-tabs .alert { border-radius: 8px; }
  @media (max-width: 700px) {
    .uab-tabs .nav-tabs { flex-wrap: nowrap; overflow-x: auto; }
    .uab-tabs .nav-tabs .nav-link { white-space: nowrap; }
    .uab-tabs .table { min-width: 620px; }
    .uab-tabs .tab-content { overflow-x: auto; }
  }
</style>
<div class="container-fluid py-2 uab-tabs">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
      <h1 class="h3 mb-0"><?php echo $esc($t('title')); ?> <small class="text-muted fs-6">1.2.1</small>
        <span class="badge <?php echo $this->isPro ? 'bg-success' : 'bg-secondary'; ?> ms-2"><?php echo $this->isPro ? 'PRO' : 'Free'; ?></span>
      </h1>
      <div class="small text-muted"><?php echo $esc($t('subtitle')); ?> · <?php echo $esc($t('lang_badge')); ?></div>
    </div>
    <div id="uab-notice" class="small fw-semibold"></div>
  </div>

  <?php if (!empty($this->updateInfo['has_update'])): ?>
    <div class="alert alert-warning d-flex justify-content-between align-items-center">
      <span><?php echo $uk ? 'Доступна нова версія на GitHub:' : 'New version available on GitHub:'; ?> <strong>v<?php echo $esc($this->updateInfo['latest']); ?></strong></span>
      <a class="btn btn-sm btn-dark" href="index.php?option=com_installer&amp;view=updates"><?php echo $uk ? 'Оновити через Joomla' : 'Update through Joomla'; ?></a>
    </div>
  <?php endif; ?>

  <div class="row g-3 mb-4">
    <div class="col-md-6">
      <div class="card h-100 text-center">
        <div class="card-body p-4">
          <div style="font-size:42px" aria-hidden="true">🗄️</div>
          <h2 class="h4 mt-2"><?php echo $uk ? 'Створити резервну копію' : 'Create backup'; ?></h2>
          <p class="text-muted"><?php echo $uk ? 'Повна копія файлів Joomla та бази даних в одному ZIP-архіві.' : 'Full Joomla files and database backup in one ZIP archive.'; ?></p>
          <div id="uab-limit-info" class="small mb-3 <?php echo (!$this->isPro && count($this->backups) >= 5) ? 'text-danger fw-bold' : 'text-muted'; ?>">
            <?php echo $this->isPro
              ? ($uk ? 'PRO: необмежена кількість резервних копій' : 'PRO: unlimited backups')
              : ($uk ? 'Free: збережено ' . count($this->backups) . ' із 5 копій' : 'Free: ' . count($this->backups) . ' of 5 backups used'); ?>
          </div>
          <div class="d-flex justify-content-center flex-wrap gap-2">
            <button type="button" id="uab-create-btn" class="btn btn-primary btn-lg" <?php echo (!$this->isPro && count($this->backups) >= 5) ? 'disabled' : ''; ?>><?php echo $esc($t('btn_create')); ?></button>
            <button type="button" id="uab-cancel-btn" class="btn btn-outline-danger d-none"><?php echo $uk ? 'Зупинити' : 'Stop'; ?></button>
          </div>
          <div id="uab-progress-wrap" class="border rounded bg-light p-3 mt-3 d-none text-start">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 small mb-2">
              <strong id="uab-progress-label"><?php echo $uk ? 'Підготовка...' : 'Preparing...'; ?></strong>
              <span id="uab-progress-meta" class="text-muted font-monospace">0%</span>
            </div>
            <div class="progress" style="height:22px">
              <div id="uab-progress-bar" class="progress-bar progress-bar-striped progress-bar-animated bg-primary fw-semibold" role="progressbar" style="width:0%" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100">0%</div>
            </div>
          </div>
        </div>
      </div>
    </div>
    <div class="col-md-6">
      <div class="card h-100 text-center">
        <div class="card-body p-4">
          <div style="font-size:42px" aria-hidden="true">🚀</div>
          <h2 class="h4 mt-2"><?php echo $uk ? 'Відновити сайт' : 'Restore website'; ?></h2>
          <p class="text-muted"><?php echo $uk ? 'Розгорніть архів на новому хостингу або локальному сервері. Майстер налаштує підключення до нової бази даних.' : 'Deploy an archive on a new host or local server. The wizard configures the destination database connection.'; ?></p>
          <button type="button" class="btn btn-outline-primary btn-lg" data-uab-tab="#uab-restore"><?php echo $uk ? 'Інструкція відновлення' : 'Restore instructions'; ?></button>
        </div>
      </div>
    </div>
  </div>

  <ul class="nav nav-tabs" role="tablist">
    <li class="nav-item"><button class="nav-link active" data-uab-tab="#uab-backups" type="button" id="uab-tab-backups-btn"><?php echo $esc($t('tab_backups')); ?> (<span id="uab-backup-count"><?php echo count($this->backups); ?></span>)</button></li>
    <li class="nav-item"><button class="nav-link" data-uab-tab="#uab-restore" type="button"><?php echo $esc($t('tab_restore')); ?></button></li>
    <li class="nav-item"><button class="nav-link" data-uab-tab="#uab-sync" type="button"><?php echo $esc($t('tab_sync')); ?></button></li>
    <li class="nav-item"><button class="nav-link" data-uab-tab="#uab-selftest" type="button"><?php echo $esc($t('tab_selftest')); ?></button></li>
    <li class="nav-item"><button class="nav-link" data-uab-tab="#uab-pro" type="button"><?php echo $esc($t('tab_pro')); ?></button></li>
  </ul>

  <div class="tab-content border border-top-0 bg-white p-3">
    <section class="tab-pane active" id="uab-backups">
      <table class="table table-sm table-striped">
        <thead><tr><th><?php echo $uk ? 'Архів' : 'Archive'; ?></th><th><?php echo $uk ? 'Дата (UTC)' : 'Date (UTC)'; ?></th><th><?php echo $uk ? 'Розмір' : 'Size'; ?></th><th><?php echo $uk ? 'Дії' : 'Actions'; ?></th></tr></thead>
        <tbody id="uab-backups-tbody">
          <?php if (!$this->backups): ?>
            <tr id="uab-empty-row"><td colspan="4" class="text-muted"><?php echo $uk ? 'Резервних копій ще немає.' : 'No backups yet.'; ?></td></tr>
          <?php endif; ?>
          <?php foreach ($this->backups as $b): ?>
            <tr>
              <td><code><?php echo $esc($b['name']); ?></code></td>
              <td><?php echo $esc($b['date']); ?></td>
              <td><?php echo number_format((int) $b['size'] / 1048576, 2); ?> MB</td>
              <td class="d-flex gap-2">
                <a class="btn btn-sm btn-outline-primary" href="index.php?option=com_uabackup&task=display.download&name=<?php echo rawurlencode((string) $b['name']); ?>&<?php echo $esc($token); ?>=1"><?php echo $esc($t('btn_download')); ?></a>
                <button type="button" class="btn btn-sm btn-outline-danger uab-del" data-name="<?php echo $esc($b['name']); ?>"><?php echo $esc($t('btn_delete')); ?></button>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </section>

    <section class="tab-pane" id="uab-restore">
      <ol class="mb-0">
        <li><?php echo $uk ? 'Створіть бекап і скачайте ZIP-архів.' : 'Create a backup and download the ZIP archive.'; ?></li>
        <li><?php echo $uk ? 'Розпакуйте архів у кореневу теку нового сайту Joomla.' : 'Extract the archive into the root folder of the target Joomla site.'; ?></li>
        <li><?php echo $uk ? 'Відкрийте https://your-domain/installer.php.' : 'Open https://your-domain/installer.php in your browser.'; ?></li>
        <li><?php echo $uk ? 'Введіть дані нової БД — після імпорту installer.php і database.sql автоматично видаляться.' : 'Enter DB details — installer.php and database.sql auto-delete after restore.'; ?></li>
      </ol>
    </section>

    <section class="tab-pane" id="uab-sync">
      <p class="small text-muted"><?php echo $uk ? 'Синхронізація Local ↔ Hosting доступна у PRO редакції.' : 'Local ↔ Hosting delta sync is included in PRO.'; ?></p>
      <div class="input-group mb-2" style="max-width:560px">
        <span class="input-group-text">Sync Key</span>
        <input id="uab-sync-key" class="form-control font-monospace" readonly value="<?php echo $esc($this->syncKey); ?>">
        <button id="uab-regen-key" type="button" class="btn btn-outline-secondary"><?php echo $uk ? 'Оновити' : 'Regenerate'; ?></button>
      </div>
    </section>

    <section class="tab-pane" id="uab-selftest">
      <button type="button" id="uab-run-st" class="btn btn-success mb-3"><?php echo $esc($t('btn_selftest')); ?></button>
      <div id="uab-st-out" class="d-grid gap-2"></div>
    </section>

    <section class="tab-pane" id="uab-pro">
      <div class="row g-3 mb-3">
        <div class="col-md-6"><div class="border rounded p-3 h-100">
          <h3 class="h5">Free</h3>
          <ul class="mb-0">
            <li><?php echo $uk ? 'Повний бекап файлів Joomla та бази даних у ZIP.' : 'Full Joomla files and database ZIP backup.'; ?></li>
            <li><?php echo $uk ? 'До 5 збережених резервних копій одночасно.' : 'Up to 5 stored backups at a time.'; ?></li>
            <li><?php echo $uk ? 'Завантаження та видалення архівів.' : 'Download and delete archives.'; ?></li>
            <li><?php echo $uk ? 'Майстер відновлення / перенесення сайту.' : 'Website restore / migration wizard.'; ?></li>
            <li><?php echo $uk ? 'Самотест резервного копіювання.' : 'Backup self-test.'; ?></li>
          </ul>
        </div></div>
        <div class="col-md-6"><div class="border rounded p-3 h-100">
          <h3 class="h5">PRO</h3>
          <ul class="mb-0">
            <li><?php echo $uk ? 'Усе, що входить у Free.' : 'Everything included in Free.'; ?></li>
            <li><?php echo $uk ? 'Необмежена кількість збережених резервних копій.' : 'Unlimited stored backups.'; ?></li>
            <li><?php echo $uk ? 'Синхронізація Local ↔ Hosting.' : 'Local ↔ Hosting synchronization.'; ?></li>
          </ul>
        </div></div>
      </div>
      <p><strong id="uab-pro-st"><?php echo $esc($this->isPro ? $t('pro_active') : $t('pro_free')); ?></strong></p>
      <p class="small text-muted">Email: <code><?php echo $esc(PayBoxLicense::buyerEmail() ?: '-'); ?></code> · Domain: <code><?php echo $esc(PayBoxLicense::siteDomain()); ?></code><?php if ($this->proPrice !== ''): ?> · <?php echo $uk ? 'Ціна:' : 'Price:'; ?> <strong><?php echo $esc($this->proPrice); ?></strong><?php endif; ?></p>
      <div class="d-flex flex-wrap gap-2 mb-3">
        <?php if ($this->checkoutUrl !== ''): ?>
          <a class="btn btn-primary" href="<?php echo $esc($this->checkoutUrl); ?>" target="_blank" rel="noopener noreferrer"><?php echo $esc($t('btn_buy_freemius')); ?></a>
        <?php endif; ?>
        <?php if ($this->privatUrl !== ''): ?>
          <a class="btn btn-outline-dark" href="<?php echo $esc($this->privatUrl); ?>" target="_blank" rel="noopener noreferrer"><?php echo $uk ? 'Оплатити через Приват Конверт' : 'Pay via Privat Konvert'; ?></a>
        <?php endif; ?>
        <button type="button" id="uab-check-lic" class="btn btn-outline-primary"><?php echo $esc($t('btn_verify_pay')); ?></button>
        <button type="button" id="uab-check-upd" class="btn btn-outline-secondary"><?php echo $esc($t('btn_check_update')); ?></button>
      </div>
      <div id="uab-upd-info" class="small text-muted">v1.2.1 → v<?php echo $esc($this->updateInfo['latest'] ?? '1.2.1'); ?></div>
    </section>
  </div>
</div>
<script>
(() => {
  const btns = document.querySelectorAll('[data-uab-tab]');
  const panes = document.querySelectorAll('.uab-tabs .tab-pane');
  btns.forEach((b) => b.addEventListener('click', () => {
    const sel = b.getAttribute('data-uab-tab');
    btns.forEach((x) => x.classList.toggle('active', x === b));
    panes.forEach((p) => p.classList.toggle('active', '#' + p.id === sel));
  }));
  const token = <?php echo json_encode($token); ?>;
  const notice = document.getElementById('uab-notice');
  function msg(s, err=false){ if(notice){ notice.textContent = s; notice.className = err ? 'small fw-semibold text-danger' : 'small fw-semibold text-success'; } }
  async function api(task, data={}){
    const body = new URLSearchParams(Object.assign({option:'com_uabackup', task:'display.'+task, [token]:'1'}, data));
    const r = await fetch('index.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json'}, body});
    const raw = await r.text();
    let j; try { j = JSON.parse(raw); } catch(e){ throw new Error('HTTP '+r.status+': '+raw.slice(0,140)); }
    if (!r.ok || j.success === false) throw new Error(j.message || 'Error');
    return j.data;
  }
  const i18n = <?php echo json_encode([
    'init' => $uk ? 'Ініціалізація бекапу...' : 'Initializing backup...',
    'db' => $uk ? 'Експорт бази даних' : 'Exporting database',
    'scan' => $uk ? 'Сканування файлів сайту' : 'Scanning site files',
    'zip' => $uk ? 'Пакування файлів у ZIP' : 'Archiving files into ZIP',
    'finish' => $uk ? 'Перевірка та завершення архіву...' : 'Finalizing archive...',
    'done' => $uk ? 'Бекап створено:' : 'Backup created:',
    'cancelled' => $uk ? 'Створення бекапу зупинено, тимчасові файли очищено.' : 'Backup cancelled and temporary files removed.',
    'stopping' => $uk ? 'Зупиняємо...' : 'Stopping...',
    'tables' => $uk ? 'табл.' : 'tables',
    'rows' => $uk ? 'рядків' : 'rows',
    'files' => $uk ? 'файлів' : 'files',
    'sec' => $uk ? 'с' : 's',
    'download' => $t('btn_download'),
    'del' => $t('btn_delete'),
  ], JSON_UNESCAPED_UNICODE); ?>;
  const createBtn = document.getElementById('uab-create-btn');
  const cancelBtn = document.getElementById('uab-cancel-btn');
  const progWrap = document.getElementById('uab-progress-wrap');
  const progBar = document.getElementById('uab-progress-bar');
  const progLabel = document.getElementById('uab-progress-label');
  const progMeta = document.getElementById('uab-progress-meta');
  let activeRunId = null;
  let cancelRequested = false;

  function setProgress(pct, label, meta, barClass){
    const p = Math.max(0, Math.min(100, Math.round(pct)));
    if (progWrap) progWrap.classList.remove('d-none');
    if (progBar) {
      progBar.style.width = p + '%';
      progBar.setAttribute('aria-valuenow', String(p));
      progBar.textContent = p + '%';
      if (barClass) {
        progBar.className = 'progress-bar fw-semibold ' + barClass;
      }
    }
    if (progLabel) progLabel.textContent = label;
    if (progMeta) progMeta.textContent = meta;
  }

  const isPro = <?php echo $this->isPro ? 'true' : 'false'; ?>;
  const freeLimit = 5;
  function refreshBackupLimitState(){
    const count = parseInt(document.getElementById('uab-backup-count')?.textContent || '0', 10);
    const info = document.getElementById('uab-limit-info');
    if (info) {
      info.textContent = isPro
        ? <?php echo json_encode($uk ? 'PRO: необмежена кількість резервних копій' : 'PRO: unlimited backups'); ?>
        : <?php echo json_encode($uk ? 'Free: збережено ' : 'Free: '); ?> + count + <?php echo json_encode($uk ? ' із 5 копій' : ' of 5 backups used'); ?>;
      info.classList.toggle('text-danger', !isPro && count >= freeLimit);
      info.classList.toggle('fw-bold', !isPro && count >= freeLimit);
    }
    if (createBtn && !activeRunId) createBtn.disabled = !isPro && count >= freeLimit;
  }
  refreshBackupLimitState();

  function bindDeleteBtn(btn){
    btn.addEventListener('click', async () => {
      try {
        await api('deleteBackup', {name: btn.dataset.name});
        const tr = btn.closest('tr');
        if (tr) tr.remove();
        const cnt = document.getElementById('uab-backup-count');
        if (cnt) cnt.textContent = String(Math.max(0, parseInt(cnt.textContent || '0', 10) - 1));
        refreshBackupLimitState();
      } catch(e){ msg(e.message, true); }
    });
  }
  document.querySelectorAll('.uab-del').forEach(bindDeleteBtn);

  function prependBackupRow(d){
    const tbody = document.getElementById('uab-backups-tbody');
    if (!tbody) return;
    const empty = document.getElementById('uab-empty-row');
    if (empty) empty.remove();
    const tr = document.createElement('tr');
    const tdName = document.createElement('td');
    const code = document.createElement('code');
    code.textContent = d.name;
    tdName.appendChild(code);
    const tdDate = document.createElement('td');
    tdDate.textContent = d.date || new Date().toISOString().slice(0, 19).replace('T', ' ');
    const tdSize = document.createElement('td');
    tdSize.textContent = ((d.size || 0) / 1048576).toFixed(2) + ' MB';
    const tdAct = document.createElement('td');
    tdAct.className = 'd-flex gap-2';
    const dl = document.createElement('a');
    dl.className = 'btn btn-sm btn-outline-primary';
    dl.href = 'index.php?option=com_uabackup&task=display.download&name=' + encodeURIComponent(d.name) + '&' + encodeURIComponent(token) + '=1';
    dl.textContent = i18n.download;
    const del = document.createElement('button');
    del.type = 'button';
    del.className = 'btn btn-sm btn-outline-danger uab-del';
    del.dataset.name = d.name;
    del.textContent = i18n.del;
    bindDeleteBtn(del);
    tdAct.appendChild(dl);
    tdAct.appendChild(del);
    tr.appendChild(tdName);
    tr.appendChild(tdDate);
    tr.appendChild(tdSize);
    tr.appendChild(tdAct);
    tbody.insertBefore(tr, tbody.firstChild);
    const cnt = document.getElementById('uab-backup-count');
    if (cnt) cnt.textContent = String(parseInt(cnt.textContent || '0', 10) + 1);
    refreshBackupLimitState();
  }

  function formatStepInfo(s){
    const elapsed = (s.elapsed_sec || 0) + i18n.sec;
    if (s.phase === 'db') {
      return {
        label: i18n.db + ' (' + s.tables_done + '/' + s.tables_total + ' ' + i18n.tables + ')',
        meta: s.rows_total + ' ' + i18n.rows + ' · ' + elapsed,
      };
    }
    if (s.phase === 'scan') {
      return {
        label: i18n.scan + '...',
        meta: s.files_total + ' ' + i18n.files + ' · ' + elapsed,
      };
    }
    if (s.phase === 'zip') {
      return {
        label: i18n.zip + ' (' + s.files_done + '/' + s.files_total + ')',
        meta: elapsed,
      };
    }
    if (s.phase === 'finish') {
      return { label: i18n.finish, meta: elapsed };
    }
    return { label: i18n.init, meta: elapsed };
  }

  cancelBtn?.addEventListener('click', () => {
    if (!activeRunId) return;
    cancelRequested = true;
    cancelBtn.disabled = true;
    setProgress(parseInt(progBar?.getAttribute('aria-valuenow') || '0', 10), i18n.stopping, '', 'progress-bar-striped progress-bar-animated bg-warning text-dark');
  });

  createBtn?.addEventListener('click', async () => {
    if (activeRunId) return;
    cancelRequested = false;
    createBtn.disabled = true;
    if (cancelBtn) { cancelBtn.disabled = false; cancelBtn.classList.remove('d-none'); }
    msg('');
    setProgress(2, i18n.init, '0' + i18n.sec, 'progress-bar-striped progress-bar-animated bg-primary');

    try {
      let step = await api('backupStart');
      activeRunId = step.run_id;
      const info0 = formatStepInfo(step);
      setProgress(step.percent || 2, info0.label, info0.meta, 'progress-bar-striped progress-bar-animated bg-primary');

      while (step.phase !== 'done') {
        if (cancelRequested) {
          await api('backupCancel', { run_id: activeRunId });
          setProgress(0, i18n.cancelled, '', 'bg-secondary');
          msg(i18n.cancelled, false);
          return;
        }
        step = await api('backupStep', { run_id: activeRunId });
        if (step.phase === 'done') {
          break;
        }
        const info = formatStepInfo(step);
        setProgress(step.percent || 0, info.label, info.meta, 'progress-bar-striped progress-bar-animated bg-primary');
      }

      const mb = ((step.size || 0) / 1048576).toFixed(2) + ' MB';
      setProgress(
        100,
        i18n.done + ' ' + step.name,
        mb + ' · ' + (step.files || 0) + ' ' + i18n.files + ' · ' + (step.tables || 0) + ' ' + i18n.tables + ' · ' + (step.elapsed_sec || 0) + i18n.sec,
        'bg-success'
      );
      msg(i18n.done + ' ' + step.name);
      prependBackupRow(step);
    } catch(e) {
      const errMsg = e && e.message ? e.message : 'Backup failed';
      setProgress(parseInt(progBar?.getAttribute('aria-valuenow') || '0', 10), errMsg, '', 'bg-danger');
      msg(errMsg, true);
      if (activeRunId) {
        try { await api('backupCancel', { run_id: activeRunId }); } catch(_) {}
      }
    } finally {
      activeRunId = null;
      cancelRequested = false;
      createBtn.disabled = false;
      refreshBackupLimitState();
      if (cancelBtn) { cancelBtn.classList.add('d-none'); cancelBtn.disabled = false; }
    }
  });
  document.getElementById('uab-run-st')?.addEventListener('click', async () => {
    try {
      const r = await api('runSelfTest');
      const out = document.getElementById('uab-st-out');
      out.textContent = '';
      (r.steps || []).forEach((s) => {
        const div = document.createElement('div');
        div.className = 'p-2 rounded border ' + (s.ok ? 'bg-success-subtle border-success-subtle' : 'bg-danger-subtle border-danger-subtle');
        div.textContent = (s.ok ? '✓ ' : '✕ ') + s.label + ' — ' + s.detail + ' (' + s.duration_ms + ' ms)';
        out.appendChild(div);
      });
      msg('Self-Test: ' + r.passed_count + ' / ' + r.total_count);
    } catch(e){ msg(e.message, true); }
  });
  document.getElementById('uab-regen-key')?.addEventListener('click', async () => {
    try { const r = await api('regenSyncKey'); document.getElementById('uab-sync-key').value = r.key; msg('Sync key updated'); } catch(e){ msg(e.message, true); }
  });
  document.getElementById('uab-check-lic')?.addEventListener('click', async () => {
    try { const r = await api('checkLicense'); msg(r.license.valid ? 'PRO Active' : 'Free Edition'); } catch(e){ msg(e.message, true); }
  });
  document.getElementById('uab-check-upd')?.addEventListener('click', async () => {
    try { const r = await api('checkUpdate'); document.getElementById('uab-upd-info').textContent = 'v1.2.1 → v' + r.latest; msg('GitHub checked'); } catch(e){ msg(e.message, true); }
  });
})();
</script>

<?php if (!empty($this->projectAdHtml)): ?>
<div class="container-fluid mt-4 mb-3">
  <div class="card border-secondary-subtle">
    <div class="card-body py-3">
      <div class="small text-muted mb-2"><?php echo I18n::isUk() ? 'Реклама від UA Project Manager' : 'Advertisement from UA Project Manager'; ?></div>
      <?php echo $this->projectAdHtml; ?>
    </div>
  </div>
</div>
<?php endif; ?>
