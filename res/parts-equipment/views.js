const pages={overview:['工作台','▦','掌握库存、出入库和设备使用情况。'],stock:['配件库存','▤','查看各类配件的库存数量和状态。'],products:['配件商品','▧','查看配件的参考价格、商品图片和购买链接。'],moves:['出入库记录','⇄','登记入库和出库，追溯每一笔库存变动。'],usage:['耗材使用跟踪','◉','查看设备使用情况、加盟商历史和配件耗用记录。']};
pages.shipping=['发货记录','⇥','登记发给加盟商的货物，查询发货时间和物流信息。'];
pages.repairs=['寄回与维修区','⚙','分别管理加盟商寄回收件和设备维修。'];
pages.logistics=['发货与维修总览','▦','并排查看发货明细与维修进度。'];
pages.firmware=['代码烧录查询区','⌘','按设备类型查找程序及其版本。'];
pages.staff=['网页操作记录','◎','按周查看网页操作，点击日期范围展开该周的明细。'];
const beijingCalendar=new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Shanghai'});
function beijingToday(){return beijingCalendar.format(new Date())}

const platformNames = {
  RC: 'RC物联',
  KWX: '酷玩星',
  XX: '小熊远控',
  XH: '星河远控',
  DR: 'DriveNet',
  XHQ: '小红七'
};
const productImageLimit = 512 * 1024;
const productImageTypes = ['image/jpeg', 'image/png', 'image/webp'];

function platformLabel(code) {
  return Object.hasOwn(platformNames, code) ? platformNames[code] : code || '';
}

