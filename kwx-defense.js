(()=>{
'use strict';
if (window.platformFundsGuard20261224) return;
window.platformFundsGuard20261224=true;
const header='X-KWX-OTP', platform='酷玩星';
const nativeFetch=window.fetch.bind(window);
const names={
 '/api/user/recharge.php':'调整余额',
 '/api/user/gold_recharge.php':'调整金币',
 '/api/user/getUserList.php':'扣减或清空场地能量',
 '/api/user/recharges.php':'场地能量赠送',
 '/api/operat/log_energy_change.php':'调整通用能量',
 '/api/finance/addRefundRecord.php':'提交退款记录',
 '/api/finance/cancelRefundRecord.php':'撤销退款记录'
};
const gifts={gift_energy:'场地能量赠送',clear_energy:'扣减或清空场地能量',gift_all_energy:'全场地赠送能量',clear_all_energy:'全场地清空能量'};
function match(url,method,body){
 if(String(method).toUpperCase()!=='POST')return null;
 const u=new URL(url,location.href);
 if(u.origin!==location.origin)return null;
 const path=u.pathname;
 let label=names[path];
 if(!label&&!['/api/operat/EnergyGift.php','/api/finance/original_payment_refund.php','/api/finance/android_gold_refund.php'].includes(path))return null;
 let data=body;
 if(typeof data==='string'){try{data=JSON.parse(data)}catch(_){data=new URLSearchParams(data)}}
 const read=k=>(data instanceof FormData||data instanceof URLSearchParams)?data.get(k):data&&data[k];
 if(path==='/api/operat/EnergyGift.php')label=gifts[read('action')];
 if(!label&&read('action')==='submit'&&path.startsWith('/api/finance/'))label=path.includes('android_gold')?'安卓金币原路退款':'原路退款';
 if(!label)return null;
 const details=[];
 for(const [title,keys] of [['UID',['uid','user_id','user_uid']],['场地',['venue_id']],['订单',['order_number','order_id']],['变动值',['amount','energy_amount','energy_change','refund_amount']]]){
  const v=keys.map(read).find(x=>x!=null&&x!=='');
  if(v!=null&&/^[a-zA-Z0-9_+.-]{1,96}$/.test(String(v)))details.push(title+' '+v);
 }
 return {daily:path==='/api/user/recharges.php',message:platform+' · '+label+'\n'+details.join('　')+'\n请输入当前超管的 6 位动态码。每组只能使用一次。'};
}
async function authorize(op){
 let policy;
 try{
  const p=await nativeFetch('/api/user/recharges.php?gift_policy=1',{method:'GET',cache:'no-store',credentials:'same-origin',redirect:'error'});
  policy=await p.json();
 }catch(_){return {error:'无法核对权限，本次操作未提交'};}
 if(!policy||policy.code!==0||typeof policy.needs_otp!=='boolean')return {error:policy&&policy.msg||'无法核对权限，请重新登录'};
 if(!policy.needs_otp)return op.daily?{}:{error:'仅超级管理员可进行平台调账和退款'};
 const code=window.prompt(op.message);
 if(code===null)return {error:'已取消，未提交本次操作'};
 if(!/^\d{6}$/.test(code.trim()))return {error:'请输入 6 位动态码，本次操作未提交'};
 return {code:code.trim()};
}
function refused(message){
 return new Response(JSON.stringify({code:4601,funds_step_rejected:true,success:false,ok:false,message,msg:message,error:message,data:[]}),{headers:{'Content-Type':'application/json; charset=utf-8'}});
}
window.fetch=async function(resource,init={}){
 const req=resource instanceof Request;
 const method=init.method||(req?resource.method:'GET'),url=req?resource.url:resource;
 let body=init.body;
 if(req&&body===undefined&&String(method).toUpperCase()==='POST'&&new URL(url,location.href).origin===location.origin&&/\/api\/(finance|operat)\//.test(resource.url)){
  try{body=await (/multipart\/form-data/i.test(resource.headers.get('Content-Type')||'')?resource.clone().formData():resource.clone().text())}catch(_){}
 }
 const op=match(url,method,body);
 if(!op)return nativeFetch(resource,init);
 const a=await authorize(op);
 if(a.error)return refused(a.error);
 const headers=new Headers(init.headers||(req?resource.headers:undefined));
 if(a.code)headers.set(header,a.code);
 return nativeFetch(resource,{...init,headers,redirect:'error'});
};
const X=XMLHttpRequest.prototype,open=X.open,send=X.send,meta=new WeakMap();
X.open=function(method,url,...rest){meta.set(this,{method,url,async:rest[0]!==false});return open.call(this,method,url,...rest)};
X.send=function(body){
 const m=meta.get(this),op=m&&match(m.url,m.method,body);
 if(!op)return send.call(this,body);
 if(!m.async)throw new Error('请刷新页面后进行异步验证');
 authorize(op).then(a=>{
  if(meta.get(this)!==m||this.readyState!==1)return;
  if(a.error){this.abort();window.alert(a.error);return;}
  if(a.code)this.setRequestHeader(header,a.code);
  send.call(this,body);
 }).catch(()=>{this.abort();window.alert('未收到提交结果，请先核对流水，勿重复操作');});
};
})();

