<?php
declare(strict_types=1);

// Run with php -n so the native Swoole class can be replaced with protocol-level doubles.
// Covers the Resend-first / SMTP-fallback ordering in App\Support\Mailer::send().
namespace Swoole {
    class Coroutine {
        public static function getCid(): int { return 1; }
        public static function sleep(float $seconds): void {}
    }
}
namespace Swoole\Coroutine {
    /** Scripted SMTP server double: answers the full dialogue successfully, or fails at AUTH when $rejectAuth is set. */
    class Socket {
        public static int $connects = 0;
        public static array $sent = [];
        public static bool $rejectAuth = false;
        public array $events = [];
        public int $errCode = 0;
        public string $errMsg = '';
        private bool $configured = false;
        private array $responses = [];
        public function __construct(...$args) { self::$connects++; }
        public function setProtocol(array $settings): bool {
            $this->events[] = ['tls', $settings];
            $this->configured = ($settings['open_ssl'] ?? false) === true;
            return true;
        }
        public function connect(string $host, int $port, float $timeout): bool {
            if ($port === 465 && ! $this->configured) throw new \RuntimeException('Implicit TLS must be configured before connect');
            $this->events[] = ['connect', $port];
            $this->responses = self::$rejectAuth
                ? ["220 test SMTP ready\r\n", "250-test ok\r\n250 AUTH LOGIN\r\n", "334 VXNlcm5hbWU6\r\n", "334 UGFzc3dvcmQ6\r\n", "535 auth failed\r\n"]
                : ["220 test SMTP ready\r\n", "250-test ok\r\n250 AUTH LOGIN\r\n", "334 VXNlcm5hbWU6\r\n", "334 UGFzc3dvcmQ6\r\n", "235 auth ok\r\n", "250 ok\r\n", "250 ok\r\n", "354 go\r\n", "250 queued\r\n"];
            return true;
        }
        public function send(string $data) { self::$sent[] = $data; return strlen($data); }
        public function recv(int $length, float $timeout) { return array_shift($this->responses) ?? ''; }
        public function sslHandshake(): bool { $this->events[] = ['handshake']; return true; }
        public function close(): void { $this->events[] = ['close']; }
    }
}
namespace {
    define('AF_INET', 2); define('SOCK_STREAM', 1); define('IPPROTO_IP', 0);
    require __DIR__ . '/../src/Support/Mailer.php';

    use App\Support\Mailer;

    $failures = [];
    $check = static function (bool $cond, string $msg) use (&$failures): void { if (! $cond) $failures[] = $msg; };
    $mailFrom = static function (): string {
        foreach (\Swoole\Coroutine\Socket::$sent as $c) if (str_starts_with($c, 'MAIL FROM:')) return substr($c, 0, -2);
        return '';
    };

    $env = static function (array $vars): void {
        foreach (['MAIL_ENABLED', 'MAIL_RESEND_API_KEY', 'MAIL_RESEND_FROM', 'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME', 'MAIL_ACCOUNTS', 'MAIL_USERNAME', 'MAIL_PASSWORD'] as $k) putenv($k);
        foreach ($vars as $k => $v) putenv($k . '=' . $v);
        \Swoole\Coroutine\Socket::$connects = 0; \Swoole\Coroutine\Socket::$sent = []; \Swoole\Coroutine\Socket::$rejectAuth = false;
        Mailer::$resendHttp = null;
    };
    $smtpOnly = ['MAIL_ENABLED' => 'true', 'MAIL_FROM_ADDRESS' => 'smtp-sender@example.test', 'MAIL_FROM_NAME' => '观澜',
        'MAIL_USERNAME' => 'smtp-user@example.test', 'MAIL_PASSWORD' => 'smtp-pass'];
    $both = $smtpOnly + ['MAIL_RESEND_API_KEY' => 're_test', 'MAIL_RESEND_FROM' => 'noreply@guanlan.example.test'];

    // 1. Resend 成功 → 不碰 SMTP
    $env($both);
    $calls = [];
    Mailer::$resendHttp = static function (string $url, string $key, string $body) use (&$calls): array {
        $calls[] = [$url, $key, json_decode($body, true)];
        return ['status' => 200, 'body' => '{"id":"email_1"}'];
    };
    $ok = Mailer::send('user@example.test', '观澜注册验证码', '<p>123456</p>');
    $check($ok === true, 'resend-ok: send must succeed');
    $check(\Swoole\Coroutine\Socket::$connects === 0, 'resend-ok: SMTP must not be touched');
    $check(count($calls) === 1 && $calls[0][0] === 'https://api.resend.com/emails' && $calls[0][1] === 're_test', 'resend-ok: wrong endpoint or key');
    $check(($calls[0][2]['from'] ?? '') === '=?UTF-8?B?' . base64_encode('观澜') . '?= <noreply@guanlan.example.test>', 'resend-ok: from must be display name + MAIL_RESEND_FROM, got ' . ($calls[0][2]['from'] ?? ''));
    $check(($calls[0][2]['to'] ?? null) === ['user@example.test'] && ($calls[0][2]['subject'] ?? '') === '观澜注册验证码' && ($calls[0][2]['html'] ?? '') === '<p>123456</p>', 'resend-ok: to/subject/html mismatch');
    echo 'PASS resend-ok (SMTP untouched)' . PHP_EOL;

