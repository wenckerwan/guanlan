<script setup lang="ts">
import { Cloud, HeartHandshake, Home } from 'lucide-vue-next'

/**
 * 站点页脚：友情链接区 + 版权行。
 * 友链与赞助入口集中在此维护；外链一律 rel="noopener noreferrer" 新窗口打开。
 */
const friendLinks = [
  { href: 'https://wencker.top/', label: '个人主页', note: 'wencker.top', home: true },
  { href: 'https://afdian.com/a/wencker', label: '爱发电赞助', note: '支持观澜持续更新', sponsor: true },
  { href: 'https://www.rainyun.com/home', label: '本站由雨云提供计算服务', note: 'rainyun.com', cloud: true },
  { href: 'https://ai.wencker.top/home', label: '温科API', note: 'ai.wencker.top', logo: '/logo/wencker-api.webp' },
]
const year = new Date().getFullYear()
</script>

<template>
  <footer class="site-footer">
    <div class="page-wrap site-footer__inner">
      <section class="site-footer__links" aria-label="友情链接">
        <span class="site-footer__heading">友情链接</span>
        <ul>
          <li v-for="link in friendLinks" :key="link.href">
            <a :href="link.href" target="_blank" rel="noopener noreferrer" class="site-footer__link" :class="{ sponsor: link.sponsor }">
              <HeartHandshake v-if="link.sponsor" :size="14" aria-hidden="true" />
              <Home v-else-if="link.home" :size="14" aria-hidden="true" />
              <Cloud v-else-if="link.cloud" :size="14" aria-hidden="true" />
              <img v-else-if="link.logo" :src="link.logo" alt="" width="16" height="16" class="site-footer__logo" />
              <span class="site-footer__label">{{ link.label }}</span>
              <small v-if="link.note">{{ link.note }}</small>
            </a>
          </li>
        </ul>
      </section>
      <div class="site-footer__meta">
        <span>观澜 · 考研政治知识库</span>
        <span>© {{ year }} <a href="https://wencker.top/" target="_blank" rel="noopener noreferrer" class="site-footer__author">wencker</a></span>
      </div>
    </div>
  </footer>
</template>

<style scoped>
.site-footer { margin-top: 48px; border-top: 1px solid var(--line); background: var(--paper); }
.site-footer__inner { padding-top: 34px; padding-bottom: 40px; }
.site-footer__heading { display: block; margin-bottom: 14px; color: var(--muted); font-size: 11px; letter-spacing: 2px; }
.site-footer__links ul { display: flex; flex-wrap: wrap; gap: 12px; margin: 0; padding: 0; list-style: none; }
.site-footer__link { display: inline-flex; align-items: center; gap: 8px; padding: 11px 16px; border: 1px solid var(--line); border-radius: 14px; background: var(--gl-surface); color: var(--ink); font-size: 13px; text-decoration: none; transition: border-color .15s; }
.site-footer__link:hover { border-color: var(--red); }
.site-footer__link.sponsor { color: var(--red); }
.site-footer__link.sponsor svg { color: var(--red); flex: none; }
.site-footer__link svg { color: var(--muted); flex: none; }
.site-footer__logo { flex: none; border-radius: 4px; object-fit: cover; }
.site-footer__author { color: inherit; text-decoration: none; border-bottom: 1px dotted var(--line); }
.site-footer__author:hover { color: var(--red); border-bottom-color: var(--red); }
.site-footer__link small { color: var(--muted); font-size: 11px; }
.site-footer__meta { display: flex; flex-wrap: wrap; gap: 6px 18px; margin-top: 26px; padding-top: 18px; border-top: 1px dashed var(--line); color: var(--muted); font-size: 11px; }
@media (max-width: 640px) { .site-footer { margin-top: 52px; } }
</style>