let data;
let account = {name: '', canWrite: false};
let revision = -1;
let csrf = '';
let page = 'overview';
let filter = '';
let platformFilter = '';
let globalQuery = '';
let lowOnly = false;
let pendingOnly = false;
let movePage = 1;
let moveKind = '', movePlatformOverride = null;
let auditFilter = 'normal';
const nav=document.querySelector('nav'),app=document.querySelector('#app'),modal=document.querySelector('#modal');
const esc=value=>String(value??'').replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
const part=id=>data.parts.find(row=>row[0]===id);
const device=id=>data.devices.find(row=>row[0]===id);
const liveParts=()=>data.parts.filter(row=>!data.deletedParts.includes(row[0]));
const liveDevices=()=>data.devices.filter(row=>!data.deletedDevices.includes(row[0]));
const active=id=>data.history.find(row=>row.device===id&&!row.end);
const byDate=(a,b)=>recordMinute(b.date).localeCompare(recordMinute(a.date));
const show=(rows,cols)=>rows.length?'<div class="table-scroll"><table><thead><tr>'+cols.map(col=>'<th scope="col">'+col+'</th>').join('')+'</tr></thead><tbody>'+rows.map(row=>'<tr>'+row.map(cell=>'<td>'+cell+'</td>').join('')+'</tr>').join('')+'</tbody></table></div>':'<p class="empty">暂无符合条件的记录</p>';
const pill=(label,cls='')=>'<span class="pill '+cls+'">'+esc(label)+'</span>';
const button=(label,action,primary=false)=>showAction(action)?'<button type="button" class="btn '+(primary?'primary':'')+'" data-action="'+esc(action)+'">'+esc(label)+'</button>':'';
const link=(label,action)=>showAction(action)?'<button type="button" class="link" data-action="'+esc(action)+'">'+esc(label)+'</button>':'';
const panel=(title,content,action='',extra='')=>'<section class="panel '+extra+'"><div class="section-head"><h2>'+title+'</h2>'+action+'</div>'+content+'</section>';
const matches=(...fields)=>fields.join(' ').toLowerCase().includes(filter.trim().toLowerCase());
function compactRecords(rows,columns,titleIndex,summaryIndexes=[],{grid=false,initiallyOpen=false}={}){
  const cards=rows.map(row=>{
    const fields=columns.flatMap((label,index)=>label==='操作'?[]:[[label,row[index]]]);
    const actionIndex=columns.indexOf('操作');
    const preview=summaryIndexes.map(index=>'<span class="record-preview">'+row[index]+'</span>').join('');
    return logisticsCard(row[titleIndex],'',preview,fields,row[actionIndex]||'',initiallyOpen);
  });
  return cards.length&&grid?'<div class="logistics-cards stock-grid">'+cards.join('')+'</div>':logisticsCards(cards);
}
function productUrl(value){
  try{
    const url=new URL(value);
    return ['https:','http:'].includes(url.protocol)?url.href:'';
  }catch{return ''}
}
function productImage(value){
  const url = value || '';
  return /^\/api\/parts_equipment\/api\.php\?image=[1-9]\d*$/.test(url)
    || /^data:image\/(png|jpeg|webp);base64,[A-Za-z0-9+/]+=*$/.test(url) ? url : '';
}
function productPrice(cents){
  return Number.isInteger(cents)?'¥ '+(cents/100).toFixed(2):'—';
}
function productDetails(info,name){
  info??={};
  const url=productUrl(info.url);
  const image=productImage(info.image);
  const label=esc(name||'商品图片');
  const preview=image
    ? '<button type="button" class="product-image-slot rc-photo-trigger" aria-haspopup="dialog" aria-label="放大查看 '+label+'">'
      +'<img class="product-image" src="'+esc(image)+'" alt="'+label+'" loading="lazy"></button>'
    : '<div class="product-image-slot">—</div>';
  return [productPrice(info.price),url?'<a class="link" href="'+esc(url)+'" target="_blank" rel="noopener noreferrer">打开网购链接</a>':'—',
    preview];
}
function partTitle(name,id){
  const title=esc(name);
  return '<strong class="part-name" title="'+title+'">'+title+'</strong><small>'+esc(id)+'</small>';
}
function partSearchValues([id,name,unit,,qty,,code,productId,,spec]){return [id,name,unit,qty,code,productId,spec]}
function inventory(rows,short=false){
  const editable=account.canWrite&&!short&&page==='stock';
  return compactRecords(rows.map(([id,name,unit,,qty,min,code,,,spec])=>[
    partTitle(name,id),
    ...(short?[]:[esc(code||'—'),esc(spec||'—')]),stockQuantity(qty)+' '+esc(unit),
    pill(stockQuantity(qty)<=min?'库存偏低':'库存正常',stockQuantity(qty)<=min?'warn':''),
    ...(editable?[link('编辑','edit:'+id)+'　'+link('编辑商品资料','editProduct:'+id)+'　'+link('撤销','deletePart:'+id)]:[])
  ]),['配件',...(short?[]:['关联编号','规格']),'当前库存','状态',...(editable?['操作']:[])],0,[short?1:3],{grid:!short&&page==='stock'});
}
function catalogProducts(){
  return [...data.products.filter(row=>!row.deleted),...liveParts().map(row=>({id:row[7],name:row[1],info:row[8],partId:row[0]}))];
}
function productCards(rows){
  return compactRecords(rows.map(({id,name,info,partId})=>[
    partTitle(name,id),
    ...productDetails(info,name),
    account.canWrite ? link('编辑商品资料', (partId?'editProduct:':'editCatalog:') + (partId || id))
      + (partId ? '' : link('撤销','deleteCatalog:'+id)) : ''
  ]), ['商品','参考价','购买链接','商品图片','操作'], 0, [1], {grid:true, initiallyOpen:page==='products'});
}
function productSearchValues(row){
  return [row.name,row.id,row.info?.url,productPrice(row.info?.price)];
}
function mechIcon(name){
  return '<span class="mech-icon mech-'+name+'" aria-hidden="true"></span>';
}
function repairBadge(id){
  if(id!=='repairs')return '';
  const count=progressCounts().pending;
  return count?'<span class="repair-badge" aria-label="'+count+' 条待处理" title="暂存待转发、维修中及完工待返寄">'+count+'</span>':'';
}
function workspaceDirectory(){
  const priority=['shipping','repairs','stock'];
  const remaining=Object.keys(pages).filter(id=>id!=='overview'&&id!=='staff'&&!priority.includes(id));
  const tiles=[...priority,...remaining].map(id=>{
    const [label]=pages[id];
    return '<button type="button" class="workspace-tile" data-action="page:'+id+'">'+mechIcon(id)+'<span>'+esc(label)+'</span>'+repairBadge(id)+'</button>';
  }).join('');
  return '<div class="workspace-home">'+progressMonitor()+'<section class="workspace-directory panel" aria-labelledby="workspaceTitle">'+
    '<div class="section-head"><h2 id="workspaceTitle">业务专区</h2>'+button('数据备份与交接','backup')+'</div>'+
    '<div class="workspace-tiles">'+tiles+'</div></section>'+
    recentBusinessActivity()+'</div>';
}
function redraw(){
  app.dataset.page=page;
  nav.innerHTML=Object.entries(pages).filter(([id])=>id!=='staff').map(([id,[name]])=>'<button class="'+(page===id?'active':'')+'" '+(page===id?'aria-current="page" ':'')+'data-action="page:'+id+'">'+mechIcon(id)+'<span class="nav-label">'+name+'</span>'+repairBadge(id)+'</button>').join('');
  document.querySelector('#crumb').textContent=pages[page][0];
  document.querySelector('#storageStatus').textContent=platformLabel(originPlatform)+' · '+account.name+(account.canWrite?' · 可登记':' · 只读');
  if(page==='firmware'){ firmwareCatalog.render(); return; }
  if(page==='overview'){
    app.innerHTML=workspaceDirectory();
    return;
  }
  const actions={stock:button('＋ 新增配件','addPart')+button('＋ 登记入库','in',true),products:button('＋ 新增配件商品','addProduct',true),moves:button('＋ 登记出库','out')+button('＋ 登记入库','in',true),usage:button('＋ 从库存领用','use')+button('＋ 新增设备','addDevice')+button('＋ 登记设备使用','assign',true),shipping:button('＋ 登记发货','ship',true),repairs:'',logistics:'',staff:''};
  app.innerHTML='<header class="head page-head"><div class="head-content"><div><h1>'+pages[page][0]+'</h1><p class="muted">'+pages[page][2]+'</p></div><div class="actions">'+actions[page]+'</div></div></header>'+
    '<div class="global"><div class="global-search"><span aria-hidden="true">⌕</span><input type="search" class="search search-global" id="globalSearch" aria-label="全平台业务记录搜索" placeholder="搜索已登记的配件、设备或场地" value="'+esc(globalQuery)+'"><kbd>Ctrl / ⌘ K</kbd></div></div><div id="globalResults"></div><div id="pageBody">'+
    (datedPages.has(page)
      ? recordFilters()+'<div id="results" class="'+(page==='usage'?'usage-results':'record-results panel')+'">'+results()+'</div>'
      : '<div class="panel offset"><div class="section-head"><h2>'+pages[page][0]+'</h2><div class="actions">'+(page==='stock'?button(lowOnly?'显示全部':'仅看低库存','low'):'')+
        '<input class="search" type="search" aria-label="搜索记录" placeholder="输入关键词搜索" value="'+esc(filter)+'"></div></div>'+
        (page==='stock'?todayMovementLinks():'')+'<div id="results">'+results()+'</div></div>')+'</div>';
  renderGlobal();
}
function logisticsCards(cards){
  return cards.length?'<div class="logistics-cards">'+cards.join('')+'</div>':'<p class="empty">暂无符合条件的记录</p>';
}
function logisticsCard(title,subtitle,status,fields,actions='',initiallyOpen=false){
  return '<details class="logistics-card"'+(initiallyOpen?' open':'')+'><summary class="record-summary"><span class="record-heading">'+title+'</span>'+(subtitle?'<span class="record-subtitle">'+esc(subtitle)+'</span>':'')+status+'</summary>'+
    recordDetails(fields,actions)+'</details>';
}
function recordDetails(fields,actions){
  return '<dl>'+fields.map(([label,value,wide])=>'<div'+(wide?' class="wide"':'')+'><dt>'+label+'</dt><dd>'+value+'</dd></div>').join('')+'</dl>'+
    (actions?'<footer>'+actions+'</footer>':'');
}
function shipmentItems(row){
  return (row.stockItems||[]).map(item=>item.name+' · '+item.qty+' '+item.unit);
}
function shipmentSearchValues(row){
  return [...businessValues(row),...shipmentVehicleNames(row),...shipmentVehicles(row).map(car=>vehicleSourceLabel(car,row)),...shipmentItems(row),...(row.stockItems||[]).map(item=>item.part)];
}
function finishRepairButton(id){
  return account.canWrite ? '<button type="button" class="repair-complete" data-action="finishRepair:'+esc(id)+'">登记维修完成</button>' : '';
}
function repairCards(rows,editable=false,highlights=null){
  return logisticsCards(rows.map(row=>{
    const status=row.dispatch?'已返寄':row.completed?'维修完成，待返寄':'维修中';
    const next=!editable?'':!row.completed?finishRepairButton(row.id):!row.dispatch?button('登记维修返寄','repairDispatch:'+row.id,true):'';
    const fields=[['寄回加盟商',esc(venueLabel(row))],['登记后台',esc(platformLabel(row.originPlatform||'RC'))],['使用平台',esc(platformLabel(row.platform) || '—')],['收件时间',esc(displayTime(row.when))],
      ['寄回运单号',esc(row.inbound||'—')],['维修完成时间',esc(displayTime(row.completed))],['返寄时间',esc(displayTime(row.dispatch?.when))],['返寄运单号',esc(row.dispatch?.tracking||'—')],
      ['寄回地址',esc(row.region||'—'),true],['故障或改车说明',esc(row.issue),true],['维修处理结果',esc(row.result||'—'),true]];
    const hit=highlights?.get(row.id);
    return logisticsCard(esc(row.id),[vehicleLabel(row),hit && (hit.label+' '+displayTime(hit.when))].filter(Boolean).join(' · '),
      pill(status,row.dispatch?'':row.completed?'warn':'neutral'),fields,link('查看维修详情',(editable?'repairView:':'repairPreview:')+row.id)+(editable?next+link('修改','editRepair:'+row.id)+link('撤销','deleteRepair:'+row.id):''));
  }));
}
function repairFields(row){
  return [...businessValues(row),vehicleLabel(row),...(row.materials||[]).flatMap(item=>[item.name,item.part]),
      ...Object.values(row.dispatch||{}),row.dispatch?'已返寄':row.completed?'维修完成 待返寄':'维修中'];
}
function displayTime(value){
  if(!value)return '—';
  if(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(value))return (recordMinute(value)||value).replace('T',' ');
  return value.replace('T',' ');
}
const isReadOnlyOverview=()=>page==='logistics';
function auditPage(row){
  if(row.partAudit)return pages.stock[0];
  if(row.page==='devices')return pages.usage[0];
  if(row.page==='purchases')return '采购登记';
  if(row.page)return pages[row.page]?.[0]||row.page;
  if(row.action==='入库'||row.action==='出库')return pages.moves[0];
  if(['新增配件','编辑配件','修改配件','恢复配件'].includes(row.action))return pages.stock[0];
  if(row.action==='配件使用')return pages.usage[0];
  return pages.usage[0];
}
function businessValues(record){
  const {operator,finishedBy,returnOperator,partAudit,riskReview,editUndo,...fields}=record;
  return [...Object.values(fields),...Object.values(partAudit||{}),...Object.values(partAudit?.reference||{}),
    ...(riskReview?['已核对正常',riskReview.operator,auditTime(riskReview.at),platformLabel(riskReview.originPlatform)]:[]),
    platformLabel(record.platform),platformLabel(record.originPlatform||'RC'),platformLabel(record.venuePlatform),platformLabel(record.vehiclePlatform)];
}
const isBusinessAudit=row=>row.action!=='更新员工名单'&&row.code!=='员工管理';
function auditTime(value){
  if (typeof value==='string' && /(?:Z|[+-]\d{2}:?\d{2})$/i.test(value)) {
    const minute=recordMinute(value);
    const second=value.match(/[T ]\d{2}:\d{2}:(\d{2})/);
    if(minute)return displayTime(minute)+':'+(second?.[1]||'00');
  }
  const parts=String(value).match(/^(\d{4})[/-](\d{1,2})[/-](\d{1,2})[ T]+(\d{1,2}):(\d{2}):(\d{2})$/);
  if(!parts)return String(value);
  const [,year,month,day,hour,minute,second]=parts;
  return year+'-'+month.padStart(2,'0')+'-'+day.padStart(2,'0')+' '+hour.padStart(2,'0')+':'+minute+':'+second;
}
function auditWeek(value){
  const match=recordMinute(value).match(/^(\d{4})-(\d{2})-(\d{2})/);
  if(!match)return {key:'',label:'日期未识别'};
  const [,year,month,day]=match;
  const date=new Date(Date.UTC(Number(year),Number(month)-1,Number(day)));
  date.setUTCDate(date.getUTCDate()-(date.getUTCDay()+6)%7);
  const key=date.toISOString().slice(0,10);
  date.setUTCDate(date.getUTCDate()+6);
  return {key,label:key+' 至 '+date.toISOString().slice(0,10)};
}
function isRiskAudit(row){
  return !row.riskReview && (Boolean(row.risk)||/^(修改|编辑|更改|变更|调整|点击删除|删除|撤销)/.test(row.action));
}
function riskBadge(row){
  if(row.riskReview)return pill('已核对正常');
  return isRiskAudit(row)?pill('风险操作','warn'):'';
}
function auditTabs(audit){
  const count=audit.filter(isRiskAudit).length;
  return '<div class="audit-tabs" role="group" aria-label="操作记录分类">'+
    [['normal','正常操作',audit.length-count],['risk','风险操作',count]].map(([type,label,total])=>
      '<button type="button" class="btn audit-tab" aria-pressed="'+(auditFilter===type)+'" data-action="auditFilter:'+type+'">'+label+' <span>'+total+'</span></button>').join('')+
    riskSettingsButton()+'</div>';
}
function auditMatches(row,period){
  return isBusinessAudit(row)&&platformMatch(row)&&inRecordPeriod(row.at,period)
    &&matches(auditWeek(row.at).label,auditTime(row.at),row.operator,...businessValues(row),auditPage(row));
}
function auditTimeline(period){
  const groups=new Map();
  const audit=[];
  for(const [index,row] of data.audit.entries()){
    if(!auditMatches(row,period))continue;
    audit.push(row);
    if(isRiskAudit(row)!==(auditFilter==='risk'))continue;
    const {key,label}=auditWeek(row.at);
    if(!groups.has(key))groups.set(key,{index,label,rows:[]});
    groups.get(key).rows.push(row);
  }
  const rows=[...groups].sort(([a],[b])=>b.localeCompare(a));
  return auditTabs(audit)+auditCards(rows.map(([,group])=>'<button type="button" class="record-summary audit-week-row" data-action="auditWeek:'+group.index+'"><span class="record-heading">'+esc(group.label)+'</span>'+pill(group.rows.length+' 条操作')+'</button>'));
}
function auditCards(cards){
  return cards.length?'<div class="logistics-cards audit-cards">'+cards.join('')+'</div>':'<p class="empty">暂无符合条件的记录</p>';
}
const partSourceLabels={current:'当前配件资料',history:'此前记录',archive:'配件档案'};
function auditPartName(info){
  const evidence=info.name?info:info.reference;
  if(!evidence?.name)return '';
  const source=partSourceLabels[evidence.source];
  return evidence.name+(source?'（'+source+'）':'');
}
function auditActionTitle(row){
  if(!row.partAudit)return row.action;
  const {systemId}=row.partAudit;
  const target=auditPartName(row.partAudit)||(systemId?'系统编号 '+systemId:'名称未记录');
  return row.action+' · '+target;
}
function partSourceCaption(info){
  const captions={
    snapshot:'撤销时保存的资料',
    archive:'已撤销配件档案，按配件系统编号查得',
    history:'撤销前的同编号操作记录'+(info.asOf?' · '+auditTime(info.asOf):''),
    current:'当前配件资料，按配件系统编号查得',
    missing:'原配件明细未找到，旧日志未保存撤销时的资料'
  };
  return captions[info.source]||captions.missing;
}
function cancelledPartFields(info){
  const reference=info.reference;
  const historical=info.source==='snapshot';
  const stock=n=>historical&&n!=null&&n!==''?[n,info.unit].filter(v=>v!=null&&v!=='').join(' '):'未记录';
  function value(key){
    if(key==='name'&&!info.name&&reference?.name)return auditPartName(info);
    if(info[key]!=null)return info[key]===''?'未填写':info[key];
    if(reference?.[key]==null)return '未记录';
    return (reference[key]||'未填写')+'（'+partSourceLabels[reference.source]+'）';
  }
  const entries=[
    ['配件名称',value('name')],['规格',value('spec')],
    ['配件系统编号',info.systemId||'未记录'],['自定义关联编号',value('customCode')],
    ['撤销时库存',stock(info.quantity)],['单位',value('unit')]
  ];
  if(historical&&info.minimum!=null)entries.push(['低库存预警值',stock(info.minimum)]);
  entries.push(['资料来源',partSourceCaption(info),true]);
  if(reference)entries.push(['补充资料来源',partSourceCaption(reference),true]);
  const history=reference?.historyDetail?reference:info;
  if(history.historyDetail)entries.push([history.historyAction||'此前记录',history.historyDetail,true]);
  return entries;
}
function auditRecordCard(row,actions='',extra='',showControls=true){
  const info=row.partAudit;
  const fields=info?cancelledPartFields(info).map(([k,v,wide])=>[esc(k),esc(v),wide]):[];
  fields.push(['操作人员',esc(row.operator||'—')],['登记后台',esc(platformLabel(row.originPlatform||'RC'))],['操作页面',esc(auditPage(row))]);
  if(row.businessPlatform)fields.push(['业务平台',esc(platformLabel(row.businessPlatform))]);
  if(!info){
    const isPartId=row.page==='stock'&&/^PJ-RC-\d+$/.test(row.code||'');
    fields.push([isPartId&&!row.customCode?'配件系统编号':'关联编号',esc(row.customCode||row.code||'—')]);
    if(row.customCode&&row.customCode!==row.code)fields.push([isPartId?'配件系统编号':'系统编号',esc(row.code||'—')]);
  }
  if(row.operatorId)fields.push(['后台账号 ID',esc(row.operatorId)]);
  fields.push([info?'撤销说明':'操作明细','<span class="audit-text">'+esc(row.detail||row.input?.['撤销原因']||'—')+'</span>',true]);
  for(const [label,pair] of Object.entries(row.changes||{})){
    const showValue=value=>value==null||value===''?'（空）':esc(value);
    fields.push([esc(label),showValue(pair[0])+' → '+showValue(pair[1]),true]);
  }
  for(const [heading,values] of [['撤销前资料',row.previous],['登记内容',row.input]]){
    const entries=Object.entries(values||{}).filter(([key,val])=>!info||(
      val!==''&&!['名称','规格','单位','数量','低库存预警值','关联编号','配件系统编号','系统配件编号','自定义关联编号','撤销原因'].includes(key)));
    if(entries.length)fields.push([heading,entries.map(([key,val])=>esc(key)+' · '+esc(val)).join('<br>'),true]);
  }
  if(row.riskReview){
    const review=row.riskReview;
    fields.push(['核对结果','已核对正常'],['原操作类型',esc(row.risk||'风险操作')],
      ['核对人',esc(review.operator+(review.operatorId?'（ID '+review.operatorId+'）':''))],
      ['核对后台',esc(platformLabel(review.originPlatform))],['核对时间（北京时间）',esc(auditTime(review.at))]);
  }
  const status=riskBadge(row)+(row.restored?pill('已恢复'):'');
  const controls=showControls?riskReviewControl(row)+riskRecoveryControl(row):'';
  return logisticsCard(esc(auditActionTitle(row)),auditTime(row.at),status+extra,fields,actions+controls);
}
function auditWeekDetail(index){
  const selected=data.audit[index];
  if(!selected||!isBusinessAudit(selected))return;
  const week=auditWeek(selected.at);
  const risk=isRiskAudit(selected);
  const period=recordPeriod('staff');
  const rows=data.audit.filter(row=>auditMatches(row,period)&&isRiskAudit(row)===risk&&auditWeek(row.at).key===week.key).sort((a,b)=>auditTime(b.at).localeCompare(auditTime(a.at)));
  const heading='<dl class="audit-meta"><div><dt>周日期范围（北京时间）</dt><dd>'+esc(week.label)+'</dd></div><div><dt>操作数量</dt><dd>'+rows.length+' 条</dd></div></dl>';
  openModal(risk?'每周风险操作详情':'每周正常操作详情',heading+auditCards(rows.map(row=>{
    const history=row.partAudit?link('查看同一配件记录','audit:'+data.audit.indexOf(row)):'';
    return auditRecordCard(row,history);
  })));
}
function auditTable(rows){
  return auditCards(rows.filter(isBusinessAudit).map(row=>auditRecordCard(row,link('查看详情','audit:'+data.audit.indexOf(row)))));
}
function auditDetail(index){
  const row=data.audit[index];
  if(!row||!isBusinessAudit(row))return;
  const section=auditPage(row);
  const id=row.partAudit?.systemId;
  const related=data.audit.filter(record=>record!==row&&isBusinessAudit(record)&&(row.partAudit
    ? id&&(record.partAudit?.systemId===id||record.input?.['配件编号']===id||record.previous?.['配件编号']===id||
      (record.code===id&&auditPage(record)===pages.stock[0]))
    : auditPage(record)===section&&isRiskAudit(record)===isRiskAudit(row)));
  openModal('网页操作详情',auditCards([auditRecordCard(row,'',pill('当前记录')).replace('<details ', '<details open ')])+
    '<h2>'+(row.partAudit?'同一配件的操作记录':'此页面的其他操作')+'（'+related.length+' 条）</h2>'+auditCards(related.map(record=>auditRecordCard(record))));
}
function renderGlobal(){
  const query=globalQuery.trim().toLowerCase();
  const output=document.querySelector('#globalResults');
  document.querySelector('#pageBody').hidden=Boolean(query);
  if(!query){output.innerHTML='';return}
  const match=(...values)=>values.join(' ').toLowerCase().includes(query);
  const parts=liveParts().filter(row=>match(...partSearchValues(row),row[8]?.url,productPrice(row[8]?.price),row[4]<=row[5]?'库存偏低':'库存正常'));
  const moves=data.moves.filter(row=>!row.deleted&&match(...businessValues(row),...partSearchValues(part(row.part)||[row.part])));
  const trace=data.moves.filter(row=>row.kind==='出库'&&!row.deleted&&match(...traceValues(row)));
  const records=data.history.filter(row=>match(...businessValues(row),...(device(row.device)||[]),row.end?'已归还':'使用中'));
  const deviceState=id=>data.deletedDevices.includes(id)?'已撤销':active(id)?'使用中':'闲置';
  const equipment=traceableDevices().filter(row=>match(...row,deviceState(row[0]))||records.some(record=>record.device===row[0])||data.audit.some(record=>(record.code===row[0]||record.linkedDevice===row[0])&&match(...businessValues(record))));
  const audit=data.audit.filter(row=>isBusinessAudit(row)&&match(row.operator,...businessValues(row),auditPage(row)));
  const shipments=liveShipments().filter(row=>match(...shipmentSearchValues(row)));
  const repairs=liveRepairs().filter(row=>match(...repairFields(row)));
  const returns=companyReturns().filter(row=>match(...businessValues(row),vehicleLabel(row),returnTypeLabel(row),returnStatus(row)));
  const vehicleGroups=matchingVehicles(query,'');
  const products=catalogProducts().filter(row=>match(...productSearchValues(row)));
  const platforms=data.platforms.filter(code=>match(code,platformLabel(code)));
  const equipmentRows=equipment.map(([id,name])=>{
    const current=active(id);
    const history=records.filter(row=>row.device===id).map(row=>{
      const period=row.date+(row.end?' 至 '+row.end:'');
      return esc([venueLabel(row),platformLabel(row.platform),period].filter(Boolean).join(' · '));
    }).join('<br>');
    return [esc(id),link(name,'history:'+id),esc(venueLabel(current)||'—'),esc(platformLabel(current?.platform)||'—'),deviceState(id),history||'—'];
  });
  output.innerHTML=(vehicleGroups.length?panel('车辆流转历史',vehicleHistoryCards(vehicleGroups),'','global'):'')+
    (products.length?panel('配件商品',productCards(products),'','global'):'')+
    (platforms.length?panel('平台名单',show(platforms.map(code=>[esc(platformLabel(code))]),['平台名称']),'','global'):'')+
    (shipments.length?panel('发货记录',shipmentCards(shipments),'','global'):'')+
    (repairs.length?panel('寄修与返寄',repairCards(repairs),'','global'):'')+
    (returns.length?panel('寄回留存',returnIntakeCards(returns),'','global'):'')+
    (page!=='products'&&parts.length?panel('配件库存',inventory(parts),'','global'):'')+
    (moves.length?panel('出入库记录',movements(moves,true),'','global'):'')+
    (trace.length?panel('耗材流向',traceCards(trace,page==='usage'),'','global'):'')+
    (equipmentRows.length?panel('设备及使用历史',show(equipmentRows,['编号','设备','当前加盟商','使用平台','状态','匹配的历史记录']),'','global'):'')+
    (audit.length?panel('操作记录',auditTable(audit),'','global'):'')||
    '<p class="empty">没有找到符合条件的信息。</p>';
  if(isReadOnlyOverview()){
    const previews=new Set(['repairPreview','history','audit','vehicleTrace','copyShipment']);
    for(const control of output.querySelectorAll('[data-action]')){
      if(!previews.has(control.dataset.action.split(':')[0]))control.remove();
    }
  }
}
function productFields(info){
  info??={};
  const image=productImage(info.image);
  return '<fieldset class="region-box"><legend>商品资料</legend><div class="product-form">'+
    field('价格（元，选填）','<input name="productPrice" inputmode="decimal" maxlength="12" placeholder="例如 25.50" value="'+(Number.isInteger(info.price)?(info.price/100).toFixed(2):'')+'">')+
    field('网购链接（选填）','<input name="productUrl" type="url" maxlength="2000" placeholder="粘贴以 https:// 开头的链接" value="'+esc(info.url||'')+'">')+
    field('上传商品图片（选填）','<input name="productImage" type="file" accept="'+productImageTypes.join(',')+'" aria-describedby="product-image-tip product-image-status">')+
    '<small id="product-image-tip">支持 JPG、PNG、WebP，超过 512 KB 的静态图片会自动压缩。</small>'+
    '<small id="product-image-status" data-product-image-status role="status"></small>'+
    (image?'<img class="product-image" src="'+esc(image)+'" alt="当前商品图片"><label class="product-remove"><input type="checkbox" name="removeProductImage" value="yes"> 移除当前图片</label>':'')+'</div></fieldset>';
}
function readProductImage(file){
  return new Promise((resolve,reject)=>{
    const reader=new FileReader();
    reader.onload=()=>productImage(reader.result)?resolve(reader.result):reject(new Error('图片格式不受支持。'));
    reader.onerror=()=>reject(new Error('图片读取失败，请重新选择。'));
    reader.readAsDataURL(file);
  });
}

