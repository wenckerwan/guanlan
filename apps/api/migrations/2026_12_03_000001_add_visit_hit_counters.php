<?php
declare(strict_types=1);

use Hyperf\Database\Migrations\Migration;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\Database\Schema\Schema;

/**
 * 访问统计增加「原始上报次数」计数器。
 *
 * 现有 visits 是 1 小时去重后的计数，无法回答「今天到底访问了多少次」。
 * hits 每次上报都 +1，不做任何去重；hits_started_at 记录该口径开始生效的日期，
 * 用于在页面上如实标注「累计次数自某日起」，避免把回填值伪装成精确历史。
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
