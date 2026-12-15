<?php
declare(strict_types=1);

require_once __DIR__ . '/_voice_room_bg_review.php';

kwx_voice_bg_json('POST', static function (Database $db, array $user): array {
    $venueId = kwx_voice_bg_venue_id($_POST);
    $venue = kwx_voice_bg_require_venue($db, $user, $venueId);
    kwx_voice_bg_require_editable($venue);
    [$temporaryPath, $extension, $mime] = kwx_voice_bg_valid_upload($_FILES['image'] ?? null);
    $reviewId = bin2hex(random_bytes(16));

    if (kwx_voice_bg_can_direct($user)) {
        $filename = kwx_voice_bg_public_filename($venueId, $reviewId, $extension);
        $destination = kwx_voice_bg_public_path($filename);
        kwx_voice_bg_make_directory(dirname($destination), 0755);
        if (!@move_uploaded_file($temporaryPath, $destination)) {
            throw new RuntimeException('保存管理员上传的背景图失败');
        }
        if (!@chmod($destination, 0644)) {
            @unlink($destination);
            throw new RuntimeException('无法为语音房背景图设置读取权限');
        }
        return ['上传成功，保存场地后生效', ['mode' => 'direct', 'url' => kwx_voice_bg_public_url($filename)]];
    }

    return kwx_voice_bg_with_venue_lock($db, $venueId, static function () use (
        $db, $user, $venueId, $temporaryPath, $extension, $mime, $reviewId
    ): array {
        $venue = kwx_voice_bg_read_venue($db, $venueId);
        kwx_voice_bg_require_editable($venue);
        $store = new KwXVoiceRoomBgReviewStore();
        $existing = $store->getReview($venueId);
        if (($existing['status'] ?? '') === 'pending') {
            throw new DomainException('已有语音房背景图等待审核，请勿重复提交', 1023);
        }
        $cooldown = $store->getCooldown($venueId);
        if ($cooldown['locked']) {
            throw new DomainException('每个场地 7 天只能提交一次，下次可上传时间：' . $cooldown['until_iso'], 1022);
        }

        $pendingPath = kwx_voice_bg_pending_path($reviewId);
        kwx_voice_bg_make_directory(dirname($pendingPath), 0700);
        if (!@move_uploaded_file($temporaryPath, $pendingPath)) {
            throw new RuntimeException('保存待审核的语音房背景图失败');
        }

        $now = time();
        $review = [
            'review_id' => $reviewId,
            'venue_id' => $venueId,
            'review_type' => 'voice_room_background',
            'image_url' => kwx_voice_bg_pending_url($venueId, $reviewId),
            'status' => 'pending',
            'reason' => '',
            'uploaded_at' => date('Y-m-d H:i:s', $now),
            'timestamp' => $now,
            'uploader_uid' => (int)($user['uid'] ?? $user['id']),
            'current_url' => (string)($venue['voice_room_bg_url'] ?? ''),
            'mime' => $mime,
            'extension' => $extension,
        ];
        // Redis 响应异常时保留文件，避免已提交的审核记录丢失原图。
        $store->submit($review);
        return ['图片已提交，等待图文审核', [
            'mode' => 'review',
            'review' => $review,
            'cooldown' => $store->getCooldown($venueId),
        ]];
    });
});
