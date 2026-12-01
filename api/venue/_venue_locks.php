<?php
require_once '../RedisHelper.php';
// /api/venue/_venue_locks.php
class VenueLocks {
    const DB_INDEX = 6;
    const LOCK_HOURS = 12;
    const LOCK_SEC = self::LOCK_HOURS * 3600;
    private $r;

    public function __construct() {
        $this->r = new RedisHelper();
        $this->r->connect();
        $this->r->selectDb(self::DB_INDEX);
    }

    private function key($type, $venue_id) {
        // $type: 'name' | 'image'
        return "venue_{$type}_lock:{$venue_id}";
    }

    public function get($type, $venue_id) {
        $k = $this->key($type, $venue_id);
        $raw = $this->r->get($k);
        if ($raw === false || $raw === null) return null;

        $ttl = $this->r->getNative()->ttl($k);
        if ($ttl === -2) return null;

        $info = json_decode($raw, true);
        if (!is_array($info)) {
            $info = [];
        }

        // 已有锁也从原锁定时间起算，且不延长 Redis 中较短的有效期。
        $now = time();
        $set_ts = (int)($info['set_ts'] ?? 0);
        if ($set_ts > 0) {
            $remaining = $set_ts + self::LOCK_SEC - $now;
            if ($remaining <= 0) return null;
            $ttl = $ttl >= 0 ? min($ttl, $remaining) : $remaining;
        }

        $info['ttl'] = $ttl;
        if ($ttl >= 0) {
            $info['until_ts']  = $now + $ttl;
            $info['until_iso'] = date('Y-m-d H:i:s', $info['until_ts']);
        }
        return $info;
    }

    public function isLocked($type, $venue_id) {
        return $this->get($type, $venue_id) !== null;
    }

    public function set($type, $venue_id, $reason = '', $by_uid = 0) {
        $k = $this->key($type, $venue_id);
        $set_ts = time();
        $until_ts = $set_ts + self::LOCK_SEC;
        $payload = [
            'venue_id'   => (int)$venue_id,
            'type'       => $type,
            'set_ts'     => $set_ts,
            'until_ts'   => $until_ts,
            'until_iso'  => date('Y-m-d H:i:s', $until_ts),
            'reason'     => $reason,
            'by_uid'     => (int)$by_uid,
        ];
        $this->r->save($k, json_encode($payload, JSON_UNESCAPED_UNICODE), self::LOCK_SEC);
        return $payload;
    }

    public function clear($type, $venue_id) {
        $this->r->getNative()->del($this->key($type, $venue_id));
    }
}
