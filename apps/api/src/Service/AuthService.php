<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\EmailVerification;
use App\Model\User;
use App\Support\Mailer;
use App\Support\Auth;
use Hyperf\DbConnection\Db;
use Throwable;

/** 认证、注册以及账号对应错题本的原子创建。 */
class AuthService
{
    public function __construct(private MistakeAccountService $mistakeAccounts)
    {
    }

    public function register(string $email, string $password, string $displayName, ?string $code = null, string $ip = ''): array
    {
        if (!Mailer::enabled()) {
            return ['error' => '邮箱验证服务未开启，暂不开放自助注册', 'status' => 503];
        }
        $email = mb_strtolower(trim($email));

        if (Mailer::enabled()) {
            if ($code === null || trim($code) === '') {
                return ['error' => '请先获取并填写邮箱验证码'];
            }
            $verifyError = $this->verifyRegisterCode($email, trim($code));
            if ($verifyError !== null) {
                return ['error' => $verifyError];
            }
        }

        if ($ip !== '') {
            $quotaError = (new RegistrationQuotaService())->reserve($ip);
            if ($quotaError !== null) return ['error' => $quotaError, 'status' => 429];
        }
        return $this->createAccount($email, $password, $displayName);
    }

    public function createByAdmin(string $email, string $password, string $displayName, string $role): array
    {
        $actor = Auth::user();
        if (!$actor || !$actor->isAdmin() || !$actor->isActive()) throw new \RuntimeException('需要管理员权限', 403);
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 191) throw new \RuntimeException('邮箱格式不正确', 422);
        if (mb_strlen($password) < 6) throw new \RuntimeException('密码至少 6 位', 422);
        if (mb_strlen($displayName) > 191) throw new \RuntimeException('昵称最多 191 个字符', 422);
        if (!in_array($role, ['user', 'admin'], true)) throw new \RuntimeException('无效的角色', 422);
        return $this->createAccount($email, $password, $displayName, $role);
    }

    private function createAccount(string $email, string $password, string $displayName, string $role = 'user'): array
    {
        if (User::query()->where('email', $email)->exists()) {
            return ['error' => '该邮箱已注册'];
        }

        try {
            $user = Db::transaction(function () use ($email, $password, $displayName, $role): User {
                $user = User::create([
                    'email' => $email,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'display_name' => $displayName !== '' ? $displayName : mb_substr($email, 0, strpos($email, '@') ?: 8),
                    'role' => $role,
                    'status' => 'active',
                ]);
                $this->mistakeAccounts->provision($user);
                return $user->fresh(['mistakeAccount']);
            }, 3);
        } catch (Throwable $exception) {
            if (str_contains($exception->getMessage(), 'Duplicate') || str_contains($exception->getMessage(), '1062')) {
                return ['error' => '该邮箱已注册或账号创建冲突，请重试'];
            }
            throw $exception;
        }

        return ['user' => $user];
    }

    public function login(string $email, string $password): ?User
    {
        $user = User::query()->with('mistakeAccount')->where('email', mb_strtolower(trim($email)))->first();
        if (! $user || ! password_verify($password, (string) $user->password_hash) || ! $user->isActive()) {
            return null;
        }
        $user->last_login_at = date('Y-m-d H:i:s');
        $user->save();
        return $user;
    }

    /**
     * 发送注册验证码。返回 ['ok'=>true] 或 ['error'=>...]。
     * 已注册的邮箱不发信但返回同样的成功提示，避免枚举。
     */
    public function sendRegisterCode(string $email, string $ip): array
    {
        if (! Mailer::enabled()) {
            return ['error' => '邮箱验证服务未开启', 'status' => 503];
        }
        $email = mb_strtolower(trim($email));
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $reservation = Db::transaction(function () use ($email, $ip, $code): array {
            // Real rows, not gap locks: even two first-ever requests serialize.
            $this->lockVerificationQuota($email, $ip);
            $now = time(); // Waiting for a lock must not shorten the cooldown/expiry.
            $windowStart = date('Y-m-d H:i:s', $now - 3600);
            $dayStart = date('Y-m-d H:i:s', $now - 86400);
            $last = EmailVerification::query()
                ->where('email', $email)->where('purpose', 'register')
                ->orderByDesc('id')->first();
            if ($last && strtotime((string) $last->created_at) > $now - 60) {
                return ['error' => '发送过于频繁，请 60 秒后再试'];
            }
            $emailCount = EmailVerification::query()
                ->where('email', $email)->where('purpose', 'register')
                ->where('created_at', '>=', $windowStart)->count();
            if ($emailCount >= 5) {
                return ['error' => '该邮箱验证码请求过于频繁，请一小时后再试'];
            }
            $dailyEmailCount = EmailVerification::query()->where('email', $email)->where('purpose', 'register')
                ->where('created_at', '>=', $dayStart)->count();
            if ($dailyEmailCount >= 10) return ['error' => '该邮箱今日验证码次数已达上限，请稍后再试'];
            if ($ip !== '') {
                $ipCount = EmailVerification::query()->where('ip', $ip)
                    ->where('created_at', '>=', $windowStart)->count();
                if ($ipCount >= 20) {
                    return ['error' => '请求过于频繁，请稍后再试'];
                }
            }
            $dailyLimit = max(1, (int) (getenv('MAIL_DAILY_LIMIT') ?: 500));
            if (EmailVerification::query()->where('created_at', '>=', $dayStart)->count() >= $dailyLimit) {
                return ['error' => '今日验证码发送额度已达上限，请稍后再试'];
            }
            EmailVerification::create([
                'email' => $email,
                'purpose' => 'register',
                'code_hash' => hash('sha256', $code . $email),
                'attempts' => 0,
                'expires_at' => date('Y-m-d H:i:s', $now + 300),
                'ip' => $ip !== '' ? $ip : null,
                'created_at' => date('Y-m-d H:i:s', $now),
            ]);
            return ['ok' => true];
        }, 3);
        if (isset($reservation['error'])) {
            return $reservation;
        }

        // Never perform SMTP inside a retried transaction. Failed delivery still
        // consumes quota: deleting/refunding here would permit unlimited retries.

        if (User::query()->where('email', $email)->exists()) {
            return ['ok' => true];
        }

        $sent = Mailer::send($email, '观澜注册验证码', self::codeHtml($code));
        if (! $sent) {
            return ['error' => '验证码发送失败，请稍后重试', 'status' => 503];
        }
        return ['ok' => true];
    }

    /** 校验注册验证码。成功返回 null，失败返回错误文案（消耗一次尝试机会）。 */
    public function verifyRegisterCode(string $email, string $code): ?string
    {
        $email = mb_strtolower(trim($email));
        return Db::transaction(function () use ($email, $code): ?string {
            // Share the sender's email lock so issuing a new code and consuming
            // the latest code have one order, including when no code exists yet.
            $this->lockVerificationQuota($email);
            $row = EmailVerification::query()
                ->where('email', $email)->where('purpose', 'register')
                ->orderByDesc('id')->lockForUpdate()->first();
            // Do NOT filter used_at in SQL: using the newest code must never
            // resurrect an older, still-unused code.
            if (! $row || $row->used_at !== null || strtotime((string) $row->expires_at) <= time()) {
                return '验证码已过期，请重新获取';
            }
            if ((int) $row->attempts >= 5) {
                return '验证码错误次数过多，请重新获取';
            }
            if (! hash_equals((string) $row->code_hash, hash('sha256', $code . $email))) {
                $row->attempts = (int) $row->attempts + 1;
                $row->save();
                return '验证码不正确';
            }
            $row->used_at = date('Y-m-d H:i:s');
            $row->save();
            return null;
        }, 3);
    }

    /** Must be called inside the transaction that checks/reserves/consumes. */
    private function lockVerificationQuota(string $email, string $ip = ''): void
    {
        $keys = [hash('sha256', 'email:register:' . $email)];
        if ($ip !== '') {
            $keys[] = hash('sha256', 'ip:' . $ip);
            // Shared by all senders so distinct emails/IPs cannot race the budget.
            $keys[] = hash('sha256', 'global:mail:register');
        }
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            // Unique PK insertion waits for a concurrent first insertion. Keep
            // these rows permanently: deleting a live lock would split its mutex.
            Db::table('email_verification_locks')->upsert([['lock_key' => $key]], ['lock_key'], ['lock_key']);
            Db::table('email_verification_locks')->where('lock_key', $key)->lockForUpdate()->first();
        }
    }

    private static function codeHtml(string $code): string
    {
        return '<div style="max-width:480px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;overflow:hidden;font-family:-apple-system,\'PingFang SC\',\'Microsoft YaHei\',sans-serif;color:#1f2937;">'
            . '<div style="background:#b91c1c;color:#fff;padding:24px 32px;font-size:20px;font-weight:700;letter-spacing:1px;">观澜 · 考研政治知识库</div>'
            . '<div style="padding:32px;">'
            . '<p style="margin:0 0 16px;">你好，</p>'
            . '<p style="margin:0 0 20px;">你正在注册观澜账号，本次验证码为：</p>'
            . '<p style="margin:0 0 24px;font-size:36px;font-weight:700;letter-spacing:10px;color:#b91c1c;text-align:center;background:#fef2f2;border-radius:8px;padding:16px 0;">' . $code . '</p>'
            . '<p style="margin:0 0 6px;color:#6b7280;font-size:13px;">验证码 5 分钟内有效，请勿泄露给他人。</p>'
            . '<p style="margin:0;color:#6b7280;font-size:13px;">如果这不是你的操作，请忽略本邮件。</p>'
            . '</div>'
            . '<div style="padding:16px 32px;background:#f9fafb;color:#9ca3af;font-size:12px;">本邮件由观澜系统发送，请勿直接回复。</div>'
            . '</div>';
    }
}
