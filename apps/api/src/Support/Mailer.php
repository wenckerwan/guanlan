<?php

declare(strict_types=1);

namespace App\Support;

use Swoole\Coroutine;
use Throwable;

/**
 * 轻量邮件发送（无第三方依赖）。
 *
 * 发送顺序：Resend HTTP API（配置了 MAIL_RESEND_API_KEY 时优先）→ SMTP 账号池（腾讯企业邮箱等）。
 * 任一通道失败都会自动尝试另一个，因此单独启用或停用任一通道都不需要改调用方代码。
 *
 * SMTP 通道：协程内使用 Swoole 原生 Coroutine\Socket（PHP ssl:// stream 在协程 hooks 下收不到延迟响应），
 * 非协程环境回退 PHP stream。465 走隐式 SSL，587 走 STARTTLS。
 * 配置全部来自环境变量 MAIL_*；支持账号池：MAIL_ACCOUNTS 为 JSON 数组时多账号轮流发、失败自动切换。
 *
 * Resend 通道：MAIL_RESEND_API_KEY 非空即启用；MAIL_RESEND_FROM 为发件地址，必须属于 Resend 中已验证的域名，
 * 未设置时回退到 MAIL_FROM_ADDRESS。发件人显示名与 SMTP 通道共用 MAIL_FROM_NAME。
 */
class Mailer
{
    private const RESEND_ENDPOINT = 'https://api.resend.com/emails';

    /** 可替换的 HTTP 请求函数，仅供测试注入；签名 fn(string $url, string $apiKey, string $body): array{status:int,body:string}。 */
    public static $resendHttp = null;

    /** Resend 通道是否已配置（只检查 Key，不发网络请求）。 */
    public static function resendConfigured(): bool
    {
        return self::resendKey() !== '';
    }

    private static function resendKey(): string
    {
        return trim(self::envVar('MAIL_RESEND_API_KEY', ''));
    }

    private static function resendFrom(): string
    {
        $from = trim(self::envVar('MAIL_RESEND_FROM', ''));

        return $from !== '' ? $from : trim(self::envVar('MAIL_FROM_ADDRESS', ''));
    }
    /**
     * @return array<int, array{host:string,port:int,username:string,password:string,from:string,name:string}>
     */
    public static function accounts(): array
    {
        $json = self::envVar('MAIL_ACCOUNTS', '');
        if ($json !== '') {
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $accounts = [];
                foreach ($decoded as $item) {
                    if (! is_array($item) || (string) ($item['username'] ?? '') === '') {
                        continue;
                    }
                    $accounts[] = [
                        'host' => (string) ($item['host'] ?? 'smtp.exmail.qq.com'),
                        'port' => (int) ($item['port'] ?? 465),
                        'username' => (string) $item['username'],
                        'password' => (string) ($item['password'] ?? ''),
                        'from' => (string) ($item['from'] ?? $item['username']),
                        'name' => (string) ($item['name'] ?? self::envVar('MAIL_FROM_NAME', '观澜')),
                    ];
                }
                if ($accounts !== []) {
                    return $accounts;
                }
            }
        }

