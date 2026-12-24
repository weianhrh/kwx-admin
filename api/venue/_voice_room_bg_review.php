<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/_common.php';
require_once __DIR__ . '/../lib/mcn_scope.php';

const KWX_VOICE_BG_ORIGIN = 'https://open.kwxapp.cn';
const KWX_VOICE_BG_LIMIT = 5 * 1024 * 1024;
const KWX_VOICE_BG_MIME_TYPES = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];

function kwx_voice_bg_user(Database $db, string $sessionToken): ?array
{
    if (defined('KWX_JOINT_REVIEW')) return KWX_REVIEW_ACTOR;
    if ($sessionToken === '') {
        return null;
    }

    $sql = 'SELECT * FROM admin_users WHERE session_token = ?';
    if (auth_has_column($db, 'admin_users', 'session_expires')) {
        $sql .= ' AND session_expires > NOW()';
    }
    $rows = $db->query($sql . ' LIMIT 2', [$sessionToken]);
    if ($rows === false) {
        throw new RuntimeException('读取语音房背景图操作账号失败');
    }
    if (count($rows) !== 1) {
        return null;
    }

    $user = $rows[0];
    $role = (int)($user['role_id'] ?? 0);
    if (!in_array($role, (defined('KWX_JOINT_REVIEW') ? [6] : [1, 2, 3, 4]), true)) {
        return $user;
    }

    $organization = kwx_mcn_find_organization($db, (int)$user['id']);
    if ($organization) {
        if ((int)$organization['status'] !== 1) {
            return null;
        }
        $user['account_type'] = 'mcn';
        $user['mcn_id'] = (int)$organization['id'];
    }
    return $user;
}

function kwx_voice_bg_is_mcn(array $user): bool
{
    return strtolower(trim((string)($user['account_type'] ?? ''))) === 'mcn'
        || (int)($user['mcn_id'] ?? 0) > 0;
}

function kwx_voice_bg_can_direct(array $user): bool
{
    return in_array((int)($user['role_id'] ?? 0), (defined('KWX_JOINT_REVIEW') ? [6] : [1, 2]), true)
        && !kwx_voice_bg_is_mcn($user);
}

function kwx_voice_bg_current_user(Database $db): array
{
    $token = $_COOKIE[AUTH_COOKIE] ?? '';
    $user = is_string($token) ? kwx_voice_bg_user($db, $token) : null;
    if (!$user) {
        throw new DomainException('未登录或会话已过期', 1001);
    }
    if (!in_array((int)($user['role_id'] ?? 0), (defined('KWX_JOINT_REVIEW') ? [6] : [1, 2, 3, 4]), true)) {
        throw new DomainException('当前账号无权访问语音房背景图', 1002);
    }
    return $user;
}

function kwx_voice_bg_venue_id(array $input): int
{
    $value = $input['venue_id'] ?? $input['id'] ?? null;
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        throw new DomainException('缺少有效的场地 ID', 1003);
    }
    return $id;
}

function kwx_voice_bg_require_venue(Database $db, array $user, int $venueId): array
{
    if (kwx_voice_bg_is_mcn($user)) {
        // MCN 以机构绑定关系为准，不能用旧 venue_id 回退。
        $venues = kwx_mcn_bound_venues($db, (int)$user['id']);
        $allowed = in_array($venueId, array_map('intval', array_column($venues, 'id')), true);
    } else {
        $allowed = venue_scope_can_access($db, $user, $venueId);
    }
    if (!$allowed) {
        throw new DomainException('当前账号无权操作该场地', 1002);
    }
    return kwx_voice_bg_read_venue($db, $venueId);
}

function kwx_voice_bg_read_venue(Database $db, int $venueId): array
{
    $rows = $db->query('SELECT id, voice_room_bg_url, is_banned FROM venues WHERE id = ? LIMIT 1', [$venueId]);
    if ($rows === false) {
        throw new RuntimeException('读取场地语音房背景图失败');
    }
    if (!$rows) {
        throw new DomainException('场地不存在', 1004);
    }
    return $rows[0];
}

