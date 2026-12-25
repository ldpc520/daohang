# 风语轮迹网站导航（PHP + SQLite 3）

个人网站导航/书签管理，宝塔风格深色侧栏 + 可调主题色 / 8 组素雅双色主题，思路参考 OneNav。
当前版本 **v1.4.22**（2026-12-25），更新记录见两个仓库的提交历史。MIT 许可证。

## 仓库与升级

- Gitee（主）：https://gitee.com/ldtv/daohang
- GitHub（镜像）：https://github.com/ldpc520/daohang
- 远程升级：打开后台自动检测新版本（清单 `version.json`，Gitee 优先、
  jsDelivr/GitHub 兜底），有新版在顶部和「在线升级」菜单提示，
  点「升级到 vX.X.X」自动下载覆盖；下载包多源依次尝试
  （加速镜像 → GitHub → Gitee）。升级保留 `data/`、`config.php`、`icons/`，
  旧文件备份到 `data/backups/`，日志 `data/upgrade.log`。
- 本地升级：后台上传 zip，或宝塔传 zip 到站点根目录后后台填文件名。

## 功能一览

- 前台：分类侧栏（单色线性图标）、卡片（图标+名称+简介+域名+标签）、
  实时筛选、搜索引擎切换（百度/必应/搜狗）、常用站点（按点击量）、
  深色模式（跟随系统/手动）、`/` 聚焦搜索、Esc 清空、失效站点标灰
- 图标：直连优先，失败自动走本站代理绕防盗链，再兜底 DuckDuckGo
  图标服务；可一键缓存到本地 `icons/` 文件夹
- 后台：概览（含安全自检）、基本设置（站名/Logo/主题色/8 组素雅双色主题/每排卡片数，默认配色保留现有主题颜色）、
  添加站点（自动抓名称/图标/SEO 简介）、全部站点（筛选/搜索/分页/
  拖拽排序/批量移动删除/一键测活/图标本地缓存）、分类管理
  （48 个单色图标下拉选择、拖拽排序）、数据备份（.db 下载恢复、JSON 导出导入、浏览器书签 HTML 导入、
  定时在线备份：对象存储 R2/OSS/COS、邮箱、WebDAV 可选，
  内容可选仅数据库或数据库+图标，间隔/保留份数可设，
  带立即备份、测试连接和计划任务触发地址，备份包清除密钥）、修改密码、在线升级
- 安全：默认密码红条提醒、登录连错 5 次锁定 10 分钟、
  数据库暴露自检、私有链接、CSRF 防护
- JSON API：`index.php?c=api`

## 环境与安装

- PHP 7.4+，需 `pdo_sqlite`、`mbstring`、`curl`、`zip` 扩展（宝塔默认都有）
- 上传全部文件到站点根目录，`data/`、`icons/` 目录可写
- 访问首页自动建库；默认账号 `admin` / `admin123`，**登录后立刻改密码**
- Nginx 务必加：`location ^~ /data/ { deny all; }`，防止数据库被下载

## 目录结构

```
index.php          入口（前台/登录/后台/API/升级/测活/图标缓存）
config.php         初始配置（升级不覆盖）
core/db.php        数据库建表与示例数据
core/functions.php 通用函数、单色 SVG 图标库
core/backup.php    定时在线备份（对象存储/邮箱/WebDAV）
assets/            style.css / app.js
data/nav.db        SQLite 数据库（备份重点）
data/backups/      升级/恢复前的自动备份
icons/             本地缓存的站点图标
version.txt        当前版本号
version.json       远程升级清单
```

## 维护约定

- 每次改代码：升版本号（`version.txt` + `version.json`，含更新说明），
  同步推送 Gitee 与 GitHub 两个仓库，zip 同步到 Google Drive
  `Muse_ldpc520/代码/导航源码`
- 后台 UI 标准：控件统一 30px 高、按钮白底主题色描边自适应文字、
  图标单色线性、侧栏文字固定白色、卡片白底黑字、主题色与双色主题全局生效、
  侧栏选中为白底描边样式、侧栏字体大小可在基本设置调节（12–18px）、
  首页默认不选中分类、深色切换按钮在右上角
- 不用 Google 的服务（国内不可用），图标兜底用 DuckDuckGo
