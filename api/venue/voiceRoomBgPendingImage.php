<?php
declare(strict_types=1);

require_once __DIR__ . '/_voice_room_bg_review.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

try {
    $db = new Database();
    try {
        $user = kwx_voice_bg_current_user($db);
        $venueId = kwx_voice_bg_venue_id($_GET);
        kwx_voice_bg_require_venue($db, $user, $venueId);
    } finally {
        $db->close();
    }
    $reviewId = $_GET['review_id'] ?? '';
    $review = (new KwXVoiceRoomBgReviewStore())->getReview($venueId);
    if (!is_string($reviewId) || ($review['review_id'] ?? '') !== $reviewId
        || ($review['status'] ?? '') !== 'pending' || !isset(KWX_VOICE_BG_MIME_TYPES[$review['mime']])) {
        throw new DomainException('图片已处理或不存在');
    }

    $path = kwx_voice_bg_pending_path($reviewId);
    $image = @fopen($path, 'rb');
    if (!$image) {
        throw new DomainException('图片已处理或不存在');
    }
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . $review['mime']);
    if ($method === 'GET') {
        fpassthru($image);
    }
    fclose($image);
} catch (DomainException $e) {
    http_response_code(404);
} catch (Throwable $e) {
    error_log('[kwx-voice-room-bg-preview] ' . $e->getMessage());
    http_response_code(500);
}
