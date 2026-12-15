<?php
declare(strict_types=1);

require_once __DIR__ . '/_voice_room_bg_review.php';

kwx_voice_bg_json('GET', static function (Database $db, array $user): array {
    $venueId = kwx_voice_bg_venue_id($_GET);
    $venue = kwx_voice_bg_require_venue($db, $user, $venueId);
    $direct = kwx_voice_bg_can_direct($user);
    $banned = (int)$venue['is_banned'] === 1;
    $data = [
        'mode' => $direct ? 'direct' : 'review',
        'current_url' => (string)($venue['voice_room_bg_url'] ?? ''),
        'review' => null,
        'can_upload' => !$banned,
        'blocked_reason' => $banned ? '该场地已被封禁，无法修改' : '',
        'cooldown' => ['locked' => false, 'ttl' => 0, 'until_ts' => 0, 'until_iso' => ''],
    ];
    if (!$direct) {
        $store = new KwXVoiceRoomBgReviewStore();
        $data['review'] = $store->getReview($venueId);
        $data['cooldown'] = $store->getCooldown($venueId);
        $data['can_upload'] = !$banned && !$data['cooldown']['locked']
            && ($data['review']['status'] ?? '') !== 'pending';
    }
    return ['获取成功', $data];
});
