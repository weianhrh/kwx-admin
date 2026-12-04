const firmwareCatalog = (() => {
  const chunkSize = 384 * 1024;
  const maxFirmware = 32 * 1024 * 1024;
  const maxSource = 4 * 1024 * 1024;
  const presetDeviceTypes = ['汽车', '坦克', '挖掘机', '推土机', '翻斗车', '娃娃机', '液压推土机', '液压翻斗', '液压挖掘机'];
  const versionOrder = new Intl.Collator('zh-CN', {numeric: true, sensitivity: 'base'});
  const dialog = document.getElementById('firmwareDialog');
  let programs = [];
  let selected = null;
  let versions = [];
  let programId = 0;
  let deviceType = '';
  let nameQuery = '';
  let versionQuery = '';
  let generation = 0;
  let submitting = false;
  let attempt = null;

  function read(action, values = {}) {
    return request(api + '?' + new URLSearchParams({firmware: action, ...values}));
  }

  function write(action, values) {
    return request(api + '?firmware=' + action, {
      method: 'POST',
      headers: {'Content-Type': 'application/json', 'X-RC-Parts-CSRF': csrf},
      body: JSON.stringify(values)
    });
  }

  function action(label, name, primary = false, id = '') {
    return '<button type="button" class="btn' + (primary ? ' primary' : '') + '" data-fw="' + name
      + '" data-fw-id="' + esc(id) + '">' + esc(label) + '</button>';
  }

  function notice(text) {
    return '<p class="fw-empty" role="status">' + esc(text) + '</p>';
  }

  function heading(title, subtitle, actions) {
    return '<header class="head page-head"><div class="head-content"><div><h1>' + esc(title)
      + '</h1><p class="muted">' + esc(subtitle) + '</p></div><div class="actions">' + actions + '</div></div></header>';
  }

  function types() {
    const registered = new Set(programs.map(item => item.device_type));
    const custom = [...registered].filter(type => !presetDeviceTypes.includes(type));
    return presetDeviceTypes.concat(custom.sort(versionOrder.compare));
  }

  function typeOptions() {
    return types().map(type => '<option value="' + esc(type) + '"' + (type === deviceType ? ' selected' : '')
      + '>' + esc(type) + '</option>').join('');
  }

  function searched(value, query) {
    return String(value).toLocaleLowerCase().includes(query.trim().toLocaleLowerCase());
  }

  function catalogRows() {
    const rows = programs.filter(item => (!deviceType || item.device_type === deviceType) && searched(item.name, nameQuery));
    if (!rows.length) return notice(programs.length ? '没有找到匹配的程序，可调整名称或设备类型。'
      : account.canWrite ? '目录还是空的，点击「新增程序」登记第一个程序。' : '暂无已登记的程序。');
    return '<ul class="fw-programs">' + rows.map(item =>
      '<li><button type="button" class="fw-program" data-fw="open" data-fw-id="' + esc(item.id) + '">'
      + '<span class="fw-program-name">' + esc(item.name) + '</span><span class="fw-type">' + esc(item.device_type)
      + '</span><span class="fw-count">' + esc(item.versions) + ' 个版本</span><span class="fw-chevron" aria-hidden="true">›</span></button></li>'
    ).join('') + '</ul>';
  }

  function catalogView() {
    return heading('代码烧录查询区', '按设备类型和程序名称查找烧录资料。', account.canWrite ? action('＋ 新增程序', 'newProgram', true) : '')
      + '<section class="panel fw-panel"><div class="fw-section-head"><h2>程序目录</h2><div class="fw-filters">'
      + '<label>设备类型<select id="fwDeviceFilter"><option value="">全部设备类型</option>'
      + typeOptions()
      + '</select></label><label>程序名称<input type="search" id="fwProgramSearch" placeholder="搜索程序名称" value="'
      + esc(nameQuery) + '"></label></div></div><div id="fwRows">' + catalogRows() + '</div></section>';
  }

  function byteLabel(size) {
    if (size < 1024) return size + ' B';
    return size < 1048576 ? (size / 1024).toFixed(1) + ' KB' : (size / 1048576).toFixed(1) + ' MB';
  }

  function versionRows() {
    const rows = versions.filter(row => searched(row.version_label, versionQuery));
    if (!rows.length) return notice(versions.length ? '没有找到这个版本号。'
      : account.canWrite ? '这个程序还没有版本，点击「登记版本」上传固件或填写源码。' : '这个程序还没有已登记的版本。');
    return '<div class="fw-table-scroll"><table class="fw-table"><thead><tr>'
      + ['版本号 / 说明','烧录固件','源码','登记人 / 时间'].map(label => '<th scope="col">' + label + '</th>').join('')
      + '</tr></thead><tbody>' + rows.map(row => {
        const file = Number(row.file_bytes) ? action('下载固件', 'download', false, row.id)
          + '<small class="fw-file">' + esc(row.file_name) + ' · ' + byteLabel(Number(row.file_bytes)) + '</small>' : '<span class="fw-muted">未上传</span>';
        const code = Number(row.source_bytes) ? '<div class="fw-tools">' + action('复制源码', 'copy', false, row.id)
          + action('查看源码', 'preview', false, row.id) + '</div>' : '<span class="fw-muted">未填写</span>';
        return '<tr><th scope="row"><span class="fw-version">' + esc(row.version_label) + '</span>'
          + (row.notes ? '<small class="fw-notes">' + esc(row.notes) + '</small>' : '') + '</th><td>' + file
          + '</td><td>' + code + '</td><td>' + esc(row.admin_name) + '<small>' + esc(row.published_at) + '</small></td></tr>';
      }).join('') + '</tbody></table></div>';
  }

  function detailView() {
    return heading(selected.name, '设备类型 · ' + selected.device_type,
      action('返回程序目录', 'back') + (account.canWrite ? action('＋ 登记版本', 'newVersion', true) : ''))
      + '<section class="panel fw-panel"><div class="fw-section-head"><h2>烧录代码表</h2>'
      + '<div class="fw-filters"><label>版本号<input type="search" id="fwVersionSearch" placeholder="搜索版本号" value="'
      + esc(versionQuery) + '"></label></div></div><div id="fwRows">' + versionRows() + '</div></section>';
  }

  async function render() {
    const ticket = ++generation;
    const target = programId;
    app.innerHTML = notice('正在读取烧录资料…');
    try {
      const result = target ? await read('versions', {programId: target}) : await read('catalog');
      if (page !== 'firmware' || ticket !== generation) return;
      if (target) {
        selected = result.program;
        versions = result.versions.sort((a, b) => versionOrder.compare(b.version_label, a.version_label) || Number(b.id) - Number(a.id));
        app.innerHTML = detailView();
      } else {
        programs = result.programs;
        if (!types().includes(deviceType)) deviceType = '';
        app.innerHTML = catalogView();
      }
    } catch (failure) {
      if (page !== 'firmware' || ticket !== generation) return;
      app.innerHTML = '<section class="panel fw-panel">' + notice(failure.message)
        + '<div class="fw-retry">' + action('重试', 'reload') + (target ? action('返回程序目录', 'back') : '') + '</div></section>';
    }
  }

  function directory() {
    programId = 0;
    selected = null;
    versions = [];
    versionQuery = '';
    ++generation;
  }

  function openDialog(title, body) {
    attempt = null;
    dialog.innerHTML = '<div class="head"><h2 id="fwDialogTitle">' + esc(title) + '</h2>'
      + action('关闭', 'close') + '</div>' + body;
    dialog.showModal();
  }

  function form(kind, fields, saveLabel) {
    return '<form data-fw-form="' + kind + '"><fieldset class="fw-fields">' + fields + '</fieldset>'
      + '<p class="fw-status" role="status" aria-live="polite"></p><div class="actions"><button class="btn primary" type="submit">'
      + saveLabel + '</button>' + action('取消', 'close') + '</div></form>';
  }

  function addProgram() {
    openDialog('新增程序', form('program',
      '<label>设备类型<select name="deviceType" required><option value="">请选择设备类型</option>' + typeOptions()
      + '<option value="custom" data-fw-new-type>＋ 自定义类型</option></select></label>'
      + '<label hidden>自定义类型名称<input name="customType" maxlength="60" placeholder="输入新类型名称" disabled></label>'
      + '<label>程序名称<input name="name" required maxlength="120" placeholder="填写便于查找的程序名称"></label>', '保存程序'));
  }

  function addVersion() {
    openDialog('登记版本', form('version',
      '<p class="fw-context">' + esc(selected.device_type) + ' · ' + esc(selected.name) + '</p>'
      + '<label>版本号<input name="version" required maxlength="80" placeholder="例如 V1.2.0"></label>'
      + '<label>烧录固件<input type="file" name="firmware"><small>选择原文件，最大 32 MB。</small></label>'
      + '<label>源码<textarea name="source" class="fw-code" spellcheck="false" rows="7" placeholder="粘贴本版本的源码，可保留换行和缩进"></textarea>'
      + '<small>固件和源码至少填写一项，源码最大 4 MB。</small></label>'
      + '<label>版本说明（选填）<textarea name="notes" maxlength="2000" rows="2" placeholder="例如适用板型、改动或烧录说明"></textarea></label>',
      '保存版本'));
  }

  function hex(bytes) {
    return Array.from(bytes, n => n.toString(16).padStart(2, '0')).join('');
  }

  async function digest(bytes) {
    if (!window.crypto?.subtle) throw new Error('请用 HTTPS 打开后台，以便校验烧录资料。');
    return hex(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)));
  }

  function encode(bytes) {
    const strings = [];
    for (let i = 0; i < bytes.length; i += 8192) {
      strings.push(String.fromCharCode(...bytes.subarray(i, i + 8192)));
    }
    return btoa(strings.join(''));
  }

  function decode(text) {
    return Uint8Array.from(atob(text), char => char.charCodeAt(0));
  }

  async function saveVersion(formNode, status) {
    const fields = formNode.elements;
    const file = fields.firmware.files[0];
    const source = fields.source.value;
    const version = fields.version.value.trim();
    if (!version) throw new Error('请填写版本号。');
    if (!file && !source.trim()) throw new Error('请上传烧录固件或填写源码，至少提供一项。');
    if (file && (!file.size || file.size > maxFirmware)) throw new Error('请选择非空且不超过 32 MB 的固件文件。');
    const sourceData = new TextEncoder().encode(source.trim() ? source : '');
    if (sourceData.length > maxSource) throw new Error('源码超过 4 MB，请检查粘贴的内容。');
    status.textContent = '正在校验资料…';
    const fileData = file ? new Uint8Array(await file.arrayBuffer()) : new Uint8Array(0);
    const meta = {
      programId, fileName: file?.name || '', fileBytes: fileData.length, sourceBytes: sourceData.length,
      fileSha: file ? await digest(fileData) : '', sourceSha: sourceData.length ? await digest(sourceData) : ''
    };
    const signature = JSON.stringify(meta);
    if (!attempt || attempt.signature !== signature) {
      attempt = {key: hex(crypto.getRandomValues(new Uint8Array(16))), signature};
    }
    const key = attempt.key;
    const draft = await write('begin', {...meta, key});
    const identity = {key, versionId: draft.versionId};
    const total = fileData.length + sourceData.length;
    let sent = 0;
    for (const [kind, bytes] of [['firmware', fileData], ['source', sourceData]]) {
      for (let offset = 0; offset < bytes.length; offset += chunkSize) {
        const block = bytes.subarray(offset, offset + chunkSize);
        status.textContent = '正在上传 · ' + Math.floor(sent * 100 / total) + '%';
        await write('upload', {...identity, kind, chunk: offset / chunkSize, data: encode(block)});
        sent += block.length;
      }
    }
    status.textContent = '正在保存版本…';
    await write('publish', {...identity, version, notes: fields.notes.value});
    versionQuery = '';
  }

  async function retrieve(row, kind, control) {
    const isFile = kind === 'firmware';
    const size = Number(isFile ? row.file_bytes : row.source_bytes);
    const sha = isFile ? row.file_sha : row.source_sha;
    const bytes = new Uint8Array(size);
    for (let offset = 0; offset < size; offset += chunkSize) {
      control.textContent = '读取 ' + Math.floor(offset * 100 / size) + '%';
      const result = await read('content', {versionId: row.id, kind, chunk: offset / chunkSize});
      const block = decode(result.data);
      if (block.length !== Math.min(chunkSize, size - offset)) throw new Error('读取不完整，请重试。');
      bytes.set(block, offset);
    }
    if (await digest(bytes) !== sha) throw new Error('资料校验失败，请重新读取。');
    return bytes;
  }

  function download(bytes, filename) {
    const url = URL.createObjectURL(new Blob([bytes], {type: 'application/octet-stream'}));
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  }

  function showSource(row, source) {
    openDialog('查看源码', '<p class="fw-context">' + esc(selected.name) + ' · ' + esc(row.version_label)
      + '</p><textarea class="fw-code" id="fwSourceText" aria-label="本版本源码" readonly spellcheck="false" rows="15"></textarea>'
      + '<div class="actions">' + action('复制源码', 'copyVisible', true) + '</div><p class="fw-status" role="status"></p>');
    dialog.querySelector('#fwSourceText').value = source;
  }

  async function copySource(text) {
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch {
      const buffer = document.createElement('textarea');
      buffer.value = text;
      buffer.readOnly = true;
      buffer.className = 'clipboard-buffer';
      const previous = document.activeElement;
      (dialog.open ? dialog : document.body).append(buffer);
      try {
        buffer.focus();
        buffer.select();
        return document.execCommand('copy');
      } catch {
        return false;
      } finally {
        buffer.remove();
        previous?.focus({preventScroll: true});
      }
    }
  }

  function selectForCopy() {
    const text = dialog.querySelector('#fwSourceText');
    text.focus();
    text.select();
    dialog.querySelector('.fw-status').textContent = '源码已选中，请按 Ctrl+C 或使用系统的复制菜单。';
  }

  async function takeVersion(control) {
    const row = versions.find(item => Number(item.id) === Number(control.dataset.fwId));
    if (!row) return;
    const command = control.dataset.fw;
    const ticket = generation;
    const label = control.textContent;
    control.disabled = true;
    try {
      const bytes = await retrieve(row, command === 'download' ? 'firmware' : 'source', control);
      if (ticket !== generation || page !== 'firmware') return;
      if (command === 'download') {
        download(bytes, row.file_name);
      } else {
        const source = new TextDecoder('utf-8', {fatal: true, ignoreBOM: true}).decode(bytes);
        if (command === 'copy' && await copySource(source)) {
          showToast('已复制 ' + row.version_label + ' 的源码');
        } else if (!dialog.open && ticket === generation && page === 'firmware') {
          showSource(row, source);
          if (command === 'copy') selectForCopy();
        }
      }
    } catch (error) {
      showToast(error.message);
    } finally {
      control.disabled = false;
      control.textContent = label;
    }
  }

  app.addEventListener('click', event => {
    const control = event.target.closest('[data-fw]');
    if (!control || page !== 'firmware') return;
    switch (control.dataset.fw) {
      case 'back': directory(); render(); break;
      case 'reload': render(); break;
      case 'open': programId = Number(control.dataset.fwId); versionQuery = ''; render(); break;
      case 'newProgram': if (account.canWrite) addProgram(); break;
      case 'newVersion': if (account.canWrite && selected) addVersion(); break;
      case 'preview': case 'copy': case 'download': takeVersion(control); break;
    }
  });

  app.addEventListener('input', event => {
    if (event.target.id === 'fwProgramSearch') {
      nameQuery = event.target.value;
      document.getElementById('fwRows').innerHTML = catalogRows();
    } else if (event.target.id === 'fwVersionSearch') {
      versionQuery = event.target.value;
      document.getElementById('fwRows').innerHTML = versionRows();
    }
  });

  app.addEventListener('change', event => {
    if (event.target.id === 'fwDeviceFilter') {
      deviceType = event.target.value;
      document.getElementById('fwRows').innerHTML = catalogRows();
    }
  });

  dialog.addEventListener('change', event => {
    const select = event.target;
    if (select.name !== 'deviceType') return;
    const custom = select.selectedOptions[0].hasAttribute('data-fw-new-type');
    const input = select.form.elements.customType;
    input.closest('label').hidden = !custom;
    input.disabled = !custom;
    input.required = custom;
    if (custom) input.focus();
  });

  dialog.addEventListener('cancel', event => {
    if (submitting) event.preventDefault();
  });
  dialog.addEventListener('close', () => {
    dialog.replaceChildren();
    attempt = null;
  });
  dialog.addEventListener('click', async event => {
    const command = event.target.closest('[data-fw]')?.dataset.fw;
    if (command === 'close' && !submitting) dialog.close();
    if (command === 'copyVisible') {
      const text = dialog.querySelector('#fwSourceText');
      if (await copySource(text.value)) dialog.querySelector('.fw-status').textContent = '源码已复制。';
      else selectForCopy();
    }
  });
  dialog.addEventListener('submit', async event => {
    event.preventDefault();
    if (submitting || !account.canWrite) return;
    const formNode = event.target;
    const status = formNode.querySelector('.fw-status');
    const fieldset = formNode.querySelector('fieldset');
    const submit = formNode.querySelector('[type="submit"]');
    submitting = true;
    fieldset.disabled = submit.disabled = true;
    const closeButtons = [...dialog.querySelectorAll('[data-fw="close"]')];
    closeButtons.forEach(button => { button.disabled = true; });
    status.classList.remove('error');
    try {
      if (formNode.dataset.fwForm === 'program') {
        const fields = formNode.elements;
        const type = (fields.customType.disabled ? fields.deviceType.value : fields.customType.value).trim();
        if (!type) throw new Error('请填写设备类型。');
        const result = await write('addProgram', {deviceType: type, name: fields.name.value});
        programId = Number(result.programId);
        versionQuery = '';
      } else {
        await saveVersion(formNode, status);
      }
      dialog.close();
      showToast(formNode.dataset.fwForm === 'program' ? '程序已保存，可以登记版本' : '版本已保存');
      await render();
    } catch (error) {
      status.classList.add('error');
      status.textContent = error.message;
    } finally {
      submitting = false;
      fieldset.disabled = submit.disabled = false;
      closeButtons.forEach(button => { button.disabled = false; });
    }
  });

  return {render, directory};
})();
