<?php
/**
 * VerifiedBadge 后台动作处理器
 *
 * 所有后台操作均验证管理员权限并使用 CSRF 防护。
 */
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class VerifiedBadge_Action extends Typecho_Widget implements Widget_ActionInterface
{
    /**
     * 动作分发入口
     */
    public function action()
    {
        // 仅管理员可操作
        $user = VerifiedBadge_Plugin::currentUser();
        $user->pass('administrator');

        // CSRF 防护
        Helper::security()->protect();

        // 确保插件数据表存在（缺失时自动补建）
        if (!VerifiedBadge_Plugin::ensureTables()) {
            $this->notice('插件数据表缺失且无法自动创建，请检查数据库权限', 'error');
            return;
        }

        $request = $this->request;
        $do = $request->get('do');

        switch ($do) {
            case 'create':
                $this->createBadge($request);
                break;
            case 'edit':
                $this->editBadge($request);
                break;
            case 'delete':
                $this->deleteBadge($request);
                break;
            case 'grant':
                $this->grantBadge($request);
                break;
            case 'revoke':
                $this->revokeBadge($request);
                break;
            case 'setPrimary':
                $this->setPrimary($request);
                break;
            case 'applyApprove':
                $this->handleApply($request, 1);
                break;
            case 'applyReject':
                $this->handleApply($request, 2);
                break;
            case 'deleteApply':
                $this->deleteApply($request);
                break;
            default:
                $this->response->goBack();
        }
    }

    /* ======================================================
     * 徽章管理
     * ====================================================== */

    /**
     * 创建徽章
     *
     * @param Typecho_Widget_Request $request
     */
    private function createBadge($request)
    {
        $db = Typecho_Db::get();

        $name = trim($request->get('name', ''));
        $slug = trim($request->get('slug', ''));
        $description = trim($request->get('description', ''));
        $iconUrl = trim($request->get('icon_url', ''));

        // 图标地址安全校验：仅允许 http/https 链接（上传返回的路径也始终是完整 http(s) 地址）
        if ('' !== $iconUrl && !preg_match('#^https?://#i', $iconUrl)) {
            $this->notice('图标地址仅支持 http:// 或 https:// 链接', 'error');
            return;
        }

        if ('' === $name || mb_strlen($name, 'UTF-8') > 100) {
            $this->notice('徽章名称不能为空且不能超过 100 个字符', 'error');
        }
        if (mb_strlen($description, 'UTF-8') > 255) {
            $this->notice('徽章描述不能超过 255 个字符', 'error');
        }

        // slug 规范化并保证唯一
        if ('' === $slug) {
            $slug = $name;
        }
        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $slug);
        if ('' === $slug) {
            $slug = 'badge-' . time();
        }
        $exists = $db->fetchRow($db->select('id')->from('table.' . VerifiedBadge_Plugin::TABLE_BADGES)
            ->where('slug = ?', $slug));
        if ($exists) {
            $this->notice('徽章标识（slug）已存在，请更换', 'error');
        }

        // 图标：优先上传，其次外部 URL
        if ('' === $iconUrl) {
            try {
                $iconUrl = VerifiedBadge_Plugin::handleUpload();
            } catch (Exception $e) {
                $this->notice($e->getMessage(), 'error');
            }
        }
        if ('' === $iconUrl) {
            $this->notice('请上传徽章图标或填写图标地址', 'error');
        }

        $db->query($db->insert('table.' . VerifiedBadge_Plugin::TABLE_BADGES)->rows([
            'name'        => $name,
            'slug'        => $slug,
            'description' => $description,
            'icon_url'    => $iconUrl,
            'sort'        => intval($request->get('sort', 0)),
            'created'     => time(),
        ]));

        $this->notice('徽章创建成功', 'success');
    }

    /**
     * 编辑徽章
     *
     * @param Typecho_Widget_Request $request
     */
    private function editBadge($request)
    {
        $db = Typecho_Db::get();
        $badgeId = intval($request->get('id', 0));
        $badge = $db->fetchRow($db->select()->from('table.' . VerifiedBadge_Plugin::TABLE_BADGES)
            ->where('id = ?', $badgeId));
        if (!$badge) {
            $this->notice('徽章不存在', 'error');
        }

        $name = trim($request->get('name', ''));
        $description = trim($request->get('description', ''));
        $iconUrl = trim($request->get('icon_url', ''));

        // 图标地址安全校验：仅允许 http/https 链接
        if ('' !== $iconUrl && !preg_match('#^https?://#i', $iconUrl)) {
            $this->notice('图标地址仅支持 http:// 或 https:// 链接', 'error');
            return;
        }

        if ('' === $name || mb_strlen($name, 'UTF-8') > 100) {
            $this->notice('徽章名称不能为空且不能超过 100 个字符', 'error');
        }

        // 新图标：优先上传新文件，其次外部 URL，最后保留原图标
        $hasNewFile = isset($_FILES['icon'])
            && UPLOAD_ERR_NO_FILE !== intval($_FILES['icon']['error'])
            && !empty($_FILES['icon']['tmp_name']);
        if ($hasNewFile) {
            try {
                $iconUrl = VerifiedBadge_Plugin::handleUpload();
            } catch (Exception $e) {
                $this->notice($e->getMessage(), 'error');
            }
        } elseif ('' === $iconUrl) {
            $iconUrl = $badge['icon_url'];
        }

        $db->query($db->update('table.' . VerifiedBadge_Plugin::TABLE_BADGES)->rows([
            'name'        => $name,
            'description' => $description,
            'icon_url'    => $iconUrl,
            'sort'        => intval($request->get('sort', $badge['sort'])),
        ])->where('id = ?', $badgeId));

        $this->notice('徽章修改成功', 'success');
    }

    /**
     * 删除徽章（同步清理用户关联与申请记录）
     *
     * @param Typecho_Widget_Request $request
     */
    private function deleteBadge($request)
    {
        $db = Typecho_Db::get();
        $badgeId = intval($request->get('id', 0));
        if ($badgeId <= 0) {
            $this->notice('参数错误', 'error');
        }

        $db->query($db->delete('table.' . VerifiedBadge_Plugin::TABLE_BADGES)->where('id = ?', $badgeId));
        $db->query($db->delete('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)->where('badge_id = ?', $badgeId));
        $db->query($db->delete('table.' . VerifiedBadge_Plugin::TABLE_APPLY)->where('badge_id = ?', $badgeId));

        VerifiedBadge_Plugin::clearCache();
        $this->notice('徽章已删除', 'success');
    }

    /* ======================================================
     * 授予 / 撤销
     * ====================================================== */

    /**
     * 授予徽章（支持批量：每行一个 uid / 用户名 / 邮箱）
     *
     * @param Typecho_Widget_Request $request
     */
    private function grantBadge($request)
    {
        $db = Typecho_Db::get();
        $badgeId = intval($request->get('badge_id', 0));
        $users = trim($request->get('users', ''));

        if ($badgeId <= 0) {
            $this->notice('请选择要授予的徽章', 'error');
        }
        $badge = $db->fetchRow($db->select('id')->from('table.' . VerifiedBadge_Plugin::TABLE_BADGES)
            ->where('id = ?', $badgeId));
        if (!$badge) {
            $this->notice('徽章不存在', 'error');
        }

        // 解析用户输入
        $uids = [];
        foreach (preg_split('/[\r\n,，\s]+/', $users) as $item) {
            $item = trim($item);
            if ('' === $item) {
                continue;
            }
            $uid = $this->resolveUid($db, $item);
            if ($uid > 0) {
                $uids[$uid] = $uid;
            }
        }

        if (empty($uids)) {
            $this->notice('未找到有效的用户（支持 uid、用户名或邮箱）', 'error');
        }

        $currentUid = intval(VerifiedBadge_Plugin::currentUser()->uid);
        $granted = 0;
        $skipped = 0;
        foreach ($uids as $uid) {
            $exists = $db->fetchRow($db->select('id')->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)
                ->where('badge_id = ?', $badgeId)
                ->where('user_id = ?', $uid));
            if ($exists) {
                $skipped++;
                continue;
            }
            $db->query($db->insert('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)->rows([
                'badge_id'   => $badgeId,
                'user_id'    => $uid,
                'is_primary' => 0,
                'granted_by' => $currentUid,
                'created'    => time(),
            ]));
            $granted++;
        }

        VerifiedBadge_Plugin::clearCache();
        $this->notice('成功授予 ' . $granted . ' 个用户' . ($skipped > 0 ? '，跳过 ' . $skipped . ' 个已拥有该徽章的用户' : ''), 'success');
    }

    /**
     * 撤销徽章
     *
     * @param Typecho_Widget_Request $request
     */
    private function revokeBadge($request)
    {
        $db = Typecho_Db::get();
        $id = intval($request->get('id', 0));
        if ($id <= 0) {
            $this->notice('参数错误', 'error');
        }

        $row = $db->fetchRow($db->select('user_id')->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)
            ->where('id = ?', $id));
        if ($row) {
            $db->query($db->delete('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)->where('id = ?', $id));
            VerifiedBadge_Plugin::clearCache(intval($row['user_id']));
        }

        $this->notice('徽章已撤销', 'success');
    }

    /**
     * 后台设置指定用户的主徽章
     *
     * @param Typecho_Widget_Request $request
     */
    private function setPrimary($request)
    {
        $db = Typecho_Db::get();
        $userId = intval($request->get('user_id', 0));
        $badgeId = intval($request->get('badge_id', 0));
        if ($userId <= 0 || $badgeId <= 0) {
            $this->notice('参数错误', 'error');
        }

        $owns = $db->fetchRow($db->select('id')->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)
            ->where('user_id = ?', $userId)
            ->where('badge_id = ?', $badgeId));
        if (!$owns) {
            $this->notice('该用户未拥有此徽章', 'error');
        }

        $db->query($db->update('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)
            ->rows(['is_primary' => 0])
            ->where('user_id = ?', $userId));
        $db->query($db->update('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)
            ->rows(['is_primary' => 1])
            ->where('user_id = ?', $userId)
            ->where('badge_id = ?', $badgeId));

        VerifiedBadge_Plugin::clearCache($userId);
        $this->notice('主徽章已更新', 'success');
    }

    /* ======================================================
     * 申请审核
     * ====================================================== */

    /**
     * 处理申请（通过 / 拒绝）
     *
     * @param Typecho_Widget_Request $request
     * @param int                    $status 1 通过 / 2 拒绝
     */
    private function handleApply($request, $status)
    {
        $db = Typecho_Db::get();
        $applyId = intval($request->get('id', 0));
        $apply = $db->fetchRow($db->select()->from('table.' . VerifiedBadge_Plugin::TABLE_APPLY)
            ->where('id = ?', $applyId));
        if (!$apply) {
            $this->notice('申请记录不存在', 'error');
        }

        $rows = [
            'status'     => $status,
            'handled_by' => intval(VerifiedBadge_Plugin::currentUser()->uid),
            'handled_at' => time(),
            'note'       => trim($request->get('note', '')),
        ];

        if (1 === $status) {
            // 通过申请：授予徽章
            $badgeId = intval($apply['badge_id']);
            $userId = intval($apply['user_id']);
            $exists = $db->fetchRow($db->select('id')->from('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)
                ->where('badge_id = ?', $badgeId)
                ->where('user_id = ?', $userId));
            if (!$exists) {
                $db->query($db->insert('table.' . VerifiedBadge_Plugin::TABLE_USER_BADGES)->rows([
                    'badge_id'   => $badgeId,
                    'user_id'    => $userId,
                    'is_primary' => 0,
                    'granted_by' => $rows['handled_by'],
                    'created'    => time(),
                ]));
            }
            VerifiedBadge_Plugin::clearCache($userId);
        }

        $db->query($db->update('table.' . VerifiedBadge_Plugin::TABLE_APPLY)->rows($rows)
            ->where('id = ?', $applyId));

        $this->notice(1 === $status ? '已通过该申请并授予徽章' : '已拒绝该申请', 'success');
    }

    /**
     * 删除申请记录
     *
     * @param Typecho_Widget_Request $request
     */
    private function deleteApply($request)
    {
        $db = Typecho_Db::get();
        $applyId = intval($request->get('id', 0));
        if ($applyId > 0) {
            $db->query($db->delete('table.' . VerifiedBadge_Plugin::TABLE_APPLY)->where('id = ?', $applyId));
        }
        $this->notice('申请记录已删除', 'success');
    }

    /* ======================================================
     * 私有工具
     * ====================================================== */

    /**
     * 解析用户标识为 uid（支持 uid / 用户名 / 邮箱）
     *
     * @param Typecho_Db $db
     * @param string     $item
     * @return int
     */
    private function resolveUid($db, $item)
    {
        if (ctype_digit($item)) {
            return intval($item);
        }

        $row = $db->fetchRow($db->select('uid')->from('table.users')
            ->where('name = ?', $item)->limit(1));
        if ($row) {
            return intval($row['uid']);
        }

        $row = $db->fetchRow($db->select('uid')->from('table.users')
            ->where('mail = ?', $item)->limit(1));
        return $row ? intval($row['uid']) : 0;
    }

    /**
     * 输出提示并返回上一页
     *
     * @param string $msg
     * @param string $type notice / success / error
     */
    private function notice($msg, $type = 'notice')
    {
        Typecho_Widget::widget('Widget_Notice')->set($msg, $type);
        $this->response->goBack();
    }
}
