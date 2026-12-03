<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\VisitWindow;
use Hyperf\DbConnection\Db;

/**
 * 访问统计：两套口径并存。
 *
 * - visits（对外称「访客」）同一浏览器每小时最多计一次，按北京时间自然日归集
 * - hits（对外称「访问次数」）每次上报都 +1，不去重，含刷新与站内跳转
 */
class VisitService
{
    public function overview(): array
    {
        return Db::transaction(fn () => $this->snapshot(VisitWindow::date(time())));
    }

    public function record(string $browserId): array
    {
        return Db::transaction(function () use ($browserId): array {
            // A common lock orders all writers, including first-time browser inserts.
            Db::table('site_visit_totals')->where('id', 1)->lockForUpdate()->first();
            $now = time();
            $date = VisitWindow::date($now);
            $hash = hash('sha256', $browserId);

            // 原始次数：每次上报都计，不受 1 小时窗口影响。
            Db::table('site_visit_days')->insertOrIgnore(['date' => $date, 'visits' => 0, 'hits' => 0]);
            Db::table('site_visit_days')->where('date', $date)->increment('hits');
            Db::table('site_visit_totals')->where('id', 1)->increment('hits');
            Db::table('site_visit_totals')->where('id', 1)->whereNull('hits_started_at')
                ->update(['hits_started_at' => $date]);

            $browser = Db::table('site_visit_browsers')->where('browser_hash', $hash)->first();
            $counted = VisitWindow::shouldCount($browser ? (int) $browser->last_counted_at : null, $now);
            if ($counted) {
                Db::table('site_visit_browsers')->updateOrInsert(
                    ['browser_hash' => $hash], ['last_counted_at' => $now]
                );
                Db::table('site_visit_days')->insertOrIgnore(['date' => $date, 'visits' => 0]);
                Db::table('site_visit_days')->where('date', $date)->increment('visits');
                Db::table('site_visit_totals')->where('id', 1)->increment('visits');
                Db::table('site_visit_totals')->where('id', 1)->whereNull('started_at')->update(['started_at' => $date]);
            }

            return $this->snapshot($date) + ['counted' => $counted];
        }, 3);
    }

    private function snapshot(string $date): array
    {
        $total = Db::table('site_visit_totals')->where('id', 1)->first();
        $day = Db::table('site_visit_days')->where('date', $date)->first();
        return [
            // 访客（1 小时去重）
            'total' => (int) $total->visits,
            'today' => (int) ($day->visits ?? 0),
            // 访问次数（不去重）
            'hitsTotal' => (int) ($total->hits ?? 0),
            'hitsToday' => (int) ($day->hits ?? 0),
            'hitsStartedAt' => $total->hits_started_at,
            'date' => $date,
            'startedAt' => $total->started_at,
        ];
    }
}
