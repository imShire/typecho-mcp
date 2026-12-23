<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 附件工具
 *
 * 写文件逻辑复用 Widget_Upload::uploadHandle (bytes 分支),
 * 记录结构参考 Widget_Upload::upload()。
 */
class McpServer_AttachmentTool extends McpServer_AbstractTool
{
    /**
     * upload_attachment
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function uploadAttachment(array $args)
    {
        $filename = self::str($args, 'filename');
        $base64 = isset($args['contentBase64']) ? preg_replace('/\s+/', '', (string)$args['contentBase64']) : '';
        if ('' === $filename || '' === $base64) {
            throw new McpServer_ToolException('参数错误: filename 和 contentBase64 不能为空');
        }

        // 大小上限 (插件配置, 默认 10MB) —— 解码前先比 base64 长度 (约 4/3 字节数),
        // 避免先解码再比较导致超大请求体撑爆内存
        $maxKb = (int)self::pluginOption('maxUploadKb', 10240);
        if (strlen($base64) > (int)($maxKb * 1024 * 4 / 3) + 8) {
            throw new McpServer_ToolException("已拒绝: 文件大小超过上限 {$maxKb}KB");
        }

        $bytes = base64_decode($base64, true);
        if (false === $bytes) {
            throw new McpServer_ToolException('参数错误: contentBase64 不是合法的 base64');
        }
        if (strlen($bytes) > $maxKb * 1024) {
            throw new McpServer_ToolException("已拒绝: 文件大小超过上限 {$maxKb}KB");
        }

        $cid = self::int($args, 'cid', 0, 1);
        $db = self::db();
        if ($cid > 0) {
            $parent = $db->fetchRow($db->select('cid')->from('table.contents')
                ->where('cid = ?', $cid)->limit(1));
            if (!$parent) {
                throw new McpServer_ToolException("未找到关联内容: cid={$cid}");
            }
        }

        // 写入 uploads 目录
        $result = Widget_Upload::uploadHandle(array(
            'name' => $filename,
            'bytes' => $bytes,
            'size' => strlen($bytes),
        ));
        if (false === $result) {
            throw new McpServer_ToolException('上传失败: 无法写入 uploads 目录');
        }

        // slug 列有唯一索引, 文件名不能直接当 slug (重复上传同名文件会冲突)
        $struct = array(
            'title' => $result['name'],
            'slug' => sprintf('%u', crc32(uniqid())),
            'type' => 'attachment',
            'status' => 'publish',
            'text' => serialize($result),
            'allowComment' => 1,
            'allowPing' => 0,
            'allowFeed' => 1,
            'parent' => $cid > 0 ? $cid : 0,
            'commentsNum' => 0,
            'order' => 0,
            'authorId' => self::adminUid(),
            'created' => Typecho_Date::time(),
            'modified' => Typecho_Date::time(),
        );
        $attCid = (int)$db->query($db->insert('table.contents')->rows($struct));

        return array(
            'cid' => $attCid,
            'name' => $result['name'],
            'url' => self::siteUrl() . $result['path'],
            'path' => $result['path'],
            'size' => (int)$result['size'],
            'mime' => $result['mime'],
        );
    }

    /**
     * list_attachments
     *
     * @access public
     * @param array $args
     * @return array
     */
    public static function listAttachments(array $args)
    {
        list($page, $pageSize, $offset) = self::pageArgs($args);
        $db = self::db();
        $total = (int)$db->fetchRow($db->select('COUNT(cid) AS c')->from('table.contents')
            ->where('type = ?', 'attachment'))['c'];
        $rows = $db->fetchAll($db->select()->from('table.contents')->where('type = ?', 'attachment')
            ->order('created', Typecho_Db::SORT_DESC)->limit($pageSize)->offset($offset));

        $items = array();
        foreach ($rows as $row) {
            $meta = @unserialize($row['text']);
            $items[] = array(
                'cid' => (int)$row['cid'],
                'name' => $row['title'],
                'url' => is_array($meta) && !empty($meta['path']) ? self::siteUrl() . $meta['path'] : NULL,
                'path' => is_array($meta) && !empty($meta['path']) ? $meta['path'] : NULL,
                'size' => is_array($meta) && !empty($meta['size']) ? (int)$meta['size'] : 0,
                'mime' => is_array($meta) && !empty($meta['mime']) ? $meta['mime'] : '',
                'parent' => (int)$row['parent'],
                'created' => (int)$row['created'],
            );
        }
        return array('total' => $total, 'page' => $page, 'pageSize' => $pageSize, 'items' => $items);
    }

    /**
     * delete_attachment
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function deleteAttachment(array $args)
    {
        self::requireConfirm($args);
        $cid = self::int($args, 'cid', 0, 1);
        $db = self::db();
        $row = $db->fetchRow($db->select('text')->from('table.contents')
            ->where('cid = ?', $cid)->where('type = ?', 'attachment')->limit(1));
        if (!$row) {
            throw new McpServer_ToolException("未找到附件: cid={$cid}");
        }

        $meta = @unserialize($row['text']);
        $deletedFile = false;
        if (is_array($meta) && !empty($meta['path'])) {
            $full = realpath(__TYPECHO_ROOT_DIR__ . $meta['path']);
            $root = realpath(__TYPECHO_ROOT_DIR__);
            // 防目录穿越: 必须落在站点根目录之内 (带分隔符前缀, 防兄弟目录前缀绕过)
            $rootSep = $root . DIRECTORY_SEPARATOR;
            if ($full && $root && (0 === strpos($full, $rootSep) || $full === $root) && is_file($full)) {
                $deletedFile = @unlink($full);
            }
        }
        $db->query($db->delete('table.contents')->where('cid = ?', $cid));

        return array('deleted' => $cid, 'fileDeleted' => $deletedFile);
    }

    /**
     * 读取插件配置项
     *
     * @access private
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    private static function pluginOption($key, $default = NULL)
    {
        static $config = NULL;
        if (NULL === $config) {
            $config = array();
            $row = self::db()->fetchRow(self::db()->select('value')->from('table.options')
                ->where('name = ?', 'plugin:McpServer'));
            if ($row) {
                $value = json_decode($row['value'], true);
                if (!is_array($value)) {
                    // Typecho 1.2 及更早版本使用 PHP serialize
                    $value = @unserialize($row['value']);
                }
                if (is_array($value)) {
                    $config = $value;
                }
            }
        }
        return isset($config[$key]) && '' !== $config[$key] ? $config[$key] : $default;
    }
}
