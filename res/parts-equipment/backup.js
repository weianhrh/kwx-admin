function openBackup() {
  const today = beijingToday();
  const presets = [['today', '今日'], ['yesterday', '昨日'], ['custom', '自定义'], ['all', '全部历史']];
  const choices = presets.map(([value, label]) => '<label><input type="radio" name="preset" value="' + value + '"'
    + (value === 'today' ? ' checked' : '') + '><span>' + label + '</span></label>').join('');
  function timeField(label, name, time) {
    return field(label, '<input type="datetime-local" name="' + name + '" value="' + today + 'T' + time + '" required disabled>');
  }
  openModal('数据备份与交接', '<form id="backupExportForm"><fieldset class="backup-presets"><legend>导出范围（北京时间）</legend>'
    + '<div>' + choices + '</div></fieldset><div class="form-grid" data-custom-period hidden>'
    + timeField('开始时间', 'start', '00:00') + timeField('结束时间', 'end', '23:59') + '</div>'
    + '<p class="muted" data-export-hint></p><p class="error" role="alert"></p>'
    + (account.canWrite ? '<div class="actions"><button class="btn primary" type="submit">导出 JSON</button></div>' : '') + '</form>');
  const form = modal.querySelector('#backupExportForm');
  const controls = form.elements;
  function displayRange() {
    const custom = controls.preset.value === 'custom';
    form.querySelector('[data-custom-period]').hidden = !custom;
    controls.start.disabled = controls.end.disabled = !custom;
    const hint = controls.preset.value === 'all'
      ? '导出全平台库存、设备和全部历史业务记录。商品图片保存在 RC 后台。'
      : '导出全平台所选时段的业务和操作记录，附相关配件与设备资料。'
        + (custom ? '仅登记日期的出入库等记录按整天计入。' : '');
    form.querySelector('[data-export-hint]').textContent = hint;
    form.querySelector('.error').textContent = '';
  }
  displayRange();
  form.addEventListener('change', displayRange);
  form.addEventListener('submit', event => {
    event.preventDefault();
    const preset = controls.preset.value;
    const fields = {preset};
    if (preset === 'custom') {
      fields.start = controls.start.value;
      fields.end = controls.end.value;
      if (fields.start > fields.end) {
        form.querySelector('.error').textContent = '结束时间不能早于开始时间。';
        controls.end.focus();
        return;
      }
    }
    exportData(preset === 'all' ? 'exportBackup' : 'exportPeriod', fields);
  });
}

function periodHandover(state) {
  // Use the exact revision and range committed by RC, including across a Beijing midnight.
  const [exportLog, ...earlierLogs] = state.audit;
  const range = exportLog.exportRange;
  const matchesTime = value => inRecordPeriod(value, range);
  const audit = earlierLogs.filter(row => matchesTime(row.at));
  const refs = new Set();
  for (const row of audit) {
    for (const id of [row.code, row.linkedDevice, row.input?.['配件编号'], row.previous?.['配件编号'],
      row.input?.['设备编号'], row.previous?.['设备编号'], row.input?.['关联出库']]) {
      if (id) refs.add(id);
    }
  }
  const shipments = state.shipments.filter(row => matchesTime(row.when));
  for (const shipment of shipments) {
    for (const item of shipment.stockItems || []) {
      if (item.part) refs.add(item.part);
      if (item.moveId) refs.add(item.moveId);
    }
  }
  const moves = [], usageFollowups = [];
  for (const {followups, ...move} of state.moves) {
    if (matchesTime(move.date)) {
      moves.push(move);
      refs.add(move.part);
      if (move.device) refs.add(move.device);
    }
    if (refs.has(move.id)) refs.add(move.part);
    for (const use of followups || []) {
      if (matchesTime(use.date)) {
        usageFollowups.push({...use, moveId: move.id, part: move.part, deleted: Boolean(move.deleted)});
        refs.add(move.part);
        if (use.device) refs.add(use.device);
      }
    }
  }
  const returns = state.returns.filter(row => matchesTime(row.when));
  const repairs = [];
  for (const row of state.repairs) {
    const {when, completed, result, serviceFee, dispatch, materials, ...intake} = row;
    const vehicle = {id: row.id, device: row.device, deviceName: row.deviceName, vehiclePlatform: row.vehiclePlatform,
      platform: row.platform, originPlatform: row.originPlatform, deleted: row.deleted};
    if (matchesTime(when)) repairs.push({...intake, when, event: '寄修收件'});
    if (matchesTime(completed)) repairs.push({...vehicle, when: completed, result, serviceFee, event: '维修完工'});
    if (dispatch && matchesTime(dispatch.when)) repairs.push({...vehicle, ...dispatch, event: '维修返寄'});
  }
  // Material rows carry no date. Use the registration event, which also works for older repairs.
  for (const entry of audit) {
    if (entry.action === '登记维修库存配件' || entry.action === '登记维修自购配件') {
      repairs.push({id: entry.code, when: entry.at, event: entry.action, device: entry.linkedDevice,
        platform: entry.businessPlatform, originPlatform: entry.originPlatform, operator: entry.operator,
        detail: entry.detail, input: entry.input});
    }
  }
  const history = [];
  for (const {date, end, ...assignment} of state.history) {
    if (matchesTime(date)) history.push({...assignment, date, event: '设备领用'});
    if (matchesTime(end)) history.push({...assignment, date: end, event: '设备归还'});
  }
  for (const event of history) refs.add(event.device);
  const deletedParts = new Set(state.deletedParts);
  const deletedDevices = new Set(state.deletedDevices);
  const referenceAtExport = {
    parts: state.parts.filter(row => refs.has(row[0]) || (row[7] && refs.has(row[7]))).map(row => ({
      id: row[0], name: row[1], unit: row[2], stockAtExport: row[4], minimum: row[5], customCode: row[6],
      productId: row[7], productInfo: row[8], spec: row[9], deleted: deletedParts.has(row[0])
    })),
    products: state.products.filter(row => refs.has(row.id)),
    devices: state.devices.filter(row => refs.has(row[0])).map(([id, name]) => ({id, name, deleted: deletedDevices.has(id)}))
  };
  return {format: 'rc-parts-equipment-handover', version: 1, exportedAt: exportLog.at.replace(' ', 'T') + '+08:00',
    range, data: {moves, shipments, returns, repairs, usageFollowups, history, audit}, referenceAtExport};
}

function downloadBackup(state, action) {
  if (action === 'exportBackup') {
    const file = {format: 'rc-parts-equipment-online', version: 1, exportedAt: new Date().toISOString(), data: state};
    downloadFile(JSON.stringify(file), 'application/json', 'RC配件设备管理数据-' + beijingToday() + '.json');
    return;
  }
  const file = periodHandover(state);
  const {preset, start, end} = file.range;
  const stamp = value => value.replace('T', '_').replace(':', '');
  const label = preset === 'custom' ? stamp(start) + '-至-' + stamp(end) : start.slice(0, 10);
  downloadFile(JSON.stringify(file, null, 2), 'application/json', 'RC配件设备交接-' + label + '.json');
}
