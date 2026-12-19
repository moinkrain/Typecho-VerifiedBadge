<?php
/**
 * VerifiedBadge 认证徽章
 *
 * 为 Typecho 提供完整的认证徽章解决方案：
 * 管理员可创建多种徽章类型、上传自定义图标（JPG/PNG/SVG）、批量授予/撤销用户徽章、
 * 记录授予历史；用户在昵称旁展示徽章、选择主徽章并可在线提交认证申请。
 *
 * @package VerifiedBadge
 * @author  lbdhi
 * @link    https://lbdhi.com/
 * @since   1.0.0
 * @version 1.0.0
 */
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/* ======================================================
 * 调试辅助（可选开启）
 *
 * 在 config.inc.php 中临时添加：
 *     define('__VERIFIEDBADGE_DEBUG__', true);
 * 即可将未捕获异常以「类型 / 信息 / 位置 / 堆栈」形式直接输出在页面上，
 * 用于定位 Server Error / 500 的真实原因。排查完成后请删除该常量。
 * ====================================================== */
if (defined('__VERIFIEDBADGE_DEBUG__') && __VERIFIEDBADGE_DEBUG__) {
    $vbDebugPrev = set_exception_handler(function (\Throwable $vbDebugEx) use (&$vbDebugPrev) {
        echo '<div style="margin:24px auto;max-width:860px;padding:18px 20px;border:1px solid #c33;'
            . 'border-left:5px solid #c33;border-radius:8px;background:#fffdfd;color:#333;'
            . 'font:13px/1.7 Consolas,Menlo,monospace;white-space:pre-wrap;word-break:break-all">'
            . '<b style="color:#c33;font-size:14px">VerifiedBadge 调试信息</b>' . "\n\n"
            . '类型: ' . get_class($vbDebugEx) . "\n"
            . '信息: ' . htmlspecialchars($vbDebugEx->getMessage()) . "\n"
            . '位置: ' . htmlspecialchars($vbDebugEx->getFile() . ':' . $vbDebugEx->getLine()) . "\n\n"
            . '堆栈:' . "\n" . htmlspecialchars($vbDebugEx->getTraceAsString())
            . '</div>';
        if (is_callable($vbDebugPrev)) {
            call_user_func($vbDebugPrev, $vbDebugEx);
        }
        exit(1);
    });
}

class VerifiedBadge_Plugin implements Typecho_Plugin_Interface
{
    /** 徽章类型表 */
    const TABLE_BADGES = 'verified_badges';

    /** 用户徽章关联表 */
    const TABLE_USER_BADGES = 'verified_user_badges';

    /** 申请记录表 */
    const TABLE_APPLY = 'verified_apply';

    /** 用户展示设置表（每用户独立展示模式） */
    const TABLE_SETTINGS = 'verified_badge_settings';

    /** 徽章图标存储目录（相对 uploads 目录） */
    const UPLOAD_SUB_DIR = 'verified-badge';

    /** 运行时缓存：uid => 徽章数组 */
    private static $badgeCache = [];

    /** 待批量预取的 uid 集合 */
    private static $prefetchUids = [];

    /** 运行时缓存：uid => 用户自定义展示模式 */
    private static $displayModeCache = [];

    /* ======================================================
     * 插件生命周期
     * ====================================================== */

    /**
     * 启用插件
     *
     * @return string
     */
    public static function activate()
    {
        // 诊断增强：启用流程后续由 Typecho 核心继续执行 config()/personalConfig()，
        // 其中任何未捕获异常都会以笼统的「Server Error」呈现。此处注册临时异常处理器，
        // 让真实错误（类型/信息/位置/堆栈）直接显示在页面上，便于定位问题；启用成功时不触发。
        set_exception_handler(function ($vbEx) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>VerifiedBadge 启用诊断</title></head>'
                . '<body style="font:14px/1.6 sans-serif;padding:30px;background:#f6f7f9">'
                . '<div style="max-width:900px;margin:0 auto;background:#fff;border:1px solid #f0d4d4;border-radius:12px;padding:24px">'
                . '<h2 style="margin:0 0 12px;color:#c0392b">启用插件时发生错误（HTTP 500）</h2>'
                . '<p style="margin:4px 0"><strong>类型：</strong>' . htmlspecialchars(get_class($vbEx)) . '</p>'
                . '<p style="margin:4px 0"><strong>信息：</strong>' . htmlspecialchars($vbEx->getMessage()) . '</p>'
                . '<p style="margin:4px 0"><strong>位置：</strong>' . htmlspecialchars($vbEx->getFile() . ':' . $vbEx->getLine()) . '</p>'
                . '<pre style="margin:12px 0 0;background:#f7f8fa;padding:12px;border-radius:8px;overflow:auto;font-size:12px;line-height:1.5">'
                . htmlspecialchars($vbEx->getTraceAsString()) . '</pre></div></body></html>';
            exit;
        });

        self::installTables();
        // 校验数据表是否真正就绪，建表失败时在启用提示中给出真实原因
        $tablesOk = self::ensureTables();

        // 确保个人配置记录存在，避免启用后访问个人资料页（profile.php）时核心抛 500
        self::ensurePersonalConfigRecord();

