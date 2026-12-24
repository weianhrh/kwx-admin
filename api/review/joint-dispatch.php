<?php
declare(strict_types=1);
if (($_SERVER['IR_KWX_REVIEW'] ?? '')!=='1') {http_response_code(403);exit;}
require __DIR__.'/joint-auth.php';
$jrPath=$_SERVER['DOCUMENT_URI'] ?? '';
$jrKey=($_SERVER['REQUEST_METHOD'] ?? '').':'.$jrPath;
if (!preg_match('~^(?:GET:/api/(?:index/adminbackstage|pop/fetch_vuln|venue/getPendingImages|operat/ReporthandV2|pop/get_today_vendor_counters|pop/get_today_counters|checkin/next_prompt_redis|pop/get_highrate_venues|venue/get_audit_list|operat/get_current_user|venue/getPendingVehicleNameAudits|pop/get_device_violation_review_list|gl/get_sb|operat/ban_record|operat/checkin_report|operat/ReporthandRecord|venue/voiceRoomBgPendingImage|review/sso)\.php|POST:/api/(?:pop/clear_device_violation|checkin/click_redis|operat/ReporthandV2|pop/handle_device_ban|venue/deletePendingImage|venue/rejectImage|venue/reviewImage|venue/reviewVehicleNameAudit|venue/reviewVoiceRoomBg|venue/review_venue_description|venue/review_venue_name|pop/append_device_ban|pop/clear_device_violation_review_ignore)\.php)$~D',$jrKey)) jr_deny();
if ($jrPath==='/api/review/sso.php') {require __DIR__.'/sso.php';exit;}
jr_session(__DIR__,$jrSource);
if ($jrPath==='/api/index/adminbackstage.php') {
    $jrConn=require __DIR__.'/joint-db.php';
    $jrRow=$jrConn->query("
        SELECT
            (
                SELECT COUNT(*)
                FROM Reports
                WHERE status IN ('未处理', '处理中')
            ) +
            (
                SELECT COUNT(*)
                FROM voice_reports
                WHERE status IN ('未处理', '处理中')
            ) AS report_count
    ")->fetch_assoc();
    header('Content-Type: application/json');
    echo json_encode(['code'=>0,'data'=>['reportCount'=>(int)$jrRow['report_count']]]);
    exit;
}
$jrFile=dirname(__DIR__,2).$jrPath;
if (!is_file($jrFile) || realpath($jrFile)!==$jrFile) jr_deny();
chdir(dirname($jrFile));
require $jrFile;
