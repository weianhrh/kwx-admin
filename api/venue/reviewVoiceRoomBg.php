<?php
declare(strict_types=1);

require_once __DIR__ . '/_voice_room_bg_review.php';

kwx_voice_bg_json('POST', static function (Database $db, array $user): array {
    if (!kwx_voice_bg_can_direct($user)) {
        throw new DomainException('仅平台管理员可审核语音房背景图', 1002);
    }
    if (!preg_match('~^application/json(?:\s*;|$)~i', (string)($_SERVER['CONTENT_TYPE'] ?? ''))) {
        throw new DomainException('请使用 JSON 提交审核结果', 1003);
    }
    $input = auth_request_data();
    $venueId = kwx_voice_bg_venue_id($input);
    $reviewId = $input['review_id'] ?? '';
    $action = $input['action'] ?? '';
    $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
    if (!is_string($reviewId) || !preg_match('/^[a-f0-9]{32}$/D', $reviewId)
        || !in_array($action, ['approve', 'reject'], true)) {
        throw new DomainException('缺少有效的审核记录或审核操作', 1003);
    }
    if ($action === 'reject' && ($reason === '' || strlen($reason) > 1500)) {
        throw new DomainException('请填写有效的驳回原因', 1003);
    }

    return kwx_voice_bg_with_venue_lock($db, $venueId, static function () use (
        $db, $user, $venueId, $reviewId, $action, $reason
    ): array {
        $store = new KwXVoiceRoomBgReviewStore();
        $review = $store->getReview($venueId);
        if (($review['review_id'] ?? '') !== $reviewId) {
            throw new DomainException('审核记录已更新或过期，请刷新后再操作', 1004);
        }

        $decision = $action === 'approve' ? 'approved' : 'rejected';
        if ($review['status'] === $decision) {
            return ['该审核已处理', ['status' => $decision, 'image_url' => $review['image_url'], 'reason' => $review['reason']]];
        }
        if ($review['status'] !== 'pending') {
            throw new DomainException('该审核已处理，请刷新列表', 1004);
        }

        $venue = kwx_voice_bg_read_venue($db, $venueId);
        $filename = kwx_voice_bg_public_filename($venueId, $reviewId, $review['extension']);
        $publishedUrl = kwx_voice_bg_public_url($filename);
        if ($publishedUrl === $venue['voice_room_bg_url']) {
            // 上次已写入场地背景图，允许重试补写审核结果。
            $decision = 'approved';
        } elseif ($decision === 'approved') {
            kwx_voice_bg_require_editable($venue);
            $pendingPath = kwx_voice_bg_pending_path($reviewId);
            if (!is_file($pendingPath)) {
                throw new DomainException('找不到待审核原图，请驳回并让提交人重新上传', 1004);
            }
            $destination = kwx_voice_bg_public_path($filename);
            kwx_voice_bg_make_directory(dirname($destination), 0755);
            $stagedPath = $destination . '.upload';
            if (!@copy($pendingPath, $stagedPath) || !@chmod($stagedPath, 0644) || !@rename($stagedPath, $destination)) {
                if (is_file($stagedPath)) {
                    @unlink($stagedPath);
                }
                throw new RuntimeException('转存语音房背景图失败');
            }

            $updated = $db->query(
                'UPDATE venues SET voice_room_bg_url = ? WHERE id = ? AND COALESCE(is_banned, 0) <> 1',
                [$publishedUrl, $venueId],
                true
            );
            if ($updated === false) {
                throw new RuntimeException('更新场地语音房背景图失败');
            }
            if ($updated === 0) {
                $currentVenue = kwx_voice_bg_read_venue($db, $venueId);
                kwx_voice_bg_require_editable($currentVenue);
                if ($currentVenue['voice_room_bg_url'] !== $publishedUrl) {
                    throw new RuntimeException('未能确认场地语音房背景图已更新');
                }
            }
        }

        $review['status'] = $decision;
        $review['reason'] = $decision === 'approved' ? '' : $reason;
        $review['image_url'] = $decision === 'approved' ? $publishedUrl : '';
        $review['reviewer_uid'] = (int)($user['uid'] ?? $user['id']);
        $review['reviewed_at'] = date('Y-m-d H:i:s');
        $store->finish($review);
        kwx_voice_bg_delete_pending($reviewId);

        return [$decision === 'approved' ? '语音房背景图审核通过' : '语音房背景图已驳回', [
            'status' => $decision,
            'image_url' => $review['image_url'],
            'reason' => $review['reason'],
        ]];
    });
});
