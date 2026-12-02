import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const config = readFileSync(new URL('../../../docker/nginx/production.conf', import.meta.url), 'utf8')

test('main API gateway routes only to the HttpOnly BFF, not raw bearer PHP API', () => {
  assert.match(config, /location \/api\/v1\/\s*\{\s*proxy_pass http:\/\/web:3000;/)
  assert.match(config, /location \/api\/\s*\{ return 404; \}/)
  assert.doesNotMatch(config, /proxy_pass http:\/\/api:9501/)
  // 马原知识宇宙已下线：/api/v2/ 只允许 410，不得再转发到任何上游。
  assert.match(config, /location \/api\/v2\/ \{ return 410; \}/)
  assert.doesNotMatch(config, /proxy_pass http:\/\/mayuan-api/)
})

test('decommissioned mayuan entry never proxies to a sub-app', () => {
  assert.match(config, /location \/mayuan\/ \{ return 410; \}/)
  assert.doesNotMatch(config, /proxy_pass http:\/\/mayuan-web/)
})

test('security headers cover errors as well as successful pages', () => {
  for (const name of ['Content-Security-Policy', 'X-Frame-Options', 'X-Content-Type-Options', 'Referrer-Policy', 'Permissions-Policy', 'Strict-Transport-Security']) {
    assert.match(config, new RegExp(`add_header ${name} [^\\n]+ always;`))
  }
  for (const directive of ["frame-ancestors 'self'", "object-src 'none'", "base-uri 'self'", "form-action 'self'", "connect-src 'self'"]) assert.ok(config.includes(directive))
  assert.ok(!config.includes("'unsafe-eval'"))
  assert.match(config, /server_tokens off;/)
  assert.match(config, /proxy_hide_header X-Powered-By;/)
})

test('authentication rate limit remains on browser API endpoints', () => {
  assert.match(config, /auth\/\(login\|register\|email\/code\)/)
  assert.match(config, /limit_req zone=guanlan_auth burst=10 nodelay;/)
  assert.match(config, /limit_req_status 429;/)
})

test('general API traffic is rate limited per source', () => {
  // 检索、列表等高频接口此前没有独立限流，单来源可无限刷取。
  assert.match(config, /limit_req_zone \$guanlan_api_limit_key zone=guanlan_api:10m rate=120r\/m;/)
  assert.match(config, /~\^\/api\/v1\/ \$binary_remote_addr;/)
  assert.match(config, /limit_req zone=guanlan_api burst=40 nodelay;/)
  // 空 key（非 API 请求）不应计入，保证静态资源与页面不被误伤。
  assert.match(config, /map \$uri \$guanlan_api_limit_key \{\s*default "";/)
})
