<?php
/**
 * VerifiedBadge 前台申请组件
 *
 * 提供「/badge/apply」申请页面与「/action/verified-badge-apply」提交处理。
 */
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class VerifiedBadge_Apply extends Typecho_Widget implements Widget_ActionInterface
{
    /**
     * 申请提交处理
     */
    public function action()
    {
        $user = VerifiedBadge_Plugin::currentUser();
        // 需要登录用户
        $user->pass('subscriber');

        // CSRF 防护
        Helper::security()->protect();

        // 确保插件数据表存在（缺失时自动补建）
        if (!VerifiedBadge_Plugin::ensureTables()) {
            $this->redirectBack('插件数据表缺失且无法自动创建，请稍后再试');
            return;
        }

        $do = $this->request->get('do', 'apply');
        if ('cancel' === $do) {
            $this->cancelApply($user);
            return;
        }
        if ('settings' === $do) {
            $this->saveSettings($user);
            return;
        }
        $this->submitApply($user);
    }

    /**
     * 申请页面渲染
     */
    public function index()
    {
        $user = VerifiedBadge_Plugin::currentUser();
        $user->pass('subscriber');

        // 确保插件数据表存在（缺失时自动补建）
        if (!VerifiedBadge_Plugin::ensureTables()) {
            echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="' . Helper::options()->charset . '">'
                . '<title>系统提示</title></head><body style="font-family:sans-serif;padding:40px;text-align:center">'
                . '<p>插件数据表缺失且无法自动创建，请联系管理员检查数据库。</p></body></html>';
            return;
        }

        $db = Typecho_Db::get();
        $config = VerifiedBadge_Plugin::configData();
        $enableApply = '0' !== (string) $config->enableApply;

        // 当前用户已拥有的徽章
        $owned = VerifiedBadge_Plugin::badgesOf($user->uid);
        $ownedMap = [];
        foreach ($owned as $badge) {
            $ownedMap[$badge['id']] = true;
        }

        // 所有徽章类型
        $badges = $db->fetchAll($db->select()->from('table.' . VerifiedBadge_Plugin::TABLE_BADGES)
            ->order('sort', 'DESC')->order('id', 'ASC'));

        // 我的申请记录（关联徽章名称）
        $applies = $db->fetchAll($db->select('a.*', 'b.name AS badge_name', 'b.icon_url AS badge_icon')
            ->from('table.' . VerifiedBadge_Plugin::TABLE_APPLY . ' AS a')
            ->join('table.' . VerifiedBadge_Plugin::TABLE_BADGES . ' AS b', 'b.id = a.badge_id')
            ->where('a.user_id = ?', intval($user->uid))
            ->order('a.created', 'DESC'));

        $statusText = [0 => '待审核', 1 => '已通过', 2 => '已拒绝'];
        $security = Helper::security();
        $siteUrl = Helper::options()->siteUrl;

        echo '<!DOCTYPE html>';
        echo '<html lang="zh-CN"><head><meta charset="' . Helper::options()->charset . '">';
        echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<title>认证徽章申请 - ' . htmlspecialchars(Helper::options()->title) . '</title>';
        echo '<style>' . $this->pageCss() . VerifiedBadge_Plugin::renderCss() . '</style>';
        echo '</head><body>';
        echo '<div class="vba-wrap">';
        echo '<a class="vba-back" href="' . htmlspecialchars($siteUrl) . '">&larr; 返回首页</a>';
        echo '<header class="vba-header">';
        echo '<h1>认证徽章申请</h1>';
        echo '<p>申请你心仪的认证徽章，通过审核后即可在昵称旁展示。</p>';
        echo '</header>';

        if (!$enableApply) {
            echo '<div class="vba-empty">申请功能暂未开启，请稍后再试。</div>';
            echo '</div></body></html>';
            return;
        }

        // 徽章列表
        echo '<section class="vba-section"><h2>可申请的徽章</h2>';
        if (empty($badges)) {
            echo '<div class="vba-empty">暂无可申请的徽章。</div>';
        } else {
            echo '<div class="vba-grid">';
            foreach ($badges as $badge) {
                $bid = intval($badge['id']);
                $name = htmlspecialchars($badge['name']);
                $desc = htmlspecialchars($badge['description']);
                $icon = htmlspecialchars($badge['icon_url']);
                $isOwned = isset($ownedMap[$bid]);
                $pending = false;
                foreach ($applies as $apply) {
                    if (intval($apply['badge_id']) === $bid && 0 === intval($apply['status'])) {
                        $pending = true;
                        break;
                    }
                }

                echo '<div class="vba-card">';
                echo '<div class="vba-card-icon"><img src="' . $icon . '" alt="' . $name . '" loading="lazy"></div>';
                echo '<div class="vba-card-body">';
                echo '<h3>' . $name . '</h3>';
                echo '<p>' . ('' !== $desc ? $desc : '暂无描述') . '</p>';
                if ($isOwned) {
                    echo '<span class="vba-state owned">已获得</span>';
                } elseif ($pending) {
                    echo '<span class="vba-state pending">审核中</span>';
                } else {
                    echo '<form class="vba-apply-form" action="' . $security->getIndex('/action/verified-badge-apply') . '" method="post">';
                    echo '<input type="hidden" name="badge_id" value="' . $bid . '">';
                    echo '<input type="text" name="reason" maxlength="255" placeholder="申请理由（可选）">';
                    echo '<button type="submit">申请</button>';
                    echo '</form>';
                }
                echo '</div></div>';
            }
            echo '</div>';
        }
        echo '</section>';

        // 我的徽章
        echo '<section class="vba-section"><h2>我拥有的徽章</h2>';
        if (empty($owned)) {
            echo '<div class="vba-empty">你还没有获得任何徽章。</div>';
        } else {
            echo '<div class="vba-owned">';
            foreach ($owned as $badge) {
                $name = htmlspecialchars($badge['name']);
                $icon = htmlspecialchars($badge['icon_url']);
                echo '<span class="vba-owned-item" title="' . $name . '">'
                    . '<img src="' . $icon . '" alt="' . $name . '"><em>' . $name . '</em>'
                    . ($badge['is_primary'] ? '<i>主</i>' : '')
                    . '</span>';
            }
            echo '</div>';
        }
        echo '</section>';

        // 我的徽章设置（仅拥有徽章时显示）
        if (!empty($owned)) {
            $displayMode = VerifiedBadge_Plugin::userDisplayMode($user->uid);
            $primaryId = 0;
            foreach ($owned as $badge) {
                if ($badge['is_primary']) {
                    $primaryId = intval($badge['id']);
                    break;
                }
            }
            echo '<section class="vba-section"><h2>我的徽章设置</h2>';
            echo '<form class="vba-settings" action="' . $security->getIndex('/action/verified-badge-apply') . '" method="post">';
            echo '<input type="hidden" name="do" value="settings">';
            echo '<div class="vba-setting-row"><label>主徽章</label>';
            echo '<select name="primary_badge">';
            echo '<option value="0"' . (0 === $primaryId ? ' selected' : '') . '>不设置（默认展示第一枚）</option>';
            foreach ($owned as $badge) {
                $bid = intval($badge['id']);
                $selected = $bid === $primaryId ? ' selected' : '';
                echo '<option value="' . $bid . '"' . $selected . '>' . htmlspecialchars($badge['name']) . '</option>';
            }
            echo '</select></div>';
            echo '<div class="vba-setting-row"><label>展示模式</label><div class="vba-radio">';
            $modeOptions = [
                'site'    => '跟随站点设置',
                'all'     => '展示全部徽章',
                'primary' => '仅展示主徽章',
            ];
            foreach ($modeOptions as $val => $label) {
                $checked = $val === $displayMode ? ' checked' : '';
                echo '<label class="vba-radio-item"><input type="radio" name="display_mode" value="' . $val . '"' . $checked . '>'
                    . $label . '</label>';
            }
            echo '</div></div>';
            echo '<button class="vba-settings-btn" type="submit">保存设置</button>';
            echo '</form></section>';
        }

        // 申请记录
        echo '<section class="vba-section"><h2>我的申请记录</h2>';
        if (empty($applies)) {
            echo '<div class="vba-empty">暂无申请记录。</div>';
        } else {
            echo '<table class="vba-table"><thead><tr><th>徽章</th><th>申请理由</th><th>状态</th><th>申请时间</th><th>操作</th></tr></thead><tbody>';
            foreach ($applies as $apply) {
                $name = htmlspecialchars($apply['badge_name']);
                $reason = htmlspecialchars($apply['reason']);
                $status = intval($apply['status']);
                $time = date('Y-m-d H:i', intval($apply['created']));
                echo '<tr>';
                echo '<td>' . $name . '</td>';
                echo '<td>' . ('' !== $reason ? $reason : '-') . '</td>';
                echo '<td><span class="vba-state s' . $status . '">' . $statusText[$status] . '</span></td>';
                echo '<td>' . $time . '</td>';
                echo '<td>';
                if (0 === $status) {
                    echo '<a class="vba-cancel" href="' . $security->getIndex('/action/verified-badge-apply?do=cancel&id=' . intval($apply['id'])) . '">撤销申请</a>';
                } else {
                    echo '-';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</section>';

        echo '</div></body></html>';
    }

    /* ======================================================
     * 私有方法
     * ====================================================== */

    /**
     * 提交申请
     *
     * @param Typecho_Widget $user
     */
    private function submitApply($user)
    {
        $config = VerifiedBadge_Plugin::configData();
        if ('0' === (string) $config->enableApply) {
            $this->redirectBack('申请功能暂未开启');
        }

        $db = Typecho_Db::get();
        $badgeId = intval($this->request->get('badge_id', 0));
        $reason = trim($this->request->get('reason', ''));
        $uid = intval($user->uid);

        if ($badgeId <= 0) {
            $this->redirectBack('请选择要申请的徽章');
        }
        if (mb_strlen($reason, 'UTF-8') > 255) {
            $this->redirectBack('申请理由不能超过 255 个字符');
        }

        // 徽章必须存在
        $badge = $db->fetchRow($db->select('id')->from('table.' . VerifiedBadge_Plugin::TABLE_BADGES)
            ->where('id = ?', $badgeId));
        if (!$badge) {
            $this->redirectBack('徽章不存在');
        }

        // 已拥有该徽章则无需申请
        $owned = $db->fetchRow($db->select('id')->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)
            ->where('badge_id = ?', $badgeId)
            ->where('user_id = ?', $uid));
        if ($owned) {
            $this->redirectBack('你已经拥有该徽章');
        }

        // 防重复申请（待审核中不可重复提交）
        $pending = $db->fetchRow($db->select('id')->from('table.' . VerifiedBadge_Plugin::TABLE_APPLY)
            ->where('user_id = ?', $uid)
            ->where('badge_id = ?', $badgeId)
            ->where('status = 0'));
        if ($pending) {
            $this->redirectBack('该徽章正在审核中，请耐心等待');
        }

        $db->query($db->insert('table.' . VerifiedBadge_Plugin::TABLE_APPLY)->rows([
            'user_id'  => $uid,
            'badge_id' => $badgeId,
            'reason'   => $reason,
            'status'   => 0,
            'created'  => time(),
        ]));

        $this->redirectBack('申请已提交，请等待管理员审核', 'success');
    }

    /**
     * 撤销待审核申请
     *
     * @param Typecho_Widget $user
     */
    private function cancelApply($user)
    {
        $db = Typecho_Db::get();
        $id = intval($this->request->get('id', 0));
        if ($id > 0) {
            $db->query($db->delete('table.' . VerifiedBadge_Plugin::TABLE_APPLY)
                ->where('id = ?', $id)
                ->where('user_id = ?', intval($user->uid))
                ->where('status = 0'));
        }
        $this->redirectBack('申请已撤销', 'success');
    }

    /**
     * 保存用户的徽章展示设置（主徽章 + 展示模式）
     *
     * @param Typecho_Widget $user
     */
    private function saveSettings($user)
    {
        $db = Typecho_Db::get();
        $uid = intval($user->uid);

        $primaryBadgeId = intval($this->request->get('primary_badge', 0));
        $displayMode = (string) $this->request->get('display_mode', 'site');

        // 校验主徽章必须属于该用户
        if ($primaryBadgeId > 0) {
            $owned = $db->fetchRow($db->select('id')->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)
                ->where('badge_id = ?', $primaryBadgeId)
                ->where('user_id = ?', $uid));
            if (!$owned) {
                $this->redirectBack('无效的主徽章选择');
            }
        }

        if (!in_array($displayMode, ['site', 'all', 'primary'], true)) {
            $this->redirectBack('无效的展示模式');
        }

        VerifiedBadge_Plugin::saveUserSettings($uid, $primaryBadgeId, $displayMode);

        $this->redirectBack('设置已保存', 'success');
    }

    /**
     * 返回申请页
     *
     * @param string $msg
     * @param string $type
     */
    private function redirectBack($msg, $type = 'notice')
    {
        try {
            $url = Typecho_Router::url('verified-badge-apply');
        } catch (Exception $e) {
            $url = Helper::options()->index . 'badge/apply';
        }
        if ('' !== $msg) {
            Typecho_Widget::widget('Widget_Notice')->set($msg, $type);
        }
        $this->response->redirect($url);
    }

    /**
     * 申请页样式
     *
     * @return string
     */
    private function pageCss()
    {
        return <<<CSS
body{margin:0;padding:0;background:#f6f6f3;color:#2c2c2c;font-family:"Helvetica Neue","PingFang SC","Microsoft YaHei",sans-serif;-webkit-font-smoothing:antialiased}
.vba-wrap{max-width:860px;margin:0 auto;padding:40px 20px 60px}
.vba-back{display:inline-block;margin-bottom:24px;color:#8b8b8b;text-decoration:none;font-size:14px}
.vba-back:hover{color:#333}
.vba-header h1{font-size:28px;margin:0 0 8px}
.vba-header p{color:#777;margin:0 0 32px;font-size:14px}
.vba-section{background:#fff;border-radius:14px;padding:24px;margin-bottom:24px;box-shadow:0 1px 3px rgba(0,0,0,.06)}
.vba-section h2{font-size:16px;margin:0 0 18px;padding-bottom:12px;border-bottom:1px solid #f0f0ec}
.vba-empty{color:#999;font-size:14px;padding:12px 0;text-align:center}
.vba-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px}
.vba-card{display:flex;gap:14px;align-items:flex-start;border:1px solid #ecece8;border-radius:12px;padding:16px;transition:border-color .2s,box-shadow .2s}
.vba-card:hover{border-color:#d8d8d0;box-shadow:0 4px 14px rgba(0,0,0,.05)}
.vba-card-icon{flex:0 0 48px}
.vba-card-icon img{width:48px;height:48px;border-radius:50%;object-fit:contain;display:block}
.vba-card-body{flex:1;min-width:0}
.vba-card-body h3{margin:0 0 6px;font-size:15px}
.vba-card-body p{margin:0 0 12px;font-size:13px;color:#888;word-break:break-all}
.vba-apply-form{display:flex;gap:8px}
.vba-apply-form input[type=text]{flex:1;min-width:0;border:1px solid #ddd;border-radius:8px;padding:7px 10px;font-size:13px;outline:none}
.vba-apply-form input[type=text]:focus{border-color:#7d8ee8}
.vba-apply-form button{border:none;background:#5b6bd6;color:#fff;border-radius:8px;padding:7px 14px;font-size:13px;cursor:pointer;transition:background .2s}
.vba-apply-form button:hover{background:#4756c0}
.vba-state{display:inline-block;font-size:12px;padding:3px 10px;border-radius:20px}
.vba-state.owned{background:#e8f7ee;color:#2c8a55}
.vba-state.pending{background:#fff4e0;color:#c07d12}
.vba-state.s0{background:#fff4e0;color:#c07d12}
.vba-state.s1{background:#e8f7ee;color:#2c8a55}
.vba-state.s2{background:#fdeaea;color:#c0392b}
.vba-owned{display:flex;flex-wrap:wrap;gap:12px}
.vba-owned-item{display:inline-flex;align-items:center;gap:8px;background:#fafaf8;border:1px solid #eee;border-radius:20px;padding:6px 14px 6px 8px;font-size:13px}
.vba-owned-item img{width:22px;height:22px;border-radius:50%;object-fit:contain}
.vba-owned-item em{font-style:normal;color:#444}
.vba-owned-item i{font-style:normal;background:#5b6bd6;color:#fff;font-size:10px;border-radius:8px;padding:1px 6px}
.vba-table{width:100%;border-collapse:collapse;font-size:13px}
.vba-table th{text-align:left;color:#999;font-weight:500;padding:8px 10px;border-bottom:1px solid #f0f0ec}
.vba-table td{padding:10px;border-bottom:1px solid #f6f6f2;color:#444}
.vba-cancel{color:#c0392b;text-decoration:none}
.vba-settings{max-width:560px}
.vba-setting-row{margin-bottom:16px}
.vba-setting-row>label{display:block;font-size:13px;color:#666;margin-bottom:8px}
.vba-setting-row select{width:100%;box-sizing:border-box;border:1px solid #ddd;border-radius:8px;padding:9px 12px;font-size:13px;outline:none;background:#fff;color:#2c2c2c;height:auto;line-height:1.5}
.vba-setting-row select:focus{border-color:#7d8ee8}
.vba-radio{display:flex;flex-wrap:wrap;gap:10px}
.vba-radio-item{display:inline-flex;align-items:center;gap:6px;font-size:13px;color:#444;cursor:pointer;background:#fafaf8;border:1px solid #eee;border-radius:8px;padding:8px 12px;transition:border-color .2s,background .2s}
.vba-radio-item:has(input:checked){border-color:#7d8ee8;background:#f0f2ff}
.vba-radio-item input{margin:0}
.vba-settings-btn{border:none;background:#5b6bd6;color:#fff;border-radius:8px;padding:9px 20px;font-size:13px;cursor:pointer;transition:background .2s}
.vba-settings-btn:hover{background:#4756c0}
CSS;
    }
}
