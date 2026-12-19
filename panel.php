<?php if (!defined('__TYPECHO_ROOT_DIR__')) { exit; } ?>
<?php
// 诊断增强：面板内发生任何未捕获异常时，直接在页面输出真实错误信息与堆栈，
// 便于在 Typecho 默认的「Server Error / Database Query Error」之外拿到具体的 500 根因。
set_exception_handler(function ($vbEx) {
    echo '<div style="max-width:1160px;margin:40px auto;padding:22px 24px;background:#fff;border:1px solid #f0d8d2;border-radius:16px;font:13px/1.6 -apple-system,BlinkMacSystemFont,&quot;Segoe UI&quot;,&quot;PingFang SC&quot;,&quot;Microsoft YaHei&quot;,sans-serif;color:#55665d">'
        . '<h3 style="margin:0 0 12px;color:#c4452d;font-size:15px">VerifiedBadge 面板发生错误（HTTP 500）</h3>'
        . '<p style="margin:4px 0"><strong>类型：</strong>' . htmlspecialchars(get_class($vbEx)) . '</p>'
        . '<p style="margin:4px 0"><strong>信息：</strong>' . htmlspecialchars($vbEx->getMessage()) . '</p>'
        . '<p style="margin:4px 0"><strong>位置：</strong>' . htmlspecialchars($vbEx->getFile() . ':' . $vbEx->getLine()) . '</p>'
        . '<pre style="margin:12px 0 0;background:#f7f8fa;padding:12px;border-radius:8px;overflow:auto;font-size:12px;line-height:1.5">'
        . htmlspecialchars($vbEx->getTraceAsString()) . '</pre></div>';
    exit;
});
include __TYPECHO_ROOT_DIR__ . '/admin/common.php';
include __TYPECHO_ROOT_DIR__ . '/admin/header.php';
include __TYPECHO_ROOT_DIR__ . '/admin/menu.php';

/* ============ 权限验证：仅管理员 ============ */
$vbUser = VerifiedBadge_Plugin::currentUser();
$vbUser->pass('administrator');

// 确保插件数据表存在（缺失时自动补建），避免出现 Database Query Error
if (!VerifiedBadge_Plugin::ensureTables()) {
    $vbTablesError = VerifiedBadge_Plugin::$ensureTablesError;
    echo '<div style="max-width:1160px;margin:20px auto;padding:22px 24px;background:#fff;border:1px solid #f0d8d2;border-radius:16px;box-shadow:0 1px 2px rgba(24,35,29,.05)">'
        . '<strong style="color:#c4452d;font-size:15px">数据库错误：插件数据表无法自动创建</strong>'
        . '<p style="margin:8px 0 0;color:#55665d;font-size:13px">'
        . '请检查数据库账户是否拥有 CREATE 权限。'
        . ($vbTablesError ? '<br><code style="color:#8fa098">' . htmlspecialchars($vbTablesError) . '</code>' : '')
        . '</p></div>';
    include __TYPECHO_ROOT_DIR__ . '/admin/footer.php';
    exit;
}

$vbDb = Typecho_Db::get();
$vbSecurity = Helper::security();

/* ============ 页面参数 ============ */
$tab = $request->get('tab', 'badges');
$allowedTabs = ['badges', 'create', 'edit', 'grant', 'apply', 'records'];
if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'badges';
}

/* 编辑模式：?tab=edit&id=xxx 复用新建表单 */
$editBadge = null;
if ('edit' === $tab && intval($request->get('id', 0)) > 0) {
    $tab = 'create';
    $editBadge = $vbDb->fetchRow($vbDb->select()->from('table.' . VerifiedBadge_Plugin::TABLE_BADGES)
        ->where('id = ?', intval($request->get('id', 0))));
    if (!$editBadge) {
        $tab = 'badges';
    }
}

/* ============ 统计数据 ============ */
$statBadges = intval($vbDb->fetchObject($vbDb->select(['COUNT(id)' => 'num'])
    ->from('table.' . VerifiedBadge_Plugin::TABLE_BADGES))->num);
$statGrants = intval($vbDb->fetchObject($vbDb->select(['COUNT(id)' => 'num'])
    ->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES))->num);
$statUsers = intval($vbDb->fetchObject($vbDb->select(['COUNT(DISTINCT user_id)' => 'num'])
    ->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES))->num);
$statPending = intval($vbDb->fetchObject($vbDb->select(['COUNT(id)' => 'num'])
    ->from('table.' . VerifiedBadge_Plugin::TABLE_APPLY)->where('status = 0'))->num);