        // 前台展示钩子
        Typecho_Plugin::factory('Widget_Abstract_Contents')->filter = ['VerifiedBadge_Plugin', 'contentsFilter'];
        Typecho_Plugin::factory('Widget_Abstract_Comments')->filter = ['VerifiedBadge_Plugin', 'commentsFilter'];
        Typecho_Plugin::factory('Widget_Abstract_Users')->filter = ['VerifiedBadge_Plugin', 'usersFilter'];
        // 页面底部输出样式：Typecho 1.2 使用 footer 钩子，1.3 使用 callFooter 钩子
        Typecho_Plugin::factory('Widget_Archive')->footer = ['VerifiedBadge_Plugin', 'frontendAssets'];
        Typecho_Plugin::factory('Widget_Archive')->callFooter = ['VerifiedBadge_Plugin', 'frontendAssets'];
        Typecho_Plugin::factory('Widget_Users_Author')->___badges = ['VerifiedBadge_Plugin', 'authorBadges'];
        Typecho_Plugin::factory('Widget_Users_Profile')->___badges = ['VerifiedBadge_Plugin', 'authorBadges'];
        // 后台个人资料页底部钩子：在左侧栏昵称旁展示当前用户的认证徽章
        Typecho_Plugin::factory('admin/profile.php')->bottom = ['VerifiedBadge_Plugin', 'profileBottom'];

        // 后台菜单与面板
        $menuIndex = Helper::addMenu('VerifiedBadge');
        Helper::addPanel($menuIndex, 'VerifiedBadge/panel.php', '徽章管理', '认证徽章', 'administrator');

        // 后台动作分发
        Helper::addAction('verified-badge', 'VerifiedBadge_Action');
        // 前台申请动作分发
        Helper::addAction('verified-badge-apply', 'VerifiedBadge_Apply');
        // 前台申请页面路由
        Helper::addRoute('verified-badge-apply', '/badge/apply', 'VerifiedBadge_Apply', 'index');

        if ($tablesOk) {
            return '认证徽章插件已启用，请前往「管理后台 -> 控制台 -> 徽章管理」创建徽章并授予用户。';
        }

