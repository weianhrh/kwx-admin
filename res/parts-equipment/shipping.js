const shipmentPickers = new WeakMap();

function shipmentVehicles(row) {
  return row?.vehicles || (row?.device ? [row] : []);
}

function shipmentVehicleNames(row) {
  return shipmentVehicles(row).map(vehicleLabel);
}

function sourceVenueLabel(car, shipment) {
  if (shipment?.returnId) return '公司暂存';
  if (car.sourceVenueId == null) return '来源场地未记录';
  if (!Number(car.sourceVenueId)) return '未绑定场地';
  return [car.sourceVenueName, '#' + car.sourceVenueId].filter(Boolean).join(' ');
}

function vehicleSourceLabel(car, shipment) {
  return [platformLabel(car.vehiclePlatform || car.platform || 'RC'), sourceVenueLabel(car, shipment)].join(' · ');
}

function vehicleModeField(singleField) {
  return '<fieldset class="dispatch-picker"><legend>发货车辆（选填）</legend>'
    + '<div class="dispatch-picker-bar"><div class="dispatch-modes" role="group" aria-label="发货车辆选择方式">'
    + '<button type="button" data-vehicle-mode="single">单选</button><button type="button" data-vehicle-mode="batch">多选</button></div>'
    + '<label class="dispatch-source">车辆来源平台<select data-shipment-source><option value="">跨平台查找</option>'
    + platformOptions('') + '</select></label></div>'
    + '<div data-single-vehicle>' + singleField + '<small class="muted" data-single-note></small></div>'
    + '<div data-batch-vehicles hidden>'
    + lookupField('车辆所在场地', 'vehicleVenue', 'venues')
    + '<label>查找车辆<input type="search" data-batch-search placeholder="车辆名称、序列号或图传编号" autocomplete="off"></label>'
    + '<div class="dispatch-list-head"><span data-batch-status role="status"></span>'
    + '<button type="button" class="link" data-select-visible hidden>全选当前结果</button></div>'
    + '<div class="dispatch-options" data-batch-options></div>'
    + '<details class="dispatch-selection"><summary><strong data-batch-count>已选 0 辆</strong><span data-selection-preview></span></summary>'
    + '<div data-batch-selected></div></details></div></fieldset>';
}

