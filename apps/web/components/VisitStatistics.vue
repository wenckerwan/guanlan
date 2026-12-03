<script setup lang="ts">
import { CalendarDays, ChartNoAxesColumnIncreasing, Info, Users } from 'lucide-vue-next'

type VisitStats = {
  // 访客（同一浏览器每小时最多计一次）
  total: number
  today: number
  date: string
  startedAt: string | null
  // 访问次数（不去重）
  hitsTotal?: number
  hitsToday?: number
  hitsStartedAt?: string | null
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
    <span><Users :size="14" aria-hidden="true" />今日访客 <strong>{{ format(stats?.today) }}</strong> 人</span>
    <span><CalendarDays :size="14" aria-hidden="true" />今日访问 <strong>{{ format(stats?.hitsToday) }}</strong> 次</span>
    <span><Users :size="14" aria-hidden="true" />累计访客 <strong>{{ format(stats?.total) }}</strong> 人</span>
    <span><ChartNoAxesColumnIncreasing :size="14" aria-hidden="true" />累计访问 <strong>{{ format(stats?.hitsTotal) }}</strong> 次</span>
    <span class="visit-info" tabindex="0" aria-label="访客与访问次数的统计口径说明">
      <Info :size="14" aria-hidden="true" />
      <span role="tooltip">访客：同一浏览器每小时最多计 1 人，按北京时间分日；访问次数：不去重，含刷新与站内跳转<span v-if="stats?.hitsStartedAt">，自 {{ stats.hitsStartedAt }} 起为原始计数，此前按原计数回填</span><span v-if="stats?.startedAt">；自 {{ stats.startedAt }} 起累计</span>。</span>
    </span>
  </div>
</template>
