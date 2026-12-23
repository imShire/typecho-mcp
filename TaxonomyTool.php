<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 分类与标签工具
 */
class McpServer_TaxonomyTool extends McpServer_AbstractTool
{
    /**
     * list_categories
     *
     * @access public
     * @param array $args
     * @return array
     */
    public static function listCategories(array $args)
    {
        $rows = self::db()->fetchAll(self::db()->select()->from('table.metas')
            ->where('type = ?', 'category')->order('order', Typecho_Db::SORT_ASC));
        $items = array();
        foreach ($rows as $row) {
            $items[] = array(
                'mid' => (int)$row['mid'],
                'name' => $row['name'],
                'slug' => $row['slug'],
                'description' => $row['description'],
                'parent' => (int)$row['parent'],
                'count' => (int)$row['count'],
                'order' => (int)$row['order'],
            );
        }
        return array('total' => count($items), 'items' => $items);
    }

    /**
     * create_category
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function createCategory(array $args)
    {
        $name = self::str($args, 'name');
        if ('' === $name) {
            throw new McpServer_ToolException('参数错误: name 不能为空');
        }
        $db = self::db();

        $slug = self::str($args, 'slug');
        $slug = '' === $slug ? Typecho_Common::slugName($name, "", 128) : Typecho_Common::slugName($slug, "", 128);
        if (NULL === $slug || '' === $slug) {
            $slug = 'category-' . Typecho_Date::time();
        }
        $slug = self::uniqueMetaSlug($slug, 'category');

        $parent = self::int($args, 'parent', 0, 0);
        if ($parent > 0) {
            self::fetchMeta($parent, 'category');
        }

        $mid = (int)$db->query($db->insert('table.metas')->rows(array(
            'name' => $name,
            'slug' => $slug,
            'type' => 'category',
            'description' => self::str($args, 'description'),
            'count' => 0,
            'order' => 0,
            'parent' => $parent,
        )));
        return array('mid' => $mid, 'slug' => $slug);
    }

    /**
     * update_category
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function updateCategory(array $args)
    {
        $mid = self::int($args, 'mid', 0, 1);
        self::fetchMeta($mid, 'category');

        $rows = array();
        if (isset($args['name'])) {
            $rows['name'] = self::str($args, 'name');
        }
        if (isset($args['description'])) {
            $rows['description'] = self::str($args, 'description');
        }
        if (isset($args['slug'])) {
            $slug = self::str($args, 'slug');
            $slug = '' === $slug ? Typecho_Common::slugName($rows['name'], "", 128)
                : Typecho_Common::slugName($slug, "", 128);
            if (NULL !== $slug && '' !== $slug) {
                $rows['slug'] = self::uniqueMetaSlug($slug, 'category', $mid);
            }
        }
        if (isset($args['parent'])) {
            $parent = self::int($args, 'parent', 0, 0);
            if ($parent == $mid) {
                throw new McpServer_ToolException('参数错误: 父分类不能是自身');
            }
            if ($parent > 0) {
                self::fetchMeta($parent, 'category');
            }
            $rows['parent'] = $parent;
        }
        if (empty($rows)) {
            throw new McpServer_ToolException('参数错误: 没有可更新的字段');
        }
        self::db()->query(self::db()->update('table.metas')->rows($rows)->where('mid = ?', $mid));
        return array('mid' => $mid, 'updated' => array_keys($rows));
    }

    /**
     * delete_category
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function deleteCategory(array $args)
    {
        self::requireConfirm($args);
        $mid = self::int($args, 'mid', 0, 1);
        $meta = self::fetchMeta($mid, 'category');
        if ((int)$meta['count'] > 0) {
            throw new McpServer_ToolException("已拒绝: 分类 \"{$meta['name']}\" 下仍有 {$meta['count']} 篇文章, 请先移除文章");
        }
        self::db()->query(self::db()->delete('table.metas')->where('mid = ?', $mid)->where('type = ?', 'category'));
        return array('deleted' => $mid);
    }

    /**
     * list_tags
     *
     * @access public
     * @param array $args
     * @return array
     */
    public static function listTags(array $args)
    {
        $rows = self::db()->fetchAll(self::db()->select()->from('table.metas')
            ->where('type = ?', 'tag')->order('mid', Typecho_Db::SORT_DESC));
        $items = array();
        foreach ($rows as $row) {
            $items[] = array(
                'mid' => (int)$row['mid'],
                'name' => $row['name'],
                'slug' => $row['slug'],
                'count' => (int)$row['count'],
            );
        }
        return array('total' => count($items), 'items' => $items);
    }

    /**
     * delete_tag
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function deleteTag(array $args)
    {
        self::requireConfirm($args);
        $mid = self::int($args, 'mid', 0, 1);
        self::fetchMeta($mid, 'tag');

        $db = self::db();
        $db->query($db->delete('table.relationships')->where('mid = ?', $mid));
        $db->query($db->delete('table.metas')->where('mid = ?', $mid)->where('type = ?', 'tag'));
        return array('deleted' => $mid);
    }

    // ---------- 内部助手 ----------

    /**
     * 读取 meta 行并按类型校验
     *
     * @access private
     * @param integer $mid
     * @param string $type category|tag
     * @throws McpServer_ToolException
     * @return array
     */
    private static function fetchMeta($mid, $type)
    {
        if ($mid < 1) {
            throw new McpServer_ToolException('参数错误: mid 必须为正整数');
        }
        $row = self::db()->fetchRow(self::db()->select()->from('table.metas')
            ->where('mid = ?', $mid)->where('type = ?', $type)->limit(1));
        if (!$row) {
            throw new McpServer_ToolException("未找到 {$type}: mid={$mid}");
        }
        return $row;
    }

    /**
     * meta slug 唯一性检查
     *
     * @access private
     * @param string $slug
     * @param string $type
     * @param integer $excludeMid
     * @return string
     */
    private static function uniqueMetaSlug($slug, $type, $excludeMid = 0)
    {
        $db = self::db();
        $candidate = $slug;
        $i = 2;
        while (true) {
            $select = $db->select('mid')->from('table.metas')
                ->where('slug = ?', $candidate)->where('type = ?', $type)->limit(1);
            if ($excludeMid > 0) {
                $select->where('mid != ?', $excludeMid);
            }
            $row = $db->fetchRow($select);
            if (!$row) {
                return $candidate;
            }
            $candidate = $slug . '-' . $i;
            $i++;
            if ($i > 1000) {
                throw new McpServer_ToolException('slug 冲突: 无法生成唯一 slug');
            }
        }
    }
}
