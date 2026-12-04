function riskSettingsButton() {
  if (!account.canWrite || typeof data.riskRestoreEnabled !== 'boolean' || auditFilter !== 'risk') return '';
  return button('恢复设置（' + (data.riskRestoreEnabled ? '已开启' : '已关闭') + '）', 'riskSettings');
}

function riskRecoveryControl(row) {
  if (!(isRiskAudit(row) || row.riskReview) || row.restored) return '';
  if (!row.restoreKey) return row.risk === '修改记录' ? '' : pill('无可恢复原单', 'neutral');
  if (!data.riskRestoreEnabled) return pill('恢复已关闭', 'neutral');
  if (!account.canWrite) return '';
  return button(row.risk === '修改记录' ? '还原本次修改' : '恢复记录', 'reviewRestore:' + encodeURIComponent(row.restoreKey));
}

function riskReviewControl(row) {
  return account.canWrite && isRiskAudit(row) && row.reviewKey ? button('核对无误，标记正常','openRiskReview:' + row.reviewKey) : '';
}

function openRiskReview(key) {
  const row = data.audit.find(entry => entry.reviewKey === key);
  if (!account.canWrite || !row || !isRiskAudit(row)) return;
  openModal('核对风险操作','<div data-risk-review="' + esc(key) + '" data-revision="' + revision + '">'
    + auditRecordCard(row,'','',false).replace('<details ', '<details open ')
    + '<p class="review-caption">确认后，这条记录归入正常操作，并记下你的账号和核对时间。</p>'
    + '<p class="error" role="alert"></p><div class="actions">' + button('确认标记正常','confirmRiskReview',true)
    + button('返回','backRiskReview') + '</div></div>');
  modal.querySelector('[data-action="backRiskReview"]').focus({preventScroll:true});
}

function commitRiskReview() {
  const container = modal.querySelector('[data-risk-review]');
  if (container) return saveRecoveryChange('reviewRisk',container.dataset.riskReview,{confirmReview:'正常'},container,'已核对，记录已归入正常操作');
}

function confirmEditSave(form) {
  const box = document.createElement('dialog');
  box.setAttribute('aria-labelledby','confirmEditTitle');
  box.className = 'edit-confirmation';
  const subject = [modal.querySelector('#dialogTitle').textContent,form.dataset.device].filter(Boolean).join(' · ');
  box.innerHTML = '<h2 id="confirmEditTitle">确认保存修改</h2><p>' + esc(subject) + '</p>'
    + '<p class="muted">保存后，这次修改将列入风险操作，等待核对。</p>'
    + '<form method="dialog"><div class="actions"><button class="btn primary" value="save">确认保存修改</button>'
    + '<button class="btn" value="back" autofocus>返回编辑</button></div></form>';
  document.body.append(box);
  return new Promise(resolve => {
    box.addEventListener('close', () => { const confirmed = box.returnValue === 'save'; box.remove(); resolve(confirmed); },{once:true});
    box.showModal();
  });
}

function showRiskSettings() {
  if (!account.canWrite || typeof data.riskRestoreEnabled !== 'boolean') return;
  openModal('风险操作恢复设置', '<div data-risk-settings data-revision="' + revision + '">'
    + '<label class="recovery-switch"><input id="riskRestoreEnabled" type="checkbox" role="switch"'
    + (data.riskRestoreEnabled ? ' checked' : '') + '>允许管理员恢复已撤销的记录或还原修改</label>'
    + '<p class="muted">此开关对所有已接入的后台生效。开启后，每次恢复仍需二次确认。</p>'
    + '<p class="error" role="alert"></p><div class="actions">'
    + button('保存设置', 'saveRiskSettings', true) + button('取消', 'close') + '</div></div>');
}

function restoreStockImpact(row) {
  if (row.risk === '修改记录') {
    const qty = row.changes?.['数量'];
    const move = qty && data.moves.find(item => item.id === row.code);
    if (!move) return '';
    const delta = (Number(qty[0]) - Number(qty[1])) * (move.kind === '入库' ? 1 : -1);
    const item = part(move.part);
    return '还原后，' + (item?.[1] || move.part) + '的公共库存将' + (delta > 0 ? '增加 ' : '减少 ') + Math.abs(delta) + ' ' + (item?.[2] || '') + '。';
  }
  const movement = data.moves.find(move => move.id === row.code && move.deleted);
  if (row.page === 'moves' && movement) {
    const item = part(movement.part);
    return '恢复后，' + (item?.[1] || movement.part) + '的公共库存将'
      + (movement.kind === '入库' ? '增加 ' : '减少 ') + movement.qty + ' ' + (item?.[2] || '') + '。';
  }
  if (row.page === 'repairs') {
    const repair = data.repairs.find(record => record.id === row.code && record.deleted);
    const stock = (repair?.materials || []).filter(material => material.createdMove);
    if (stock.length) return '恢复这张维修单将一并恢复关联领料，从公共库存扣除'
      + stock.map(material => (material.name || material.part) + ' ' + material.qty + ' ' + (material.unit || '')).join('、') + '。';
  }
  return '';
}

