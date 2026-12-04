// Vehicle history is reconstructed from the saved business records, including records from the first release.
let indexedState;
let logistics;

function vehicleKey(row) {
  const source = row.vehiclePlatform || row.platform || 'RC';
  return encodeURIComponent(source + '/' + String(row.device || '').trim().toUpperCase());
}

function logisticsIndex() {
  if (indexedState === data) return logistics;
  const vehicles = new Map();
  const sent = new Map();
  const shipmentsByMove = new Map(), repairsByMove = new Map();
  function indexMoves(index, items, row) {
    for (const id of new Set((items || []).map(item => item.moveId).filter(Boolean))) {
      if (!index.has(id)) index.set(id, []);
      index.get(id).push(row);
    }
  }
  function append(row, event, when, venue, tracking, status, businessPlatform, rank = 0) {
    if (!row.device || !when) return;
    const key = vehicleKey(row);
    if (!vehicles.has(key)) vehicles.set(key, {key, serial: row.device, name: '', source: row.vehiclePlatform || row.platform || 'RC', events: []});
    const group = vehicles.get(key);
    if (!group.name && row.deviceName) group.name = row.deviceName;
    group.events.push({when, event, venue, tracking, status, platform: businessPlatform, source: row.shipmentSource || '', id: row.id, rank});
  }
  for (const row of liveShipments()) {
    indexMoves(shipmentsByMove, row.stockItems, row);
    const venue = venueLabel(row);
    if (row.returnId) sent.set(row.returnId, row);
    for (const member of shipmentVehicles(row)) {
      append({...member, id:row.id, shipmentSource:vehicleSourceLabel(member,row)}, row.returnId ? '暂存转发' : '发给加盟商', row.when, venue, row.tracking, '已发往 ' + venue, recordPlatform(row));
    }
  }
  for (const row of companyReturns()) {
    append(row, returnTypeLabel(row), row.when, venueLabel(row), row.inbound, row.storageType === 'temporary' ? '公司暂存中' : '公司留存中', recordPlatform(row));
  }
  for (const row of liveRepairs()) {
    indexMoves(repairsByMove, row.materials, row);
    const venue = venueLabel(row);
    append(row, '收到寄修', row.when, venue, row.inbound, '公司维修中', recordPlatform(row));
    append(row, '维修完成', row.completed, venue, '', '已完工待返寄', recordPlatform(row), 1);
    if (row.dispatch) {
      const destination = venueLabel(row.dispatch);
      append(row, '维修返寄', row.dispatch.when, destination, row.dispatch.tracking, '已返寄至 ' + destination, recordPlatform(row), 2);
    }
  }
  for (const group of vehicles.values()) {
    group.events.sort((a,b) => recordMinute(a.when).localeCompare(recordMinute(b.when)) || a.id.localeCompare(b.id) || a.rank - b.rank);
    group.latest = group.events[group.events.length - 1];
  }
  indexedState = data;
  logistics = {vehicles, sent, shipmentsByMove, repairsByMove};
  return logistics;
}

function matchingVehicles(query, platform, period = null) {
  const term = query.trim().toLowerCase();
  const groups = [];
  for (const group of logisticsIndex().vehicles.values()) {
    const byVehicle = !term || [group.serial, group.name, platformLabel(group.source)].join(' ').toLowerCase().includes(term);
    const events = group.events.filter(e => inRecordPeriod(e.when, period)
      && (!platform || group.source === platform || e.platform === platform)
      && (byVehicle || [e.id, e.event, e.venue, e.source, e.tracking, e.status, platformLabel(e.platform)].join(' ').toLowerCase().includes(term)));
    if (events.length) groups.push(period ? {...group, events, latest: events[events.length - 1]} : group);
  }
  return groups.sort((a,b) => recordMinute(b.latest.when).localeCompare(recordMinute(a.latest.when)) || a.serial.localeCompare(b.serial));
}

function vehicleHistoryCards(groups, scoped = false) {
  if (!groups.length) return '<p class="empty">暂无符合条件的车辆流转记录</p>';
  const labels = {'发给加盟商':['sent','已发货'], '暂存转发':['sent','已转发'], '维修返寄':['sent','已返寄'],
    '收到寄修':['repair','维修中'], '维修完成':['ready','待返寄'], '加盟商寄回暂存':['held','暂存中'], '寄回公司留存':['held','公司留存']};
  return '<div class="fleet-list"><div class="fleet-columns fleet-labels" aria-hidden="true"><span>车辆 / 序列号</span>'
    + '<span>流转状态</span><span>关联场地</span><span>最近流转</span><span></span></div>' + groups.map(group => {
      const event = group.latest, [tone, status] = labels[event.event] || ['held',event.event];
      const title = group.name || group.serial, site = event.venue || '—';
      return '<button type="button" class="vehicle-history-row fleet-columns fleet-row" data-action="'
        + (scoped ? 'usageVehicle:' : 'vehicleTrace:') + esc(group.key) + '">'
        + '<span class="fleet-identity"><strong title="' + esc(title) + '">' + esc(title) + '</strong>'
        + '<span class="fleet-id"><span class="fleet-platform">' + esc(platformLabel(group.source)) + '</span>'
        + (group.name ? '<span class="fleet-serial" title="' + esc(group.serial) + '">' + esc(group.serial) + '</span>' : '') + '</span></span>'
        + '<span class="fleet-state ' + tone + '">' + esc(status) + '</span>'
        + '<span class="fleet-place" title="' + esc(site) + '">' + esc(site) + '</span>'
        + '<span class="fleet-date"><time>' + esc(displayTime(recordMinute(event.when) || event.when)) + '</time><small>'
        + group.events.length + ' 条记录</small></span><span class="fleet-chevron" aria-hidden="true">›</span></button>';
    }).join('') + '</div>';
}