        return '认证徽章插件已启用，但插件数据表创建失败（' . self::$ensureTablesError
            . '）。请检查数据库账户是否拥有 CREATE 权限，然后进入「徽章管理」页面重试自动建表。';
    }

    /**
     * 禁用插件（保留数据表与已上传的图标）
     */
    public static function deactivate()
    {
        Helper::removeAction('verified-badge');
        Helper::removeAction('verified-badge-apply');
        Helper::removeRoute('verified-badge-apply');
        $menuIndex = Helper::removeMenu('VerifiedBadge');
        Helper::removePanel($menuIndex, 'VerifiedBadge/panel.php');
    }

    /**
     * 插件配置面板
     *
     * @param Typecho_Widget_Helper_Form $form
     */
    public static function config(Typecho_Widget_Helper_Form $form)
    {
        $displayMode = new Typecho_Widget_Helper_Form_Element_Radio(
            'displayMode',
            [
                'all'     => '展示全部徽章',
                'primary' => '仅展示主徽章',
            ],
            'all',
            '展示模式',
            '选择在昵称旁展示用户拥有的全部徽章，或仅展示用户选定的主徽章。'
        );
        $form->addInput($displayMode);

        $enableApply = new Typecho_Widget_Helper_Form_Element_Radio(
            'enableApply',
            [
                '1' => '开启',
                '0' => '关闭',
            ],
            '1',
            '用户徽章申请',
            '是否允许用户在前台申请认证徽章。'
        );
        $form->addInput($enableApply);

        $uploadSize = new Typecho_Widget_Helper_Form_Element_Text(
            'uploadSize',
            null,
            '512',
            '图标大小限制（KB）',
            '上传徽章图标的最大体积，单位 KB，默认 512（即 0.5MB）。'
        );
        $form->addInput($uploadSize);

        // 注：保存按钮由 Typecho 核心在设置页自动添加，插件无需（也不应）重复添加。

        // 兼容修复：Typecho 核心在本方法返回后会执行 $this->options->plugin('VerifiedBadge') 读取配置，
        // 若 options 表缺少 plugin:VerifiedBadge 记录（插件升级、配置被清理等场景），会抛出
        // 「插件的配置信息没有找到」并导致设置页 500。此处检测到缺失/损坏时自动补写默认配置，
        // 并同步注入本次请求的 Options 缓存，保证设置页能正常打开。
        self::ensureConfigRecord($form);
    }

    /**
     * 确保插件配置记录存在且有效
     *
     * Typecho 核心 Widget\Plugins\Config::config() 在本插件 config() 返回后会调用
     * $this->options->plugin('VerifiedBadge') 读取配置，而 Options 组件在请求开始时已将
     * 全部选项载入内存缓存，因此仅向数据库补写记录还不够，还需同步注入当前请求的 Options
     * 缓存（Helper::options() 与核心的 $this->options 是同一实例），避免核心读取时抛出
     * 「插件的配置信息没有找到」导致设置页 500。
     *
     * @param Typecho_Widget_Helper_Form $form
     */
    private static function ensureConfigRecord(Typecho_Widget_Helper_Form $form)
    {
        $optionName = 'plugin:VerifiedBadge';

        try {
            $db = Typecho_Db::get();
            $row = $db->fetchRow($db->select()->from('table.options')
                ->where('name = ?', $optionName)
                ->where('user = 0'));

            $stored = self::parseConfigValue(isset($row['value']) ? $row['value'] : '');
            $defaults = self::configDefaults($form);

            $fixed = null;
            if (null === $stored) {
                // 记录缺失或内容无法解析：用表单默认值重建
                $fixed = $defaults;
            } else {
                // 剔除历史遗留键、补齐缺失键，避免核心回填时 getInput() 返回 null 报错
                $filtered = array_intersect_key($stored, $defaults);
                if (count($filtered) !== count($stored) || count($filtered) !== count($defaults)) {
                    $fixed = array_merge($defaults, $filtered);
                }
            }

            if (null === $fixed) {
                return;
            }

            // 注意：必须用 JSON 格式存储。Typecho 1.3 核心在「启用插件」「保存设置」时通过
            // configPlugin() 用 json_decode + array_merge 合并既有配置；若用 serialize() 存储，
            // json_decode 会得到 null，array_merge(null, ...) 在 PHP 8 下抛出 TypeError → Server Error。
            $encoded = json_encode($fixed);

            if (empty($row)) {
                $db->query($db->insert('table.options')->rows([
                    'name'  => $optionName,
                    'value' => $encoded,
                    'user'  => 0,
                ]));
            } else {
                $db->query($db->update('table.options')->rows(['value' => $encoded])
                    ->where('name = ?', $optionName)
                    ->where('user = 0'));
            }

            Helper::options()->{$optionName} = $encoded;
        } catch (Exception $e) {
            // 数据库不可用等极端情况：保持原样，交由核心处理，不在设置页吞掉真实错误
        }
    }

    /**
     * 解析已存储的插件配置值
     *
     * @param mixed $raw
     * @return array|null 解析成功返回数组，否则返回 null
     */
    private static function parseConfigValue($raw)
    {
        if (empty($raw)) {
            return null;
        }

        $data = @unserialize($raw);
        if (is_array($data)) {
            return $data;
        }

        $data = @json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /**
     * 从配置表单提取默认值（剔除无 name 的提交按钮项）
     *
     * @param Typecho_Widget_Helper_Form $form
     * @return array
     */
    private static function configDefaults(Typecho_Widget_Helper_Form $form)
    {
        $defaults = [];
        foreach ($form->getValues() as $key => $val) {
            if ('' !== (string) $key) {
                $defaults[$key] = $val;
            }
        }
        return $defaults;
    }

    /**
     * 确保个人配置记录存在（修复 profile.php 500）
     *
     * Typecho 核心 Widget\Users\Profile::personalForm() 在调用插件 personalConfig() 之后，
     * 会执行 $this->options->personalPlugin('VerifiedBadge') 读取 options 表
     * _plugin:VerifiedBadge（user=0）记录；该记录不存在或无法解析时会抛出
     * 「插件VerifiedBadge的配置信息没有找到」导致个人资料页 500。
     *
     * 由于本插件实现了 personalConfigHandle()，核心在保存个人设置时不会写入 _plugin: 记录
     * （个人设置由插件自行存放到徽章数据表），因此需要在此主动补写一条空配置记录，
     * 并同步注入当前请求的 Options 缓存，保证 personalPlugin() 能正常读取。
     */
    private static function ensurePersonalConfigRecord()
    {
        try {
            $optionName = '_plugin:VerifiedBadge';
            $db = Typecho_Db::get();
            $row = $db->fetchRow($db->select()->from('table.options')
                ->where('name = ?', $optionName)
                ->where('user = 0'));

            $encoded = '{}';
            if (!empty($row)) {
                // 已有记录：内容损坏则重建，否则原样保留（不覆盖已保存的个人设置）
                if (null === self::parseConfigValue(isset($row['value']) ? $row['value'] : '')) {
                    $db->query($db->update('table.options')->rows(['value' => $encoded])
                        ->where('name = ?', $optionName)
                        ->where('user = 0'));
                } else {
                    $encoded = $row['value'];
                }
            } else {
                $db->query($db->insert('table.options')->rows([
                    'name'  => $optionName,
                    'value' => $encoded,
                    'user'  => 0,
                ]));
            }

            // 注入当前请求的 Options 缓存（Helper::options() 与核心 $this->options 是同一实例）
            Helper::options()->{$optionName} = $encoded;
        } catch (\Throwable $e) {
            // 极端情况（数据库不可用等）静默降级
        }
    }

    /**
     * 个人配置面板：选择主徽章
     *
     * @param Typecho_Widget_Helper_Form $form
     */
    public static function personalConfig(Typecho_Widget_Helper_Form $form)
    {
        try {
            // 自愈补写个人配置记录，避免核心 personalPlugin() 因缺少记录抛出 500
            self::ensurePersonalConfigRecord();

            $user = self::currentUser();
            if (!$user->hasLogin()) {
                return;
            }

            $badges = self::badgesOf($user->uid);
            if (empty($badges)) {
                $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
                    'primaryBadge',
                    null,
                    '',
                    '主徽章',
                    '你目前还没有获得任何徽章，暂时无法设置主徽章。'
                ));
                return;
            }

            $options = [];
            $default = 0;
            foreach ($badges as $badge) {
                // 选项文字后带上徽章图标（Radio 选项标签经 Layout::html() 原样输出，可安全嵌入 <img>）
                $name = htmlspecialchars($badge['name']);
                $icon = htmlspecialchars($badge['icon_url']);
                $iconHtml = '';
                if ('' !== $icon) {
                    $iconHtml = '<img src="' . $icon . '" alt=""'
                        . ' style="width:18px;height:18px;border-radius:4px;object-fit:contain;'
                        . 'vertical-align:-4px;margin-left:6px">';
                }
                $options[$badge['id']] = $name . $iconHtml;
                if ($badge['is_primary']) {
                    $default = $badge['id'];
                }
            }
            if (0 === $default) {
                $default = $badges[0]['id'];
            }

            $form->addInput(new Typecho_Widget_Helper_Form_Element_Radio(
                'primaryBadge',
                $options,
                $default,
                '主徽章',
                '选择在昵称旁优先展示的徽章（当站点开启「仅展示主徽章」时生效）。'
            ));
        } catch (\Throwable $e) {
            // 个人设置区块异常时静默降级，避免影响个人资料页正常渲染
        }
    }

    /**
     * 保存个人配置：将主徽章选择写入数据库
     *
     * @param array $settings
     * @param bool  $isInit
     */
    public static function personalConfigHandle($settings, $isInit = false)
    {
        try {
            $user = self::currentUser();
            if (!$user->hasLogin() || empty($settings['primaryBadge'])) {
                return;
            }

            $badgeId = intval($settings['primaryBadge']);
            $uid = intval($user->uid);
            self::savePrimaryBadge($uid, $badgeId);
        } catch (\Throwable $e) {
            // 保存主徽章失败时静默降级，不阻断个人资料页
        }
    }

    /**
     * 设置用户主徽章（仅当用户确实拥有该徽章时生效）
     *
     * @param int $uid
     * @param int $badgeId
     * @return void
     */
    public static function savePrimaryBadge($uid, $badgeId)
    {
        $uid = intval($uid);
        $badgeId = intval($badgeId);
        if ($uid <= 0 || $badgeId <= 0) {
            return;
        }

        $db = Typecho_Db::get();
        // 先清除该用户的所有主徽章标记
        $db->query($db->update('table.' . self::TABLE_USER_BADGES)
            ->rows(['is_primary' => 0])
            ->where('user_id = ?', $uid));

        // 设置新的主徽章（仅当该用户确实拥有此徽章）
        $db->query($db->update('table.' . self::TABLE_USER_BADGES)
            ->rows(['is_primary' => 1])
            ->where('user_id = ?', $uid)
            ->where('badge_id = ?', $badgeId));

        // 失效缓存
        self::clearCache($uid);
    }

    /**
     * 读取用户自定义展示模式
     *
     * @param int $uid
     * @return string 'all' / 'primary' / 'site'（site 表示跟随站点设置）
     */
    public static function userDisplayMode($uid)
    {
        $uid = intval($uid);
        if ($uid <= 0) {
            return 'site';
        }
        if (array_key_exists($uid, self::$displayModeCache)) {
            return self::$displayModeCache[$uid];
        }

        $mode = 'site';
        try {
            $db = Typecho_Db::get();
            $row = $db->fetchRow($db->select('display_mode')
                ->from('table.' . self::TABLE_SETTINGS)
                ->where('user_id = ?', $uid));
            if ($row && in_array($row['display_mode'], ['all', 'primary', 'site'], true)) {
                $mode = $row['display_mode'];
            }
        } catch (\Throwable $e) {
            // 设置表缺失时按「跟随站点设置」处理
        }
        self::$displayModeCache[$uid] = $mode;
        return $mode;
    }

    /**
     * 解析用户最终展示模式：用户自定义优先，否则跟随站点配置
     *
     * @param int $uid
     * @return string 'all' / 'primary'
     */
    public static function displayModeFor($uid)
    {
        $mode = self::userDisplayMode($uid);
        if (in_array($mode, ['all', 'primary'], true)) {
            return $mode;
        }
        return self::configData()->displayMode;
    }

    /**
     * 保存用户的徽章展示设置（主徽章 + 展示模式）
     *
     * @param int    $uid
     * @param int    $primaryBadgeId 主徽章 id，0 表示不修改
     * @param string $displayMode    'site' / 'all' / 'primary'
     * @return void
     */
    public static function saveUserSettings($uid, $primaryBadgeId, $displayMode)
    {
        $uid = intval($uid);
        if ($uid <= 0) {
            return;
        }

        if (intval($primaryBadgeId) > 0) {
            self::savePrimaryBadge($uid, $primaryBadgeId);
        }

        if (!in_array($displayMode, ['site', 'all', 'primary'], true)) {
            return;
        }

        $db = Typecho_Db::get();
        try {
            $exists = $db->fetchRow($db->select('user_id')
                ->from('table.' . self::TABLE_SETTINGS)
                ->where('user_id = ?', $uid));
            if ($exists) {
                $db->query($db->update('table.' . self::TABLE_SETTINGS)
                    ->rows(['display_mode' => $displayMode])
                    ->where('user_id = ?', $uid));
            } else {
                $db->query($db->insert('table.' . self::TABLE_SETTINGS)->rows([
                    'user_id'      => $uid,
                    'display_mode' => $displayMode,
                ]));
            }
            // 失效展示模式缓存
            unset(self::$displayModeCache[$uid]);
        } catch (\Throwable $e) {
            // 保存展示模式失败时静默降级
        }
    }

    /* ======================================================
     * 前台展示钩子
     * ====================================================== */

    /**
     * 文章内容过滤钩子：收集文章作者的 uid，用于批量预取
     *
     * @param array $row
     * @param mixed $widget
     * @return array
     */
    public static function contentsFilter($row, $widget)
    {
        $uid = intval(isset($row['authorId']) ? $row['authorId'] : 0);
        if ($uid > 0) {
            self::$prefetchUids[$uid] = $uid;
        }
        return $row;
    }

    /**
     * 评论内容过滤钩子：为注册用户的昵称追加徽章
     *
     * @param array $row
     * @param mixed $widget
     * @return array
     */
    public static function commentsFilter($row, $widget)
    {
        try {
            $uid = intval(isset($row['authorId']) ? $row['authorId'] : 0);
            if ($uid <= 0) {
                return $row;
            }

            self::prefetch();
            $badges = self::badgesOf($uid);
            if (!empty($badges)) {
                $row['author'] = (isset($row['author']) ? $row['author'] : '')
                    . self::renderBadges($badges, self::displayModeFor($uid));
            }
        } catch (\Throwable $e) {
            // 钩子异常时保持原数据，不阻断页面渲染
        }
        return $row;
    }

    /**
     * 用户数据过滤钩子：为文章作者昵称追加徽章
     *
     * @param array $row
     * @param mixed $widget
     * @return array
     */
    public static function usersFilter($row, $widget)
    {
        try {
            $uid = intval(isset($row['uid']) ? $row['uid'] : 0);
            if ($uid <= 0) {
                return $row;
            }

            self::prefetch();
            $class = get_class($widget);

            // 仅在「文章作者」场景注入徽章，避免影响后台用户列表、登录态与个人资料页表单
            if (false !== strpos($class, 'Author')) {
                $badges = self::badgesOf($uid);
                if (!empty($badges) && !empty($row['screenName'])) {
                    $row['screenName'] = $row['screenName'] . self::renderBadges($badges, self::displayModeFor($uid));
                }
            }
        } catch (\Throwable $e) {
            // 钩子异常时保持原数据，不阻断页面渲染
        }
        return $row;
    }

    /**
     * 动态属性：$author->badges 返回用户徽章数组
     *
     * @param mixed $widget
     * @return array
     */
    public static function authorBadges($widget)
    {
        try {
            $uid = intval(isset($widget->uid) ? $widget->uid : 0);
            return self::badgesOf($uid);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 页面底部钩子：输出徽章样式
     *
     * @param mixed $archive
     * @param mixed $args
     */
    public static function frontendAssets($archive = null, $args = null)
    {
        echo '<style>' . self::renderCss() . '</style>';
    }

    /**
     * 后台个人资料页底部钩子：在左侧栏昵称（h2）旁展示当前用户的认证徽章
     *
     * 说明：后台 profile.php 的昵称来自登录态组件 Widget_User（不走 usersFilter 钩子），
     * 因此通过模板自带的 admin/profile.php bottom 钩子注入脚本，将徽章插入昵称节点内。
     */
    public static function profileBottom()
    {
        try {
            $user = self::currentUser();
            if (!$user->hasLogin()) {
                return;
            }
            $badges = self::badgesOf($user->uid);
            if (empty($badges)) {
                return;
            }
            $html = self::renderBadges($badges, self::displayModeFor($user->uid));
            if ('' === $html) {
                return;
            }
            // JSON_HEX_* 全部转义，确保 HTML 安全嵌入 <script> 字符串
            $json = json_encode($html, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            echo '<style>'
                . '.vb-profile-extra{display:inline-flex;align-items:center;margin-left:8px;vertical-align:middle}'
                . '.vb-profile-extra .vb-badges{display:inline-flex;align-items:center;gap:8px}'
                . '.vb-profile-extra .vb-badge{display:inline-flex;align-items:center}'
                . '.vb-profile-extra .vb-badge img{width:22px;height:22px;border-radius:6px;object-fit:contain;vertical-align:middle}'
                . '.vb-profile-extra .vb-tooltip{display:none}'
                . '</style>'
                . '<script>(function(){var h2=document.querySelector(".typecho-page-main h2");'
                . 'if(h2){var s=document.createElement("span");s.className="vb-profile-extra";'
                . 's.innerHTML=' . $json . ';h2.appendChild(s);}})();</script>';
        } catch (\Throwable $e) {
            // 钩子异常时静默降级，不阻断个人资料页渲染
        }
    }

    /**
     * 输出徽章展示样式（供前台页面与申请页共用）
     *
     * @return string
     */
    public static function renderCss()
    {
        return self::badgeCss();
    }

    /* ======================================================
     * 公开工具方法
     * ====================================================== */

    /**
     * 获取当前登录用户组件（兼容 Typecho 1.2 / 1.3）
     *
     * @return Typecho_Widget
     */
    public static function currentUser()
    {
        if (class_exists('Widget_User')) {
            return Typecho_Widget::widget('Widget_User');
        }
        return Typecho_Widget::widget('Widget_Users_Admin');
    }

    /**
     * 读取插件配置
     *
     * 注：不能命名为 config()，该名称被 Typecho 生命周期方法占用（config(Typecho_Widget_Helper_Form $form)）
     *
     * @return Typecho_Config
     */
    public static function configData()
    {
        static $config = null;
        if (null === $config) {
            try {
                $config = Helper::options()->plugin('VerifiedBadge');
            } catch (Exception $e) {
                $config = new Typecho_Config();
            }
        }
        return $config;
    }

    /**
     * 获取指定用户的徽章数组
     *
     * @param int $uid
     * @return array
     */
    public static function badgesOf($uid)
    {
        $uid = intval($uid);
        if ($uid <= 0) {
            return [];
        }

        if (array_key_exists($uid, self::$badgeCache)) {
            return self::$badgeCache[$uid];
        }

        self::prefetch($uid);
        return isset(self::$badgeCache[$uid]) ? self::$badgeCache[$uid] : [];
    }

    /**
     * 渲染徽章 HTML
     *
     * @param array  $badges
     * @param string $mode 展示模式：all 全部 / primary 仅主徽章，null 表示跟随站点配置
     * @return string
     */
    public static function renderBadges(array $badges, $mode = null)
    {
        if (empty($badges)) {
            return '';
        }

        if (null === $mode) {
            $mode = self::configData()->displayMode;
        }

        if ('primary' === $mode) {
            $primary = null;
            foreach ($badges as $badge) {
                if ($badge['is_primary']) {
                    $primary = $badge;
                    break;
                }
            }
            if (null === $primary) {
                $primary = $badges[0];
            }
            $badges = [$primary];
        }

        // 注意：所有属性一律使用单引号。徽章 HTML 会被追加进 screenName / author，
        // 主题可能将其输出在双引号包裹的属性（如 <link title="作者名" href="...">）中；
        // 若使用双引号会提前截断外层属性，导致页面出现乱码文本。单引号在双引号属性内
        // 只是普通字符，不会破坏结构；作为正文渲染时同样是合法 HTML。
        $html = "<span class='vb-badges'>";
        foreach ($badges as $badge) {
            $name = htmlspecialchars($badge['name']);
            $desc = htmlspecialchars($badge['description']);
            $icon = htmlspecialchars($badge['icon_url']);
            $tip = $name . ('' !== $desc ? ' - ' . $desc : '');
            $html .= "<span class='vb-badge' title='" . $tip . "'>"
                . "<img src='" . $icon . "' alt='" . $name . "' loading='lazy'>"
                . "<span class='vb-tooltip'><strong>" . $name . "</strong>"
                . ('' !== $desc ? "<em>" . $desc . "</em>" : '') . "</span>"
                . '</span>';
        }
        $html .= '</span>';

        return $html;
    }

    /**
     * 处理徽章图标上传（JPG / PNG / SVG，含类型、大小与 SVG 内容校验）
     *
     * @param string $field 文件表单字段名
     * @return string 上传成功后的图标 URL
     * @throws Exception
     */
    public static function handleUpload($field = 'icon')
    {
        if (empty($_FILES[$field]) || !is_uploaded_file($_FILES[$field]['tmp_name'])) {
            throw new Exception('请选择要上传的图标文件');
        }

        $file = $_FILES[$field];
        if (UPLOAD_ERR_OK !== $file['error']) {
            throw new Exception('文件上传失败，请重试');
        }

        // 大小限制（配置项，单位 KB，默认 512KB）
        $sizeLimit = intval(self::configData()->uploadSize) * 1024;
        if ($sizeLimit <= 0) {
            $sizeLimit = 512 * 1024;
        }
        if ($file['size'] > $sizeLimit || $file['size'] <= 0) {
            throw new Exception('图标文件超过大小限制（最大 ' . intval($sizeLimit / 1024) . 'KB）');
        }

        // 类型校验：扩展名白名单（真实内容另由 getimagesize / SVG 扫描校验）
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed = [
            'jpg'  => ['image/jpeg', 'image/pjpeg'],
            'jpeg' => ['image/jpeg', 'image/pjpeg'],
            'png'  => ['image/png', 'image/x-png'],
            'svg'  => ['image/svg+xml', 'image/svg'],
        ];
        if (!isset($allowed[$ext])) {
            throw new Exception('仅支持 JPG / PNG / SVG 格式的图标');
        }

        // SVG 内容安全校验：拒绝脚本、事件与可执行内容
        if ('svg' === $ext) {
            $content = @file_get_contents($file['tmp_name']);
            if (false === $content || self::isDangerousSvg($content)) {
                throw new Exception('SVG 图标内容包含危险代码，已被拒绝');
            }
        } else {
            // 位图使用 getimagesize 校验图片真实性
            $info = @getimagesize($file['tmp_name']);
            if (false === $info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                throw new Exception('图片文件无效，仅支持 JPG / PNG');
            }
        }

        // 保存文件
        $uploadRoot = defined('__TYPECHO_UPLOAD_DIR__') ? __TYPECHO_UPLOAD_DIR__ : 'usr/uploads';
        $dir = __TYPECHO_ROOT_DIR__ . '/' . trim($uploadRoot, '/') . '/' . self::UPLOAD_SUB_DIR . '/';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new Exception('图标保存目录创建失败，请检查上传目录权限');
        }

        $fileName = md5(uniqid(mt_rand(), true)) . '.' . $ext;
        if (!@move_uploaded_file($file['tmp_name'], $dir . $fileName)) {
            throw new Exception('图标文件保存失败，请检查上传目录权限');
        }

        $siteUrl = Helper::options()->siteUrl;
        return rtrim($siteUrl, '/') . '/' . trim($uploadRoot, '/') . '/' . self::UPLOAD_SUB_DIR . '/' . $fileName;
    }

    /**
     * 失效指定用户（或全部）的缓存
     *
     * @param int $uid
     */
    public static function clearCache($uid = 0)
    {
        if ($uid > 0) {
            unset(self::$badgeCache[$uid]);
            unset(self::$displayModeCache[$uid]);
        } else {
            self::$badgeCache = [];
            self::$displayModeCache = [];
        }
    }

    /* ======================================================
     * 私有方法
     * ====================================================== */

    /**
     * 插件数据表结构定义
     *
     * @return array<string, string> 表名 => CREATE TABLE SQL
     */
    private static function tableSchemas()
    {
        $prefix = Typecho_Db::get()->getPrefix();

        return [
            // 徽章类型表
            self::TABLE_BADGES => "CREATE TABLE IF NOT EXISTS `{$prefix}verified_badges` (
                `id` INT(10) unsigned NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(100) NOT NULL DEFAULT '',
                `slug` VARCHAR(100) NOT NULL DEFAULT '',
                `description` VARCHAR(255) NOT NULL DEFAULT '',
                `icon_url` VARCHAR(255) NOT NULL DEFAULT '',
                `sort` INT(10) unsigned NOT NULL DEFAULT '0',
                `created` INT(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `slug` (`slug`)
            ) DEFAULT CHARSET=utf8",
            // 用户徽章关联表
            self::TABLE_USER_BADGES => "CREATE TABLE IF NOT EXISTS `{$prefix}verified_user_badges` (
                `id` INT(10) unsigned NOT NULL AUTO_INCREMENT,
                `badge_id` INT(10) unsigned NOT NULL DEFAULT '0',
                `user_id` INT(10) unsigned NOT NULL DEFAULT '0',
                `is_primary` TINYINT(1) NOT NULL DEFAULT '0',
                `granted_by` INT(10) unsigned NOT NULL DEFAULT '0',
                `created` INT(10) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `badge_user` (`badge_id`, `user_id`),
                KEY `user_id` (`user_id`)
            ) DEFAULT CHARSET=utf8",
            // 申请记录表
            self::TABLE_APPLY => "CREATE TABLE IF NOT EXISTS `{$prefix}verified_apply` (
                `id` INT(10) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` INT(10) unsigned NOT NULL DEFAULT '0',
                `badge_id` INT(10) unsigned NOT NULL DEFAULT '0',
                `reason` VARCHAR(255) NOT NULL DEFAULT '',
                `status` TINYINT(1) NOT NULL DEFAULT '0',
                `created` INT(10) unsigned NOT NULL DEFAULT '0',
                `handled_by` INT(10) unsigned NOT NULL DEFAULT '0',
                `handled_at` INT(10) unsigned NOT NULL DEFAULT '0',
                `note` VARCHAR(255) NOT NULL DEFAULT '',
                PRIMARY KEY (`id`),
                KEY `user_id` (`user_id`),
                KEY `badge_id` (`badge_id`),
                KEY `status` (`status`)
            ) DEFAULT CHARSET=utf8",
            // 用户展示设置表（每用户独立展示模式）
            self::TABLE_SETTINGS => "CREATE TABLE IF NOT EXISTS `{$prefix}verified_badge_settings` (
                `user_id` INT(10) unsigned NOT NULL DEFAULT '0',
                `display_mode` VARCHAR(10) NOT NULL DEFAULT 'site',
                PRIMARY KEY (`user_id`)
            ) DEFAULT CHARSET=utf8",
        ];
    }

    /**
     * 安装数据库表（插件启用时调用）
     */
    private static function installTables()
    {
        self::$ensureTablesError = '';
        foreach (self::tableSchemas() as $sql) {
            try {
                Typecho_Db::get()->query($sql, Typecho_Db::WRITE);
            } catch (Exception $e) {
                // 记录建表失败原因，供启用流程与后台面板提示；不在此中断，交由 ensureTables() 统一校验
                if ('' === self::$ensureTablesError) {
                    self::$ensureTablesError = $e->getMessage();
                }
            }
        }
    }

    /**
     * 最近一次 ensureTables() 建表失败的数据库错误信息（成功时为 ''）
     *
     * @var string
     */
    public static $ensureTablesError = '';

    /**
     * 确保插件所需的全部数据表存在（缺失时自动补建）
     *
     * 在管理面板、后台动作与前台申请入口处调用，避免因数据表缺失
     * （如旧版本升级、启用时建表失败被静默忽略等场景）而出现
     * 「Database Query Error」。
     *
     * @return bool 数据表是否全部就绪
     */
    public static function ensureTables()
    {
        $db = Typecho_Db::get();
        self::$ensureTablesError = '';

        foreach (self::tableSchemas() as $sql) {
            try {
                $db->query($sql, Typecho_Db::WRITE);
            } catch (Exception $e) {
                // 记录原因并继续尝试其他表，交由下方校验统一判断
                if ('' === self::$ensureTablesError) {
                    self::$ensureTablesError = $e->getMessage();
                }
            }
        }

        $allOk = true;
        foreach (array_keys(self::tableSchemas()) as $name) {
            try {
                $db->fetchRow($db->select()->from('table.' . $name)->limit(1));
            } catch (Exception $e) {
                $allOk = false;
                if ('' === self::$ensureTablesError) {
                    self::$ensureTablesError = $e->getMessage();
                }
            }
        }

        return $allOk;
    }

    /**
     * 批量预取：一次查询填充所有待取用户的徽章缓存
     *
     * 采用增量策略：只查询尚未缓存的 uid，因此可在页面渲染过程中被多次调用，
     * 每次只执行一次 IN 查询，避免为单个用户重复查询数据库。
     *
     * @param int $uid 额外追加的 uid
     */
    private static function prefetch($uid = 0)
    {
        if ($uid > 0) {
            self::$prefetchUids[$uid] = $uid;
        }
        if (empty(self::$prefetchUids)) {
            return;
        }

        // 取出本次待处理集合，并过滤掉已经缓存的 uid
        $uids = array_values(self::$prefetchUids);
        self::$prefetchUids = [];
        $need = [];
        foreach ($uids as $rowUid) {
            if (!array_key_exists($rowUid, self::$badgeCache)) {
                $need[] = $rowUid;
            }
        }
        if (empty($need)) {
            return;
        }

        $db = Typecho_Db::get();
        try {
            $rows = $db->fetchAll($db->select('b.id', 'b.name', 'b.description', 'b.icon_url', 'ub.user_id',
                'ub.is_primary', 'ub.created AS granted_at')
                ->from('table.' . self::TABLE_USER_BADGES . ' AS ub')
                ->join('table.' . self::TABLE_BADGES . ' AS b', 'b.id = ub.badge_id')
                ->where('ub.user_id IN ?', $need)
                ->order('ub.is_primary', 'DESC')->order('b.sort', 'DESC')->order('ub.id', 'ASC'));
        } catch (Exception $e) {
            // 数据表缺失等异常：按“无徽章”降级处理，避免前台页面与插件启用流程直接抛数据库错误
            $rows = [];
        }

        foreach ($rows as $row) {
            $rowUid = intval($row['user_id']);
            self::$badgeCache[$rowUid][] = [
                'id'          => intval($row['id']),
                'name'        => $row['name'],
                'description' => $row['description'],
                'icon_url'    => $row['icon_url'],
                'is_primary'  => intval($row['is_primary']),
                'granted_at'  => intval($row['granted_at']),
            ];
        }

        // 为没有徽章的用户补空数组，避免重复查询
        foreach ($need as $rowUid) {
            if (!isset(self::$badgeCache[$rowUid])) {
                self::$badgeCache[$rowUid] = [];
            }
        }
    }

    /**
     * SVG 内容安全检测
     *
     * @param string $content
     * @return bool 是否包含危险内容
     */
    private static function isDangerousSvg($content)
    {
        if (false !== stripos($content, '<script')) {
            return true;
        }
        if (preg_match('/<foreignObject|<embed|<object|<iframe|<link|<base|<form/i', $content)) {
            return true;
        }
        // 事件属性、javascript: / data: 协议，以及数字字符实体（防 &#x6a;avascript: 等实体编码绕过）
        if (preg_match('/(onload|onerror|onclick|onmouseover|onmouseout|onmousedown|onmouseup|onfocus|onblur|onchange|onsubmit|onkeydown|onkeyup|javascript:|data:text\/html|&#(?:[0-9]+|x[0-9a-f]+);)/i', $content)) {
            return true;
        }
        return false;
    }

    /**
     * 徽章样式（内联输出，避免额外请求）
     *
     * @return string
     */
    private static function badgeCss()
    {
        return <<<CSS
.vb-badges{display:inline-flex;vertical-align:middle;margin-left:4px;gap:2px;align-items:center;position:relative}
.vb-badge{position:relative;display:inline-flex;cursor:help;line-height:0}
.vb-badge img{width:18px;height:18px;border-radius:50%;object-fit:contain;vertical-align:middle}
.vb-badge .vb-tooltip{visibility:hidden;opacity:0;position:absolute;bottom:130%;left:50%;transform:translateX(-50%) translateY(4px);z-index:999;min-width:120px;max-width:240px;padding:8px 12px;border-radius:8px;background:rgba(17,17,17,.92);color:#fff;font-size:12px;line-height:1.5;text-align:left;white-space:normal;box-shadow:0 6px 20px rgba(0,0,0,.25);transition:opacity .18s ease,transform .18s ease,visibility .18s}
.vb-badge .vb-tooltip strong{display:block;font-weight:600;font-size:12px;color:#fff}
.vb-badge .vb-tooltip em{display:block;margin-top:2px;font-style:normal;color:rgba(255,255,255,.72);font-size:11px}
.vb-badge:hover .vb-tooltip{visibility:visible;opacity:1;transform:translateX(-50%) translateY(0)}
CSS;
    }
}
