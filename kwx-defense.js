(()=>{
'use strict';
if(window.kwxDefenseLoaded)return;
window.kwxDefenseLoaded=true;
const rules={"/api/user/recharge.php": true, "/api/user/gold_recharge.php": true, "/api/operat/log_energy_change.php": true, "/api/pay/BindPaymentAccount.php": true, "/api/pay/ApplyWithdrawal.php": true, "/api/pay/modifyPayoutStatus.php": true, "/api/pay/modifyApplicationStatus.php": true, "/api/pay/handleWithdrawalReversal.php": true, "/api/finance/addRefundRecord.php": true, "/api/finance/cancelRefundRecord.php": true, "/api/login/updatepassword.php": true, "/api/franchise/FranchiseManagement.php": ["adduser", "updateuser", "update_user_venues"], "/api/operat/EnergyGift.php": ["gift_energy", "gift_all_energy", "clear_energy", "clear_all_energy"], "/api/pay/VenueWithdrawalConfig.php": ["save"], "/api/operat/venue_funds_api.php": ["create", "update", "delete"], "/api/finance/original_payment_refund.php": ["submit"], "/api/finance/android_gold_refund.php": ["submit"]};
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
