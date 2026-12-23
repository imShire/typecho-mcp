<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 站点信息与选项工具
 */
class McpServer_SiteTool extends McpServer_AbstractTool
{
    /** 允许通过 MCP 修改的站点选项白名单 */
    const EDITABLE_OPTIONS = 'title,description,siteUrl,keywords,defaultCategory,postsListSize,commentsListSize,commentDateFormat,postDateFormat,pageSize,feedFullText,markdown';

    /**
     * get_site_info
     *
     * @access public
     * @param array $args
     * @return array
     */
    public static function getSiteInfo(array $args)
    {
        $db = self::db();
        $count = function ($type) use ($db) {
            $row = $db->fetchRow($db->select('COUNT(cid) AS c')->from('table.contents')
                ->where('type = ?', $type));
            return (int)$row['c'];
        };
        $metaCount = function ($type) use ($db) {
            $row = $db->fetchRow($db->select('COUNT(mid) AS c')->from('table.metas')
                ->where('type = ?', $type));
            return (int)$row['c'];
        };
        $commentRow = $db->fetchRow($db->select('COUNT(coid) AS c')->from('table.comments'));

        return array(
            'title' => self::option('title'),
            'description' => self::option('description'),
            'keywords' => self::option('keywords'),
            'siteUrl' => self::siteUrl(),
            'generator' => self::option('generator'),
            'stats' => array(
                'posts' => $count('post'),
                'pages' => $count('page'),
                'categories' => $metaCount('category'),
                'tags' => $metaCount('tag'),
                'comments' => (int)$commentRow['c'],
            ),
        );
    }

    /**
     * update_site_options
     *
     * @access public
     * @param array $args
     * @throws McpServer_ToolException
     * @return array
     */
    public static function updateSiteOptions(array $args)
    {
        if (empty($args['options']) || !is_array($args['options'])) {
            throw new McpServer_ToolException('参数错误: 需要 options 对象');
        }

        $allowed = array_map('trim', explode(',', self::EDITABLE_OPTIONS));
        $db = self::db();
        $updated = array();
        $rejected = array();

        foreach ($args['options'] as $name => $value) {
            if (!in_array($name, $allowed, true)) {
                $rejected[] = $name;
                continue;
            }
            if (!is_string($value) && !is_numeric($value)) {
                $rejected[] = $name;
                continue;
            }
            $db->query($db->update('table.options')->rows(array('value' => (string)$value))
                ->where('name = ?', $name)->where('user = ?', 0));
            $updated[$name] = (string)$value;
        }

        if (empty($updated)) {
            throw new McpServer_ToolException('没有可更新的选项 (全部在白名单外或类型非法)'
                . (empty($rejected) ? '' : ': ' . implode(', ', $rejected)));
        }

        return array(
            'updated' => $updated,
            'rejected' => $rejected,
        );
    }
}
