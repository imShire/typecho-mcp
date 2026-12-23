<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 文章与页面 CRUD
 *
 * 直接操作 contents / relationships / metas 表,
 * 字段处理参考 var/Widget/Contents/Post/Edit.php, 但不走 Widget 会话流程。
 */
class McpServer_ContentTool extends McpServer_AbstractTool
{
    const VALID_STATUS = 'publish,draft,hidden';

    // ---------- 文章 ----------

    /**
     * list_posts
     *
     * @access public
     * @param array $args
     * @return array
     */
    public static function listPosts(array $args)
    {
        list($page, $pageSize, $offset) = self::pageArgs($args);
        $db = self::db();

        $select = $db->select()->from('table.contents')->where('type = ?', 'post');
        if ($status = self::str($args, 'status')) {
            $select->where('status = ?', $status);
        }
        if ($keyword = self::str($args, 'keyword')) {
            $select->where('title LIKE ?', '%' . $keyword . '%');
        }
        if ($slug = self::str($args, 'categorySlug')) {
            $meta = $db->fetchRow($db->select('mid')->from('table.metas')
                ->where('type = ?', 'category')->where('slug = ?', $slug)->limit(1));
            if (!$meta) {
                return array('total' => 0, 'page' => $page, 'pageSize' => $pageSize, 'items' => array());
            }
            $select->join('table.relationships', 'table.relationships.cid = table.contents.cid')
                ->where('table.relationships.mid = ?', $meta['mid']);
        }

        // 总数单独查询 (join 场景避免重复计数)
        $countSelect = $db->select('COUNT(DISTINCT table.contents.cid) AS c')->from('table.contents')
            ->where('type = ?', 'post');
        if ($status = self::str($args, 'status')) {
            $countSelect->where('status = ?', $status);
        }
        if ($keyword = self::str($args, 'keyword')) {
            $countSelect->where('title LIKE ?', '%' . $keyword . '%');
        }
        if ($slug = self::str($args, 'categorySlug')) {
            $countSelect->join('table.relationships', 'table.relationships.cid = table.contents.cid')
                ->where('table.relationships.mid = ?', $meta['mid']);
        }
        $total = (int)$db->fetchRow($countSelect)['c'];

        $rows = $db->fetchAll($select->order('table.contents.created', Typecho_Db::SORT_DESC)
            ->limit($pageSize)->offset($offset));

        $items = array();
        foreach ($rows as $row) {
            $items[] = self::contentStruct($row);
        }
        return array('total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'items' => $items);
    }

    /**
     * get_post
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function getPost(array $args)
    {
        $cid = self::int($args, 'cid', 0, 1);
        $row = self::fetchContent($cid, 'post');
        $data = self::contentStruct($row);
        $data['attachments'] = self::attachmentsOf($cid);
        return $data;
    }

    /**
     * create_post
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function createPost(array $args)
    {
        $title = self::str($args, 'title');
        if ('' === $title) {
            throw new McpServer_ToolException('参数错误: title 不能为空');
        }
        $db = self::db();
        $now = Typecho_Date::time();

        $slug = self::str($args, 'slug');
        $slug = '' === $slug ? Typecho_Common::slugName($title, "", 128) : Typecho_Common::slugName($slug, "", 128);
        if (NULL === $slug || '' === $slug) {
            $slug = 'post-' . $now;
        }
        $slug = self::uniqueSlug($slug);

        $rows = array(
            'title' => $title,
            'slug' => $slug,
            'type' => 'post',
            'status' => self::validStatus(self::str($args, 'status', 'publish')),
            'text' => self::prepareText(isset($args['text']) ? (string)$args['text'] : '', self::bool($args, 'markdown')),
            'authorId' => self::adminUid(),
            'created' => self::int($args, 'created', $now, 1),
            'modified' => $now,
            'password' => self::str($args, 'password'),
            'commentsNum' => 0,
            'allowComment' => 1,
            'allowPing' => 1,
            'allowFeed' => 1,
            'parent' => 0,
            'order' => 0,
        );
        if (self::hasViewsColumn()) {
            $rows['views'] = 0;
        }
        $cid = (int)$db->query($db->insert('table.contents')->rows($rows));

        // 默认分类: 未指定时挂到站点默认分类
        // (分类/标签数量设上限, 防恶意客户端构造超大数组制造查询洪泛)
        $categorySlugs = array_slice(self::strArray($args, 'categorySlugs'), 0, 100);
        $categoryMids = array();
        if (empty($categorySlugs)) {
            $categoryMids = array((int)self::option('defaultCategory', 1));
        } else {
            foreach ($categorySlugs as $cslug) {
                $categoryMids[] = self::ensureCategory($cslug);
            }
        }
        $tagMids = array();
        foreach (array_slice(self::strArray($args, 'tags'), 0, 100) as $tname) {
            $tagMids[] = self::ensureTag($tname);
        }
        self::syncRelationships($cid, $categoryMids, $tagMids);

        return array('cid' => $cid, 'slug' => $slug, 'permalink' => self::permalink($cid, $slug));
    }

    /**
     * update_post
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function updatePost(array $args)
    {
        $cid = self::int($args, 'cid', 0, 1);
        $old = self::fetchContent($cid, 'post');

        $rows = array('modified' => Typecho_Date::time());
        if (isset($args['title'])) {
            $rows['title'] = self::str($args, 'title', $old['title']);
        }
        if (isset($args['text'])) {
            $rows['text'] = self::prepareText((string)$args['text'], self::bool($args, 'markdown'));
        }
        if (isset($args['status'])) {
            $rows['status'] = self::validStatus(self::str($args, 'status'));
        }
        if (isset($args['password'])) {
            $rows['password'] = self::str($args, 'password');
        }
        if (isset($args['slug'])) {
            $slug = self::str($args, 'slug');
            $slug = '' === $slug ? Typecho_Common::slugName($rows['title'], "", 128)
                : Typecho_Common::slugName($slug, "", 128);
            if (NULL !== $slug && '' !== $slug) {
                $rows['slug'] = self::uniqueSlug($slug, $cid);
            }
        }
        self::db()->query(self::db()->update('table.contents')->rows($rows)->where('cid = ?', $cid));

        if (isset($args['categorySlugs']) || isset($args['tags'])) {
            $categoryMids = NULL;
            if (isset($args['categorySlugs'])) {
                $categoryMids = array();
                foreach (array_slice(self::strArray($args, 'categorySlugs'), 0, 100) as $cslug) {
                    $categoryMids[] = self::ensureCategory($cslug);
                }
            }
            $tagMids = NULL;
            if (isset($args['tags'])) {
                $tagMids = array();
                foreach (array_slice(self::strArray($args, 'tags'), 0, 100) as $tname) {
                    $tagMids[] = self::ensureTag($tname);
                }
            }
            self::partialSync($cid, $categoryMids, $tagMids);
        }

        return array('cid' => $cid, 'updated' => array_keys($rows));
    }

    /**
     * delete_post
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function deletePost(array $args)
    {
        self::requireConfirm($args);
        $cid = self::int($args, 'cid', 0, 1);
        self::fetchContent($cid, 'post');
        self::deleteContent($cid);
        return array('deleted' => $cid);
    }

    // ---------- 页面 ----------

    /**
     * list_pages
     *
     * @access public
     * @param array $args
     * @return array
     */
    public static function listPages(array $args)
    {
        list($page, $pageSize, $offset) = self::pageArgs($args);
        $db = self::db();
        $total = (int)$db->fetchRow($db->select('COUNT(cid) AS c')->from('table.contents')
            ->where('type = ?', 'page'))['c'];
        $rows = $db->fetchAll($db->select()->from('table.contents')->where('type = ?', 'page')
            ->order('created', Typecho_Db::SORT_DESC)->limit($pageSize)->offset($offset));
        $items = array();
        foreach ($rows as $row) {
            $items[] = self::contentStruct($row);
        }
        return array('total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'items' => $items);
    }

    /**
     * get_page
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function getPage(array $args)
    {
        return self::contentStruct(self::fetchContent(self::int($args, 'cid', 0, 1), 'page'));
    }

    /**
     * create_page
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function createPage(array $args)
    {
        $title = self::str($args, 'title');
        if ('' === $title) {
            throw new McpServer_ToolException('参数错误: title 不能为空');
        }
        $db = self::db();
        $now = Typecho_Date::time();

        $slug = self::str($args, 'slug');
        $slug = '' === $slug ? Typecho_Common::slugName($title, "", 128) : Typecho_Common::slugName($slug, "", 128);
        if (NULL === $slug || '' === $slug) {
            $slug = 'page-' . $now;
        }
        $slug = self::uniqueSlug($slug);

        $parent = self::int($args, 'parent', 0, 0);
        if ($parent > 0) {
            self::fetchContent($parent, 'page');
        }

        $cid = (int)$db->query($db->insert('table.contents')->rows(array(
            'title' => $title,
            'slug' => $slug,
            'type' => 'page',
            'status' => self::validStatus(self::str($args, 'status', 'publish')),
            'text' => self::prepareText(isset($args['text']) ? (string)$args['text'] : '', self::bool($args, 'markdown')),
            'authorId' => self::adminUid(),
            'created' => $now,
            'modified' => $now,
            'password' => '',
            'commentsNum' => 0,
            'allowComment' => 1,
            'allowPing' => 1,
            'allowFeed' => 1,
            'parent' => $parent,
            'order' => 0,
        )));
        return array('cid' => $cid, 'slug' => $slug);
    }

    /**
     * update_page
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function updatePage(array $args)
    {
        $cid = self::int($args, 'cid', 0, 1);
        $old = self::fetchContent($cid, 'page');

        $rows = array('modified' => Typecho_Date::time());
        if (isset($args['title'])) {
            $rows['title'] = self::str($args, 'title', $old['title']);
        }
        if (isset($args['text'])) {
            $rows['text'] = self::prepareText((string)$args['text'], self::bool($args, 'markdown'));
        }
        if (isset($args['status'])) {
            $rows['status'] = self::validStatus(self::str($args, 'status'));
        }
        if (isset($args['order'])) {
            $rows['order'] = self::int($args, 'order', 0, 0);
        }
        if (isset($args['parent'])) {
            $parent = self::int($args, 'parent', 0, 0);
            if ($parent > 0) {
                self::fetchContent($parent, 'page');
            }
            $rows['parent'] = $parent;
        }
        if (isset($args['slug'])) {
            $slug = self::str($args, 'slug');
            $slug = '' === $slug ? Typecho_Common::slugName($rows['title'], "", 128)
                : Typecho_Common::slugName($slug, "", 128);
            if (NULL !== $slug && '' !== $slug) {
                $rows['slug'] = self::uniqueSlug($slug, $cid);
            }
        }
        self::db()->query(self::db()->update('table.contents')->rows($rows)->where('cid = ?', $cid));
        return array('cid' => $cid, 'updated' => array_keys($rows));
    }

    /**
     * delete_page
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function deletePage(array $args)
    {
        self::requireConfirm($args);
        $cid = self::int($args, 'cid', 0, 1);
        self::fetchContent($cid, 'page');
        self::deleteContent($cid);
        return array('deleted' => $cid);
    }

    // ---------- 内部助手 ----------

    /**
     * 读取内容行并按类型校验
     *
     * @access private
     * @param integer $cid
     * @param string $type post|page
     * @throws McpServer_ToolException
     * @return array
     */
    private static function fetchContent($cid, $type)
    {
        if ($cid < 1) {
            throw new McpServer_ToolException('参数错误: cid 必须为正整数');
        }
        $row = self::db()->fetchRow(self::db()->select()->from('table.contents')
            ->where('cid = ?', $cid)->where('type = ?', $type)->limit(1));
        if (!$row) {
            throw new McpServer_ToolException("未找到 {$type}: cid={$cid}");
        }
        return $row;
    }

    /**
     * contents 表是否有 views 列 (由 ShireProApi 插件添加, 非标准字段)
     *
     * @access private
     * @return boolean
     */
    private static function hasViewsColumn()
    {
        static $cache = NULL;
        if (NULL === $cache) {
            $row = self::db()->fetchRow(self::db()->select()->from('table.contents')->limit(1));
            $cache = is_array($row) && array_key_exists('views', $row);
        }
        return $cache;
    }

    /**
     * 校验状态值
     *
     * @access private
     * @param string $status
     * @throws McpServer_ToolException
     * @return string
     */
    private static function validStatus($status)
    {
        if (!in_array($status, explode(',', self::VALID_STATUS), true)) {
            throw new McpServer_ToolException('参数错误: status 必须是 ' . self::VALID_STATUS);
        }
        return $status;
    }

    /**
     * 删除内容及其关联数据 (关系/评论/附件/子页面)
     *
     * @access private
     * @param integer $cid
     * @return void
     */
    private static function deleteContent($cid)
    {
        $db = self::db();

        // 附件: 删物理文件 + 记录
        foreach (self::attachmentsOf($cid) as $att) {
            self::deleteAttachmentFile($att['cid']);
        }

        // 关联计数回减
        $rels = $db->fetchAll($db->select('mid')->from('table.relationships')->where('cid = ?', $cid));
        foreach ($rels as $rel) {
            $db->query($db->update('table.metas')->expression('count', 'count - 1')
                ->where('mid = ?', $rel['mid']));
        }
        $db->query($db->delete('table.relationships')->where('cid = ?', $cid));

        // 子页面挂到顶层
        $db->query($db->update('table.contents')->rows(array('parent' => 0))
            ->where('parent = ?', $cid));

        $db->query($db->delete('table.comments')->where('cid = ?', $cid));
        $db->query($db->delete('table.contents')->where('cid = ?', $cid));
    }

    /**
     * 取内容的附件列表
     *
     * @access private
     * @param integer $cid
     * @return array
     */
    private static function attachmentsOf($cid)
    {
        $db = self::db();
        $rows = $db->fetchAll($db->select('cid', 'title', 'text')->from('table.contents')
            ->where('type = ?', 'attachment')->where('parent = ?', $cid));
        $result = array();
        foreach ($rows as $row) {
            $meta = @unserialize($row['text']);
            $result[] = array(
                'cid' => (int)$row['cid'],
                'name' => $row['title'],
                'url' => is_array($meta) && !empty($meta['path'])
                    ? self::siteUrl() . $meta['path'] : NULL,
            );
        }
        return $result;
    }

    /**
     * 删除附件记录与物理文件
     *
     * @access private
     * @param integer $attCid
     * @return void
     */
    private static function deleteAttachmentFile($attCid)
    {
        $db = self::db();
        $row = $db->fetchRow($db->select('text')->from('table.contents')
            ->where('cid = ?', $attCid)->where('type = ?', 'attachment')->limit(1));
        if ($row) {
            $meta = @unserialize($row['text']);
            if (is_array($meta) && !empty($meta['path'])) {
                $full = realpath(__TYPECHO_ROOT_DIR__ . $meta['path']);
                $root = realpath(__TYPECHO_ROOT_DIR__);
                $rootSep = $root . DIRECTORY_SEPARATOR;
                if ($full && $root && (0 === strpos($full, $rootSep) || $full === $root) && is_file($full)) {
                    @unlink($full);
                }
            }
        }
        $db->query($db->delete('table.contents')->where('cid = ?', $attCid));
    }

    /**
     * 部分更新分类/标签: 未传的一侧保持不变
     *
     * @access private
     * @param integer $cid
     * @param array|NULL $categoryMids
     * @param array|NULL $tagMids
     * @return void
     */
    private static function partialSync($cid, $categoryMids, $tagMids)
    {
        list($oldCats, $oldTags) = self::relatedMetas($cid);
        if (NULL === $categoryMids) {
            $categoryMids = array_map(function ($m) { return $m['mid']; }, $oldCats);
        }
        if (NULL === $tagMids) {
            $tagMids = array_map(function ($m) { return $m['mid']; }, $oldTags);
        }
        self::syncRelationships($cid, $categoryMids, $tagMids);
    }

    /**
     * 文章永久链接 (按默认路由 /archives/<cid>/)
     *
     * @access private
     * @param integer $cid
     * @param string $slug
     * @return string
     */
    private static function permalink($cid, $slug)
    {
        return self::siteUrl() . '/archives/' . $cid . '/';
    }
}