    // 2. Resend 返回错误 → 回退 SMTP，且 SMTP 用自己的发件地址
    $env($both);
    Mailer::$resendHttp = static fn (): array => ['status' => 500, 'body' => '{"message":"internal"}'];
    $ok = Mailer::send('user@example.test', 'Test', '<p>x</p>');
    $check($ok === true, 'fallback: send must succeed through SMTP');
    $check(\Swoole\Coroutine\Socket::$connects === 1, 'fallback: exactly one SMTP connection expected');
    $check($mailFrom() === 'MAIL FROM:<smtp-sender@example.test>', 'fallback: SMTP must use its own sender, got ' . $mailFrom());
    echo 'PASS resend-failure falls back to SMTP' . PHP_EOL;

    // 3. Resend 抛异常（网络错误） → 仍回退 SMTP
    $env($both);
    Mailer::$resendHttp = static function (): array { throw new \RuntimeException('connection refused'); };
    $ok = Mailer::send('user@example.test', 'Test', '<p>x</p>');
    $check($ok === true && \Swoole\Coroutine\Socket::$connects === 1, 'exception: must fall back to SMTP exactly once');
    echo 'PASS resend-exception falls back to SMTP' . PHP_EOL;

    // 4. 两个通道都失败 → false，SMTP 套接字已关闭
    $env($both);
    Mailer::$resendHttp = static fn (): array => ['status' => 401, 'body' => '{"message":"bad key"}'];
    \Swoole\Coroutine\Socket::$rejectAuth = true;
    $ok = Mailer::send('user@example.test', 'Test', '<p>x</p>');
    $check($ok === false, 'both-fail: must return false');
    $check(\Swoole\Coroutine\Socket::$connects === 1, 'both-fail: SMTP must have been attempted');
    echo 'PASS both-channels-fail returns false' . PHP_EOL;

    // 5. 只配置 Resend、没有 SMTP → enabled() 为 true 且能发送
    $env(['MAIL_ENABLED' => 'true', 'MAIL_RESEND_API_KEY' => 're_test', 'MAIL_RESEND_FROM' => 'noreply@guanlan.example.test']);
    Mailer::$resendHttp = static fn (): array => ['status' => 200, 'body' => '{}'];
    $check(Mailer::enabled() === true && Mailer::resendConfigured() === true, 'resend-only: enabled() must be true');
    $check(Mailer::send('user@example.test', 'Test', '<p>x</p>') === true && \Swoole\Coroutine\Socket::$connects === 0, 'resend-only: send must succeed without SMTP');
    echo 'PASS resend-only (no SMTP accounts)' . PHP_EOL;

    // 6. 兼容：未配置 Resend 时行为与改动前完全一致（纯 SMTP）
    $env($smtpOnly);
    $check(Mailer::enabled() === true && Mailer::resendConfigured() === false, 'smtp-only: enabled true / resend not configured');
    $check(Mailer::send('user@example.test', 'Test', '<p>x</p>') === true && \Swoole\Coroutine\Socket::$connects === 1, 'smtp-only: send must succeed via SMTP');
    $check($mailFrom() === 'MAIL FROM:<smtp-sender@example.test>', 'smtp-only: sender must be MAIL_FROM_ADDRESS');
    echo 'PASS smtp-only unchanged' . PHP_EOL;

    // 7. 兼容：账号池（MAIL_ACCOUNTS）路径同样不受影响
    $env(['MAIL_ENABLED' => 'true', 'MAIL_FROM_NAME' => '观澜',
        'MAIL_ACCOUNTS' => json_encode([['host' => 'smtp.example.test', 'port' => 465, 'username' => 'pool@example.test', 'password' => 'x', 'from' => 'pool@example.test']])]);
    $check(Mailer::send('user@example.test', 'Test', '<p>x</p>') === true, 'pool: send must succeed');
    $check($mailFrom() === 'MAIL FROM:<pool@example.test>', 'pool: sender must come from the account entry, got ' . $mailFrom());
    echo 'PASS account pool unchanged' . PHP_EOL;

    // 8. MAIL_ENABLED=false 时整体关闭，即使两个通道都配置了
    $env(['MAIL_ENABLED' => 'false'] + $both);
    $check(Mailer::enabled() === false, 'disabled: enabled() must be false');
    echo 'PASS disabled flag respected' . PHP_EOL;

    if ($failures) { fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL); exit(1); }
    echo "PASS Resend-first ordering, SMTP fallback and backward compatibility\n";
}