function kwx_voice_bg_require_editable(array $venue): void
{
    if ((int)$venue['is_banned'] === 1) {
        throw new DomainException('该场地已被封禁，无法修改', 1005);
    }
}

function kwx_voice_bg_json(string $method, callable $operation): void
{
    auth_json_headers();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        http_response_code(405);
        header('Allow: ' . $method);
        auth_out(1000, '请求方法无效');
    }

    try {
        if ($method === 'POST') {
            kwx_voice_bg_require_same_origin();
        }
        $db = new Database();
        try {
            [$message, $data] = $operation($db, kwx_voice_bg_current_user($db));
        } finally {
            $db->close();
        }
        auth_out(0, $message, $data);
    } catch (DomainException $e) {
        auth_out($e->getCode(), $e->getMessage());
    } catch (Throwable $e) {
        error_log('[kwx-voice-room-bg] ' . $e->getMessage());
        auth_out(1500, '处理语音房背景图失败，请稍后重试');
    }
}

function kwx_voice_bg_require_same_origin(): void
{
    $site = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    $origin = strtolower((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
    $requestOrigin = $scheme . '://' . strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $allowed = [$requestOrigin, KWX_VOICE_BG_ORIGIN, 'https://audit-kwx.rcwulian.cn'];
    if (($site !== '' && $site !== 'same-origin') || ($origin !== '' && !in_array($origin, $allowed, true))) {
        throw new DomainException('请求来源无效', 1002);
    }
}

function kwx_voice_bg_valid_upload($file): array
{
    if (!is_array($file) || !isset($file['tmp_name'], $file['error'])
        || !is_string($file['tmp_name']) || (int)$file['error'] !== UPLOAD_ERR_OK
        || !is_uploaded_file($file['tmp_name'])) {
        throw new DomainException('请选择上传成功的图片文件', 1005);
    }

    $temporaryPath = $file['tmp_name'];
    $size = filesize($temporaryPath);
    if (!$size || $size > KWX_VOICE_BG_LIMIT) {
        throw new DomainException('图片大小不能超过 5 MB', 1005);
    }
    $detected = (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
    $image = @getimagesize($temporaryPath);
    if (!isset(KWX_VOICE_BG_MIME_TYPES[$detected]) || !$image || $image['mime'] !== $detected) {
        throw new DomainException('仅支持 JPG、PNG、WEBP 格式图片', 1005);
    }
    if ($image[0] <= 0 || $image[1] <= 0 || $image[0] > 8192
        || $image[1] > 8192 || $image[0] * $image[1] > 40000000) {
        throw new DomainException('图片尺寸过大，请缩小后再上传', 1005);
    }
    return [$temporaryPath, KWX_VOICE_BG_MIME_TYPES[$detected], $detected];
}

function kwx_voice_bg_pending_path(string $reviewId): string
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $reviewId)) {
        throw new DomainException('审核记录 ID 无效', 1003);
    }
    $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'kwx-voice-room-bg-' . substr(hash('sha256', __DIR__), 0, 20);
    return $directory . DIRECTORY_SEPARATOR . $reviewId . '.upload';
}

function kwx_voice_bg_pending_url(int $venueId, string $reviewId): string
{
    return '/api/venue/voiceRoomBgPendingImage.php?venue_id=' . $venueId . '&review_id=' . $reviewId;
}

function kwx_voice_bg_public_filename(int $venueId, string $reviewId, string $extension): string
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $reviewId)
        || !in_array($extension, KWX_VOICE_BG_MIME_TYPES, true)) {
        throw new RuntimeException('语音房背景图文件名无效');
    }
    return 'voice_bg_' . $venueId . '_' . $reviewId . '.' . $extension;
}

function kwx_voice_bg_public_path(string $filename): string
{
    return __DIR__ . '/voice_room_bg/' . $filename;
}

function kwx_voice_bg_public_url(string $filename): string
{
    return KWX_VOICE_BG_ORIGIN . '/api/venue/voice_room_bg/' . $filename;
}

