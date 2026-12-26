<?php
declare(strict_types=1);

/**
 * Shared administrative sign-in failure policy. Both login routes use the
 * existing Redis DB 3 connection and retain the existing per-IP protection.
 */
final class KwxLoginLock
{
    private const MAX_FAILURES = 3;
    private const LOCK_SECONDS = 300;
    private const IP_MAX_FAILURES = 10;
    private const IP_LOCK_SECONDS = 600;

    private $helper;
    private $ip;
    private $names = [];

    public function __construct($helper, string $username, string $ip)
    {
        $this->helper = $helper;
        $this->ip = $ip;
        $this->useIdentity($username);
    }

    /**
     * Before lookup use the submitted name; after lookup use the stored
     * canonical account name for all updates, so alternate spellings
     * cannot accumulate separate failure streaks.
     */
    public function useIdentity(string $username): void
    {
        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower(trim($username), 'UTF-8')
            : strtolower(trim($username));
        $this->names = [];
        foreach ([$username, $normalized] as $name) {
            if (!in_array($name, $this->names, true)) {
                $this->names[] = $name;
            }
        }
    }

    public function check(): void
    {
        $this->run('check');
    }

    /** Records a rejected credential attempt and immediately enforces a lock. */
    public function failure(): int
    {
        return $this->run('failure');
    }

    /** Run only after all password and applicable MFA checks have succeeded. */
    public function verified(): void
    {
        $this->run('verified');
    }

    private function run(string $operation): int
    {
        $keys = [
            'kwx:login:blacklist:ip:' . $this->ip,
            'kwx:login:fail:ip_only:' . $this->ip,
        ];
        foreach ($this->names as $name) {
            $keys[] = 'kwx:login:fail:user:' . $name;
            $keys[] = 'kwx:login:fail:ip:' . $name . ':' . $this->ip;
        }
        $keys = array_values(array_unique($keys));
        $script = <<<'LUA'
local operation = ARGV[1]
local limit = tonumber(ARGV[2])
local duration = tonumber(ARGV[3])
local ipLimit = tonumber(ARGV[4])
local ipDuration = tonumber(ARGV[5])

local function count(key)
    local raw = redis.call('GET', key)
    if not raw then return 0 end
    local n = tonumber(raw)
    if not n or n < 0 or n ~= math.floor(n) then
        error('invalid login failure counter')
    end
    return n
end

local function lockStatus()
    if redis.call('EXISTS', KEYS[1]) == 1 then
        return {2, 0, 0}
    end
    local wait = 0
    for i = 3, #KEYS do
        if count(KEYS[i]) >= limit then
            local ttl = redis.call('TTL', KEYS[i])
            if ttl == -1 then
                redis.call('EXPIRE', KEYS[i], duration)
                ttl = duration
            end
            wait = math.max(wait, math.max(ttl, 1))
        end
    end
    if wait > 0 then return {1, wait, 0} end
    return nil
end

local denied = lockStatus()
if denied then return denied end

if operation == 'check' then return {0, 0, limit} end

if operation == 'verified' then
    -- Do not reset the independent per-IP abuse counter on account success.
    for i = 3, #KEYS do redis.call('DEL', KEYS[i]) end
    return {0, 0, limit}
end

if operation ~= 'failure' then error('unknown login failure operation') end

-- Validate all values before writing; redis Lua scripts do not roll back.
count(KEYS[2])
local highest = 0
for i = 3, #KEYS do
    local n = redis.call('INCR', KEYS[i])
    redis.call('EXPIRE', KEYS[i], duration)
    highest = math.max(highest, n)
end
local ipCount = redis.call('INCR', KEYS[2])
redis.call('EXPIRE', KEYS[2], duration)
if ipCount >= ipLimit then
    redis.call('SETEX', KEYS[1], ipDuration, '1')
    return {2, 0, 0}
end
if highest >= limit then return {1, duration, 0} end
return {0, 0, math.max(0, limit - highest)}
LUA;
        try {
            if (!$this->helper) {
                throw new RuntimeException('login guard unavailable');
            }
            $redis = $this->helper->getNative();
            $result = $redis->eval(
                $script,
                array_merge($keys, [
                    $operation,
                    (string)self::MAX_FAILURES,
                    (string)self::LOCK_SECONDS,
                    (string)self::IP_MAX_FAILURES,
                    (string)self::IP_LOCK_SECONDS,
                ]),
                count($keys)
            );
            if (!is_array($result) || count($result) !== 3 || !in_array((int)$result[0], [0, 1, 2], true)) {
                throw new RuntimeException('invalid login guard response');
            }
        } catch (Throwable $e) {
            error_log('[kwx-auth] shared login failure guard unavailable');
            http_response_code(503);
            self::deny('登录服务暂不可用，请稍后再试');
        }

        if ((int)$result[0] === 2) {
            self::deny('当前 IP 登录异常，请稍后再试');
        }
        if ((int)$result[0] === 1) {
            self::deny('登录失败次数过多，账号暂时锁定，请在 ' . max(1, (int)$result[1]) . ' 秒后重试');
        }
        return (int)$result[2];
    }

    private static function deny(string $message): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['code' => 1, 'msg' => $message, 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
