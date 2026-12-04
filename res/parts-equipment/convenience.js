function shipmentMessage(row) {
  const lines = [row.returnId ? '【发货记录 · 暂存转发】' : '【发货记录】'];
  function add(label, value) {
    if (value) lines.push(label + '：' + value);
  }
  add('发货单号', row.id);
  add('发货时间（北京时间）', row.when && displayTime(row.when));
  add('收货平台', platformLabel(row.platform));
  add('收货场地 / 加盟商', venueLabel(row));
  add('收货地址', row.region);
  const vehicles = shipmentVehicles(row).map(car =>
    [car.deviceName, car.device].filter(Boolean).join(' · ') + '（来源：' + vehicleSourceLabel(car,row) + '）');
  if (vehicles.length > 1) {
    lines.push('发货车辆（' + vehicles.length + ' 辆）', ...vehicles.map((vehicle,index) => (index + 1) + '. ' + vehicle));
  } else add('车辆', vehicles[0]);
  const contents = shipmentItems(row).concat(row.items || []).filter(Boolean);
  if (contents.length) lines.push('发货内容', ...contents.map(item => '· ' + item));
  add('物流公司', row.carrier);
  add('运单号', row.tracking);
  add('备注', row.note);
  return lines.join('\n');
}

async function copyShipment(id) {
  const row = liveShipments().find(item => item.id === id);
  if (!row) return;
  const message = shipmentMessage(row);
  const success = '已复制，可粘贴到微信';
  if (navigator.clipboard?.writeText) {
    try {
      await navigator.clipboard.writeText(message);
      showToast(success);
      return;
    } catch {
      // Some embedded dashboards disallow the async Clipboard API.
    }
  }
  const previous = document.activeElement;
  const text = document.createElement('textarea');
  text.className = 'clipboard-buffer';
  text.readOnly = true;
  text.value = message;
  (modal.open ? modal : document.body).append(text);
  let copied = false;
  try {
    text.focus({preventScroll: true});
    text.select();
    copied = document.execCommand('copy');
  } catch {
    // The selectable message below is also available when both APIs are blocked.
  } finally {
    text.remove();
    previous?.focus({preventScroll: true});
  }
  if (copied) {
    showToast(success);
    return;
  }
  openModal('复制微信发货信息', '<label for="shipmentCopyText">请复制下方文字后粘贴到微信。</label>'
    + '<textarea id="shipmentCopyText" readonly></textarea>');
  const manual = document.getElementById('shipmentCopyText');
  manual.value = message;
  manual.focus();
  manual.select();
}
