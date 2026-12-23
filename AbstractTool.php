<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 工具基类: 参数校验助手 + 统一返回格式 + confirm 检查
 */
abstract class McpServer_AbstractTool
{
    /**
     * 读取字符串参数
     *
     * @access protected
     * @param array $args
     * @param string $key
     * @param string $default
     * @return string
     */
    protected static function str(array $args, $key, $default = '')
    {
        return isset($args[$key]) && is_string($args[$key]) ? trim($args[$key]) : $default;
    }

    /**
     * 读取整数参数
     *
     * @access protected
     * @param array $args
     * @param string $key
     * @param integer $default
     * @param integer $min
     * @return integer
     */
    protected static function int(array $args, $key, $default = 0, $min = 0)
    {
        if (!isset($args[$key]) || !is_numeric($args[$key])) {
            return $default;
        }
        $val = (int)$args[$key];
        return $val < $min ? $default : $val;
    }

    /**
     * 读取布尔参数
     *
     * @access protected
     * @param array $args
     * @param string $key
     * @return boolean
     */
    protected static function bool(array $args, $key)
    {
        return !empty($args[$key]) && $args[$key] !== 'false';
    }

    /**
     * 读取字符串数组参数
     *
     * @access protected
     * @param array $args
     * @param string $key
     * @return array
     */
    protected static function strArray(array $args, $key)
    {
        if (empty($args[$key]) || !is_array($args[$key])) {
            return array();
        }
        $result = array();
        foreach ($args[$key] as $item) {
            if (is_string($item) && '' !== trim($item)) {
                $result[] = trim($item);
            }
        }
        return $result;
    }

    /**
     * 校验分页参数, 返回 array($page, $pageSize, $offset)
     *
     * @access protected
     * @param array $args
     * @return array
     */
    protected static function pageArgs(array $args)
    {
        $page = max(1, self::int($args, 'page', 1, 1));
        $pageSize = min(100, max(1, self::int($args, 'pageSize', 20, 1)));
        return array($page, $pageSize, $pageSize * ($page - 1));
    }

    /**
     * 危险操作必须显式 confirm
     *
     * @access protected
     * @param array $args
     * @throws McpServer_ToolException
     * @return void
     */
    protected static function requireConfirm(array $args)
    {
        if (!self::bool($args, 'confirm')) {
            throw new McpServer_ToolException('已拒绝: 危险操作必须显式传入 confirm: true');
        }
    }

    /**
     * 数据库句柄
     *
     * @access protected
     * @return Typecho_Db
     */
    protected static function db()
    {
        return Typecho_Db::get();
    }

    /**
     * 读取站点选项 (user = 0 的全局选项)
     *
     * @access protected
     * @param string $name
     * @param mixed $default
     * @return string
     */
    protected static function option($name, $default = '')
    {
        static $cache = NULL;
        if (NULL === $cache) {
            $cache = array();
            $rows = self::db()->fetchAll(self::db()->select('name', 'value')
                ->from('table.options')->where('user = ?', 0));
            foreach ($rows as $row) {
                $cache[$row['name']] = $row['value'];
            }
        }
        return isset($cache[$name]) ? $cache[$name] : $default;
    }

    /**
     * 站点 URL (兜底处理末尾斜杠)
     *
     * @access protected
     * @return string
     */
    protected static function siteUrl()
    {
        return rtrim(self::option('siteUrl', ''), '/');
    }

    /**
     * 第一个管理员用户的 uid (内容归属者, 避免硬编码 uid=1)
     *
     * @access protected
     * @return integer
     */
    protected static function adminUid()
    {
        static $uid = NULL;
        if (NULL === $uid) {
            $row = self::db()->fetchRow(self::db()->select('uid')->from('table.users')
                ->where('group = ?', 'administrator')
                ->order('uid', Typecho_Db::SORT_ASC)->limit(1));
            $uid = $row ? (int)$row['uid'] : 1;
        }
        return $uid;
    }

    /**
     * 生成全局唯一 slug (同名列数字递增)
     *
     * @access protected
     * @param string $slug 基础 slug
     * @param integer $excludeCid 更新时排除自身
     * @return string
     */
    protected static function uniqueSlug($slug, $excludeCid = 0)
    {
        $db = self::db();
        $candidate = $slug;
        $i = 2;
        while (true) {
            $select = $db->select('cid')->from('table.contents')
                ->where('slug = ?', $candidate)
                ->where('type = ? OR type = ?', 'post', 'page')
                ->limit(1);
            if ($excludeCid > 0) {
                $select->where('cid != ?', $excludeCid);
            }
            if (!$db->fetchRow($select)) {
                return $candidate;
            }
            $candidate = $slug . '-' . $i;
            $i++;
            if ($i > 1000) {
                throw new McpServer_ToolException('slug 冲突: 无法生成唯一 slug');
            }
        }
    }

