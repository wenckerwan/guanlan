<?php
declare(strict_types=1);

use Hyperf\Database\Migrations\Migration;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\Database\Schema\Schema;

/**
 * 按自然日去重的访客记录：同一浏览器当天只记一行。
 *
 * 只存 (日期, 浏览器哈希)，不存 IP、UA 或任何可回溯字段。
 * 「今日访客 N 人」= 当天在本表的行数，插入成功才 +1。
 */
class CreateSiteVisitVisitorsTable extends Migration
{
    public function up(): void
    {
        Schema::create('site_visit_visitors', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->date('date');
            $table->char('browser_hash', 64);
            $table->primary(['date', 'browser_hash']);
        });
    }

    public function down(): void { Schema::dropIfExists('site_visit_visitors'); }
}
