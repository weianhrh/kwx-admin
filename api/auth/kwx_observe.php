<?php
declare(strict_types=1);
require_once __DIR__.'/_common.php';
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('Vary: Cookie');
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Resource-Policy: same-origin');
header_remove('Access-Control-Allow-Origin');
header_remove('Access-Control-Allow-Credentials');
function kwxObsEnd(int $http, array $data): void {
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function kwxObsAllowed($rows): bool {
    return is_array($rows) && count($rows)===1 && (int)($rows[0]['role_id']??0)===1 &&
        (int)($rows[0]['id']??0)>0 && !in_array((int)$rows[0]['id'],[213,214],true);
}
function kwxObsRequest(array $request): array {
    $s = @stream_socket_client('unix:///run/kwx-observe/report.sock',$errno,$errstr,0.20);
    if (!$s) throw new RuntimeException();
    try {
        stream_set_timeout($s,1,500000);
        $msg=json_encode($request)."\n";
        if (@fwrite($s,$msg)!==strlen($msg)) throw new RuntimeException();
        $response=json_decode((string)@fgets($s,65536),true);
        if (!is_array($response)) throw new RuntimeException();
        return $response;
    } finally {fclose($s);}
}
function kwxPolicyCall(array $in): array {
    $s=@stream_socket_client('unix:///run/kwx-policy/control.sock',$no,$why,0.25);
    if(!$s)throw new RuntimeException();
    try {
        stream_set_timeout($s,3);
        $line=json_encode($in)."\n";
        if(@fwrite($s,$line)!==strlen($line))throw new RuntimeException();
        $out=json_decode((string)@fgets($s,32768),true);
        if(!is_array($out))throw new RuntimeException();
        return $out;
    } finally {fclose($s);}
}
function kwxPolicyRead(): void {
    if(($_SERVER['HTTP_X_KWX_OBSERVE']??'')!=='1')kwxObsEnd(403,['ok'=>false]);
    $answer=kwxPolicyCall(['op'=>'status','page'=>max(1,min(100000,(int)($_GET['page']??1)))]);
    kwxObsEnd(200,$answer);
}
function kwxPolicyWrite(array $p,int $actor): void {
    $target=$p['target']??null;
    $rev=$p['rev']??null;
    $otp=$_SERVER['HTTP_X_KWX_OTP']??'';
    if(!in_array($target,['high','medium'],true) || !is_string($rev) || !preg_match('/^[a-f0-9]{24}$/D',$rev) ||
        !is_string($otp) || !preg_match('/^[0-9]{6}$/D',$otp))kwxObsEnd(400,['ok'=>false,'error'=>'bad']);
    $ans=kwxPolicyCall(['op'=>'set','target'=>$target,'actor'=>$actor,'rev'=>$rev,'code'=>$otp]);
    $ok=!empty($ans['ok']);
    error_log(sprintf('[kwx-policy] admin_id=%d peer=%s target=%s result=%s',$actor,auth_client_ip(),$target,$ok?'applied':'not_applied'));
    kwxObsEnd($ok?200:409,$ans);
}

$forbidden=['ok'=>false,'message'=>'仅限已登录的酷玩星超级管理员访问'];
if (defined('KWX_JOINT_REVIEW') || ($_SERVER['REMOTE_ADDR']??'')==='47.93.53.97' ||
    (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && !in_array($_SERVER['HTTP_SEC_FETCH_SITE'],['same-origin','none'],true))) kwxObsEnd(403,$forbidden);
$token=$_COOKIE[AUTH_COOKIE]??'';
if (!is_string($token) || trim($token)==='' || strlen($token)>256) kwxObsEnd(401,$forbidden);
try {
    $db=new Database();
    $expires=auth_has_column($db,'admin_users','session_expires');
    $sql='SELECT id,role_id FROM admin_users WHERE BINARY session_token=BINARY ?'.($expires?' AND session_expires>NOW()':'').' LIMIT 2';
    $rows=$db->query($sql,[$token]);
    $db->close();
    if (!kwxObsAllowed($rows)) kwxObsEnd(403,$forbidden);
    $actor=(int)$rows[0]['id'];
    $method=$_SERVER['REQUEST_METHOD']??'';
    if ($method==='POST') {
        if (($_SERVER['HTTP_ORIGIN']??'')!=='https://open.kwxapp.cn' ||
            ($_SERVER['HTTP_X_KWX_OBSERVE']??'')!=='1' ||
            stripos($_SERVER['CONTENT_TYPE']??'','application/json')!==0 ||
            (int)($_SERVER['CONTENT_LENGTH']??0)>1024) kwxObsEnd(403,$forbidden);
        $p=json_decode((string)file_get_contents('php://input',false,null,0,1025),true);
        if (is_array($p) && ($p['op']??'')==='level') kwxPolicyWrite($p,$actor);
        if (!is_array($p) || !is_int($p['id']??null) || $p['id']<1 || $p['id']>2147483647 ||
            !in_array($p['review']??null,['checked','follow',''],true)) kwxObsEnd(400,['ok'=>false]);
        $ans=kwxObsRequest(['op'=>'mark','actor'=>$actor,'id'=>$p['id'],'review'=>$p['review']]);
        kwxObsEnd(!empty($ans['ok'])?200:409,$ans);
    }
    if ($method!=='GET') kwxObsEnd(405,['ok'=>false]);
    if (isset($_GET['policy'])) kwxPolicyRead();
    if (isset($_GET['data'])) {
        if (($_SERVER['HTTP_X_KWX_OBSERVE']??'')!=='1') kwxObsEnd(403,$forbidden);
        // No account identifiers, device IDs or IP search terms in access-log URLs.
        $q=trim((string)($_SERVER['HTTP_X_KWX_SEARCH']??''));
        $tab=$_GET['tab']??'events'; $filter=$_GET['filter']??'all'; $days=(int)($_GET['days']??1);
        if (!preg_match('/^[a-fA-F0-9.:]{0,45}$/D',$q) || !in_array($tab,['events','accounts','ips','devices','audit'],true)
            || !in_array($filter,['all','ok','fail','new','ip','pending','high','follow'],true) ||
            !in_array($days,[1,7,30],true)) kwxObsEnd(400,['ok'=>false]);
        $r=kwxObsRequest(['op'=>'list','actor'=>$actor,'tab'=>$tab,'filter'=>$filter,'days'=>$days,
            'scope'=>($_GET['scope']??'')==='franchise'?'franchise':'all',
            'match'=>in_array($_GET['match']??'',['aid','device','ip'],true)?$_GET['match']:'','q'=>$q,'page'=>max(1,min(10000,(int)($_GET['page']??1)))]);
        kwxObsEnd(200,$r);
    }
} catch (Throwable $e) {
    error_log('[kwx-observe] report temporarily unavailable');
    kwxObsEnd(503,['ok'=>false,'message'=>'观察服务暂不可用，原登录流程不受影响']);
}
$nonce=base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-".$nonce."'; style-src 'nonce-".$nonce."'; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'none'");
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>酷玩星 · 风控管理中心</title>
<style nonce="<?= $nonce ?>">

*{box-sizing:border-box}html{font:14px "Microsoft YaHei UI","Microsoft YaHei","PingFang SC",sans-serif;color:#172643;background:#f4f7fc;--blue:#275df4;--muted:#77869e;--border:#e5eaf2;--side:213px;--red:#dc414c;--green:#009674}body,h1,h2,h3,p{margin:0}body{min-width:330px}button,input,textarea,select{font:inherit;color:inherit}button{cursor:pointer;background:none;border:0;display:inline-flex;gap:7px;align-items:center;justify-content:center;transition:background .14s,color .14s;white-space:nowrap;padding:0}button:hover{color:var(--blue)}button:disabled{opacity:.45;cursor:not-allowed}input,select,textarea,.btn{border:1px solid #dce3ed;border-radius:8px;background:#fff;padding:0 13px;height:37px;outline:none;font-size:13px}input:focus,textarea:focus,select:focus,button:focus-visible{outline:2px solid #7da4ff;outline-offset:2px}textarea{padding:10px;resize:vertical;height:83px}select{cursor:pointer;padding-right:8px}.btn:hover:not(:disabled){border-color:#b2caff;background:#f6f9ff;color:var(--blue)}.btn.primary{background:var(--blue);border-color:var(--blue);color:white;box-shadow:0 3px 7px #235ef424}.btn.primary:hover{background:#154ada;color:white}.btn.danger{background:#d73745;color:white;border-color:#d73745}.btn.danger:hover{background:#c12430;color:white}.dangerText{color:#cb3442}.ico{flex:none;vertical-align:middle;stroke:currentColor;stroke-width:1.85;fill:none;stroke-linecap:round;stroke-linejoin:round}.row,.split,.tools{display:flex;align-items:center;gap:10px}.split{justify-content:space-between}.tools{flex-wrap:wrap;gap:9px}.muted,small{color:var(--muted)}small,.tiny{font-size:12px;line-height:1.55}.num,.mono,time{font-family:"Segoe UI",Arial,sans-serif;font-variant-numeric:tabular-nums}.link{color:var(--blue);font-size:13px;gap:3px}.side{position:fixed;inset:0 auto 0 0;width:var(--side);z-index:20;background:white;border-right:1px solid var(--border);padding:0 15px 18px;display:flex;flex-direction:column;overflow:auto}.brand{padding:25px 9px 32px;gap:11px}.brand b{font-size:21px;letter-spacing:1px;font-weight:800;line-height:1.15}.brand small{display:block;letter-spacing:1.6px;font:bold 10px Arial;margin-top:4px;color:#8391aa}.navtitle{color:#8d9bb1;font-size:12px;margin:0 14px 11px}.side button{width:100%;height:43px;flex-shrink:0;padding:0 14px;justify-content:flex-start;gap:12px;border-radius:9px;color:#54647f;margin-bottom:6px}.side button:hover{background:#f6f8fd;color:var(--blue)}.side button.active{background:#eaf1ff;color:#1c57ed;font-weight:600}.side .count,.pill{font-size:12px;padding:2px 7px;border-radius:6px;font-family:"Segoe UI",sans-serif;font-weight:600}.side .count{margin-left:auto;background:#fff0ed;color:#e14c3a}.spacer{flex:1;min-height:22px}.sideFoot{border-top:1px solid var(--border);padding-top:14px}.sideFoot .local{padding:9px 13px 0}.local small{display:block;padding-top:5px}.local b{font-size:13px;font-weight:500}.shell{margin-left:var(--side)}header{padding:0 30px;height:67px;border-bottom:1px solid var(--border);background:#fff}.crumb{gap:12px;font-size:13px}.iconbtn{width:33px;height:33px;border-radius:8px;color:#50607a;position:relative}.iconbtn:hover{background:#eef3ff}.alertdot{position:absolute;width:9px;height:9px;right:5px;top:4px;background:#ef494a;border-radius:50%;border:2px solid white}.avatar{background:linear-gradient(135deg,#e3eeff,#c9dcff);color:#2355bd;display:inline-grid;place-items:center;height:33px;width:33px;font-weight:700;border-radius:50%}.demo{padding:5px 10px;background:#fff7e6;color:#a96805;border:1px solid #f7e7c7;border-radius:7px;font-size:12px}.line{height:22px;width:1px;background:var(--border);margin:0 6px}.page{max-width:1750px;margin:auto;padding:25px 30px 36px}.title{margin-bottom:21px}h1{font-size:24px;letter-spacing:.2px;line-height:1.4}h2{font-size:16px}h3{font-size:14px}.title p{font-size:12px;margin-top:5px;line-height:1.6;color:var(--muted)}.card{background:white;border-radius:14px;border:1px solid var(--border);box-shadow:0 2px 5px #203f7503;min-width:0}.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:17px;margin-bottom:18px}.kpi{padding:18px 19px;text-align:left;display:block;position:relative;overflow:hidden;min-height:136px;white-space:normal}.kpi:hover{border-color:#abc3ff;box-shadow:0 4px 14px #1236730c;color:inherit}.kpi .row{font-weight:500;color:#53637e;font-size:13px;gap:9px}.sym{height:30px;width:30px;border-radius:9px;display:inline-grid;place-items:center;background:var(--tint);color:var(--c);flex:none}.kpi .num{display:block;font-size:32px;font-weight:650;line-height:1.15;margin:10px 0 5px;letter-spacing:-.8px}.spark{position:absolute;right:7%;bottom:25px;width:39%;height:44px}.charts{display:grid;grid-template-columns:1.8fr 1fr;gap:18px;margin-bottom:18px}.chart{padding:20px 21px 15px}.legend{font-size:12px;color:#5f6f8a;gap:16px}.dot{width:8px;height:8px;border-radius:50%;display:inline-block;background:var(--c);flex:none}.legend span{display:flex;align-items:center;gap:6px}.graph{position:relative;margin-top:14px;height:210px}.graph svg{overflow:visible}.graph text{fill:#8594ac;font-size:11px;font-family:"Segoe UI",sans-serif}.graph .hit{fill:transparent;cursor:crosshair}.tip{position:absolute;top:10px;pointer-events:none;color:white;background:#192946ee;padding:9px 12px;border-radius:8px;line-height:1.8;font-size:12px;z-index:2}.donutbody{height:224px;display:flex;align-items:center;justify-content:space-evenly;gap:7%}.ring{width:45%;max-width:175px;position:relative}.ring svg{display:block}.center{position:absolute;inset:0;display:grid;place-content:center;text-align:center}.center b{font-size:29px;letter-spacing:-1px;margin-bottom:1px}.dlist{flex:1;max-width:252px}.dlist button{width:100%;padding:10px 0;display:flex;justify-content:space-between;font-size:13px}.dlist .row{gap:8px}.dlist b{font-weight:600;color:#233450;margin-left:auto}.dlist small{min-width:35px;text-align:right}.tablehead{padding:19px 21px}.tablebox{overflow:auto;border-radius:0 0 14px 14px}table{border-collapse:collapse;width:100%;text-align:left;white-space:nowrap;font-size:13px;line-height:1.5}th{font-weight:500;color:#76849c;background:#f7f9fd;font-size:12px}td,th{padding:11px 16px;border-bottom:1px solid #edf0f6}td{height:63px}tr:last-child td{border:0}td:first-child,th:first-child{padding-left:21px}td:last-child,th:last-child{text-align:right;padding-right:21px}tbody tr:hover{background:#fafcff}td b{font-weight:600}td small,.person small{display:block;margin-top:2px}.person .sym{width:34px;height:34px}.person{text-align:left;line-height:1.4}.person b{font-size:13px}.pill{display:inline-flex;align-items:center;gap:5px;line-height:1.6;font-weight:500}.bad{color:#d9394b;background:#ffedef}.warn{color:#c56b0a;background:#fff3de}.good{color:#008568;background:#e3f8f1}.info{color:#275de6;background:#ebf2ff}.gray{color:#687a97;background:#f1f4f9}.pill .dot{width:6px;height:6px;background:currentColor}.filters{display:flex;align-items:center;flex-wrap:wrap;gap:10px;padding:17px 20px}.search{position:relative;min-width:210px;flex:1;max-width:340px}.search input{width:100%;padding-left:35px}.search .ico{position:absolute;left:11px;top:10px;color:#93a2be}.pages{padding:15px 20px;border-top:1px solid var(--border);font-size:13px}.pages .btn{height:31px;padding:0 9px}.empty{text-align:center!important;padding:50px 16px!important;color:var(--muted)}.blank{padding:36px 0;text-align:center;color:var(--muted)}.section{margin-top:18px}.box{padding:20px}.box h2{margin-bottom:14px}.box p,.note{line-height:1.8;font-size:13px;color:#65748e}.seg{display:inline-flex;padding:3px;background:#eef2f8;border-radius:8px;gap:3px}.seg button{padding:6px 12px;font-size:13px;color:#64748e;border-radius:6px}.seg .on{background:white;color:#265af0;box-shadow:0 1px 4px #132d5520}.overlay{position:fixed;inset:0;z-index:50;background:#0d1c3e58;display:flex;justify-content:flex-end}.dialog{background:white;width:min(512px,100vw);outline:0;display:flex;flex-direction:column;box-shadow:-12px 0 60px #0b1b401c}.overlay.modal{align-items:center;justify-content:center;padding:15px;z-index:60}.modal .dialog{border-radius:17px;max-height:95dvh;overflow:hidden}.dhead,.dfoot{padding:17px 23px;border-bottom:1px solid var(--border);flex-shrink:0}.dhead h2{font-size:17px}.dfoot{display:flex;align-items:center;gap:10px;justify-content:flex-end;border-bottom:0;border-top:1px solid var(--border)}.dcontent{overflow:auto;padding:22px 24px;line-height:1.65}.dcontent h3{margin:22px 0 10px}.dcontent h3:first-child{margin-top:0}.dcontent p{font-size:13px;line-height:1.8;margin:6px 0}.subbox{border:1px solid var(--border);border-radius:11px;padding:15px;margin:11px 0}.note{padding:11px 14px;color:#315898;background:#eff5ff;border-radius:9px}.note.caution{background:#fff6e9;color:#935610}.kv{display:grid;grid-template-columns:100px 1fr;gap:12px 5px;font-size:13px}.kv span:nth-child(odd){color:#74839b}.kv span{overflow-wrap:anywhere}.stack>*+*{margin-top:10px}.operation{display:grid;grid-template-columns:1fr 1fr;gap:10px}.field{display:grid;gap:6px;font-size:13px;margin-top:15px}.field input,.field select{width:100%;height:40px}.choice{display:flex;gap:9px;align-items:center;font-size:13px;margin-top:11px}.choice input{height:17px;width:17px;accent-color:var(--blue)}.two{display:grid;grid-template-columns:1fr 1fr;gap:18px}.rule{font-size:13px;border-bottom:1px solid var(--border);padding:16px 0;gap:18px}.rule small{display:block;margin-top:6px}.rule:last-child{border:0}.rule input{width:85px}.rule input.switch{appearance:none;padding:0;width:38px;min-width:38px;height:22px;background:#c4cfdf;border:0;border-radius:20px;cursor:pointer;position:relative}.switch:after{content:'';position:absolute;width:16px;height:16px;background:white;left:3px;top:3px;border-radius:50%}.switch:checked{background:var(--blue)}.switch:checked:after{left:19px}.toast{position:fixed;bottom:24px;left:50%;transform:translateX(-50%);box-shadow:0 4px 20px #18274120;max-width:95vw;width:max-content;background:#142644;color:white;padding:12px 19px;z-index:80;border-radius:10px;font-size:13px}.lognote{max-width:330px;white-space:normal;overflow-wrap:anywhere}#scrim{display:none}.mini .side{display:none}.mini .shell{margin-left:0}.mobileOnly{display:none}
@media(min-width:1600px){.graph{height:245px}.donutbody{height:259px}.page{padding:30px 38px}.kpi{padding:21px 24px}.kpi .num{font-size:36px}}
@media(max-width:1250px){html{--side:184px}.side{padding-inline:10px}.page,header{padding-inline:20px}.kpis,.charts{gap:12px}.kpi{padding:15px}.chart{padding:16px}.donutbody{gap:5%}.dlist button{font-size:12px}.dlist small{display:none}.kpi .spark{width:32%}td,th{padding-inline:10px}.charts{grid-template-columns:1.65fr 1fr}}
@media(max-width:1050px){.side{display:none}.shell{margin-left:0}.mini .side{display:flex}.mini #scrim{display:block;position:fixed;inset:0;background:#13254270;z-index:19}.mobileOnly{display:inline-flex}.kpi .spark{width:36%}}
@media(max-width:800px){.kpis,.two{grid-template-columns:1fr 1fr}.charts,.two{grid-template-columns:1fr}.donutbody{height:184px;justify-content:center;gap:10%}.ring{width:146px}.dlist small{display:inline}.title{align-items:flex-start;flex-wrap:wrap;gap:14px}.page{padding:18px 14px}.kpi{min-height:118px;padding:13px}.kpi .num{font-size:27px}.kpi .spark{bottom:28px}.kpi .row{gap:5px}.hideSmall{display:none}.crumb{gap:5px}header{padding-inline:11px;height:57px}.dhead,.dfoot,.dcontent{padding:16px}.tablehead{padding:15px}.demo{padding:4px 7px}.filters{padding:13px}.search{max-width:none;width:100%}.graph{height:185px}h1{font-size:22px}.dhead h2{font-size:16px}.kpi .sym{height:25px;width:25px}.kpi .sym svg{width:16px}.kpi small{font-size:11px}.tools{gap:6px}.btn{padding-inline:10px}.legend{gap:9px}.row.user{gap:5px}}
@media(max-width:500px){.kpi .spark{width:35%;height:30px;bottom:34px}.kpi .row{font-size:12px}.ring{width:126px}.donutbody{gap:6%;height:163px}.dlist button{gap:4px}.dlist small{min-width:27px}.filters select{max-width:150px}.card .tablehead h2{font-size:15px}.tablehead .link{font-size:12px}.kpis{gap:9px}.title .tools{width:100%;justify-content:space-between}.title .tools>*{flex:auto}.title .tools select{flex:1}.opText{display:none}.demo{font-size:11px}.dlist .row{gap:5px}.legend{font-size:11px}.dlist{max-width:180px}.person{white-space:nowrap}.card .graph{height:165px}.pages{padding-inline:12px}.dfoot{flex-wrap:wrap}}

@media(max-width:700px){
.tablebox{overflow:visible}.tablebox table,.tablebox tbody{display:block}.tablebox thead{display:none}.tablebox tr{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:11px 13px;padding:16px;border-top:1px solid var(--border);align-items:center}
.tablebox tr td{display:block;height:auto;min-width:0;white-space:normal;padding:0;border:0;overflow-wrap:anywhere;font-size:12px}
.tablebox td:before{content:attr(data-col);display:block;font-size:11px;color:#8190a9;margin-bottom:3px}.tablebox td.empty,.tablebox td.lognote{grid-column:1/-1}
.tablebox td[data-col="加盟商"]:before,.tablebox td[data-col="操作"]:last-child:before{display:none}.tablebox td[data-col="操作"]:last-child{grid-column:2;grid-row:1}
.tablebox td[data-col="操作"]:last-child button{background:#edf3ff;padding:7px 10px;border-radius:7px}
.tablebox td[data-col="风险事件"]{grid-column:1}.tablebox td[data-col="等级"],.tablebox td[data-col="系统结果"],.tablebox td[data-col="处置状态"]{text-align:right}
.tablebox td[data-col="发生时间"]{color:var(--muted)}.tablebox td[data-col="发生时间"]:before,.tablebox td[data-col="等级"]:before{display:none}
.tablebox tr td.empty:before{display:none}.tablebox td.lognote{max-width:none}.person .sym{width:27px;height:28px}.person{gap:6px}.person b{font-size:12px}.tablebox td:last-child:not([data-col="操作"]){text-align:left}
.rule{gap:6px}.rule input:not(.switch){width:74px;padding-inline:7px}.modal .dialog{max-height:92dvh}.dcontent .subbox{padding:12px}.dcontent .split{flex-wrap:wrap}
}
@media(max-width:370px){.dlist small{display:none}.donutbody{gap:4%}.ring{width:115px}.tablebox tr{padding-inline:10px}.kpi .row{font-size:11px}.dfoot .btn{padding-inline:6px;font-size:12px}.card .graph text{font-size:10px}}

body{min-width:300px;background:#f5f7fb}.wrap{padding:20px;max-width:1680px;margin:auto}.title{margin-bottom:15px}.title h1{font-size:21px}.kpi{min-height:118px;padding:16px}.kpi .num{font-size:29px}.kpi .sym{background:#eaf1ff;color:#265ff4}.kpi:nth-child(2) .sym{background:#f1ebff;color:#7751dd}.kpi:nth-child(3) .sym{background:#fff2e5;color:#ec8626}.kpi:nth-child(4) .sym{background:#ffedf0;color:#db384c}.kpi small{font-size:12px}.kpis{margin-top:16px}.note{margin-bottom:15px}.nav{padding:0 18px;gap:24px;overflow:auto;border-bottom:1px solid var(--border)}.nav button{padding:15px 2px;border-bottom:3px solid transparent;color:#52617b}.nav button.active{border-color:var(--blue);color:var(--blue);font-weight:bold}.kpi .spark{width:36%;height:38px;bottom:35px}.filters{padding:14px 18px}.filters .search{max-width:310px}.filters small{margin-left:auto}.summary{display:grid;grid-template-columns:2fr 1fr;gap:16px;margin-bottom:16px}.summary .card{padding:17px 19px}.summary svg.chartline{height:146px;width:100%;display:block;margin-top:12px}.summary text{font-family:Arial,sans-serif;font-size:11px;fill:#7587a1}.sectionline{margin-top:12px}.key{font-size:13px;display:inline-flex;gap:6px;align-items:center}.barline{border:0;height:6px;width:100%;border-radius:6px;overflow:hidden;appearance:none;display:block;margin-top:5px}.barline::-webkit-progress-bar{background:#edf2fa}.barline::-webkit-progress-value{background:#3467fa}.sectionline:nth-child(3) progress::-webkit-progress-value{background:#956ddd}.sectionline:nth-child(4) progress::-webkit-progress-value{background:#f59335}.sectionline:nth-child(5) progress::-webkit-progress-value{background:#ee5c64}.link{white-space:normal;overflow-wrap:anywhere;text-align:left}.read{font-size:13px;line-height:1.8}.read p{margin:9px 0}.dcontent{overflow-wrap:anywhere}.dcontent .note{margin-top:14px}.dialog{height:100%;margin-left:auto;max-width:100vw;border:0;padding:0;color:inherit}.dialog:not([open]){display:none}.dialog[open]{display:flex;max-height:100%;margin-block:0}.dialog::backdrop{background:#0c1a375c}.dfoot{flex-wrap:wrap}.status{display:flex;gap:6px;flex-wrap:wrap}.status .pill{font-size:12px}.ip{max-width:180px;overflow-wrap:anywhere;white-space:normal}.tag{color:#677997;font-size:12px}.tcell{max-width:190px;white-space:normal}.filters input{font-size:13px}#error:empty{display:none}.title .tools{flex-wrap:wrap}.safe{color:#157660;background:#e5f8f3;padding:5px 10px;border-radius:20px;font-weight:500;font-size:12px}.safe i{width:7px;height:7px;border-radius:50%;background:#13b897;display:inline-block;margin-right:5px}.muted{font-size:12px}.mobilelabel{display:none}#notice{margin:12px 0;font-size:13px;color:#56708d;line-height:1.7}.legend1{color:#2860ea}.legend2{color:#da4c52}.legend1:before,.legend2:before{content:'●';margin-right:4px}.dhead,.dfoot{flex-shrink:0}button:disabled{pointer-events:none}.tablebox td{height:55px}.tablebox .empty{white-space:normal;line-height:1.7}.sym{font-weight:bold}
@media(max-width:920px){.wrap{padding:12px}.summary{grid-template-columns:1.5fr 1fr}.kpis{gap:10px}.kpi{padding:12px}.kpi .spark{display:none}.title{flex-wrap:wrap}.kpi .row{gap:6px}}
@media(max-width:760px){.wrap{padding:9px}.summary{grid-template-columns:1fr}.summary .card{padding:14px}.nav{gap:15px;padding:0 12px}.kpi{min-height:110px}.kpi .num{font-size:23px}.kpi .spark{display:block;bottom:30px}.kpi small{font-size:11px}.title .tools{justify-content:flex-start}.title .tools>*{flex:auto}.filters small{margin-left:0}.filters .search{max-width:none}.tablebox tr td{height:auto;white-space:normal}.tablebox .tcell{max-width:none}.filters{padding:12px}.title h1{font-size:18px}.title .row{flex-wrap:wrap}.dfoot{justify-content:flex-start}.dfoot button{flex:auto}.dcontent{padding:14px}.dcontent .kv{grid-template-columns:84px 1fr}.summary svg.chartline{height:135px}.kpis{grid-template-columns:1fr 1fr}.kpi .row{font-size:12px}.hidephone{display:none}}
.policy{padding:18px 20px}.policytop{gap:10px;flex-wrap:wrap}.policybody,.modes,.modes button,.pol-actions,.policytop>.row{display:flex;align-items:center;flex-wrap:wrap;gap:10px}.policybody{margin:13px 0;justify-content:space-between}.modes button{padding:12px 17px;border:1px solid #d8e0ed;border-radius:9px;font-size:14px;color:#455777;background:#fff;font-weight:550;gap:8px}.modes button[aria-pressed="true"]{color:#2557e7;background:#f0f5ff;border-color:#729cff;opacity:1}.modes button[data-mode="medium"][aria-pressed="true"]{color:#a25a02;background:#fff6e6;border-color:#e8b774}.circle{width:15px;height:15px;border-radius:50%;background:white;border:1px solid #b2bed0}.modes button[aria-pressed="true"] .circle{border:4px solid currentColor}.modes button:not(:disabled):hover{border-color:#6391fd}.policy p{margin:0;color:#495f80}#feedHealth{color:#53718c;margin-top:5px}#feedHealth.fault{color:#b84819}#modeError{font-size:13px;color:#c33637}.ban{padding:11px 0;border-bottom:1px solid #e9eff5}.ban .split{gap:4px}.ban .mono{font-weight:600}.ban small{display:block;overflow-wrap:anywhere}.ban .pill{white-space:nowrap}.otp{font-size:19px;letter-spacing:4px}.challenge{margin-top:12px}.policytop #showBans{height:33px}.ban .tagid{font-size:11px;color:#8793a9}.dialog .note{line-height:1.65}.policy .btn{font-size:13px}.pol-actions{justify-content:flex-end}
@media(max-width:680px){.policy{padding:14px 12px}.modes{width:100%;display:grid;grid-template-columns:1fr 1fr;gap:7px}.modes button{padding:11px 5px;font-size:12px;gap:5px}.circle{width:13px;height:13px}.policytop>.row{gap:7px}.policytop h2{font-size:15px}.policytop #showBans{padding-inline:9px;font-size:12px}.policybody{gap:9px}.policy p{font-size:12px}}

</style></head>
<body>
<svg width="0" height="0" aria-hidden="true"><defs><symbol id="i-search" viewBox="0 0 24 24">
  <circle cx="11" cy="11" r="8" />
  <path d="m21 21-4.3-4.3" />
</symbol><symbol id="i-monitor-smartphone" viewBox="0 0 24 24">
  <path d="M18 8V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v7a2 2 0 0 0 2 2h8" />
  <path d="M10 19v-3.96 3.15" />
  <path d="M7 19h5" />
  <rect width="6" height="10" x="16" y="12" rx="2" />
</symbol><symbol id="i-shield-check" viewBox="0 0 24 24">
  <path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z" />
  <path d="m9 12 2 2 4-4" />
</symbol><symbol id="i-monitor" viewBox="0 0 24 24">
  <rect width="20" height="14" x="2" y="3" rx="2" />
  <line x1="8" x2="16" y1="21" y2="21" />
  <line x1="12" x2="12" y1="17" y2="21" />
</symbol><symbol id="i-shield-alert" viewBox="0 0 24 24">
  <path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z" />
  <path d="M12 8v4" />
  <path d="M12 16h.01" />
</symbol></defs></svg><main class="wrap">
<div class="title split"><div><div class="row"><h1>风控管理中心</h1><span class="safe"><i></i>登录行为仅观察</span></div><p id="stamp">正在读取酷玩星后台登录记录…</p></div>
<div class="tools"><select id="scope" aria-label="账号范围"><option value="all">全部后台账号</option><option value="franchise">加盟商及主播</option></select><select id="days" aria-label="时间范围"><option value="1">近 24 小时</option><option value="7">近 7 天</option><option value="30">近 30 天</option></select><button class="btn" id="help">规则说明</button><button class="btn primary" id="refresh">刷新</button></div></div>
<div id="error" role="alert"></div><div id="notice">设备与 IP 变化仅作观察，不触发自动拦截。下方等级独立控制后台来源。</div>
<section id="policy" class="card policy">
<div class="split policytop"><div class="row"><h2>访问风控等级</h2><span id="activeMode" class="pill gray">正在核验</span></div><button class="btn" id="showBans">封禁 IP</button></div>
<div class="policybody"><div id="modeChoices" class="modes" role="group" aria-label="访问风控等级">
<button data-mode="high" disabled aria-pressed="false"><span class="circle"></span><span>高 · 白名单访问</span></button>
<button data-mode="medium" disabled aria-pressed="false"><span class="circle"></span><span>中 · 黑名单拦截</span></button>
</div><button id="modeHistory" class="link">切换记录</button></div>
<p class="read" id="modeInfo">读取访问策略中…</p><div id="feedHealth" class="tiny"></div>
</section>

<div id="stats"></div>
<article class="card"><nav class="nav row" id="tabs"></nav><div id="tools" class="filters">
<label class="search"><input id="q" maxlength="45" placeholder="账号 ID、场地 ID、IP 或设备码" aria-label="搜索登录记录"></label>
<select id="filter" aria-label="事件筛选"><option value="all">全部记录</option><option value="pending">待核查</option><option value="high">重点关注</option><option value="fail">验证失败</option><option value="ok">登录成功</option><option value="new">新设备</option><option value="ip">新 IP</option><option value="follow">跟进中</option></select><button class="btn" id="find">查询</button><button class="link" id="reset">重置</button><small id="hint"></small></div>
<div id="rows" aria-live="polite"></div></article>
<div id="notice2" class="note section">设备码代表当前浏览器，无法证明实际使用人。新 IP、多人共用网络或设备只作为核实线索。</div>
</main><dialog id="drawer" class="dialog"></dialog><div id="toast" role="status"></div>
<script nonce="<?= $nonce ?>">
'use strict';
const $=id=>document.getElementById(id),esc=v=>String(v??'').replace(/[&<>"']/g,x=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[x])),ico=(n,w=17)=>'<svg class="ico" width="'+w+'" height="'+w+'" aria-hidden="true"><use href="#i-'+n+'"/></svg>',badge=(t,k)=>'<span class="pill '+k+'">'+esc(t)+'</span>',time=t=>new Date(t*1000+28800000).toISOString().slice(5,19).replace('T',' '),button=(t,k,v,cls='link')=>'<button class="'+cls+'" data-do="'+k+'" data-v="'+esc(v)+'">'+esc(t)+'</button>';
const tabs={events:'登录事件',accounts:'账号档案',devices:'登录设备',ips:'IP 记录',audit:'核查记录'},roles={1:'超级管理员',2:'管理员',3:'加盟商',4:'主播',5:'其他角色'},types={first:'首次采集',device:'新设备',ip:'新 IP',switch:'短时跨设备换网',repeat:'多次验证失败',retry:'多次失败后成功',shareddev:'设备关联多账号',sharedip:'IP 关联多账号',password:'密码验证失败',mfa:'动态码验证失败'},reviews={checked:'已核实',follow:'跟进中',undo:'撤销标记'},results={ok:'登录成功',password:'密码失败',mfa:'动态码失败'};
let tab='events',page=1,q='',match='',data=null,seq=0,busy=false,index=-1,refreshTimer;
const chartColors=['#3167f3','#9665ed','#f09137','#e95562'];
function status(e){return e.review?badge(reviews[e.review],e.review==='follow'?'warn':'good'):e.level?badge('待核查','warn'):badge('仅记录','gray')}
function flag(e){let a=e.flags.split(',').filter(Boolean);return a.length?a.map(k=>badge(types[k]||k,k==='first'?'info':e.level>1?'bad':'warn')).join(''):badge('历史设备及 IP','gray')}
function signin(e){return badge(results[e.result],e.result==='ok'?'good':'bad')}
function label(e){return button('账号 '+e.aid,'byAid',e.aid)+'<small>'+esc(roles[e.role]||'角色 '+e.role)+(e.venue?' · 场地 '+e.venue:'')+'</small>'}
function device(e){return esc(e.os+' · '+e.browser)+'<small class="mono">'+button(e.device.slice(0,12),'byDevice',e.device)+'</small>'}
function ip(e){return '<div class="ip mono">'+button(e.ip,'byIp',e.ip)+'</div>'}
function trend(){
 if(!data||!$('trend'))return;let w=Math.max(220,$('trend').clientWidth-3),h=146,n=+$('days').value===1?24:+$('days').value,dx=(w-52)/(n-1),max=Math.max(3,...data.trend.map(b=>b.total)),step=Math.ceil(max/3),X=i=>29+dx*i,Y=v=>118-104*v/(3*step),s='';
 const a=Array.from({length:n},(_,i)=>data.trend.find(r=>r.slot===n-1-i)||{total:0,fail:0});
 for(let i=0;i<=3;i++)s+='<path d="M29 '+Y(step*i)+'H'+(w-14)+'" stroke="#e3eaf3" stroke-dasharray="4 4"/><text x="0" y="'+(4+Y(step*i))+'">'+step*i+'</text>';
 for(let k of ['total','fail']){let color=k==='total'?chartColors[0]:chartColors[3],d=a.map((v,i)=>(i?'L':'M')+X(i)+' '+Y(v[k])).join(' ');if(k==='total')s+='<path fill="#edf3ff" opacity=".8" d="'+d+'V118H29Z"/>';s+='<path fill="none" stroke="'+color+'" stroke-width="2.2" stroke-linejoin="round" d="'+d+'"/>'}
 a.forEach((v,i)=>{let t=time(data.now-(n-1-i)*(n===24?3600:86400));if(v.total)s+='<circle cx="'+X(i)+'" cy="'+Y(v.total)+'" r="3" stroke="#3167f3" stroke-width="2" fill="white"/>';if(i===n-1||i%Math.ceil(n/(w<400?4:6))===0&&n-i>Math.ceil(n/9))s+='<text x="'+X(i)+'" y="139" text-anchor="middle">'+(n===24?t.slice(6,11):t.slice(0,5))+'</text>';s+='<rect x="'+Math.max(0,X(i)-dx/2)+'" width="'+dx+'" height="120" fill="transparent"><title>截至 '+t+' 的上一'+(n===24?'小时':'天')+' · 共 '+v.total+' 次，失败 '+v.fail+' 次</title></rect>'});
 $('trend').setAttribute('viewBox','0 0 '+w+' '+h);$('trend').innerHTML=s
}
function stats(){
 let s=data.summary,items=[['登录尝试',s.total,'全部结果','all','shield-check'],['登录设备',s.devices,'按浏览器去重','devices','monitor-smartphone'],['来源 IP',s.ips,'按地址去重','ips','monitor'],['待核查',s.pending,'含跟进中','pending','shield-alert']];
 $('stats').innerHTML='<section class="kpis">'+items.map(([name,value,note,k,icon])=>'<button class="card kpi" data-do="metric" data-v="'+k+'"><span class="row"><span class="sym">'+ico(icon)+'</span>'+name+'</span><b class="num">'+value+'</b><small>'+note+'</small></button>').join('')+'</section><section class="summary"><article class="card"><div class="split"><h2>登录趋势</h2><div class="row tiny"><span class="legend1">全部</span><span class="legend2">失败</span></div></div><svg id="trend" class="chartline" aria-label="登录总量和验证失败趋势"></svg></article><article class="card"><div class="split"><h2>登录信号</h2><small>部分重叠</small></div>'+[['验证失败',s.fail,'fail'],['新设备',s.newdev,'new'],['新 IP',s.newip,'ip'],['重点关注',s.high,'high']].map(([name,num,k])=>'<div class="sectionline"><div class="split">'+button(name,'metric',k)+'<b class="num">'+num+'</b></div><progress class="barline" value="'+num+'" max="'+(s.total||1)+'"></progress></div>').join('')+'</article></section>';trend()
}
function table(){
 const d=data,config={
 events:[['时间','账号 / 场地','设备 / 设备码','登录 IP','登录结果','观察信号','状态','操作'],(e,i)=>[time(e.ts),label(e),device(e),ip(e),signin(e),'<div class="tcell status">'+flag(e)+'</div>',status(e),button('查看核查','detail',i)]],
 accounts:[['账号 / 场地','设备数','IP 数','成功 / 失败','待核查','最近登录尝试','最近 IP','操作'],e=>[label(e),e.devs,e.ips,e.success+' / '+e.fail,e.todo,time(e.ts),ip(e),button('查看明细','byAid',e.aid)]],
 devices:[['设备 / 设备码','涉及账号','IP 数','成功 / 失败','最近账号','最近 IP','最后出现','操作'],e=>[device(e),e.accounts,e.ips,e.success+' / '+e.fail,label(e),ip(e),time(e.ts),button('关联记录','byDevice',e.device)]],
 ips:[['来源 IP','涉及账号','设备数','成功 / 失败','最近账号','最后出现','操作'],e=>[ip(e),e.accounts,e.devs,e.success+' / '+e.fail,label(e),time(e.ts),button('关联记录','byIp',e.ip)]],
 audit:[['核查时间','超管 ID','登录事件','操作'],e=>[time(e.ts),e.actor,'#'+e.event_id,badge(reviews[e.action],'info')]]};
 const [cols,make]=config[tab];let pages=Math.max(1,Math.ceil(d.total/20));
 $('rows').innerHTML='<div class="tablebox"><table><thead><tr>'+cols.map(c=>'<th>'+c+'</th>').join('')+'</tr></thead><tbody>'+(d.rows.map((e,i)=>'<tr>'+make(e,i).map((v,j)=>'<td data-col="'+cols[j]+'">'+v+'</td>').join('')+'</tr>').join('')||'<tr><td class="empty" colspan="'+cols.length+'">'+(tab==='audit'?'暂无人工核查记录':q||$('filter').value!=='all'?'暂无匹配记录，请调整筛选条件。':'此范围还没有登录记录。上线后从下一次登录开始采集，当前会话不会被打断。')+'</td></tr>')+'</tbody></table></div><div class="split pages"><small>共 '+d.total+' 条</small><div class="row">'+(page>1?button('上一页','page',page-1,'btn'):'')+page+' / '+pages+(page<pages?button('下一页','page',page+1,'btn'):'')+'</div></div>';
 $('hint').textContent=tab==='audit'?'仅记录人工核查操作':match?'精确匹配'+({aid:'账号 ID',ip:'IP',device:'设备码'}[match]):'上方统计按时间、账号范围与搜索条件汇总'
}
function controls(){
 $('tabs').innerHTML=Object.entries(tabs).map(([k,v])=>button(v,'tab',k,k===tab?'active':'')).join('');
 for(let id of ['scope','q','filter','find','reset'])$(id).disabled=tab==='audit';
 $('stats').hidden=tab==='audit';$('notice2').hidden=tab==='audit'
}
function clearView(msg){++policySeq;policyReset(msg);data=null;$('stats').innerHTML='';$('rows').innerHTML='';$('stamp').textContent='数据暂不可用';$('error').innerHTML='<div class="note caution">'+esc(msg)+'</div>';if($('drawer').open)$('drawer').close()}
async function call(params,body){
 let opt={cache:'no-store',credentials:'same-origin',headers:{'X-KWX-Observe':'1'},redirect:'error'};
 if(body){opt.method='POST';opt.headers['Content-Type']='application/json';opt.body=JSON.stringify(body)}
 else opt.headers['X-KWX-Search']=tab==='audit'?'':q;
 const response=await fetch(location.pathname+params,opt);
 if([401,403].includes(response.status))throw Error('当前账号没有访问权限或登录已失效，请使用超管账号重新登录。');
 if(response.status===409)throw Error('该记录已更新，请刷新后重试。');
 if(!response.ok)throw Error('观察服务暂不可用，请稍后刷新。');
 const r=await response.json();if(!r.ok)throw Error('读取失败，请稍后重试。');return r
}
async function load(reset=true){
 let req=++seq;if(reset)page=1;controls();$('error').innerHTML='';$('rows').setAttribute('aria-busy','true');
 try{
 let r=await call('?'+new URLSearchParams({data:1,tab,match,days:$('days').value,page,filter:tab==='audit'?'all':$('filter').value,scope:tab==='audit'?'all':$('scope').value}));
 if(req!==seq)return;data=r;page=r.page;$('stamp').textContent='更新于 '+time(r.now)+' · 北京时间 · 仅超管可见';stats();table()
 }catch(e){if(req===seq)clearView(e.message)}finally{if(req===seq)$('rows').removeAttribute('aria-busy')}
}
function show(title,html,footer=''){let d=$('drawer');d.innerHTML='<div class="dhead split"><h2>'+esc(title)+'</h2>'+button('关闭','close','')+'</div><div class="dcontent">'+html+'</div>'+(footer?'<div class="dfoot">'+footer+'</div>':'');d.showModal()}
function detail(i){if(!data||tab!=='events')return;let e=data.rows[i];if(!e)return;index=i;
 let fields=[['事件时间',time(e.ts)+' · 北京时间'],['后台账号',label(e)],['登录设备',esc(e.os+' · '+e.browser)],['设备码',button(e.device,'byDevice',e.device)],['来源 IP',ip(e)],['登录入口',e.route==='main'?'新版后台':'兼容登录入口'],['观察信号','<div class="status">'+flag(e)+'</div>'],['核查状态',status(e)]];
 show('登录事件 #'+e.id,'<div class="row">'+signin(e)+badge(['常规记录','建议核查','重点关注'][e.level],['gray','warn','bad'][e.level])+'</div><div class="subbox kv">'+fields.map(([k,v])=>'<span>'+k+'</span><span>'+v+'</span>').join('')+'</div><div class="note">标记只用于人工跟踪，记录操作人和时间，不会认可设备、封禁 IP、注销会话或修改任何资金权限。</div><div class="read"><b>核查建议</b><p>通过已登记的联系方式确认登录时间、设备和网络。可点击设备码或 IP 查询关联账号。首次采集或更换网络本身不能证明入侵。</p></div>',(e.review?button('撤销标记','mark','','btn'):'')+(e.review!=='follow'?button('标记跟进','mark','follow','btn'):'')+(e.review!=='checked'?button('标记已核实','mark','checked','btn primary'):''))
}
async function mark(v){
 if(busy||!data||tab!=='events')return;let e=data.rows[index];if(!e||!confirm('确认将登录事件 #'+e.id+' '+(reviews[v]||'撤销标记')+'？只更新核查状态。'))return;
 busy=true;try{await call('',{id:e.id,review:v});$('drawer').close();await load(false)}catch(err){clearView(err.message)}finally{busy=false}
}
function help(){show('观察模式说明','<div class="note">高档仅允许白名单访问 Open 接口和 PHP 页面，静态页保持原规则。中档取消这一层白名单限制，仍执行现有封禁和身份认证。切换需要新的超管动态码。控制服务重启或黑名单持续无法核实时自动恢复高档。</div><div class="read"><h3>采集范围</h3><p>酷玩星后台新旧两个密码登录入口。记录已匹配账号的成功、密码核验失败及明确的动态码校验失败。不把首次提示输入动态码、网关拒绝、未知账号或联合审核登录计入本表。</p><h3>设备与网络</h3><p>使用浏览器专属随机标识的摘要，记录系统及浏览器类型、服务端看到的来源 IP。清除 Cookie、无痕访问或更换浏览器都会影响识别。共享出口不代表同一个人。</p><h3>如何判断变化</h3><p>仅对比该账号过去 30 天留存的成功记录。首次登录建立参考，不代表授信。设备和 IP 同时变化、10 分钟内更换设备及网络、10 分钟内失败至少 3 次或多次失败后成功，会提示重点关注。</p><p>10 分钟内同一设备关联至少 3 个账号、同一 IP 关联至少 5 个账号，记录为关联线索。</p><h3>数据管理</h3><p>账号及场地默认按 ID 显示。列表和核查记录各保留最近 30 天，按小时清理，每类上限 10 万条。观察服务不保存密码、验证码、完整浏览器标识串或登录会话。采集故障时原登录照常处理，可能缺少个别记录。</p></div>')}
function search(v,kind=''){match=kind;v=String(v).trim();if(!/^[a-fA-F0-9.:]{0,45}$/.test(v)){$('error').innerHTML='<div class="note caution">请输入数字 ID、IP 地址或设备码。</div>';return}q=v;$('q').value=q;load()}
document.addEventListener('click',e=>{let b=e.target.closest('[data-do]');if(!b||busy||$('rows').hasAttribute('aria-busy')&&b.dataset.do==='detail')return;let k=b.dataset.do,v=b.dataset.v;
 if(k==='close')$('drawer').close();
 if(k==='tab'){tab=v;$('filter').value='all';q='';match='';$('q').value='';load()}
 if(k==='metric'){tab=['ips','devices'].includes(v)?v:'events';$('filter').value=tab==='events'?v:'all';load()}
 if(k==='page'){page=+v;load(false)}
 if(k==='detail')detail(+v);
 if(k.startsWith('by')){$('drawer').close();tab='events';$('filter').value='all';search(v,k.slice(2).toLowerCase())}
 if(k==='mark')mark(v)
});
$('help').onclick=help;$('refresh').onclick=()=>load(false);$('find').onclick=()=>search($('q').value);
$('reset').onclick=()=>{$('filter').value='all';$('scope').value='all';search('')};
$('q').onkeydown=e=>{if(e.key==='Enter')search($('q').value)};
for(let id of ['days','scope','filter'])$(id).onchange=()=>load();
$('q').parentNode.insertAdjacentHTML('afterbegin',ico('search',16));
window.addEventListener('resize',trend);
window.addEventListener('pageshow',e=>{if(e.persisted)load(false)});
document.addEventListener('visibilitychange',()=>{if(document.hidden){seq++;clearView('切回页面时会重新校验超管权限。')}else load(false)});
load();

let policyState=null,policySeq=0,changing=false;
const modeName={high:'高',medium:'中'},opNames={applied:'切换成功',requested:'切换申请',denied:'验证未通过',startup:'服务启动 · 高档',safety:'封禁核验异常 · 恢复高档'},modeMessages={bad:'请检查动态码或刷新页面。',stale:'等级已被其他管理员更改，请刷新后确认。',health:'黑名单状态暂不可核实，不允许切到中档。',limited:'验证次数过多，请稍后再试。',invalid:'动态码无效。',reused:'此动态码已使用，请等待下一组。',pending:'请先完成动态码绑定。',unprovisioned:'当前账号未绑定动态码。',offline:'验证服务暂不可用。'};
function policyReset(s){
 policyState=null;$('activeMode').textContent='状态待核验';$('activeMode').className='pill gray';$('modeInfo').textContent=s;$('feedHealth').textContent='';$('showBans').textContent='封禁 IP';$('modeHistory').disabled=$('showBans').disabled=true;
 document.querySelectorAll('[data-mode]').forEach(b=>{b.disabled=true;b.setAttribute('aria-pressed','false')})
}
async function readPolicy(pageNum=1){
 const id=++policySeq;
 try{
  let r=await fetch(location.pathname+'?policy=1&page='+pageNum,{cache:'no-store',credentials:'same-origin',redirect:'error',headers:{'X-KWX-Observe':'1'}});
  if(id!==policySeq)return;
  if(r.status===401||r.status===403){clearView('当前超管权限已失效，请重新登录。');return}
  if(!r.ok)throw Error();
  const a=await r.json();if(id!==policySeq)return;
  if(!a.ok||!modeName[a.mode])throw Error();
  policyState=a;let high=a.mode==='high',f=a.feed;
  $('activeMode').textContent='当前 · '+modeName[a.mode]+'档';$('activeMode').className='pill '+(high?'info':'warn');
  $('modeHistory').disabled=false;$('showBans').disabled=!f.ts;$('showBans').textContent='封禁 IP'+(f.ts?' · '+a.total:'');
  $('modeInfo').textContent=high?'仅白名单来源可请求酷玩星 Open 后台接口及 PHP 页面，黑名单仍优先拦截。':'允许未封禁的网络访问 Open 后台接口。账号登录、动态码、角色权限及 RC 审核隔离继续生效。';
  $('feedHealth').className='tiny'+(f.ready?'':' fault');
  $('feedHealth').textContent=(f.ready?'永久封禁 '+f.count+' 个 · 双机联动 '+f.linked+' 个 · 临时封禁 '+f.temporary+' 个':'黑名单核验未通过，暂不可切换到中档')+(f.ts?'　核验于 '+time(f.ts):'');
  document.querySelectorAll('[data-mode]').forEach(b=>{let on=b.dataset.mode===a.mode;b.disabled=on||changing||(!f.ready&&b.dataset.mode==='medium');b.setAttribute('aria-pressed',String(on))});
  return a
 }catch(e){if(id===policySeq)policyReset('暂时无法读取访问策略，请刷新核验。')}
}
function denyList(){
 let a=policyState;if(!a)return;
 let origins={peer:'RC 同步',local:'KWX 命中',both:'双机命中',temporary:'临时防护',firewall:'本机封禁'};
 let rows=a.rows.map(x=>{
  let good=x.permanent&&x.runtime&&x.kernel,temp=x.temp&&!x.permanent&&!x.runtime&&!x.kernel;
  return '<div class="ban"><div class="split"><b class="mono">'+esc(x.masked)+'</b>'+badge(good?'永久封禁':temp?'临时封禁':'待核验',good?'good':temp?'info':'warn')+'</div><div class="split"><small>'+esc(origins[x.origin])+' · '+(good?'三项均已核实':temp?'内核临时集合':'运行 '+(x.runtime?'✓':'—')+' 永久 '+(x.permanent?'✓':'—')+' 内核 '+(x.kernel?'✓':'—'))+'</small><span class="tagid">#'+esc(x.label)+'</span></div></div>'
 }).join('');
 show('已封禁 IP · '+a.total,'<div class="note '+(a.feed.ready?'':'caution')+'">'+(a.feed.ready?'永久规则已核对运行配置、持久化配置与内核。':'此列表可能已过期或存在规则差异。')+'地址已在服务器脱敏。编号用于区分显示相同的地址。</div><small>快照时间 '+time(a.feed.ts)+' · 北京时间</small>'+rows,(a.page>1?button('上一页','banPage',a.page-1,'btn'):'')+'<small>'+a.page+' / '+Math.max(1,Math.ceil(a.total/30))+'</small>'+(a.page*30<a.total?button('下一页','banPage',a.page+1,'btn'):'')+button('关闭','close','','btn'))
}
function historyPanel(){
 let a=policyState;if(!a)return;
 show('风控等级切换记录','<div class="note">仅展示最近 12 条，保留 90 天。控制服务重启或封禁状态无法持续核验时，自动恢复高档。</div>'+a.history.map(x=>'<div class="ban"><div class="split"><b>'+esc(opNames[x.result])+'</b>'+badge('目标 · '+modeName[x.target]+'档',x.target==='high'?'info':'warn')+'</div><small>'+time(x.ts)+' · '+(x.actor?'超管 ID '+Number(x.actor):'系统')+'</small></div>').join(''))
}
function modePanel(target){
 let a=policyState;if(changing||!a||a.mode===target||!modeName[target]||(!a.feed.ready&&target==='medium'))return;
 let toMed=target==='medium',warning=toMed?'切换后，白名单之外未被封禁的 IP 也能访问酷玩星 Open 后台接口。已封禁地址仍由防火墙拦截。':'切换后，白名单外的设备立即无法发起新的后台接口请求，包括已登录的设备。请先确认当前网络在白名单内。';
 show('切换到'+modeName[target]+'档','<div class="note caution">'+warning+'</div><p class="read">只调整酷玩星 Open 访问来源。原有账号权限、动态码和 RC 审核隔离不变。切换记录会保留超管 ID 与时间。</p><label class="field">当前超管的 6 位动态码<input id="modeOTP" type="password" autocomplete="off" inputmode="numeric" maxlength="6" class="otp"></label><label class="choice challenge"><input type="checkbox" id="modeAck">我已了解上述影响并确认切换</label><p id="modeError" role="alert"></p>',button('取消','close','','btn')+'<button class="btn '+(toMed?'danger':'primary')+'" id="commitMode">确认切换</button>');
 $('commitMode').onclick=()=>commitMode(target,a.rev);$('modeOTP').focus()
}
async function commitMode(target,rev){
 if(changing)return;
 const field=$('modeOTP'),err=$('modeError'),b=$('commitMode');if(!field||!b)return;
 if(!/^[0-9]{6}$/.test(field.value)||!$('modeAck').checked){err.textContent='请填写 6 位动态码并勾选确认。';return}
 const headers={'X-KWX-Observe':'1','X-KWX-OTP':field.value,'Content-Type':'application/json'};
 field.value='';changing=true;b.disabled=true;err.textContent='正在验证…';
 try{
  let r=await fetch(location.pathname,{method:'POST',headers,cache:'no-store',credentials:'same-origin',redirect:'error',body:JSON.stringify({op:'level',target,rev})});
  if([401,403].includes(r.status)){clearView('超管权限已失效，请重新登录。');return}
  let o=await r.json();
  if(!r.ok||!o.ok){err.textContent=modeMessages[o.error]||'请刷新核对当前等级。';return}
  $('drawer').close();$('error').textContent='';
 }catch(e){err.textContent='未收到确认，请先核对当前等级，不要重复提交。'}
 finally{changing=false;b.disabled=false;await readPolicy()}
}
document.querySelectorAll('[data-mode]').forEach(b=>b.onclick=()=>modePanel(b.dataset.mode));
$('showBans').onclick=async()=>{if(await readPolicy())denyList()};
$('modeHistory').onclick=async()=>{if(await readPolicy())historyPanel()};
document.addEventListener('click',async e=>{let b=e.target.closest('[data-do="banPage"]');if(b&&await readPolicy(+b.dataset.v))denyList()});
$('drawer').addEventListener('close',()=>{if(!$('drawer').open)$('drawer').replaceChildren()});
$('refresh').addEventListener('click',()=>readPolicy());
document.addEventListener('visibilitychange',()=>{if(document.hidden){++policySeq;policyReset('返回后重新验证。')}else readPolicy()});
setInterval(()=>{if(!document.hidden&&!changing&&!$('drawer').open)readPolicy()},60000);
policyReset('正在读取访问策略…');readPolicy();

</script></body></html>

<!--
ISC License

Copyright (c) for portions of Lucide are held by Cole Bemis 2013-2022 as part of Feather (MIT). All other copyright (c) for Lucide are held by Lucide Contributors 2022.

Permission to use, copy, modify, and/or distribute this software for any
purpose with or without fee is hereby granted, provided that the above
copyright notice and this permission notice appear in all copies.

THE SOFTWARE IS PROVIDED "AS IS" AND THE AUTHOR DISCLAIMS ALL WARRANTIES
WITH REGARD TO THIS SOFTWARE INCLUDING ALL IMPLIED WARRANTIES OF
MERCHANTABILITY AND FITNESS. IN NO EVENT SHALL THE AUTHOR BE LIABLE FOR
ANY SPECIAL, DIRECT, INDIRECT, OR CONSEQUENTIAL DAMAGES OR ANY DAMAGES
WHATSOEVER RESULTING FROM LOSS OF USE, DATA OR PROFITS, WHETHER IN AN
ACTION OF CONTRACT, NEGLIGENCE OR OTHER TORTIOUS ACTION, ARISING OUT OF
OR IN CONNECTION WITH THE USE OR PERFORMANCE OF THIS SOFTWARE.

-->