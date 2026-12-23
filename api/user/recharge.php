<?php
require_once __DIR__.'/../lib/kwx_guard.php';
if(($_SERVER['REQUEST_METHOD']??'')==='POST') kwxGuardStep($_COOKIE['session_token']??'');

require_once '../Database.php';

// 创建数据库连接
$database = new Database();
header('Content-Type: application/json; charset=utf-8');
function irWalletDeny() {
    http_response_code(403);
    echo json_encode(['success'=>false,'code'=>403,'message'=>'Administrator authorization required']);
    exit;
}
$irToken = $_COOKIE['session_token'] ?? null;
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($irToken) ||
    trim($irToken) === '' || strlen($irToken)>255 ||
    (isset($_SERVER['HTTP_ORIGIN']) && strtolower($_SERVER['HTTP_ORIGIN']) !== 'https://open.kwxapp.cn') ||
    (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE']==='cross-site')) {
    irWalletDeny();
}
$irRows = $database->query('SELECT id, role_id FROM admin_users WHERE BINARY session_token = BINARY ? LIMIT 2', [$irToken]);
if (!is_array($irRows) || count($irRows)!==1 || !in_array((int)$irRows[0]['role_id'], [1,2], true)) irWalletDeny();
if (!is_string($_POST['uid'] ?? null) || !preg_match('/^[1-9][0-9]{0,9}$/D', $_POST['uid']) ||
    !is_string($_POST['amount'] ?? null) || !preg_match('/^[+-]?(?:[0-9]{1,10}(?:\.[0-9]{1,2})?|\.[0-9]{1,2})$/D', $_POST['amount']) ||
    (float)$_POST['amount'] == 0.0) {
    http_response_code(400);
    echo json_encode(['success'=>false,'code'=>400,'message'=>'Invalid adjustment']);
    exit;
}
error_log(sprintf('[wallet-adjust-request] admin=%d uid=%s amount=%s peer=%s', (int)$irRows[0]['id'], $_POST['uid'], $_POST['amount'], $_SERVER['REMOTE_ADDR'] ?? ''));


// 获取请求的用户ID和充值金额
$uid = $_POST['uid'] ?? null;
$amount = $_POST['amount'] ?? null;

header('Content-Type: application/json'); // 确保返回 JSON 格式

if ($uid && is_numeric($amount)) { // 确保金额是有效数字
    // 更新用户钱包
   
   
    
    $userSql = "SELECT wallet FROM users WHERE uid = ?";
    $user = $database->query($userSql, [$uid]);
    $wallet = $user[0]['wallet'];
    
    $sql = "UPDATE users SET wallet = wallet + ? WHERE uid = ?";
    $params = [$amount, $uid];
    $result = $database->query($sql, $params, true);
    $newWallet = $amount+$wallet;
    
     // 记录余额变动
    $balanceChangeSql = "INSERT INTO balance_changes (user_id, change_amount, balance_before, balance_after, change_type, description, payment_channel) VALUES (?, ?, ?, ?, '充值', '官方代充', '官方01')";
    $balanceChangeParams = [$uid, $amount, $wallet, $newWallet];
    $database->query($balanceChangeSql, $balanceChangeParams, true);
    
  
    if ($result !== false) {
        echo json_encode([
            'code' => 0,             // 表示成功
            'success' => true,
            'message' => '充值成功'
        ]);
    } else {
        echo json_encode([
            'code' => 1,             // 非 0 表示失败
            'success' => false,
            'message' => '充值失败'
        ]);
    }
} else {
    echo json_encode([
        'code' => 1,
        'success' => false,
        'message' => '无效的用户ID或金额'
    ]);
}

$database->close();