(()=>{
'use strict';
if(window.kwxDefenseLoaded)return;
window.kwxDefenseLoaded=true;
const rules={"/api/pay/BindPaymentAccount.php": true, "/api/pay/ApplyWithdrawal.php": true, "/api/pay/modifyPayoutStatus.php": true, "/api/pay/modifyApplicationStatus.php": true, "/api/pay/handleWithdrawalReversal.php": true, "/api/login/updatepassword.php": true, "/api/franchise/FranchiseManagement.php": ["adduser", "updateuser", "update_user_venues"], "/api/pay/VenueWithdrawalConfig.php": ["save"], "/api/operat/venue_funds_api.php": ["create", "update", "delete"]};
function need(url,method,body){
 if(method.toUpperCase()!=='POST'||!/(?:^|;\s*)kwx_mfa=1(?:;|$)/.test(document.cookie))return false;
 const u=new URL(url,location.href);
 if(u.origin!==location.origin)return false;
 const rule=rules[u.pathname];
 if(!rule)return false;
 if(rule===true)return true;
 let action=u.searchParams.get('action');
 if(u.pathname.endsWith('/venue_funds_api.php'))action=action||'create';
 else if(body instanceof FormData||body instanceof URLSearchParams)action=body.get('action')||action;
 else if(typeof body==='string'){
 try{action=JSON.parse(body).action||action}catch(e){action=new URLSearchParams(body).get('action')||action}
 }
 return rule.includes(action);
}
function code(){
 const v=prompt('敏感操作需要验证器的 6 位动态码。若刚用过，请等待下一组。');
 if(v===null||!/^\d{6}$/.test(v.trim()))throw new Error('操作已取消，请输入六位动态码');
 return v.trim();
}
const send=XMLHttpRequest.prototype.send,open=XMLHttpRequest.prototype.open,requests=new WeakMap();
XMLHttpRequest.prototype.open=function(method,url,...rest){requests.set(this,[url,method]);return open.call(this,method,url,...rest)};
XMLHttpRequest.prototype.send=function(body){
 const meta=requests.get(this);
 if(meta&&need(...meta,body))this.setRequestHeader('X-KWX-OTP',code());
 return send.call(this,body);
};
const original=window.fetch.bind(window);
window.fetch=async function(resource,init={}){
 const req=resource instanceof Request;
 if(need(req?resource.url:resource,init.method||(req?resource.method:'GET'),init.body)){
  const headers=new Headers(init.headers||(req?resource.headers:undefined));
  headers.set('X-KWX-OTP',code());init={...init,headers};
 }
 return original(resource,init);
};
if(window!==top||!location.pathname.endsWith('/dashboard.html'))return;
document.addEventListener('DOMContentLoaded',()=>{
 let last='',timer;
 const box=document.createElement('div'),button=document.createElement('button'),panel=document.createElement('div');
 box.style.cssText='position:fixed;right:18px;bottom:18px;z-index:100000;font:14px/1.6 sans-serif;text-align:right;color:#172b43';
 button.style.cssText='cursor:pointer;border:0;border-radius:18px;padding:8px 16px;background:#184367;color:white';
 panel.style.cssText='background:white;border:1px solid #ccd7df;border-radius:12px;padding:14px;max-height:55vh;overflow:auto;text-align:left;width:min(365px,82vw);box-shadow:0 6px 25px #0002';
 panel.hidden=true;button.onclick=()=>panel.hidden=!panel.hidden;box.append(panel,button);
 function add(t,c){const p=document.createElement('div');p.style.cssText='padding:6px;border-bottom:1px solid #eee;color:'+c;p.textContent=t;panel.append(p)}
 async function poll(){
 try{
  const data=await (await original('/api/auth/security_status.php',{cache:'no-store'})).json();
  if(data.code!==0){box.remove();return}
  if(!box.isConnected)document.body.append(box);
  const state=({active:'双重验证已启用',pending:'待绑定 · 登录时输入独立验证器动态码'})[data.state]||'验证状态异常';
  const high=data.events.find(e=>e.level==='高');
  panel.replaceChildren();add(state,'#164869');
  if(!data.available)add('告警源不可用','#b42525');
  for(const e of data.events)add(e.time+' '+e.event+(e.id?' · 账号 '+e.id:'')+' '+e.ip,e.level==='高'?'#b42525':'#3d5266');
  button.textContent='安全告警 · '+(data.state==='pending'?'待绑定':high?'有高风险记录':'查看');
  button.style.background=high||!data.available?'#a82a29':'#184367';
  if(high&&last&&last!==high.time)panel.hidden=false;
  last=high?high.time:'none';
 }catch(e){button.textContent='安全告警 · 连接异常'}
 finally{if(box.isConnected)timer=setTimeout(poll,15000)}
 }
 poll();
});
})();