        $user = self::envVar('MAIL_USERNAME', '');
        if ($user === '' || self::envVar('MAIL_PASSWORD', '') === '') {
            return [];
        }
        return [[
            'host' => self::envVar('MAIL_HOST', 'smtp.exmail.qq.com'),
            'port' => (int) self::envVar('MAIL_PORT', '465'),
            'username' => $user,
            'password' => self::envVar('MAIL_PASSWORD', ''),
            'from' => self::envVar('MAIL_FROM_ADDRESS', $user),
            'name' => self::envVar('MAIL_FROM_NAME', '观澜'),
        ]];
    }

    public static function enabled(): bool
    {
        if (! in_array(strtolower(self::envVar('MAIL_ENABLED', 'false')), ['1', 'true', 'yes', 'on'], true)) {
            return false;
        }
        // 任一通道可用即可发信
        return self::resendConfigured() || self::accounts() !== [];
    }

    public static function send(string $to, string $subject, string $html): bool
    {
        // 1) Resend HTTP API（配置了 Key 时优先）
        if (self::resendConfigured() && self::sendViaResend($to, $subject, $html)) {
            return true;
        }

        // 2) 回退到 SMTP 账号池
        $accounts = self::accounts();
        if ($accounts === []) {
            return false;
        }
        // 随机起点轮流使用账号，失败则顺延尝试下一个
        $start = count($accounts) > 1 ? random_int(0, count($accounts) - 1) : 0;
        for ($i = 0; $i < count($accounts); ++$i) {
            $account = $accounts[($start + $i) % count($accounts)];
            if (self::sendWith($account, $to, $subject, $html)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 通过 Resend HTTP API 发送。成功返回 true；任何失败只记录日志并返回 false，由 send() 决定是否回退。
     */
    private static function sendViaResend(string $to, string $subject, string $html): bool
    {
        $from = self::resendFrom();
        if ($from === '') {
            error_log('[Mailer] Resend skipped: MAIL_RESEND_FROM / MAIL_FROM_ADDRESS is empty');

            return false;
        }
        $name = self::envVar('MAIL_FROM_NAME', '观澜');
        $payload = json_encode([
            'from' => $name !== '' ? self::encodeHeaderName($name) . ' <' . $from . '>' : $from,
            'to' => [$to],
            'subject' => $subject,
            'html' => $html,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            error_log('[Mailer] Resend payload encode failed');

            return false;
        }

        try {
            $http = self::$resendHttp ?? [self::class, 'resendHttpRequest'];
            $response = $http(self::RESEND_ENDPOINT, self::resendKey(), $payload);
            $status = (int) ($response['status'] ?? 0);
            $body = (string) ($response['body'] ?? '');
            if ($status >= 200 && $status < 300) {
                return true;
            }
            // 429/5xx 属于可重试错误，这里只记录；调用方重试时仍会先走 Resend
            error_log(sprintf('[Mailer] Resend failed: HTTP %d %s', $status, substr($body, 0, 200)));
        } catch (Throwable $exception) {
            error_log('[Mailer] Resend request failed: ' . $exception->getMessage());
        }

        return false;
    }

    /**
     * 发件人显示名按 RFC 2047 编码，保证中文显示名在邮件头里不被截断。
     */
    private static function encodeHeaderName(string $name): string
    {
        return preg_match('/^[\x20-\x7E]+$/', $name) === 1
            ? $name
            : '=?UTF-8?B?' . base64_encode($name) . '?=';
    }

    /**
     * 真实的 Resend HTTP 请求：协程内用 Swoole 协程 HTTP 客户端，否则回退 curl。
     *
     * @return array{status:int,body:string}
     */
    private static function resendHttpRequest(string $url, string $apiKey, string $body): array
    {
        $headers = ['Authorization' => 'Bearer ' . $apiKey, 'Content-Type' => 'application/json'];

        if (class_exists(Coroutine::class) && Coroutine::getCid() >= 0) {
            $client = new Coroutine\Http\Client('api.resend.com', 443, true);
            $client->set(['timeout' => 15, 'ssl_verify_peer' => true]);
            $client->setHeaders($headers);
            $client->post('/emails', $body);
            $status = (int) $client->statusCode;
            $responseBody = (string) $client->body;
            $client->close();

            return ['status' => $status, 'body' => $responseBody];
        }

        if (! function_exists('curl_init')) {
            throw new \RuntimeException('curl extension missing');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array_map(static fn ($k, $v) => $k . ': ' . $v, array_keys($headers), $headers),
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $responseBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($responseBody === false) {
            throw new \RuntimeException('curl: ' . $error);
        }

        return ['status' => $status, 'body' => (string) $responseBody];
    }

    /**
     * @param array{host:string,port:int,username:string,password:string,from:string,name:string} $account
     */
    private static function sendWith(array $account, string $to, string $subject, string $html): bool
    {
        try {
            $transport = self::inCoroutine()
                ? self::swooleTransport($account['host'], $account['port'])
                : self::streamTransport($account['host'], $account['port']);
            self::dialogue($transport, $account, $to, $subject, $html);
            $transport['close']();

            return true;
        } catch (Throwable $exception) {
            error_log('[Mailer] send failed: ' . $exception->getMessage());
            if (isset($transport)) {
                try {
                    $transport['close']();
                } catch (Throwable) {
                }
            }
            return false;
        }
    }

    /**
     * 共享 SMTP 会话：横幅 → EHLO → （可选 STARTTLS）→ 认证 → 信封 → 正文。
     *
     * @param array{send:callable(string):void,recv:callable():string,starttls:callable():void,close:callable():void} $transport
     * @param array{host:string,port:int,username:string,password:string,from:string,name:string} $account
     */
    private static function dialogue(array $transport, array $account, string $to, string $subject, string $html): void
    {
        $send = $transport['send'];
        $recv = $transport['recv'];
        $expect = static function (string $data, string $codes, string $step) use ($transport): void {
            $ok = false;
            foreach (explode(',', $codes) as $code) {
                if (str_starts_with($data, $code)) {
                    $ok = true;
                }
            }
            if (! $ok) {
                throw new \RuntimeException("SMTP step [{$step}] unexpected response: " . substr($data, 0, 200));
            }
        };

        $expect($recv(), '220', 'banner');
        $send('EHLO guanlan');
        $ehlo = $recv();
        $expect($ehlo, '250', 'ehlo');

        if ($account['port'] !== 465) {
            if (! str_contains(strtoupper($ehlo), 'STARTTLS')) {
                throw new \RuntimeException('SMTP server does not advertise STARTTLS');
            }
            $send('STARTTLS');
            $expect($recv(), '220', 'starttls');
            $transport['starttls']();
            $send('EHLO guanlan');
            $expect($recv(), '250', 'ehlo-tls');
        }

        $send('AUTH LOGIN');
        $expect($recv(), '334', 'auth-user');
        $send(base64_encode($account['username']));
        $expect($recv(), '334', 'auth-username');
        $send(base64_encode($account['password']));
        $expect($recv(), '235', 'auth-password');

        $send(sprintf('MAIL FROM:<%s>', $account['from']));
        $expect($recv(), '250', 'mail-from');
        $send(sprintf('RCPT TO:<%s>', $to));
        $expect($recv(), '250,251', 'rcpt-to');
        $send('DATA');
        $expect($recv(), '354', 'data');

        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encodedName = '=?UTF-8?B?' . base64_encode($account['name']) . '?=';
        $headers = [
            'From: ' . $encodedName . ' <' . $account['from'] . '>',
            'To: <' . $to . '>',
            'Subject: ' . $encodedSubject,
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@guanlan>',
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $payload = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($html));
        // 点透明；send() 自行追加 CRLF，终止行只传一个点，避免多发空 SMTP 命令。
        $payload = preg_replace('/^\./m', '..', $payload) ?? $payload;
        $send($payload . '.');
        $expect($recv(), '250', 'data-end');

        $send('QUIT');
    }

    /**
     * Swoole 协程原生传输。465 在 connect 内完成隐式 TLS；STARTTLS 在收到 220 后初始化并握手。
     */
    private static function swooleTransport(string $host, int $port): array
    {
        $socket = new Coroutine\Socket(\AF_INET, \SOCK_STREAM, \IPPROTO_IP);
        $enableTls = static function () use ($socket, $host): void {
            if (! $socket->setProtocol([
                'open_ssl' => true,
                'ssl_host_name' => $host,
                'ssl_verify_peer' => true,
                'ssl_allow_self_signed' => false,
            ])) {
                throw new \RuntimeException('TLS initialization failed: ' . $socket->errMsg);
            }
        };
        try {
            // sslHandshake() without an initialized TLS context can crash the native extension.
            // Enabling SSL before connect makes Swoole perform exactly one implicit handshake.
            if ($port === 465) {
                $enableTls();
            }
            if (! $socket->connect($host, $port, 15)) {
                throw new \RuntimeException("connect to {$host}:{$port} failed: " . $socket->errMsg);
            }
        } catch (Throwable $exception) {
            $socket->close();
            throw $exception;
        }

        $retryableReadErrors = [
            defined('SOCKET_ETIMEDOUT') ? constant('SOCKET_ETIMEDOUT') : 110,
            defined('SOCKET_EAGAIN') ? constant('SOCKET_EAGAIN') : 11,
        ];
        return [
            'send' => static function (string $command) use ($socket): void {
                $buffer = $command . "\r\n";
                $written = 0;
                $limit = microtime(true) + 15;
                while ($written < strlen($buffer) && microtime(true) < $limit) {
                    $n = $socket->send(substr($buffer, $written));
                    if ($n === false || $n === 0) {
                        Coroutine::sleep(0.02);
                        continue;
                    }
                    $written += $n;
                }
                if ($written < strlen($buffer)) {
                    throw new \RuntimeException('send timeout');
                }
            },
            'recv' => static function () use ($socket, $retryableReadErrors): string {
                $data = '';
                $limit = microtime(true) + 15;
                while (microtime(true) < $limit) {
                    $chunk = $socket->recv(8192, 0.5);
                    if (is_string($chunk) && $chunk !== '') {
                        $data .= $chunk;
                    }
                    if (preg_match('/(?:^|\r\n)\d{3} [^\r\n]*\r\n$/s', $data)) {
                        return $data;
                    }
                    // A short read timeout is not EOF: SMTP responses may arrive after 0.5s.
                    if ($chunk === '' || ($chunk === false && ! in_array($socket->errCode, $retryableReadErrors, true))) {
                        throw new \RuntimeException('recv eof/err: ' . $socket->errMsg);
                    }
                    Coroutine::sleep(0.05);
                }
                throw new \RuntimeException('SMTP response timeout');
            },
            'starttls' => static function () use ($socket, $enableTls): void {
                $enableTls();
                if (! $socket->sslHandshake()) {
                    throw new \RuntimeException('STARTTLS handshake failed: ' . $socket->errMsg);
                }
            },
            'close' => static function () use ($socket): void {
                try {
                    $socket->close();
                } catch (Throwable) {
                }
            },
        ];
    }

    /**
     * 非协程环境回退：PHP stream。
     */
    private static function streamTransport(string $host, int $port): array
    {
        $transport = $port === 465 ? sprintf('ssl://%s:%d', $host, $port) : sprintf('tcp://%s:%d', $host, $port);
        $socket = stream_socket_client($transport, $errno, $errstr, 15);
        if (! $socket) {
            throw new \RuntimeException("connect to {$host}:{$port} failed: {$errstr}");
        }
        stream_set_timeout($socket, 15);

        $read = static function () use ($socket): string {
            $data = '';
            $limit = microtime(true) + 15;
            while (microtime(true) < $limit) {
                $chunk = @fread($socket, 8192);
                if (is_string($chunk) && $chunk !== '') {
                    $data .= $chunk;
                }
                if (preg_match('/(?:^|\r\n)\d{3} [^\r\n]*\r\n$/s', $data)) {
                    break;
                }
                if ($chunk === false || $chunk === '') {
                    usleep(50000);
                }
            }
            return $data;
        };
        $write = static function (string $command) use ($socket): void {
            $buffer = $command . "\r\n";
            $written = 0;
            $limit = microtime(true) + 15;
            while ($written < strlen($buffer) && microtime(true) < $limit) {
                $n = @fwrite($socket, substr($buffer, $written));
                if ($n === false || $n === 0) {
                    usleep(20000);
                    continue;
                }
                $written += $n;
            }
            if ($written < strlen($buffer)) {
                throw new \RuntimeException('send timeout');
            }
        };

        return [
            'send' => $write,
            'recv' => $read,
            'starttls' => static function () use ($socket): void {
                if (! stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('STARTTLS failed');
                }
            },
            'close' => static function () use ($socket): void {
                try {
                    fclose($socket);
                } catch (Throwable) {
                }
            },
        ];
    }

    private static function inCoroutine(): bool
    {
        return class_exists(Coroutine::class) && Coroutine::getCid() >= 0;
    }

    private static function envVar(string $key, string $default): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            return $default;
        }
        return $value;
    }
}