function kwx_voice_bg_make_directory(string $directory, int $mode): void
{
    if (!is_dir($directory) && !@mkdir($directory, $mode, true) && !is_dir($directory)) {
        throw new RuntimeException('无法建立语音房背景图目录');
    }
}

function kwx_voice_bg_with_venue_lock(Database $db, int $venueId, callable $operation)
{
    $key = 'kwx_voice_room_bg:' . $venueId;
    $rows = $db->query('SELECT GET_LOCK(?, 5) AS acquired', [$key]);
    if ((int)($rows[0]['acquired'] ?? 0) !== 1) {
        throw new DomainException('该场地的背景图正在处理，请稍后重试', 1024);
    }
    try {
        return $operation();
    } finally {
        $db->query('SELECT RELEASE_LOCK(?)', [$key]);
    }
}

final class KwXVoiceRoomBgReviewStore
{
    public const TTL = 604800;
    private const DB = 6;
    private const POOL = 'kwx_venue_voice_bg_review_pool';
    private $redis;

    public function __construct()
    {
        require_once __DIR__ . '/../RedisHelper.php';
        $helper = new RedisHelper();
        $helper->connect('127.0.0.1', 6379, 2);
        $this->redis = $helper->getNative();
        if (!$this->redis->select(self::DB)) {
            throw new RuntimeException('不能选择语音房背景图审核使用的 Redis DB');
        }
    }

    private function reviewKey(int $venueId): string
    {
        return 'kwx_venue_voice_bg_review:' . $venueId;
    }

    private function cooldownKey(int $venueId): string
    {
        return 'kwx_venue_voice_bg_cooldown:' . $venueId;
    }

    public function getReview(int $venueId): ?array
    {
        $raw = $this->redis->get($this->reviewKey($venueId));
        return is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
    }

    public function getCooldown(int $venueId): array
    {
        $remaining = max(0, $this->redis->ttl($this->cooldownKey($venueId)));
        $until = $remaining > 0 ? time() + $remaining : 0;
        return [
            'locked' => $remaining > 0,
            'ttl' => $remaining,
            'until_ts' => $until,
            'until_iso' => $until ? date('Y-m-d H:i:s', $until) : '',
        ];
    }

    public function submit(array $review): void
    {
        $venueId = (int)$review['venue_id'];
        $json = json_encode($review, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->redis->multi();
        $this->redis->setex($this->reviewKey($venueId), self::TTL, $json);
        $this->redis->setex($this->cooldownKey($venueId), self::TTL, '1');
        $this->redis->sAdd(self::POOL, $venueId . ':' . $review['review_id']);
        $this->checkWriteResults($this->redis->exec(), 3);
    }

    public function finish(array $review): void
    {
        $venueId = (int)$review['venue_id'];
        $json = json_encode($review, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->redis->multi();
        $this->redis->setex($this->reviewKey($venueId), self::TTL, $json);
        $this->redis->sRem(self::POOL, $venueId . ':' . $review['review_id']);
        $this->checkWriteResults($this->redis->exec(), 2);
    }

    private function checkWriteResults($results, int $expected): void
    {
        if (!is_array($results) || count($results) !== $expected || in_array(false, $results, true)) {
            throw new RuntimeException('写入语音房背景图审核记录失败');
        }
    }

    public function listPending(): array
    {
        $members = $this->redis->sMembers(self::POOL);
        if (!is_array($members)) {
            throw new RuntimeException('读取语音房背景图审核队列失败');
        }
        $pending = [];
        foreach ($members as $member) {
            if (!preg_match('/^([1-9][0-9]*):([a-f0-9]{32})$/D', $member, $match)) {
                continue;
            }
            $review = $this->getReview((int)$match[1]);
            if (($review['review_id'] ?? '') === $match[2] && ($review['status'] ?? '') === 'pending') {
                $pending[] = $review;
            } else {
                $this->redis->sRem(self::POOL, $member);
                kwx_voice_bg_delete_pending($match[2]);
            }
        }
        return $pending;
    }
}

function kwx_voice_bg_delete_pending(string $reviewId): void
{
    $path = kwx_voice_bg_pending_path($reviewId);
    if (is_file($path)) {
        @unlink($path);
    }
}