function setupShipmentPicker(form, shipment) {
  const box = form.querySelector('.dispatch-picker');
  const source = box.querySelector('[data-shipment-source]');
  const single = box.querySelector('[name=device]');
  const multi = box.querySelector('[data-batch-vehicles]');
  const venue = multi.querySelector('[name=vehicleVenue]');
  const search = multi.querySelector('[data-batch-search]');
  const options = multi.querySelector('[data-batch-options]');
  const selectVisible = multi.querySelector('[data-select-visible]');
  const note = box.querySelector('[data-single-note]');
  const members = shipmentVehicles(shipment);
  const chosen = new Map(members.map(car => [vehicleKey(car), car]));
  source.value = members[0]?.vehiclePlatform || form.elements.platform.value || originPlatform;
  let mode = members.length > 1 ? 'batch' : 'single';
  let available = [], visible = [], partial = '', timer, controller;

  function renderSelection() {
    const cars = [...chosen.values()];
    multi.querySelector('[data-batch-count]').textContent = '已选 ' + cars.length + ' 辆';
    multi.querySelector('[data-selection-preview]').textContent = cars.slice(0,2).map(v => v.deviceName || v.device).join('、')
      + (cars.length > 2 ? '…' : '');
    multi.querySelector('[data-batch-selected]').innerHTML = cars.length ? cars.map(car =>
      '<div class="dispatch-picked"><span><strong>' + esc(car.deviceName || car.device) + '</strong><small>'
      + esc(car.device + ' · ' + vehicleSourceLabel(car)) + '</small></span><button class="link" type="button" data-remove-vehicle="'
      + esc(vehicleKey(car)) + '" aria-label="移除 ' + esc(platformLabel(car.vehiclePlatform || car.platform) + ' ' + car.device) + '">移除</button></div>'
    ).join('') : '<p class="muted">尚未选择车辆</p>';
    const full = visible.length && visible.every(car => chosen.has(vehicleKey(car)));
    selectVisible.textContent = full ? '取消全选当前结果' : '全选当前结果';
    selectVisible.hidden = !visible.length;
    for (const input of options.querySelectorAll('input')) input.checked = chosen.has(input.dataset.vehicleKey);
  }

  function renderOptions(message = '') {
    const term = search.value.trim().toLowerCase();
    const scopedVenue = !!venue.dataset.venueId;
    visible = scopedVenue && term ? available.filter(car =>
      [car.deviceName,car.share_name,car.device,car.image_device_serial,car.bk_image_device_serial]
        .some(value => String(value || '').toLowerCase().includes(term))) : available;
    options.innerHTML = visible.map(car => {
      const name = car.deviceName || car.device;
      return '<label class="dispatch-option"><input type="checkbox" value="' + esc(car.device) + '" data-vehicle-key="' + esc(vehicleKey(car)) + '"><span>'
        + '<strong title="' + esc(name) + '">' + esc(name) + '</strong><small>' + esc(car.device + ' · ' + vehicleSourceLabel(car))
        + (car.image_device_serial ? ' · 图传 ' + esc(car.image_device_serial) : '') + '</small></span></label>';
    }).join('');
    options.hidden = !visible.length;
    const result = visible.length ? (scopedVenue ? '场地内匹配 ' : '搜索结果 ') + visible.length + ' 辆'
      : scopedVenue && !term ? '该场地暂无车辆。' : '没有匹配的车辆。';
    multi.querySelector('[data-batch-status]').textContent = message || [result, partial].filter(Boolean).join(' · ');
    renderSelection();
  }

  function cancelRequest() {
    clearTimeout(timer);
    controller?.abort();
    controller = null;
  }

  function load(delay = 0) {
    cancelRequest();
    available = []; partial = '';
    if (mode !== 'batch') return;
    const venueId = venue.dataset.venueId;
    const scope = venueId ? venue.dataset.source : source.value;
    if (scope && !connectedPlatforms.includes(scope)) { renderOptions(platformLabel(scope) + '尚未接入车辆查询。'); return; }
    if (!venueId && !search.value.trim()) { renderOptions('选择车辆所在场地，或输入关键词找车。'); return; }
    const signal = (controller = new AbortController()).signal;
    const args = new URLSearchParams({lookup:venueId ? 'venueVehicles' : 'vehicles', platform:scope, q:venueId || search.value.trim()});
    renderOptions('正在加载车辆…');
    timer = setTimeout(async () => {
      try {
        const result = await request(api + '?' + args, {signal});
        if (signal.aborted || !form.isConnected || !modal.open) return;
        const unique = new Map();
        for (const row of result.items) {
          if (!row.serial_number || !connectedPlatforms.includes(row.platform) || (scope && row.platform !== scope)) continue;
          const car = {device:row.serial_number, deviceName:row.name || row.share_name || '', vehiclePlatform:row.platform, vehicleLinked:true,
            sourceVenueId:Number(row.venue_id || 0), sourceVenueName:row.venue_name || '', share_name:row.share_name,
            image_device_serial:row.image_device_serial, bk_image_device_serial:row.bk_image_device_serial};
          unique.set(vehicleKey(car),car);
        }
        available = [...unique.values()];
        const unavailable = (result.unavailablePlatforms || []).map(platformLabel);
        partial = unavailable.length ? unavailable.join('、') + '暂未返回结果' : '';
        renderOptions();
      } catch (error) {
        if (!signal.aborted && form.isConnected && modal.open) renderOptions(error.message);
      }
    }, delay);
  }

  function setVehicle(car, checked) {
    const key = vehicleKey(car);
    if (!checked) chosen.delete(key);
    else if (!chosen.has(key)) chosen.set(key,car);
  }

  function singleVehicle() {
    const value = single.value.trim();
    if (!value) return null;
    const linked = !!single.dataset.source && single.value === single.dataset.selectedValue;
    const car = {device:value, deviceName:linked ? single.dataset.vehicleName : '',
      vehiclePlatform:linked ? single.dataset.source : source.value, vehicleLinked:linked};
    if (linked && single.dataset.venueId !== '') {
      car.sourceVenueId = Number(single.dataset.venueId);
      car.sourceVenueName = single.dataset.sourceVenueName || '';
    }
    return car;
  }

  function resetInput(input) {
    closeLookup(input);
    input.value = '';
    clearLookupIdentity(input);
  }

  function showMode() {
    box.querySelector('[data-single-vehicle]').hidden = mode !== 'single';
    multi.hidden = mode !== 'batch';
    single.disabled = mode !== 'single';
    for (const button of box.querySelectorAll('[data-vehicle-mode]')) {
      button.setAttribute('aria-pressed',String(button.dataset.vehicleMode === mode));
    }
    note.textContent = mode === 'single' && chosen.size > 1
      ? '当前按单辆发货。切回多选可查看已勾选的 ' + chosen.size + ' 辆。' : '';
  }

  for (const button of box.querySelectorAll('[data-vehicle-mode]')) button.addEventListener('click', () => {
    const next = button.dataset.vehicleMode;
    if (next === mode) return;
    if (next === 'batch') {
      const car = singleVehicle();
      if (car && !car.vehiclePlatform) { note.textContent = '手填序列号请先选择车辆来源平台。'; return; }
      if (car) setVehicle(car,true);
      closeLookup(single);
    } else {
      cancelRequest();
      closeLookup(venue);
      const first = chosen.values().next().value;
      resetInput(single);
      if (first) {
        source.value = first.vehiclePlatform || first.platform || 'RC';
        if (venue.dataset.source !== source.value) { resetInput(venue); search.value = ''; }
        single.value = single.dataset.selectedValue = first.device;
        single.dataset.source = first.vehicleLinked ? source.value : '';
        single.dataset.vehicleName = first.deviceName || '';
        single.dataset.venueId = first.sourceVenueId ?? '';
        single.dataset.sourceVenueName = first.sourceVenueName || '';
        single.closest('.lookup-field').querySelector('[data-lookup-selection]').textContent = vehicleSourceLabel(first);
      }
    }
    mode = next;
    showMode();
    if (mode === 'batch') load();
  });
  source.addEventListener('change', () => {
    resetInput(venue);
    if (mode === 'single' && single.dataset.source && source.value && single.dataset.source !== source.value) resetInput(single);
    search.value = '';
    load();
  });
  search.addEventListener('input', () => { if (venue.dataset.venueId) renderOptions(); else load(220); });
  options.addEventListener('change', event => {
    const car = visible.find(item => vehicleKey(item) === event.target.dataset.vehicleKey);
    if (car) { setVehicle(car,event.target.checked); renderSelection(); }
  });
  selectVisible.addEventListener('click', () => {
    const add = !visible.every(car => chosen.has(vehicleKey(car)));
    for (const car of visible) setVehicle(car,add);
    renderSelection();
  });
  multi.addEventListener('click', event => {
    const remove = event.target.closest('[data-remove-vehicle]');
    if (remove) { chosen.delete(remove.dataset.removeVehicle); renderSelection(); }
  });
  venue.addEventListener('input', () => {
    if (venue.dataset.venueId && venue.value !== venue.dataset.selectedValue) {
      clearLookupIdentity(venue);
      search.value = '';
      load();
    }
  });
  shipmentPickers.set(form,{
    setVenue() { search.value = ''; load(); },
    vehicles() {
      const items = mode === 'batch' ? [...chosen.values()] : [singleVehicle()].filter(Boolean);
      return items.map(car => {
        const platform = car.vehiclePlatform || car.platform;
        if (!platform) throw new Error('手填序列号请先选择车辆来源平台。');
        const item = car.vehicleLinked ? {device:car.device, vehiclePlatform:platform} : {device:car.device, manualPlatform:platform};
        if (car.sourceVenueId != null) item.sourceVenueId = car.sourceVenueId;
        return item;
      });
    },
    cancelRequest
  });
  showMode();
  if (mode === 'batch') load();
}
