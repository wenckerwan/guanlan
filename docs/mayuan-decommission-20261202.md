# 马原知识宇宙下线记录（2026-12-02）

## 结论

马原知识宇宙（前端 `/mayuan/`、接口 `/api/v2/`）于 2026-12-02 停用下线。网关对旧入口统一返回 **410 Gone**，生产编排不再启动 `mayuan-api` / `mayuan-web`，主站不再提供入口、搜索类型与收藏类型。

## 下线范围

| 层次 | 处置 |
| --- | --- |
| 主站首页 | 「学习宇宙 · 交互式探索」移除「马原知识宇宙」卡片，仅保留史纲时间实验室与专题页 |
| 站内搜索 | 前端移除 `concept` 类型；后端搜索结果不再包含 `concept` 分组与 `sources.concept` 状态 |
| 收藏/笔记 | 类型白名单移除 `mayuan_concept`、`mayuan_relation`、`mayuan_comparison`、`mayuan_experiment`（16 → 12 类） |
| 网关 | `location /mayuan/`、`location /api/v2/` 改为 `return 410`，不再转发任何上游 |
| 生产编排 | 删除 `mayuan-api`、`mayuan-web` 两个服务及其构建上下文，编排仅保留 `mysql`、`redis`、`api`、`web`、`gateway` |
| 后端代码 | 删除 `App\Service\MayuanSearchSource`；`KnowledgeSearch::project()` 只投影史纲事件 |
| 环境模板 | 删除 `MAYUAN_ORIGINS`，`NUXT_PUBLIC_MAYUAN_BASE` 不再读取 |
| 源码 | `vendor/mayuan/` 子树已从仓库删除（265 MB）；需要恢复时从 git 历史或上游仓库取回 |

## 网关行为

```text
/mayuan, /mayuan/  → 410 Gone
/api/v2, /api/v2/  → 410 Gone
```

`410` 而非 `404`，用于向搜索引擎和外部调用方明确「资源已永久移除」，同时避免与主站 `/api/` 的 404 兜底混淆。两个 `location =` 精确匹配块覆盖无尾斜杠的形式。

## 数据边界

- 生产 MySQL 实例上**不存在 `mayuan` 库**（`show databases` 仅有 `guanlan` 等）。下线前 `/api/v2/content` 已返回 `500`，说明该子应用的内容数据源早已缺失，本次下线没有删除任何马原数据。
- 用户历史上以 `mayuan_*` 类型保存的收藏与笔记若存在，记录仍在 `guanlan` 库中，只是不再允许通过接口新建（类型白名单 16 → 12）；既有记录的读取不受类型白名单影响。
- 浏览器 `localStorage` 中的 `mayuan-v2-local-state` 属于用户本地数据，服务端无法清理，也不需要清理。

## 恢复步骤

如需重新上线：

1. 从 git 历史取回源码：`git checkout <下线前提交> -- vendor/mayuan`；或从上游 `git@github.com:wenckerwan/guanlan-mayuan-universe.git` 重新引入。
2. `git revert` 下线提交，恢复首页入口、网关路由与编排服务。
3. 建库并导入内容（该模块下线前内容库已缺失，需按迁移与本仓导入脚本重建 `mayuan` schema）。
4. 重新配置 `MAYUAN_ORIGINS`（及需要时的 `NUXT_PUBLIC_MAYUAN_BASE`）。
5. `docker compose -f compose.production.yml up -d --build mayuan-api mayuan-web` 后核对 `/mayuan/` 探针与 `/api/v2/` 内容接口。

## 验证记录

| 项目 | 结果 |
| --- | --- |
| `python tools/phpcheck.py` | OK（190 文件 / 131 类 / 40 表） |
| `python tools/doclink.py` | OK（40 文件 65 条相对链接） |
| `apps/api/tests/KnowledgeSearchTest.php` | 改为仅史纲投影后通过 |
| `apps/api/tests/SearchServiceTest.php` | 移除马原桩件，降级路径改测 `sources.history` |
| `apps/api/tests/SecurityBoundaryTest.php` | 移除依赖 `vendor/mayuan` 的断言 |
| `apps/api/tests/StudyIntegrationTest.php` | 类型白名单 16 → 12 |
| `apps/web/tests/gateway-security.test.mjs` | 断言 `/mayuan/`、`/api/v2/` 为 410 且无上游 |