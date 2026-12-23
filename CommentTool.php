<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 评论工具
 */
class McpServer_CommentTool extends McpServer_AbstractTool
{
    /**
     * list_comments
     *
     * @access public
     * @param array $args
     * @return array
     */
    public static function listComments(array $args)
    {
        list($page, $pageSize, $offset) = self::pageArgs($args);
        $db = self::db();

        $countSelect = $db->select('COUNT(coid) AS c')->from('table.comments');
        $select = $db->select()->from('table.comments');
        if ($status = self::str($args, 'status')) {
            $countSelect->where('status = ?', $status);
            $select->where('status = ?', $status);
        }
        if ($cid = self::int($args, 'cid', 0, 1)) {
            $countSelect->where('cid = ?', $cid);
            $select->where('cid = ?', $cid);
        }
        $total = (int)$db->fetchRow($countSelect)['c'];
        $rows = $db->fetchAll($select->order('created', Typecho_Db::SORT_DESC)->limit($pageSize)->offset($offset));

        $items = array();
        foreach ($rows as $row) {
            $items[] = self::commentStruct($row);
        }
        return array('total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'items' => $items);
    }

    /**
     * get_comment
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function getComment(array $args)
    {
        return self::commentStruct(self::fetchComment(self::int($args, 'coid', 0, 1)));
    }

    /**
     * set_comment_status
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function setCommentStatus(array $args)
    {
        $coid = self::int($args, 'coid', 0, 1);
        $status = self::str($args, 'status');
        if (!in_array($status, array('approved', 'waiting', 'spam'), true)) {
            throw new McpServer_ToolException('参数错误: status 必须是 approved/waiting/spam');
        }
        $comment = self::fetchComment($coid);
        $db = self::db();
        $db->query($db->update('table.comments')->rows(array('status' => $status))->where('coid = ?', $coid));

        // 同步文章评论数 (approved 才计入)
        $approved = (int)$db->fetchRow($db->select('COUNT(coid) AS c')->from('table.comments')
            ->where('cid = ?', $comment['cid'])->where('status = ?', 'approved'))['c'];
        $db->query($db->update('table.contents')->rows(array('commentsNum' => $approved))
            ->where('cid = ?', $comment['cid']));

        return array('coid' => $coid, 'status' => $status);
    }

    /**
     * reply_comment: 以管理员身份回复
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function replyComment(array $args)
    {
        $coid = self::int($args, 'coid', 0, 1);
        $text = self::str($args, 'text');
        if ('' === $text) {
            throw new McpServer_ToolException('参数错误: text 不能为空');
        }
        $parent = self::fetchComment($coid);
        $db = self::db();

        $admin = $db->fetchRow($db->select()->from('table.users')
            ->where('group = ?', 'administrator')->order('uid', Typecho_Db::SORT_ASC)->limit(1));
        if (!$admin) {
            throw new McpServer_ToolException('内部错误: 未找到管理员账号');
        }

        $newCoid = (int)$db->query($db->insert('table.comments')->rows(array(
            'cid' => $parent['cid'],
            'created' => Typecho_Date::time(),
            'author' => $admin['screenName'],
            'authorId' => $admin['uid'],
            'ownerId' => $admin['uid'],
            'mail' => $admin['mail'],
            'url' => $admin['url'],
            'ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '127.0.0.1',
            'agent' => 'typecho-mcp/' . McpServer_Plugin::VERSION,
            'text' => $text,
            'type' => 'comment',
            'status' => 'approved',
            'parent' => $coid,
        )));

        $approved = (int)$db->fetchRow($db->select('COUNT(coid) AS c')->from('table.comments')
            ->where('cid = ?', $parent['cid'])->where('status = ?', 'approved'))['c'];
        $db->query($db->update('table.contents')->rows(array('commentsNum' => $approved))
            ->where('cid = ?', $parent['cid']));

        return array('coid' => $newCoid, 'parent' => $coid, 'cid' => (int)$parent['cid']);
    }

    /**
     * delete_comment
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function deleteComment(array $args)
    {
        self::requireConfirm($args);
        $coid = self::int($args, 'coid', 0, 1);
        $comment = self::fetchComment($coid);
        $db = self::db();

        // 子孙评论递归收集并一并删除, 避免产生孤儿评论
        $deleted = array($coid);
        $queue = array($coid);
        while (!empty($queue)) {
            $current = array_shift($queue);
            $children = $db->fetchAll($db->select('coid')->from('table.comments')->where('parent = ?', $current));
            foreach ($children as $child) {
                $childId = (int)$child['coid'];
                $deleted[] = $childId;
                $queue[] = $childId;
            }
        }
        foreach ($deleted as $id) {
            $db->query($db->delete('table.comments')->where('coid = ?', $id));
        }

        $approved = (int)$db->fetchRow($db->select('COUNT(coid) AS c')->from('table.comments')
            ->where('cid = ?', $comment['cid'])->where('status = ?', 'approved'))['c'];
        $db->query($db->update('table.contents')->rows(array('commentsNum' => $approved))
            ->where('cid = ?', $comment['cid']));

        return array('deleted' => $deleted, 'cid' => (int)$comment['cid']);
    }

    // ---------- 内部助手 ----------

    /**
     * 读取评论行
     *
     * @access private
     * @param integer $coid
     * @throws McpServer_ToolException
     * @return array
     */
    private static function fetchComment($coid)
    {
        if ($coid < 1) {
            throw new McpServer_ToolException('参数错误: coid 必须为正整数');
        }
        $row = self::db()->fetchRow(self::db()->select()->from('table.comments')
            ->where('coid = ?', $coid)->limit(1));
        if (!$row) {
            throw new McpServer_ToolException("未找到评论: coid={$coid}");
        }
        return $row;
    }

    /**
     * 评论输出结构
     *
     * @access private
     * @param array $row
     * @return array
     */
    private static function commentStruct(array $row)
    {
        return array(
            'coid' => (int)$row['coid'],
            'cid' => (int)$row['cid'],
            'parent' => (int)$row['parent'],
            'author' => $row['author'],
            'authorId' => (int)$row['authorId'],
            'mail' => $row['mail'],
            'url' => $row['url'],
            'ip' => $row['ip'],
            'text' => $row['text'],
            'status' => $row['status'],
            'type' => $row['type'],
            'created' => (int)$row['created'],
        );
    }
}
