<?php
// 兼容原 CLI：默认只读预览；--apply 仅供人工分批维护使用，正常网页后台按场地即时同步，无需计划任务。
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__).'/Database.php';
require_once dirname(__DIR__).'/lib/kwx_gift_net_settlement.php';
date_default_timezone_set('Asia/Shanghai');
$apply=false; $venueId=0; $limit=200;
foreach (array_slice($argv,1) as $arg) {
    if ($arg==='--apply') $apply=true;
    elseif (preg_match('/\A--venue=([1-9][0-9]{0,9})\z/',$arg,$m)) $venueId=(int)$m[1];
    elseif (preg_match('/\A--limit=([1-9][0-9]{0,3})\z/',$arg,$m) && (int)$m[1]<=1000) $limit=(int)$m[1];
    else { fwrite(STDERR,"仅支持 --apply --venue=ID --limit=1~1000\n"); exit(2); }
}
function kwxGiftReport(array $r): void {
    $r=['time'=>date('Y-m-d H:i:s')]+$r;
    echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE).PHP_EOL;
}
$db=null; $conn=null; $locked=false; $active=false; $failed=0; $settled=0;
try {
    $db=new Database();
    $conn=$db->getConnection();
    if (!$conn->set_charset('utf8mb4')) throw new RuntimeException('数据库字符集异常');
    if ($apply) {
        $lock=kwxGiftNetRows($db,"SELECT GET_LOCK('kwx_gift_net_settlement',0) AS acquired");
        if ((int)($lock[0]['acquired']??0)!==1) { kwxGiftReport(['status'=>'busy']); exit(0); }
        $locked=true;
        kwxGiftNetAssertSchema($db);
    }
    $cutover=kwxGiftCutover($db);
    $sql="SELECT g.id,g.reservation_id,g.uid,g.payment_amount,g.send_time
      FROM gift_orders g WHERE g.id>? AND g.status='已完成' AND g.pays_type='金币'
       AND g.note IN ('gift','venue_gift')
       AND NOT EXISTS (SELECT 1 FROM kwx_8899_fee_exempt_ledger e WHERE e.venue_id=g.reservation_id
           AND e.source_type='gift_net_income' AND e.source_id=g.id)";
    $args=[$cutover];
    if ($venueId>0) { $sql.=' AND g.reservation_id=?'; $args[]=$venueId; }
    $sql.=' ORDER BY g.id ASC LIMIT '.$limit;
    $pending=kwxGiftNetRows($db,$sql,$args);
    foreach ($pending as $o) {
        $id=(int)$o['id']; $vid=(int)$o['reservation_id'];
        try {
            if (!$apply) {
                $gold=kwxGiftNetGold($o['payment_amount']);
                kwxGiftReport(['status'=>'preview','order_id'=>$id,'venue_id'=>$vid,'coins'=>$gold,
                    'expected_net_yuan'=>kwxGiftNetMoney(kwxGiftNetForGold($gold))]);
                continue;
            }
            if (!$conn->begin_transaction()) throw new RuntimeException('事务启动失败');
            $active=true;
            $res=kwxGiftSettleOne($db,$cutover,$id,$vid);
            if (!$conn->commit()) throw new RuntimeException('事务提交失败');
            $active=false;
            if ($res['status']==='settled') $settled++;
            kwxGiftReport($res);
        } catch (Throwable $e) {
            if ($active) {
                if (!$conn->rollback()) throw new RuntimeException('事务回滚失败，立即停止任务');
                $active=false;
            }
            $failed++;
            kwxGiftReport(['status'=>'error','order_id'=>$id,'venue_id'=>$vid,'msg'=>$e->getMessage()]);
        }
    }
    kwxGiftReport(['status'=>'complete','mode'=>$apply?'apply':'preview','cutover_order_id'=>$cutover,
        'scanned'=>count($pending),'settled'=>$settled,'failed'=>$failed]);
} catch (Throwable $e) {
    if ($active && $conn) $conn->rollback();
    $failed++;
    kwxGiftReport(['status'=>'fatal','msg'=>$e->getMessage()]);
} finally {
    if ($locked && $db) {
        try { $db->query("SELECT RELEASE_LOCK('kwx_gift_net_settlement')"); } catch (Throwable $ignored) {}
    }
    if ($db) $db->close();
}
exit($failed>0 ? 1 : 0);