async function isAnimatedProductImage(file) {
  if (file.type === 'image/jpeg') return false;
  const header = new DataView(await file.slice(0, 65536).arrayBuffer());
  if (file.type === 'image/webp') {
    return header.byteLength > 20 && header.getUint32(12) === 0x56503858
      && (header.getUint8(20) & 2) !== 0;
  }
  for (let offset = 8; offset + 8 <= header.byteLength; offset += 12 + header.getUint32(offset)) {
    const chunk = header.getUint32(offset + 4);
    if (chunk === 0x6163544c) return true; // APNG animation control before image data.
    if (chunk === 0x49444154) break;
  }
  return false;
}

async function decodeProductImage(file) {
  if (typeof createImageBitmap === 'function') {
    try {
      return await createImageBitmap(file);
    } catch {
      // Use the browser image decoder when the bitmap decoder cannot read this file.
    }
  }
  const image = new Image();
  image.src = await readProductImage(file);
  try {
    await image.decode();
    return image;
  } catch {
    throw new Error('无法读取这张图片，请重新选择。');
  }
}

async function compressProductImage(file) {
  if (!file.size || !productImageTypes.includes(file.type)) {
    throw new Error('请选择有效的 JPG、PNG 或 WebP 图片。');
  }
  if (file.size <= productImageLimit) return file;
  if (await isAnimatedProductImage(file)) {
    throw new Error('动图超过 512 KB，请先压缩动图或选择静态图片。');
  }
  const image = await decodeProductImage(file);
  const canvas = document.createElement('canvas');
  try {
    const context = canvas.getContext('2d');
    if (context) {
      const width = image.naturalWidth ?? image.width;
      const height = image.naturalHeight ?? image.height;
      const presets = [[1920, 0.86], [1600, 0.78], [1280, 0.72], [960, 0.72], [640, 0.7], [320, 0.7]];
      for (const [longEdge, quality] of presets) {
        const scale = Math.min(1, longEdge / Math.max(width, height));
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        context.imageSmoothingQuality = 'high';
        context.drawImage(image, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/webp', quality));
        if (blob?.size && blob.size <= productImageLimit && productImageTypes.includes(blob.type)) {
          return blob;
        }
      }
    }
    throw new Error('这张图片无法压缩到 512 KB 以内，请换一张图片。');
  } finally {
    image.close?.();
    canvas.width = canvas.height = 0;
  }
}

function openModal(title,body){
  modal.classList.toggle('repair-share',title==='加盟商截图页');
  modal.classList.toggle('audit-dialog',title==='网页操作详情'||title.startsWith('每周')||title.startsWith('维修单 · '));
  cancelLookup();
  modal.innerHTML='<div class="head"><h2 id="dialogTitle">'+title+'</h2>'+button('关闭','close')+'</div>'+body;
  modal.scrollTop=0;
  if(!modal.open)modal.showModal();
}
function options(rows){return rows.map(([id,name])=>'<option value="'+esc(id)+'">'+esc(id)+' · '+esc(name)+'</option>').join('')}
function field(label,control){return '<label>'+label+control+'</label>'}
function partPicker(selectedPart,canAdd=false){
  const items=liveParts().map(([id,name,unit,,qty,,code,productId,,spec])=>{
    const description=[name,spec,id,code].filter(Boolean).join(' · ');
    return '<label class="part-choice" data-part-key="'+esc((description+' '+productId).toLowerCase())+'">'
      +'<input type="radio" name="part" value="'+esc(id)+'" required'+(id===selectedPart?' checked':'')+'>'
      +'<span>'+esc(description)+'</span><small>库存 '+stockQuantity(qty)+' '+esc(unit)+'</small></label>';
  }).join('');
  const message=canAdd?'没有匹配的配件。':'没有匹配的配件，请换个关键词。';
  return '<fieldset class="part-picker"><legend>选择配件</legend>'
    +'<input type="search" class="search" data-part-search aria-label="搜索配件" placeholder="输入配件名称或编号">'
    +'<div class="part-choices">'+items+'</div><div class="part-picker-empty" data-part-empty'+(items?' hidden':'')+'>'
    +'<p class="muted">'+message+'</p>'+(canAdd?button('新增配件','addPart:in'):'')+'</div></fieldset>';
}
function repairTotal(row){
  return (row.serviceFee||0)+(row.materials||[]).reduce((sum,item)=>sum+item.qty*item.price,0);
}
function repairMaterialRows(row,source,showPrice=true){
  const items=(row.materials||[]).filter(item=>!source||item.source===source);
  return show(items.map(item=>[esc(item.name),...(!source?[item.source==='stock'?'库存配件':'自购配件']:[]),
    esc(item.qty+' '+item.unit),...(showPrice?[productPrice(item.price),productPrice(item.qty*item.price)]:[])]),
    ['配件',...(!source?['来源']:[]),'数量',...(showPrice?['单价','小计']:[])]);
}
function repairView(id,readOnly=false){
  const row=liveRepairs().find(item=>item.id===id);
  if(!row)return;
  const details=[['车辆',vehicleLabel(row)],['使用平台',platformLabel(row.platform)||'—'],['寄回场地 / 加盟商',venueLabel(row)],['登记后台',platformLabel(row.originPlatform||'RC')],['寄回地址',row.region||'—'],
    ['收件时间',displayTime(row.when)],['寄回运单号',row.inbound||'—'],['故障描述',row.issue],
    ['维修完成时间',displayTime(row.completed)],['维修处理结果',row.result||'—']];
  const fields='<dl class="audit-meta">'+details.map(([label,value])=>'<div><dt>'+label+'</dt><dd>'+esc(value)+'</dd></div>').join('')+'</dl>';
  const actions=!readOnly&&!row.completed?'<div class="actions">'+finishRepairButton(id)+'</div>':'';
  const share=row.completed?'<div class="actions">'+button('打开维修完成单（加盟商截图）','repairShare:'+id,true)+'</div>':'';
  const stockAction=!readOnly&&!row.completed?button('领用库存配件','repairStock:'+id)+button('关联已有出库','repairExisting:'+id):'';
  const selfAction=!readOnly&&!row.completed?button('登记自购配件','repairSelf:'+id):'';
  const materials='<div class="repair-materials">'+panel('库存配件',repairMaterialRows(row,'stock'),stockAction)+
    panel('自购配件',repairMaterialRows(row,'self'),selfAction)+'</div>';
  const dispatch=row.dispatch;
  const delivery=dispatch?show([[esc(displayTime(dispatch.when)),esc(venueLabel(dispatch)),esc(dispatch.region||'—'),esc(dispatch.carrier),esc(dispatch.tracking||'—'),esc(dispatch.note||'—')]],
    ['返寄时间','收货方','收货地址','承运商','运单号','备注']):'<p class="empty">'+(row.completed?'维修已完成，等待返寄。':'维修完成后可登记返寄。')+'</p>';
  const dispatchAction=!readOnly&&row.completed&&!dispatch?button('登记维修返寄','repairDispatch:'+id,true):'';
  openModal('维修单 · '+id,share+fields+materials+actions+panel('返寄物流',delivery,dispatchAction));
}
function repairShare(id){
  const row=liveRepairs().find(item=>item.id===id);
  if(!row?.completed)return;
  const receipt=[['维修单号',row.id],['车辆序列号',row.device],
    ['收件时间（北京时间）',displayTime(row.when)],['维修完成时间（北京时间）',displayTime(row.completed)],['处理结果',row.result||'—']];
  if(row.dispatch)receipt.push(['返寄时间（北京时间）',displayTime(row.dispatch.when)],['承运商 / 运单号',[row.dispatch.carrier,row.dispatch.tracking].filter(Boolean).join(' · ')]);
  const header='<section class="receipt" aria-label="设备维修完成单"><header><h2>设备维修完成单</h2><p>设备维修完成</p></header><dl>'+
    receipt.map(([label,value])=>'<div><dt>'+label+'</dt><dd>'+esc(value)+'</dd></div>').join('')+'</dl>';
  const service=row.serviceFee?'<p>维修服务费 <strong>'+productPrice(row.serviceFee)+'</strong></p>':'';
  const summary='<div class="repair-receipt-total">'+service+'<p>费用合计 <strong>'+productPrice(repairTotal(row))+'</strong></p></div>';
  openModal('加盟商截图页',header+((row.materials||[]).length?repairMaterialRows(row):'<p class="empty">本次维修未登记配件。</p>')+summary+'</section><div class="actions offset">'+
    button('打印 / 另存为 PDF','printRepair',true)+button('返回维修详情',(page==='repairs'&&account.canWrite?'repairView:':'repairPreview:')+id)+'</div>');
}
function history(id){
  const rows=data.history.filter(row=>row.device===id).sort(byDate);
  openModal(esc(device(id)?.[1]||id)+' · '+esc(id),show(rows.map(row=>[esc(venueLabel(row)),esc(platformLabel(row.platform)||'—'),esc(row.date),esc(row.end||'使用中'),esc(row.note||'—')]),['加盟商','使用平台','开始日期','归还日期','备注'])+ '<div class="section-head"><h2>操作记录</h2></div>'+auditTable(data.audit.filter(row=>row.code===id||row.linkedDevice===id)));
}