function restoreDialog(row, expectedRevision, finalStep) {
  if (!row || !account.canWrite || !data.riskRestoreEnabled || !row.restoreKey || row.restored) return;
  const code = row.code || row.customCode;
  const info = row.partAudit;
  const item = info ? cancelledPartFields(info) : [['业务单号',code]];
  const metadata = [['原操作',row.action],...item,['原操作人',row.operator],
    ['登记后台',platformLabel(row.originPlatform || 'RC')],['原操作时间（北京时间）',auditTime(row.at)]];
  if (row.detail) metadata.push([info ? '撤销说明' : '原操作明细',row.detail]);
  if (row.risk === '修改记录') {
    const value = v => v === '' || v == null ? '（空）' : v;
    for (const [field,[before,after]] of Object.entries(row.changes || {})) metadata.push(['还原' + field,value(after) + ' → ' + value(before)]);
  }
  const details = '<dl class="audit-meta">' + metadata.map(([label,value]) => '<div><dt>' + esc(label)
    + '</dt><dd>' + esc(value || '—') + '</dd></div>').join('') + '</dl>';
  const impact = restoreStockImpact(row);
  const subject = info ? [auditPartName(info),info.systemId].filter(Boolean).join(' · ') || '该配件' : code || row.action;
  openModal(finalStep ? '确认恢复' : '核对恢复记录',
    '<div data-restore-stage="' + (finalStep ? 'confirm' : 'review') + '" data-revision="' + expectedRevision
    + '" data-restore-key="' + esc(row.restoreKey) + '">'
    + (finalStep ? '<p>确认' + (row.risk === '修改记录' ? '还原本次修改' : '恢复') + ' ' + esc(subject) + '？操作结果和本次操作人会记入网页操作记录。</p>' : details)
    + (impact ? '<p>' + esc(impact) + '</p>' : '')
    + '<p class="error" role="alert"></p><div class="actions">'
    + button(finalStep ? '确认恢复' : '下一步，确认恢复', finalStep ? 'commitRestore' : 'confirmRestoreStep', true)
    + button('取消', 'cancelRestore') + '</div></div>');
  // Moving the focus to Cancel also avoids submitting the next step with a repeated Enter.
  modal.querySelector('[data-action="cancelRestore"]').focus();
}

function openRestoreReview(key) {
  const row = data.audit.find(entry => entry.restoreKey === key);
  restoreDialog(row, revision, false);
}

async function saveRecoveryChange(action, id, fields, container, message) {
  if (!container || !modal.open || !account.canWrite || saving) return;
  const controls = container.querySelectorAll('button, input');
  const error = container.querySelector('.error');
  error.textContent = '';
  saving = true;
  for (const control of controls) control.disabled = true;
  let stale = false;
  try {
    await saveAction(action, id, fields, Number(container.dataset.revision), message);
  } catch (failure) {
    stale = failure.status === 409;
    if (stale) {
      modal.close();
      showToast(failure.message);
    } else {
      error.textContent = failure.message;
    }
  } finally {
    saving = false;
    for (const control of controls) control.disabled = false;
  }
  if (stale) await refreshData();
}

function saveRiskSettings() {
  const container = modal.querySelector('[data-risk-settings]');
  if (!container || !modal.open || saving) return;
  const enabled = container.querySelector('[role="switch"]').checked;
  if (enabled === data.riskRestoreEnabled) {
    modal.close();
    return;
  }
  return saveRecoveryChange('setRiskRestoreEnabled', '', {enabled}, container, enabled ? '已开启风险操作恢复' : '已关闭风险操作恢复');
}

function confirmRestoreStep() {
  const container = modal.querySelector('[data-restore-stage="review"]');
  if (!container || !modal.open || saving) return;
  const row = data.audit.find(entry => entry.restoreKey === container.dataset.restoreKey);
  restoreDialog(row, Number(container.dataset.revision), true);
}

function commitRestore() {
  const container = modal.querySelector('[data-restore-stage="confirm"]');
  if (container && data.riskRestoreEnabled) {
    return saveRecoveryChange('restoreRisk', container.dataset.restoreKey, {confirmRestore:'恢复'}, container, '已恢复业务记录');
  }
}
