let activityState, materialActivity;

function repairMaterialActivity() {
  if (data === activityState) return materialActivity;
  const byRepair = new Map(), byMove = new Map();
  function add(map, key, entry) {
    if (!map.has(key)) map.set(key, []);
    map.get(key).push(entry);
  }
  for (const log of data.audit) {
    if (!['登记维修库存配件','登记维修自购配件'].includes(log.action)) continue;
    const event = {when: log.at, label: '维修用料', platform: recordPlatform(log), info: [log.code,log.detail,log.linkedDevice]};
    add(byRepair, log.code, event);
    const moveId = log.input?.['关联出库'] || String(log.detail || '').split(' · ').pop();
    if (log.action === '登记维修库存配件' && /^CK-\d+$/.test(moveId)) add(byMove, moveId, event);
  }
  activityState = data;
  materialActivity = {byRepair, byMove};
  return materialActivity;
}

function usageMaterials(period) {
  const found = [], highlights = new Map(), contextByMove = new Map();
  const activity = repairMaterialActivity();
  for (const row of liveOutbound()) {
    const stock = part(row.part);
    const byPart = matches(row.id, row.part, ...(stock ? partSearchValues(stock) : []));
    const context = traceContext(row);
    const baseLabel = row.repairId ? '维修出库' : row.source === 'directUse' ? '库存领用' : '出库';
    const events = [{when:row.date, label:baseLabel, platform:recordPlatform(row),
      info:[row.takenBy, venueLabel(row), row.note, equipmentLabel(row.device || ''), baseLabel, context.source]}];
    for (const use of row.followups || []) {
      events.push({when:use.date, label:'补记使用', platform:recordPlatform(use),
        info:[use.partner, use.purpose, use.relatedRepair, equipmentLabel(use.device || '')]});
    }
    for (const ship of context.shipments) {
      events.push({when:ship.when, label:'随货发出', platform:recordPlatform(ship),
        info:[ship.id, ship.tracking, ...shipmentVehicleNames(ship), venueLabel(ship), ship.region]});
    }
    for (const event of activity.byMove.get(row.id) || []) {
      const repair = context.repairs.find(r => r.id === event.info[0]);
      if (repair) events.push({...event, info:[...event.info, vehicleLabel(repair), venueLabel(repair), repair.issue]});
    }
    const eligible = events.filter(e => (!platformFilter || e.platform === platformFilter)
      && (byPart || matches(e.label, e.when, e.platform, platformLabel(e.platform), ...e.info)));
    let latest = lastPeriodEvent(eligible, period);
    if (!latest && period.preset === 'all' && (!platformFilter || context.platforms.includes(platformFilter))
      && matches(...traceValues(row, context))) latest = {when:row.date, label:baseLabel};
    if (!latest) continue;
    found.push(row);
    highlights.set(row.id, latest);
    contextByMove.set(row.id, context);
  }
  found.sort((a,b) => recordMinute(highlights.get(b.id).when).localeCompare(recordMinute(highlights.get(a.id).when)));
  return {rows:found, highlights, contextByMove};
}

function usageDevices(period) {
  const cards = [];
  const all = period.preset === 'all';
  const grouped = new Map(), changes = new Map();
  for (const entry of data.history) {
    if (!platformMatch(entry)) continue;
    const from = recordMinute(entry.date).slice(0,10);
    const to = recordMinute(entry.end || beijingToday()).slice(0,10);
    if (!all && (!from || (period.end && from > period.end.slice(0,10)) || (period.start && to < period.start.slice(0,10)))) continue;
    if (!grouped.has(entry.device)) grouped.set(entry.device, []);
    grouped.get(entry.device).push(entry);
  }
  // Catalog devices carry no creation date. Use their recorded catalog operations when present.
  const catalogActions = new Set(['新增台账设备','修改台账设备','还原修改台账设备','撤销台账设备','恢复台账设备','新增设备','修改设备','撤销设备','删除设备','恢复设备']);
  for (const log of data.audit) {
    if (catalogActions.has(log.action) && !changes.has(log.code) && platformMatch(log) && inRecordPeriod(log.at, period)) changes.set(log.code, log);
  }
  const catalog = data.devices.filter(([id]) => !data.deletedDevices.includes(id) || grouped.has(id) || changes.has(id));
  for (const [id, name] of catalog) {
    const entries = grouped.get(id) || [], change = changes.get(id);
    const archived = data.deletedDevices.includes(id), current = active(id);
    const currentStatus = archived ? '已撤销' : current ? '使用中' : '闲置';
    if (!entries.length && !change && (!all || platformFilter)) continue;
    const byIdentity = matches(id, name);
    const selected = byIdentity ? entries : entries.filter(row =>
      matches(row.partner, row.note, row.date, row.end, row.platform, platformLabel(row.platform), row.end ? '已归还' : '使用中'));
    if (!byIdentity && !selected.length && !(change && matches(change.detail, change.action)) && !(all && matches(currentStatus))) continue;
    const entry = selected.slice().sort((a,b) => recordMinute(b.date).localeCompare(recordMinute(a.date)))[0];
    const endDay = period.end ? period.end.slice(0,10) : beijingToday();
    const inUse = entry && (!entry.end || recordMinute(entry.end).slice(0,10) > endDay);
    const status = all ? currentStatus : entry ? (inUse ? '时段内领用中' : '期间已归还') : change.action;
    const actions = link('查看使用历史', 'history:' + id) + (archived ? '' : link('修改名称', 'editDevice:' + id)
      + (current ? link('修改领用方', 'editPartner:' + id) + link('修改平台', 'editPlatform:' + id)
        + link('登记归还', 'return:' + id) : link('撤销', 'deleteDevice:' + id)));
    const fields = [['台账编号', esc(id)], ['当前状态', esc(currentStatus)], ['当前领用方', esc(venueLabel(current) || '—')]];
    if (entry) fields.push(['匹配的领用记录',esc([venueLabel(entry), entry.date, entry.end || '使用中'].filter(Boolean).join(' · ')),true]);
    if (change) fields.push(['档案操作',esc(change.action + ' · ' + auditTime(change.at)),true]);
    cards.push(logisticsCard(esc(name), id, pill(status, 'neutral'), fields, actions));
  }
  return cards;
}

function usageSection(title, icon, count, unit, body, empty, main = false) {
  return '<section class="usage-section' + (main ? ' fleet-section' : '') + '"><div class="usage-section-head"><h2>'
    + mechIcon(icon) + esc(title) + '</h2><span class="usage-count">' + count + ' ' + unit + '</span></div>'
    + (count ? body : '<p class="usage-empty">' + esc(empty) + '</p>') + '</section>';
}

function usageResults(period) {
  const vehicles = matchingVehicles(filter, platformFilter, period);
  const materials = usageMaterials(period), devices = usageDevices(period);
  return '<div class="usage-layout">'
    + usageSection('车辆流转历史','usage',vehicles.length,'辆',vehicleHistoryCards(vehicles,true),'当前筛选下没有车辆流转记录',true)
    + usageSection('耗材流向','moves',materials.rows.length,'笔',traceCards(materials.rows,account.canWrite,materials),'当前筛选下没有耗材流向记录')
    + usageSection('台账设备使用','stock',devices.length,'台',logisticsCards(devices),'当前筛选下没有台账设备使用记录') + '</div>';
}
