const datedPages = new Set(['usage', 'shipping', 'repairs', 'logistics', 'moves', 'staff']);
const pagePeriods = new Map();
const timePresets = {today: '今日', yesterday: '昨日', custom: '自定义', all: '全部'};
const beijingMinute = new Intl.DateTimeFormat('sv-SE', {timeZone: 'Asia/Shanghai',
  year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'});

function recordMinute(value) {
  if (typeof value !== 'string' || !value) return '';
  // Older local dates use slashes; timestamps carrying an offset represent instants.
  if (/(?:Z|[+-]\d{2}:?\d{2})$/i.test(value)) {
    const instant = new Date(value);
    return Number.isNaN(instant.getTime()) ? '' : beijingMinute.format(instant).replace(' ', 'T');
  }
  const parts = /^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[ T]+(\d{1,2}):(\d{2})(?::\d{2}(?:\.\d+)?)?)?$/.exec(value);
  if (!parts) return '';
  const [, year, month, day, hour, minute] = parts;
  const date = year + '-' + month.padStart(2, '0') + '-' + day.padStart(2, '0');
  return hour === undefined ? date : date + 'T' + hour.padStart(2, '0') + ':' + minute;
}

function recordPeriod(key = page) {
  const saved = pagePeriods.get(key);
  if (saved?.preset === 'custom') return saved;
  const preset = saved?.preset || 'today';
  if (preset === 'all') return {preset, start: '', end: ''};
  const day = preset === 'yesterday' ? beijingCalendar.format(new Date(Date.now() - 86400000)) : beijingToday();
  return {preset, start: day + 'T00:00', end: day + 'T23:59'};
}

function inRecordPeriod(value, period) {
  if (!period || (!period.start && !period.end)) return true;
  const minute = recordMinute(value);
  if (!minute) return false;
  // A date-only entry is known to the day, never to midnight.
  const start = period.start.slice(0, minute.length), end = period.end.slice(0, minute.length);
  return (!start || minute >= start) && (!end || minute <= end);
}

function periodCaption(period) {
  if (!period.start && !period.end) return '全部时间';
  if (period.preset !== 'custom') return period.start.slice(0, 10);
  const start = displayTime(period.start), end = displayTime(period.end);
  if (!period.start) return '截至 ' + end;
  if (!period.end) return start + ' 起';
  if (period.start.endsWith('T00:00') && period.end.endsWith('T23:59')) {
    return start.slice(0,10) === end.slice(0,10) ? start.slice(0,10) : start.slice(0,10) + ' 至 ' + end.slice(0,10);
  }
  return start + ' 至 ' + (start.slice(0,10) === end.slice(0,10) ? end.slice(11) : end);
}

function recordFilters() {
  const period = recordPeriod();
  const buttons = Object.entries(timePresets).map(([key, label]) =>
    '<button type="button" aria-pressed="' + (period.preset === key) + '" data-action="recordPeriod:' + key + '"'
    + (key === 'custom' ? ' aria-haspopup="dialog"' : '') + '>' + label + '</button>').join('');
  const pending = page === 'repairs' ? '<button type="button" class="btn" aria-pressed="' + pendingOnly
    + '" data-action="pendingFilter">' + (pendingOnly ? '显示全部记录' : '仅看待处理') + '</button>' : '';
  const placeholder = page === 'usage' ? '配件、车辆、设备或加盟商' : '输入关键词搜索';
  const kinds = page === 'moves' ? '<select class="search" data-move-kind aria-label="出入库类型"><option value="">全部类型</option>'
    + ['入库','出库'].map(k => '<option' + (moveKind === k ? ' selected' : '') + '>' + k + '</option>').join('') + '</select>' : '';
  return '<div class="record-filters"><div class="record-time-tools"><div class="record-presets" role="group" aria-label="时间筛选">'
    + buttons + '</div><span class="record-range-caption">' + esc(periodCaption(period)) + '<small>北京时间</small></span></div>'
    + '<div class="record-query-tools">' + platformFilterControl() + kinds + pending
    + '<input class="search" type="search" aria-label="搜索记录" placeholder="' + placeholder + '" value="' + esc(filter) + '"></div></div>';
}

function applyRecordPeriod(preset, start = '', end = '') {
  pagePeriods.set(page, {preset, start, end});
  movePage = 1;
  if (modal.open) modal.close();
  redraw();
  app.querySelector('[data-action="recordPeriod:' + preset + '"]')?.focus({preventScroll: true});
}

function chooseRecordPeriod(preset) {
  if (!Object.hasOwn(timePresets, preset) || !datedPages.has(page)) return;
  if (preset !== 'custom') { applyRecordPeriod(preset); return; }
  const period = recordPeriod(), dateOnly = page === 'moves';
  const inputType = dateOnly ? 'date' : 'datetime-local';
  const suffix = dateOnly ? '日期' : '时间';
  const initial = period.preset === 'all' ? {start: beijingToday() + 'T00:00', end: beijingToday() + 'T23:59'} : period;
  function input(name, label, value) {
    return field(label + suffix, '<input name="' + name + '" type="' + inputType + '" value="' + esc(dateOnly ? value.slice(0,10) : value) + '">');
  }
  openModal('自定义时段（北京时间）', '<form id="recordPeriodForm"><div class="form-grid">'
    + input('start', '开始', initial.start) + input('end', '结束', initial.end) + '</div>'
    + (page === 'usage' ? '<p class="muted">出库、耗材补记和台账领用按日期筛选，车辆流转可精确到分钟。</p>' : '')
    + '<p class="error" role="alert"></p><div class="actions"><button class="btn primary" type="submit">应用筛选</button>'
    + button('取消','close') + '</div></form>');
  modal.querySelector('#recordPeriodForm').addEventListener('submit', event => {
    event.preventDefault();
    const form = event.currentTarget;
    let {start, end} = Object.fromEntries(new FormData(form));
    const error = form.querySelector('.error');
    if (!start && !end) {
      error.textContent = '请至少选择一个' + suffix + '。'; form.elements.start.focus(); return;
    }
    if (start && end && start > end) {
      error.textContent = '结束' + suffix + '不能早于开始' + suffix + '。'; form.elements.end.focus(); return;
    }
    if (dateOnly) { if (start) start += 'T00:00'; if (end) end += 'T23:59'; }
    applyRecordPeriod('custom', start, end);
  });
}

function lastPeriodEvent(events, period) {
  let latest;
  for (const event of events) {
    if (!event.when || !inRecordPeriod(event.when, period)) continue;
    if (!latest || recordMinute(event.when) >= recordMinute(latest.when)) latest = event;
  }
  return latest;
}