?>
<style>
/* ===== VerifiedBadge 管理面板（高级版） ===== */
.vb-panel{
    --vb-ink:#18231d;            /* 墨色（微偏绿黑） */
    --vb-body:#55665d;           /* 正文 */
    --vb-muted:#8fa098;          /* 次要文字 */
    --vb-line:#e3eae5;           /* 边框 */
    --vb-bg:#f3f8f4;             /* 浅底 */
    --vb-accent:#0e7c5e;         /* 主强调色：深翡翠绿（认证/信任） */
    --vb-accent-2:#0a5f49;
    --vb-accent-soft:#e2f2ea;
    --vb-danger:#c4452d;
    --vb-danger-soft:#fdeeea;
    --vb-warn:#a06f1e;
    --vb-warn-soft:#f8f0dd;
    --vb-radius:14px;
    --vb-shadow:0 1px 2px rgba(24,35,29,.05),0 14px 34px -18px rgba(24,35,29,.22);
    max-width:1160px;
    margin:0 auto;
    padding:26px 30px 34px;
    border-radius:20px;
    background:radial-gradient(1100px 260px at 50% -60px,rgba(14,124,94,.08),transparent 62%),
               linear-gradient(180deg,#f9fbf9 0%,#f1f6f2 100%);
    border:1px solid #e6ede8;
    box-shadow:var(--vb-shadow);
    font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Hiragino Sans GB","Microsoft YaHei","Helvetica Neue",Arial,sans-serif;
    color:var(--vb-body);
    font-size:13px;
    line-height:1.65;
}
/* 面板头部 */
.vb-head{display:flex;align-items:center;gap:14px;margin:2px 0 22px}
.vb-head-icon{width:46px;height:46px;border-radius:13px;display:grid;place-items:center;background:var(--vb-accent);color:#fff;box-shadow:0 8px 20px -8px rgba(14,124,94,.55)}
.vb-head-icon svg{width:24px;height:24px}
.vb-head-title{margin:0;font-size:19px;font-weight:600;letter-spacing:-.01em;color:var(--vb-ink)}
.vb-head-sub{margin:3px 0 0;font-size:12.5px;color:var(--vb-muted)}
/* 统计概览 */
.vb-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px}
.vb-stat{position:relative;overflow:hidden;display:flex;flex-direction:column;gap:4px;background:#fff;border:1px solid var(--vb-line);border-radius:var(--vb-radius);padding:16px 18px 15px;transition:transform .2s ease,box-shadow .2s ease}
.vb-stat::after{content:"";position:absolute;right:-26px;top:-26px;width:84px;height:84px;border-radius:50%;background:radial-gradient(circle,rgba(14,124,94,.10),transparent 68%)}
.vb-stat:hover{transform:translateY(-2px);box-shadow:0 10px 22px -12px rgba(24,35,29,.18)}
.vb-stat .ico{width:34px;height:34px;border-radius:10px;display:grid;place-items:center;background:var(--vb-bg);color:var(--vb-muted);margin-bottom:4px}
.vb-stat .ico svg{width:17px;height:17px}
.vb-stat b{display:block;font-size:27px;font-weight:700;letter-spacing:-.02em;line-height:1.15;color:var(--vb-ink);font-variant-numeric:tabular-nums}
.vb-stat span:last-child{display:block;font-size:12.5px;color:var(--vb-muted)}
.vb-stat.hl .ico{background:var(--vb-accent-soft);color:var(--vb-accent)}
.vb-stat.hl b{color:var(--vb-accent)}
.vb-stat.warn .ico{background:var(--vb-warn-soft);color:var(--vb-warn)}
.vb-stat.warn b{color:var(--vb-warn)}
/* 标签页导航 */
.vb-tabs{display:flex;gap:4px;flex-wrap:wrap;margin-bottom:20px;background:#fff;border:1px solid var(--vb-line);border-radius:13px;padding:5px}
.vb-tabs a{display:inline-flex;align-items:center;gap:6px;padding:8px 15px;border-radius:9px;font-size:13px;font-weight:500;color:var(--vb-body);text-decoration:none;transition:background .18s ease,color .18s ease,box-shadow .18s ease}
.vb-tabs a:hover{color:var(--vb-ink);background:var(--vb-bg)}
.vb-tabs a.on{background:var(--vb-accent);color:#fff;box-shadow:0 4px 14px -5px rgba(14,124,94,.5)}
.vb-count{display:inline-flex;min-width:18px;height:18px;padding:0 5px;align-items:center;justify-content:center;border-radius:9px;background:var(--vb-accent-soft);color:var(--vb-accent);font-size:11px;font-style:normal;font-weight:600}
.vb-tabs a.on .vb-count{background:rgba(255,255,255,.22);color:#fff}
/* 卡片 */
.vb-card{background:#fff;border:1px solid var(--vb-line);border-radius:var(--vb-radius);padding:22px 24px;margin-bottom:18px;box-shadow:0 1px 2px rgba(24,35,29,.03)}
.vb-card h3{margin:0 0 16px;font-size:15px;font-weight:600;letter-spacing:-.01em;color:var(--vb-ink);display:flex;align-items:center;gap:8px}
.vb-card h3 small{font-weight:400;color:var(--vb-muted);font-size:12px}
/* 表格 */
.vb-table{width:100%;border-collapse:collapse;font-size:13px}
.vb-table th{text-align:left;padding:9px 12px;color:var(--vb-muted);font-weight:600;font-size:11.5px;letter-spacing:.03em;border-bottom:1px solid var(--vb-line);white-space:nowrap}
.vb-table td{padding:11px 12px;border-bottom:1px solid #eef2ef;color:var(--vb-body);vertical-align:middle}
.vb-table tbody tr{transition:background .15s ease}
.vb-table tbody tr:hover td{background:#f8fbf9}
.vb-table td code{background:var(--vb-bg);border-radius:5px;padding:1px 6px;font-size:12px;color:var(--vb-ink)}
.vb-table .num{font-variant-numeric:tabular-nums;white-space:nowrap}
/* 徽章图标（方形圆角，更贴近"奖章"质感） */
.vb-icon{width:26px;height:26px;border-radius:7px;object-fit:contain;vertical-align:middle;background:var(--vb-bg);border:1px solid var(--vb-line)}
.vb-badge-name{display:inline-flex;align-items:center;gap:8px;font-weight:500;color:var(--vb-ink)}
/* 状态标签 */
.vb-tag{display:inline-block;font-size:11px;font-weight:500;padding:2px 9px;border-radius:999px;background:var(--vb-bg);color:var(--vb-muted)}
.vb-tag.primary{background:var(--vb-accent-soft);color:var(--vb-accent)}
.vb-tag.done{background:var(--vb-accent-soft);color:var(--vb-accent)}
.vb-tag.reject{background:var(--vb-danger-soft);color:var(--vb-danger)}
/* 操作列与按钮 */
.vb-actions{white-space:nowrap}
.vb-btn{display:inline-flex;align-items:center;gap:4px;padding:6px 13px;border-radius:8px;font-size:12px;font-weight:500;text-decoration:none;transition:background .18s ease,color .18s ease,border-color .18s ease,box-shadow .18s ease,transform .1s ease;border:1px solid transparent;cursor:pointer;line-height:1.6;font-family:inherit}
.vb-btn:active{transform:scale(.97)}
.vb-btn.main{background:var(--vb-accent);color:#fff;box-shadow:0 4px 14px -6px rgba(14,124,94,.5)}
.vb-btn.main:hover{background:var(--vb-accent-2)}
.vb-btn.ghost{background:#fff;color:var(--vb-body);border-color:#d9e3dd}
.vb-btn.ghost:hover{border-color:var(--vb-accent);color:var(--vb-accent)}
.vb-btn.danger{background:#fff;color:var(--vb-danger);border-color:#f0d8d2}
.vb-btn.danger:hover{background:var(--vb-danger);color:#fff;border-color:var(--vb-danger)}
.vb-btn.primary{background:var(--vb-accent-soft);color:var(--vb-accent)}
.vb-btn.primary:hover{background:var(--vb-accent);color:#fff}
.vb-btn.ok{background:var(--vb-accent-soft);color:var(--vb-accent)}
.vb-btn.ok:hover{background:var(--vb-accent);color:#fff}
.vb-btn.sm{padding:4px 10px;font-size:12px}
/* 表单 */
.vb-field{margin-bottom:16px}
.vb-field label{display:block;font-size:13px;font-weight:500;color:var(--vb-ink);margin-bottom:6px}
.vb-field label em{font-style:normal;color:var(--vb-danger);margin-left:2px}
.vb-field input[type=text],.vb-field textarea,.vb-field select{width:100%;max-width:560px;box-sizing:border-box;border:1px solid #d7e1db;border-radius:9px;padding:9px 12px;font-size:13px;outline:none;transition:border-color .18s ease,box-shadow .18s ease;background:#fff;color:var(--vb-ink);font-family:inherit}
/* 覆盖后台全局样式可能给 select 设置的固定高度，避免下拉框文字被裁切 */
.vb-field select{height:auto;line-height:1.5;min-height:38px;appearance:auto}
.vb-field input[type=text]:focus,.vb-field textarea:focus,.vb-field select:focus{border-color:var(--vb-accent);box-shadow:0 0 0 3px rgba(14,124,94,.13)}
.vb-field textarea{min-height:72px;resize:vertical}
.vb-field input[type=file]{font-size:12.5px;color:var(--vb-body)}
.vb-field .hint{font-size:12px;color:var(--vb-muted);margin-top:5px}
.vb-field-row{display:flex;gap:16px;flex-wrap:wrap}
.vb-field-row .vb-field{flex:1;min-width:220px}
.vb-submit{margin-top:4px;display:flex;gap:10px;align-items:center}
/* 空状态 */
.vb-empty{padding:38px 0 34px;text-align:center;color:var(--vb-muted);font-size:13px}
/* 图标实时预览（新建/编辑徽章） */
.vb-icon-box{display:inline-flex;align-items:center;gap:12px;margin:0 0 18px;padding:10px 16px;background:var(--vb-bg);border:1px dashed #c9d6cf;border-radius:12px}
.vb-icon-box-label{font-size:12px;font-weight:500;color:var(--vb-muted);flex-shrink:0}
.vb-icon-preview-img{width:46px;height:46px;border-radius:12px;object-fit:contain;background:#fff;border:1px solid var(--vb-line);display:block;box-shadow:0 1px 2px rgba(24,35,29,.05)}
.vb-field-sm{max-width:280px}
/* 文件上传（隐藏原生控件，用样式化按钮替代浏览器默认样式） */
.vb-upload{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.vb-file-input{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0 0 0 0);border:0;white-space:nowrap}
.vb-file-name{font-size:12px;color:var(--vb-muted);max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
/* 双栏布局 */
.vb-grid-2{display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start}
.vb-apply-reason{max-width:280px;color:var(--vb-body)}
@media (max-width:900px){.vb-panel{padding:18px}.vb-stats{grid-template-columns:repeat(2,1fr)}.vb-grid-2{grid-template-columns:1fr}}
</style>
<div class="vb-panel">

    <!-- 面板头部 -->
    <div class="vb-head">
        <div class="vb-head-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 5 6v5c0 4.5 3 8 7 10 4-2 7-5.5 7-10V6l-7-3Z"/><path d="m9 12 2 2 4-4"/></svg>
        </div>
        <div>
            <h2 class="vb-head-title">认证徽章管理</h2>
            <p class="vb-head-sub">创建徽章、授予用户并审核认证申请</p>
        </div>
    </div>

    <!-- 统计概览 -->
    <div class="vb-stats">
        <div class="vb-stat">
            <span class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="9" r="5.5"/><path d="M8.5 14 7 21l5-2.6L17 21l-1.5-7"/></svg></span>
            <b><?php echo $statBadges; ?></b><span>徽章类型</span>
        </div>
        <div class="vb-stat hl">
            <span class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="8" width="18" height="4" rx="1"/><path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/><path d="M12 8v13"/><path d="M12 8H9.5a2.5 2.5 0 0 1 0-5C12 3 12 8 12 8Z"/><path d="M12 8h2.5a2.5 2.5 0 0 0 0-5C12 3 12 8 12 8Z"/></svg></span>
            <b><?php echo $statGrants; ?></b><span>累计授予</span>
        </div>
        <div class="vb-stat">
            <span class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9.5" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></span>
            <b><?php echo $statUsers; ?></b><span>覆盖用户</span>
        </div>
        <div class="vb-stat warn">
            <span class="ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span>
            <b><?php echo $statPending; ?></b><span>待审核申请</span>
        </div>
    </div>

    <!-- 标签页导航 -->
    <nav class="vb-tabs">
        <a href="<?php echo Helper::url('VerifiedBadge/panel.php'); ?>&tab=badges" class="<?php echo 'badges' === $tab ? 'on' : ''; ?>">徽章列表</a>
        <a href="<?php echo Helper::url('VerifiedBadge/panel.php'); ?>&tab=create" class="<?php echo 'create' === $tab ? 'on' : ''; ?>"><?php echo $editBadge ? '编辑徽章' : '新建徽章'; ?></a>
        <a href="<?php echo Helper::url('VerifiedBadge/panel.php'); ?>&tab=grant" class="<?php echo 'grant' === $tab ? 'on' : ''; ?>">授予管理</a>
        <a href="<?php echo Helper::url('VerifiedBadge/panel.php'); ?>&tab=apply" class="<?php echo 'apply' === $tab ? 'on' : ''; ?>">申请审核<?php if ($statPending > 0) { echo '<em class="vb-count">' . $statPending . '</em>'; } ?></a>
        <a href="<?php echo Helper::url('VerifiedBadge/panel.php'); ?>&tab=records" class="<?php echo 'records' === $tab ? 'on' : ''; ?>">授予记录</a>
    </nav>

<?php if ('badges' === $tab) : $vbBadges = $vbDb->fetchAll($vbDb->select()->from('table.' . VerifiedBadge_Plugin::TABLE_BADGES)->order('sort', 'DESC')->order('id', 'ASC')); ?>
    <div class="vb-card">
        <h3>已创建的徽章 <small>共 <?php echo count($vbBadges); ?> 种</small></h3>
        <?php if (empty($vbBadges)) : ?>
            <div class="vb-empty">还没有创建任何徽章，点击「新建徽章」开始吧。</div>
        <?php else : ?>
            <table class="vb-table">
                <thead><tr><th>图标</th><th>名称</th><th>标识（slug）</th><th>描述</th><th class="num">授予人数</th><th class="num">排序</th><th>操作</th></tr></thead>
                <tbody>
                <?php
                $grantCounts = [];
                $rows = $vbDb->fetchAll($vbDb->select('badge_id', ['COUNT(id)' => 'num'])
                    ->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)->group('badge_id'));
                foreach ($rows as $r) { $grantCounts[intval($r['badge_id'])] = intval($r['num']); }
                foreach ($vbBadges as $badge) :
                    $count = isset($grantCounts[intval($badge['id'])]) ? $grantCounts[intval($badge['id'])] : 0;
                ?>
                <tr>
                    <td><img class="vb-icon" src="<?php echo htmlspecialchars($badge['icon_url']); ?>" alt=""></td>
                    <td><span class="vb-badge-name"><img class="vb-icon" src="<?php echo htmlspecialchars($badge['icon_url']); ?>" alt=""><?php echo htmlspecialchars($badge['name']); ?></span></td>
                    <td><code><?php echo htmlspecialchars($badge['slug']); ?></code></td>
                    <td><?php echo htmlspecialchars($badge['description']); ?></td>
                    <td class="num"><?php echo $count; ?></td>
                    <td class="num"><?php echo intval($badge['sort']); ?></td>
                    <td class="vb-actions">
                        <a class="vb-btn ghost sm" href="<?php echo Helper::url('VerifiedBadge/panel.php'); ?>&tab=edit&id=<?php echo intval($badge['id']); ?>">编辑</a>
                        <a class="vb-btn danger sm" href="<?php $vbSecurity->index('/action/verified-badge?do=delete&id=' . intval($badge['id'])); ?>" onclick="return confirm('确定删除该徽章吗？其关联的用户授予与申请记录将一并清除。');">删除</a>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ('create' === $tab) :
    $vbPreviewIcon = 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#c9d6cf" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="1.8"/><path d="m4.5 18 4.2-4.2c.5-.5 1.3-.5 1.8 0l3.6 3.6"/><path d="M14.5 14.5 16 13c.5-.5 1.3-.5 1.8 0l2 2"/></svg>');
    $vbCurrentIcon = ($editBadge && !empty($editBadge['icon_url'])) ? htmlspecialchars($editBadge['icon_url']) : '';
?>
    <div class="vb-card">
        <h3><?php echo $editBadge ? '编辑徽章：' . htmlspecialchars($editBadge['name']) : '新建徽章'; ?></h3>
        <form action="<?php $vbSecurity->index('/action/verified-badge?do=' . ($editBadge ? 'edit&id=' . intval($editBadge['id']) : 'create')); ?>" method="post" enctype="multipart/form-data">
            <div class="vb-field-row">
                <div class="vb-field">
                    <label>徽章名称<em>*</em></label>
                    <input type="text" name="name" maxlength="100" value="<?php echo $editBadge ? htmlspecialchars($editBadge['name']) : ''; ?>" placeholder="例如：认证作者">
                </div>
                <?php if (!$editBadge) : ?>
                <div class="vb-field">
                    <label>标识（slug）</label>
                    <input type="text" name="slug" maxlength="100" value="" placeholder="留空自动生成，例如 verified-author">
                    <div class="hint">仅允许字母、数字、下划线与中划线，需唯一。</div>
                </div>
                <?php endif; ?>
            </div>
            <div class="vb-field">
                <label>徽章描述</label>
                <textarea name="description" maxlength="255" placeholder="鼠标悬停时展示的说明文字"><?php echo $editBadge ? htmlspecialchars($editBadge['description']) : ''; ?></textarea>
            </div>
            <div class="vb-field-row">
                <div class="vb-field">
                    <label>上传图标<em>*</em></label>
                    <div class="vb-upload">
                        <input type="file" name="icon" id="vb-icon-file" class="vb-file-input" accept=".jpg,.jpeg,.png,.svg,image/jpeg,image/png,image/svg+xml">
                        <label class="vb-btn ghost" for="vb-icon-file">选择图标文件</label>
                        <span class="vb-file-name" id="vb-icon-file-name">未选择文件</span>
                    </div>
                    <?php if ($editBadge) : ?>
                        <div class="hint">留空则保留当前图标。</div>
                    <?php endif; ?>
                    <div class="hint">支持 JPG / PNG / SVG，最大 <?php echo max(1, intval(VerifiedBadge_Plugin::configData()->uploadSize)); ?> KB。</div>
                </div>
                <div class="vb-field">
                    <label>或填写图标地址</label>
                    <input type="text" name="icon_url" id="vb-icon-url" value="<?php echo $vbCurrentIcon; ?>" placeholder="https://example.com/badge.png">
                </div>
            </div>
            <div class="vb-icon-box">
                <span class="vb-icon-box-label">图标预览</span>
                <img id="vb-icon-preview" class="vb-icon-preview-img" src="<?php echo $vbCurrentIcon ? $vbCurrentIcon : $vbPreviewIcon; ?>" alt="图标预览">
            </div>
            <div class="vb-field vb-field-sm">
                <label>排序值</label>
                <input type="text" name="sort" value="<?php echo $editBadge ? intval($editBadge['sort']) : '0'; ?>" placeholder="数字越大越靠前">
                <div class="hint">数字越大，在列表与昵称旁展示越靠前。</div>
            </div>
            <div class="vb-submit">
                <button class="vb-btn main" type="submit"><?php echo $editBadge ? '保存修改' : '创建徽章'; ?></button>
                <a class="vb-btn ghost" href="<?php echo Helper::url('VerifiedBadge/panel.php'); ?>&tab=badges">返回列表</a>
            </div>
        </form>
    </div>
    <script>
    (function () {
        var preview = document.getElementById('vb-icon-preview');
        var file = document.getElementById('vb-icon-file');
        var url = document.getElementById('vb-icon-url');
        var fileName = document.getElementById('vb-icon-file-name');
        if (!preview) { return; }
        if (file) {
            file.addEventListener('change', function () {
                var f = file.files && file.files[0];
                if (!f) { return; }
                if (fileName) { fileName.textContent = f.name; }
                var reader = new FileReader();
                reader.onload = function (e) { preview.src = e.target.result; };
                reader.readAsDataURL(f);
            });
        }
        if (url) {
            url.addEventListener('input', function () {
                var v = url.value.trim();
                if (v) { preview.src = v; }
            });
        }
    })();
    </script>
<?php endif; ?>

<?php if ('grant' === $tab) :
    $allBadges = $vbDb->fetchAll($vbDb->select()->from('table.' . VerifiedBadge_Plugin::TABLE_BADGES)->order('sort', 'DESC')->order('id', 'ASC'));
    $grants = $vbDb->fetchAll($vbDb->select('ub.id AS ub_id', 'ub.is_primary', 'ub.created AS granted_at',
        'ub.user_id AS uid', 'ub.badge_id', 'u.screenName', 'u.name', 'b.name AS badge_name', 'b.icon_url')
        ->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES . ' AS ub')
        ->join('table.users AS u', 'u.uid = ub.user_id')
        ->join('table.' . VerifiedBadge_Plugin::TABLE_BADGES . ' AS b', 'b.id = ub.badge_id')
        ->order('ub.created', 'DESC')->limit(100));
?>
    <div class="vb-grid-2">
        <div class="vb-card">
            <h3>批量授予徽章</h3>
            <?php if (empty($allBadges)) : ?>
                <div class="vb-empty">请先创建徽章再进行授予。</div>
            <?php else : ?>
            <form action="<?php $vbSecurity->index('/action/verified-badge?do=grant'); ?>" method="post">
                <div class="vb-field">
                    <label>选择徽章<em>*</em></label>
                    <select name="badge_id">
                        <?php foreach ($allBadges as $badge) : ?>
                            <option value="<?php echo intval($badge['id']); ?>"><?php echo htmlspecialchars($badge['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="vb-field">
                    <label>授予用户<em>*</em></label>
                    <textarea name="users" placeholder="每行一个用户，支持 uid、用户名或邮箱，例如：&#10;admin@example.com&#10;demo_user"></textarea>
                    <div class="hint">支持批量授予，一行一个；已拥有该徽章的用户将自动跳过。</div>
                </div>
                <button class="vb-btn main" type="submit">授予徽章</button>
            </form>
            <?php endif; ?>
        </div>
        <div class="vb-card">
            <h3>最近授予 <small>最近 100 条</small></h3>
            <?php if (empty($grants)) : ?>
                <div class="vb-empty">暂无授予记录。</div>
            <?php else : ?>
            <table class="vb-table">
                <thead><tr><th>用户</th><th>徽章</th><th>主徽章</th><th class="num">授予时间</th><th>操作</th></tr></thead>
                <tbody>
                <?php foreach ($grants as $g) : ?>
                <tr>
                    <td><?php echo htmlspecialchars($g['screenName'] ? $g['screenName'] : $g['name']); ?></td>
                    <td><span class="vb-badge-name"><img class="vb-icon" src="<?php echo htmlspecialchars($g['icon_url']); ?>" alt=""><?php echo htmlspecialchars($g['badge_name']); ?></span></td>
                    <td><?php echo intval($g['is_primary']) ? '<span class="vb-tag primary">主</span>' : '<span class="vb-tag">-</span>'; ?></td>
                    <td class="num"><?php echo date('Y-m-d H:i', intval($g['granted_at'])); ?></td>
                    <td class="vb-actions">
                        <?php if (!intval($g['is_primary'])) : ?>
                        <a class="vb-btn primary sm" href="<?php $vbSecurity->index('/action/verified-badge?do=setPrimary&user_id=' . intval($g['uid']) . '&badge_id=' . intval($g['badge_id'])); ?>">设为主徽章</a>
                        <?php endif; ?>
                        <a class="vb-btn danger sm" href="<?php $vbSecurity->index('/action/verified-badge?do=revoke&id=' . intval($g['ub_id'])); ?>" onclick="return confirm('确定撤销该用户的此徽章吗？');">撤销</a>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ('apply' === $tab) :
    $pendingApplies = $vbDb->fetchAll($vbDb->select('a.*', 'u.screenName', 'u.name', 'u.mail', 'b.name AS badge_name', 'b.icon_url')
        ->from('table.' . VerifiedBadge_Plugin::TABLE_APPLY . ' AS a')
        ->join('table.users AS u', 'u.uid = a.user_id')
        ->join('table.' . VerifiedBadge_Plugin::TABLE_BADGES . ' AS b', 'b.id = a.badge_id')
        ->where('a.status = 0')->order('a.created', 'ASC'));
    $handledApplies = $vbDb->fetchAll($vbDb->select('a.*', 'u.screenName', 'u.name', 'b.name AS badge_name')
        ->from('table.' . VerifiedBadge_Plugin::TABLE_APPLY . ' AS a')
        ->join('table.users AS u', 'u.uid = a.user_id')
        ->join('table.' . VerifiedBadge_Plugin::TABLE_BADGES . ' AS b', 'b.id = a.badge_id')
        ->where('a.status != 0')->order('a.handled_at', 'DESC')->limit(100));
?>
    <div class="vb-card">
        <h3>待审核申请 <small><?php echo count($pendingApplies); ?> 条</small></h3>
        <?php if (empty($pendingApplies)) : ?>
            <div class="vb-empty">暂无待审核的申请。</div>
        <?php else : ?>
        <table class="vb-table">
            <thead><tr><th>用户</th><th>徽章</th><th>申请理由</th><th class="num">申请时间</th><th>操作</th></tr></thead>
            <tbody>
            <?php foreach ($pendingApplies as $a) : ?>
            <tr>
                <td><?php echo htmlspecialchars($a['screenName'] ? $a['screenName'] : $a['name']); ?><div class="vb-apply-reason" style="font-size:12px;color:#a0a6b2"><?php echo htmlspecialchars($a['mail']); ?></div></td>
                <td><span class="vb-badge-name"><img class="vb-icon" src="<?php echo htmlspecialchars($a['icon_url']); ?>" alt=""><?php echo htmlspecialchars($a['badge_name']); ?></span></td>
                <td class="vb-apply-reason"><?php echo htmlspecialchars($a['reason']); ?></td>
                <td class="num"><?php echo date('Y-m-d H:i', intval($a['created'])); ?></td>
                <td class="vb-actions">
                    <a class="vb-btn ok sm" href="<?php $vbSecurity->index('/action/verified-badge?do=applyApprove&id=' . intval($a['id'])); ?>">通过</a>
                    <a class="vb-btn danger sm" href="<?php $vbSecurity->index('/action/verified-badge?do=applyReject&id=' . intval($a['id'])); ?>" onclick="return confirm('确定拒绝该申请吗？');">拒绝</a>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <div class="vb-card">
        <h3>已处理申请 <small>最近 100 条</small></h3>
        <?php if (empty($handledApplies)) : ?>
            <div class="vb-empty">暂无已处理的申请。</div>
        <?php else : ?>
        <table class="vb-table">
            <thead><tr><th>用户</th><th>徽章</th><th>结果</th><th>处理备注</th><th class="num">处理时间</th><th>操作</th></tr></thead>
            <tbody>
            <?php foreach ($handledApplies as $a) : ?>
            <tr>
                <td><?php echo htmlspecialchars($a['screenName'] ? $a['screenName'] : $a['name']); ?></td>
                <td><?php echo htmlspecialchars($a['badge_name']); ?></td>
                <td><?php echo 1 === intval($a['status']) ? '<span class="vb-tag done">已通过</span>' : '<span class="vb-tag reject">已拒绝</span>'; ?></td>
                <td><?php echo htmlspecialchars($a['note']); ?></td>
                <td class="num"><?php echo date('Y-m-d H:i', intval($a['handled_at'])); ?></td>
                <td class="vb-actions"><a class="vb-btn danger sm" href="<?php $vbSecurity->index('/action/verified-badge?do=deleteApply&id=' . intval($a['id'])); ?>">删除</a></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ('records' === $tab) :
    $records = $vbDb->fetchAll($vbDb->select('ub.id', 'ub.is_primary', 'ub.created AS granted_at',
        'u.screenName', 'u.name', 'b.name AS badge_name', 'b.icon_url', 'g.screenName AS grantor')
        ->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES . ' AS ub')
        ->join('table.users AS u', 'u.uid = ub.user_id')
        ->join('table.' . VerifiedBadge_Plugin::TABLE_BADGES . ' AS b', 'b.id = ub.badge_id')
        ->join('table.users AS g', 'g.uid = ub.granted_by', Typecho_Db::LEFT_JOIN)
        ->order('ub.created', 'DESC')->limit(200));
?>
    <div class="vb-card">
        <h3>授予记录 <small>最近 200 条</small></h3>
        <?php if (empty($records)) : ?>
            <div class="vb-empty">暂无授予记录。</div>
        <?php else : ?>
        <table class="vb-table">
            <thead><tr><th>用户</th><th>徽章</th><th>主徽章</th><th>授予人</th><th class="num">授予时间</th><th>操作</th></tr></thead>
            <tbody>
            <?php foreach ($records as $r) : ?>
            <tr>
                <td><?php echo htmlspecialchars($r['screenName'] ? $r['screenName'] : $r['name']); ?></td>
                <td><span class="vb-badge-name"><img class="vb-icon" src="<?php echo htmlspecialchars($r['icon_url']); ?>" alt=""><?php echo htmlspecialchars($r['badge_name']); ?></span></td>
                <td><?php echo intval($r['is_primary']) ? '<span class="vb-tag primary">主</span>' : '<span class="vb-tag">-</span>'; ?></td>
                <td><?php echo htmlspecialchars($r['grantor']); ?></td>
                <td class="num"><?php echo date('Y-m-d H:i', intval($r['granted_at'])); ?></td>
                <td class="vb-actions"><a class="vb-btn danger sm" href="<?php $vbSecurity->index('/action/verified-badge?do=revoke&id=' . intval($r['id'])); ?>" onclick="return confirm('确定撤销该徽章吗？');">撤销</a></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
<?php endif; ?>

</div>
<?php include __TYPECHO_ROOT_DIR__ . '/admin/footer.php'; ?>