    /**
     * 同步文章的分类/标签关系 (先清后建, 并修正 metas.count)
     *
     * @access protected
     * @param integer $cid
     * @param array $categoryMids
     * @param array $tagMids
     * @return void
     */
    protected static function syncRelationships($cid, array $categoryMids, array $tagMids)
    {
        $db = self::db();

        // 旧的关联计数减一
        $old = $db->fetchAll($db->select('mid')->from('table.relationships')->where('cid = ?', $cid));
        foreach ($old as $rel) {
            $db->query($db->update('table.metas')->expression('count', 'count - 1')
                ->where('mid = ?', $rel['mid']));
        }
        $db->query($db->delete('table.relationships')->where('cid = ?', $cid));

        // 建立新关联
        foreach (array_unique(array_merge($categoryMids, $tagMids)) as $mid) {
            $db->query($db->insert('table.relationships')->rows(array('cid' => $cid, 'mid' => $mid)));
            $db->query($db->update('table.metas')->expression('count', 'count + 1')
                ->where('mid = ?', $mid));
        }
    }

    /**
     * 按 slug 找分类 mid, 找不到则创建
     *
     * @access protected
     * @param string $slug
     * @return integer mid
     * @throws McpServer_ToolException
     */
    protected static function ensureCategory($slug)
    {
        $db = self::db();
        $slug = Typecho_Common::slugName($slug, $slug);
        $row = $db->fetchRow($db->select('mid')->from('table.metas')
            ->where('type = ?', 'category')->where('slug = ?', $slug)->limit(1));
        if ($row) {
            return (int)$row['mid'];
        }
        return (int)$db->query($db->insert('table.metas')->rows(array(
            'name' => $slug, 'slug' => $slug, 'type' => 'category',
            'description' => '', 'count' => 0, 'order' => 0,
        )));
    }

    /**
     * 按名称找标签 mid, 不存在则创建
     *
     * @access protected
     * @param string $name
     * @return integer mid
     */
    protected static function ensureTag($name)
    {
        $db = self::db();
        $row = $db->fetchRow($db->select('mid')->from('table.metas')
            ->where('type = ?', 'tag')->where('name = ?', $name)->limit(1));
        if ($row) {
            return (int)$row['mid'];
        }
        $slug = Typecho_Common::slugName($name, "");
        $slug = "" === $slug ? md5($name) : $slug;
        return (int)$db->query($db->insert('table.metas')->rows(array(
            'name' => $name, 'slug' => $slug, 'type' => 'tag',
            'description' => '', 'count' => 0, 'order' => 0,
        )));
    }

    /**
     * 取出文章/页面关联的分类和标签
     *
     * @access protected
     * @param integer $cid
     * @return array array(categories, tags)
     */
    protected static function relatedMetas($cid)
    {
        $db = self::db();
        $categories = array();
        $tags = array();
        $rows = $db->fetchAll($db->select('mid')->from('table.relationships')->where('cid = ?', $cid));
        foreach ($rows as $rel) {
            $meta = $db->fetchRow($db->select('name', 'slug', 'type')->from('table.metas')
                ->where('mid = ?', $rel['mid']));
            if (!$meta) {
                continue;
            }
            $item = array('mid' => (int)$rel['mid'], 'name' => $meta['name'], 'slug' => $meta['slug']);
            if ('category' == $meta['type']) {
                $categories[] = $item;
            } else {
                $tags[] = $item;
            }
        }
        return array($categories, $tags);
    }

    /**
     * markdown 文本前缀处理 (与后台 writePost 逻辑一致)
     *
     * @access protected
     * @param string $text
     * @param boolean $isMarkdown
     * @return string
     */
    protected static function prepareText($text, $isMarkdown)
    {
        if ($isMarkdown && self::option('markdown', 0) && 0 !== strpos($text, '<!--markdown-->')) {
            $text = '<!--markdown-->' . $text;
        }
        return $text;
    }

    /**
     * 内容的公开输出结构
     *
     * @access protected
     * @param array $row contents 表行
     * @return array
     */
    protected static function contentStruct(array $row)
    {
        $data = array(
            'cid' => (int)$row['cid'],
            'title' => $row['title'],
            'slug' => $row['slug'],
            'type' => $row['type'],
            'status' => $row['status'],
            'created' => (int)$row['created'],
            'modified' => (int)$row['modified'],
            'authorId' => (int)$row['authorId'],
            'commentsNum' => (int)$row['commentsNum'],
            'views' => isset($row['views']) ? (int)$row['views'] : 0,
            'allowComment' => (int)$row['allowComment'],
            'allowPing' => (int)$row['allowPing'],
            'allowFeed' => (int)$row['allowFeed'],
            'order' => (int)$row['order'],
            'parent' => (int)$row['parent'],
        );
        if ('page' == $row['type'] || 'post' == $row['type']) {
            list($categories, $tags) = self::relatedMetas((int)$row['cid']);
            $data['categories'] = $categories;
            $data['tags'] = $tags;
            $data['text'] = preg_replace('/^<!--markdown-->/', '', $row['text']);
        }
        return $data;
    }
}
