<?php
declare(strict_types=1);

use Hyperf\Database\Migrations\Migration;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\Database\Schema\Schema;
use Hyperf\DbConnection\Db;

/**
 * 访问统计增加「原始上报次数」计数器。
 *
 * 现有 visits 是 1 小时去重计数，首页原本把它显示为「访问次数」。
 * 新口径把它作为「访客人数」，另外记录每次上报的原始次数 hits（不去重）。
 *
 * 历史原始次数没有落库，无法重构，因此上线时把 hits 回填为同日的 visits，
 * 用它作为基线，保证「累计访客」与「累计访问」从同一个数出发、不出现自相矛盾。
 * hits_started_at 记录原始计数真正开始生效的日期，供页面标注口径切换点。
 */
class AddVisitHitCounters extends Migration
{
    public function up(): void
    {
        Schema::table('site_visit_days', function (Blueprint $table) {
            $table->unsignedBigInteger('hits')->default(0)->after('visits');
        });
        Schema::table('site_visit_totals', function (Blueprint $table) {
            $table->unsignedBigInteger('hits')->default(0)->after('visits');
            $table->date('hits_started_at')->nullable()->after('hits');
        });

        // 基线回填：以现有去重计数作为原始次数的起点。
        Db::statement('UPDATE site_visit_days SET hits = visits');
        Db::statement('UPDATE site_visit_totals SET hits = visits, hits_started_at = CURDATE()');
    }

    public function down(): void
    {
        Schema::table('site_visit_totals', function (Blueprint $table) {
            $table->dropColumn(['hits', 'hits_started_at']);
        });
        Schema::table('site_visit_days', function (Blueprint $table) {
            $table->dropColumn('hits');
        });
    }
}