function showVehicleHistory(key, scoped = false) {
  const group = logisticsIndex().vehicles.get(key);
  if (!group) return;
  const title = [platformLabel(group.source), group.name, group.serial].filter(Boolean).join(' · ');
  if (scoped) {
    const match = matchingVehicles(filter, platformFilter, recordPeriod('usage')).find(item => item.key === key);
    if (!match) return;
    const timeline = match.events.map(e => '<li><time>' + esc(displayTime(recordMinute(e.when) || e.when)) + '</time>'
      + '<strong>' + esc(e.event) + '</strong><span>' + esc([platformLabel(e.platform), e.venue].filter(Boolean).join(' · ')) + '</span>'
      + (e.source ? '<small>车辆来源 · ' + esc(e.source) + '</small>' : '')
      + '<small>' + esc(e.id) + (e.tracking ? '　运单 ' + esc(e.tracking) : '') + '</small></li>').join('');
    openModal(esc(title), '<div class="journey-tools"><span>' + esc(periodCaption(recordPeriod('usage'))) + ' · '
      + match.events.length + ' 条流转</span>' + button('查看完整历史','vehicleTrace:' + key) + '</div>'
      + '<ol class="journey-events">' + timeline + '</ol>');
    return;
  }
  const rows = group.events.map(e => [esc(displayTime(e.when)), esc(e.event), esc(e.source || '—'), esc(e.venue || '—'),
    esc(platformLabel(e.platform)), esc(e.tracking || '—'), esc(e.id)]);
  openModal(esc(title), '<p class="vehicle-current">' + esc(group.latest.status) + '</p>'
    + show(rows, ['时间（北京）', '业务', '发货车辆来源', '加盟商 / 场地', '业务平台', '运单号', '业务单号']));
}

function returnStatus(row) {
  if (logisticsIndex().sent.has(row.id)) return '已转发';
  return row.storageType === 'temporary' ? '暂存中' : '留存中';
}

function pendingTemporary(row) {
  return row.storageType === 'temporary' && !logisticsIndex().sent.has(row.id);
}

function returnTypeLabel(row) {
  return row.storageType === 'temporary' ? '加盟商寄回暂存' : '寄回公司留存';
}

function returnMarkField(type) {
  return field('留存标记', '<select name="storageType"><option value="temporary">加盟商寄回暂存</option><option value="company"'
    + (type === 'company' ? ' selected' : '') + '>公司留存</option></select>');
}

function progressCounts() {
  const repairs = liveRepairs().filter(platformMatch);
  const temporary = companyReturns().filter(row => row.storageType === 'temporary' && platformMatch(row));
  const held = temporary.filter(pendingTemporary).length;
  const working = repairs.filter(row => !row.completed && !row.dispatch).length;
  const waiting = repairs.filter(row => row.completed && !row.dispatch).length;
  return {held, working, waiting, transferred: temporary.length - held, returned: repairs.length - working - waiting, pending: held + working + waiting};
}

function todayMovementLinks(today = beijingToday()) {
  const rows = movementRows({start:today + 'T00:00', end:today + 'T23:59'}, '');
  const directions = [['in','入库'], ['out','出库']];
  return '<div class="monitor-movements" role="group" aria-label="全平台今日出入库">' + directions.map(([action,label]) => {
    const count = rows.filter(row => row.kind === label).length;
    return '<button type="button" data-action="todayMoves:' + action + '"><span>今日' + label + '</span><b>' + count
      + ' 笔</b><i aria-hidden="true">›</i></button>';
  }).join('') + '</div>';
}

