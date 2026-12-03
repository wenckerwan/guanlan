<script setup lang="ts">
import { CalendarDays, ChartNoAxesColumnIncreasing, Info, Users } from 'lucide-vue-next'

type VisitStats = {
  // 1 小时去重口径（旧接口字段，保留兼容）
  total: number
  today: number
  date: string
  startedAt: string | null
  // 原始上报次数
  hitsTotal?: number
  hitsToday?: number
  hitsStartedAt?: string | null
  // 按日去重访客
  visitorsToday?: number
  visitorsTotal?: number
}
const stats = ref<VisitStats | null>(null)
function update(event: Event) {
  stats.value = (event as CustomEvent<VisitStats | null>).detail
}
const format = (value: number | undefined) => value === undefined ? '--' : value.toLocaleString('zh-CN')
onMounted(() => {
  window.addEventListener('guanlan:visits', update)
  stats.value = (window as Window & { GuanlanVisits?: VisitStats | null }).GuanlanVisits ?? null
})
onBeforeUnmount(() => window.removeEventListener('guanlan:visits', update))
</script>

<template>
  <div class="visit-statistics" aria-label="网站访问统计">
    <span><Users :size="14" aria-hidden="true" />今日访客 <strong>{{ format(stats?.visitorsToday) }}</strong> 人</span>
    <span><CalendarDays :size="14" aria-hidden="true" />今日访问 <strong>{{ format(stats?.hitsToday) }}</strong> 次</span>
    <span><Users :size="14" aria-hidden="true" />累计访客 <strong>{{ format(stats?.visitorsTotal) }}</strong> 人</span>
    <span><ChartNoAxesColumnIncreasing :size="14" aria-hidden="true" />累计访问 <strong>{{ format(stats?.hitsTotal) }}</strong> 次</span>
    <span class="visit-info" tabindex="0" aria-label="访客按浏览器去重，访问次数不去重，均按北京时间计算">
      <Info :size="14" aria-hidden="true" />
      <span role="tooltip">访客按浏览器去重（同一浏览器当天只计 1 人）；访问次数不去重，含刷新与站内跳转；均按北京时间计算<span v-if="stats?.hitsStartedAt">。访问次数自 {{ stats.hitsStartedAt }} 起统计</span><span v-if="stats?.startedAt">，访客自 {{ stats.startedAt }} 起累计</span>。</span>
    </span>
  </div>
</template>