function progressMonitor() {
  const parts = liveParts();
  const low = parts.filter(part => part[4] <= part[5]).length;
  const {held, working, waiting, transferred, returned, pending} = progressCounts();
  const shipments = liveShipments().filter(platformMatch);
  const today = beijingToday();
  const shippedToday = shipments.filter(row => recordMinute(row.when).slice(0,10) === today).length;
  function card(title, value, unit, details, action) {
    return '<button type="button" class="progress-card" data-action="' + action + '"><span>' + title + '</span>'
      + '<strong>' + value + '<small>' + unit + '</small></strong>'
      + details.map(detail => '<span class="progress-detail">' + esc(detail) + '</span>').join('') + '</button>';
  }
  return '<section class="panel progress-monitor"><div class="section-head"><h1>业务监视台</h1>'
    + '<label class="workspace-platform">业务平台' + platformFilterControl() + '</label></div><div class="progress-cards">'
    + '<div class="progress-card inventory-monitor"><button type="button" class="inventory-main" data-action="page:stock">'
    + '<span>配件库存 · 全平台共用</span><strong>' + parts.length + '<small>种配件</small></strong>'
    + '<span class="progress-detail">低库存 ' + low + ' 种</span></button>' + todayMovementLinks(today) + '</div>'
    + card('寄回与维修', pending, '条待处理', ['暂存 ' + held + ' · 维修中 ' + working + ' · 待返寄 ' + waiting, '已转发 ' + transferred + ' · 已返寄 ' + returned], 'page:repairs')
    + card('发货记录', shippedToday, '笔今日发货', ['累计发货 ' + shipments.length + ' 笔'], 'page:shipping')
    + '</div></section>';
}

function recentBusinessActivity() {
  const rows = [];
  for (const [index, row] of data.audit.entries()) {
    if (!isBusinessAudit(row) || !platformMatch(row)) continue;
    const reference = row.partAudit?.systemId || row.code || '—';
    const operator = row.operator || (row.operatorId ? '账号 ID ' + row.operatorId : '—');
    rows.push('<button type="button" class="activity-row" data-action="audit:' + index + '">'
      + '<strong class="activity-operator" title="' + esc(operator) + '">' + esc(operator) + '</strong>'
      + '<span class="activity-action">' + esc(auditActionTitle(row)) + '</span>'
      + '<span class="activity-ref" title="' + esc(reference) + '">' + esc(reference) + '</span>'
      + '<time>' + esc(auditTime(row.at)) + '</time><span class="activity-status">'
      + (riskBadge(row) || '<span class="activity-normal">正常</span>') + '</span></button>');
    if (rows.length === 5) break;
  }
  const header = '<div class="activity-head"><span>操作人</span><span>操作事项</span><span>业务编号</span>'
    + '<span>时间（北京时间）</span><span>状态</span></div>';
  return panel('最近操作', rows.length ? '<div class="activity-list">' + header + rows.join('') + '</div>' : '<p class="empty">暂无操作记录</p>',
    button('网页操作记录', 'page:staff'), 'workspace-activity');
}

function returnExportRows(scope, period, platform = platformFilter) {
  const sent = logisticsIndex().sent;
  return companyReturns().filter(row => row.storageType === 'temporary' && (!platform || recordPlatform(row) === platform)
    && (inRecordPeriod(row.when,period) || inRecordPeriod(sent.get(row.id)?.when,period))
    && (scope === 'all' || (scope === 'sent') === sent.has(row.id)))
    .sort((a,b) => b.when.localeCompare(a.when));
}

function selectReturnExport() {
  const period = recordPeriod('repairs');
  const count = returnExportRows('held',period).length;
  openModal('导出寄回暂存', '<p>' + esc(platformLabel(platformFilter) || '全部平台') + ' · ' + esc(periodCaption(period)) + '（北京时间）</p>'
    + field('导出范围', '<select id="returnExportScope" data-start="' + esc(period.start) + '" data-end="' + esc(period.end)
      + '"><option value="held">暂存中</option><option value="sent">已转发</option><option value="all">全部暂存记录</option></select>')
    + '<p id="returnExportCount" class="muted">共 ' + count + ' 条</p>' + button('下载 CSV', 'downloadReturns', true));
}

function returnsCsv(rows) {
  const cells = [['暂存单号','标记','暂存状态','收件时间（北京时间）','登记后台','原业务平台','车辆来源平台','车辆序列号','设备名称',
    '寄回加盟商 / 场地','寄回地址','寄回运单','备注/故障描述','转发单号','转发时间（北京时间）','收货平台','新加盟商 / 场地','物流公司','发货运单']];
  for (const row of rows) {
    const ship = logisticsIndex().sent.get(row.id);
    cells.push([row.id,'加盟商寄回暂存',returnStatus(row),displayTime(row.when),platformLabel(row.originPlatform || 'RC'),platformLabel(recordPlatform(row)),
      platformLabel(row.vehiclePlatform || row.platform || 'RC'),row.device,row.deviceName,venueLabel(row),row.region,row.inbound,row.note,
      ship?.id,ship ? displayTime(ship.when) : '',ship ? platformLabel(recordPlatform(ship)) : '',ship ? venueLabel(ship) : '',ship?.carrier,ship?.tracking]);
  }
  function quote(cell) {
    let value = String(cell ?? '');
    if (/^[\t\r\n]|^\s*[=+@-]/u.test(value)) value = "'" + value;
    return '"' + value.replace(/"/g, '""') + '"';
  }
  return '\uFEFF' + cells.map(row => row.map(quote).join(',')).join('\r\n') + '\r\n';
}
