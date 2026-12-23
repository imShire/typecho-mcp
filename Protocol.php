<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 工具业务异常: 消息会作为 isError 结果返回给 MCP 客户端
 */
class McpServer_ToolException extends Exception
{
}

/**
 * MCP 协议层: JSON-RPC 2.0 编解码 + tools 注册表分发
 *
 * 只实现 Streamable HTTP 必需的子集:
 *   initialize / ping / tools/list / tools/call / notifications/*
 */
class McpServer_Protocol
{
    /** JSON-RPC 标准错误码 */
    const ERR_PARSE = -32700;
    const ERR_INVALID_REQUEST = -32600;
    const ERR_METHOD_NOT_FOUND = -32601;
    const ERR_INVALID_PARAMS = -32602;
    const ERR_INTERNAL = -32603;

    /**
     * 工具注册表: 名称 => array(desc, inputSchema, handler)
     * handler 签名: function (array $args): array
     */
    private static function registry()
    {
        return array(
            // ---- 站点 ----
            'get_site_info' => array(
                'description' => '获取站点信息: 标题、描述、地址、Typecho 版本、文章/页面/分类/评论统计',
                'inputSchema' => array('type' => 'object', 'properties' => new stdClass),
                'handler' => array('McpServer_SiteTool', 'getSiteInfo'),
            ),
            'update_site_options' => array(
                'description' => '更新白名单内的站点选项 (title/description/siteUrl/keywords 等)',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'options' => array(
                            'type' => 'object',
                            'description' => '要更新的选项键值对',
                        ),
                    ),
                    'required' => array('options'),
                ),
                'handler' => array('McpServer_SiteTool', 'updateSiteOptions'),
            ),

            // ---- 文章 ----
            'list_posts' => array(
                'description' => '列出文章 (导航链接), 支持状态/分类/关键词过滤和分页',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'page' => array('type' => 'integer', 'minimum' => 1, 'default' => 1),
                        'pageSize' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20),
                        'status' => array('type' => 'string', 'enum' => array('publish', 'draft', 'hidden')),
                        'categorySlug' => array('type' => 'string'),
                        'keyword' => array('type' => 'string'),
                    ),
                ),
                'handler' => array('McpServer_ContentTool', 'listPosts'),
            ),
            'get_post' => array(
                'description' => '按 cid 获取文章详情, 含分类、标签、附件引用',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array('cid' => array('type' => 'integer', 'minimum' => 1)),
                    'required' => array('cid'),
                ),
                'handler' => array('McpServer_ContentTool', 'getPost'),
            ),
            'create_post' => array(
                'description' => '新建文章。categorySlugs 指定分类, tags 不存在则自动创建',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'title' => array('type' => 'string'),
                        'text' => array('type' => 'string'),
                        'slug' => array('type' => 'string'),
                        'markdown' => array('type' => 'boolean', 'default' => false, 'description' => 'text 是否为 Markdown (站点开启 markdown 时自动加前缀)'),
                        'categorySlugs' => array('type' => 'array', 'items' => array('type' => 'string')),
                        'tags' => array('type' => 'array', 'items' => array('type' => 'string')),
                        'status' => array('type' => 'string', 'enum' => array('publish', 'draft', 'hidden'), 'default' => 'publish'),
                        'password' => array('type' => 'string', 'description' => '文章密码, 留空不加密'),
                        'created' => array('type' => 'integer', 'description' => '发布时间 unix 时间戳, 默认当前'),
                    ),
                    'required' => array('title'),
                ),
                'handler' => array('McpServer_ContentTool', 'createPost'),
            ),
            'update_post' => array(
                'description' => '按 cid 更新文章字段',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'cid' => array('type' => 'integer', 'minimum' => 1),
                        'title' => array('type' => 'string'),
                        'text' => array('type' => 'string'),
                        'slug' => array('type' => 'string'),
                        'markdown' => array('type' => 'boolean'),
                        'categorySlugs' => array('type' => 'array', 'items' => array('type' => 'string')),
                        'tags' => array('type' => 'array', 'items' => array('type' => 'string')),
                        'status' => array('type' => 'string', 'enum' => array('publish', 'draft', 'hidden')),
                        'password' => array('type' => 'string'),
                    ),
                    'required' => array('cid'),
                ),
                'handler' => array('McpServer_ContentTool', 'updatePost'),
            ),
            'delete_post' => array(
                'description' => '删除文章及其评论/附件引用 (危险操作)',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'cid' => array('type' => 'integer', 'minimum' => 1),
                        'confirm' => array('type' => 'boolean', 'default' => false, 'description' => '必须显式传 true 才会执行删除'),
                    ),
                    'required' => array('cid'),
                ),
                'handler' => array('McpServer_ContentTool', 'deletePost'),
            ),

            // ---- 页面 ----
            'list_pages' => array(
                'description' => '列出独立页面, 支持分页',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'page' => array('type' => 'integer', 'minimum' => 1, 'default' => 1),
                        'pageSize' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20),
                    ),
                ),
                'handler' => array('McpServer_ContentTool', 'listPages'),
            ),
            'get_page' => array(
                'description' => '按 cid 获取页面详情',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array('cid' => array('type' => 'integer', 'minimum' => 1)),
                    'required' => array('cid'),
                ),
                'handler' => array('McpServer_ContentTool', 'getPage'),
            ),
            'create_page' => array(
                'description' => '新建独立页面, parent 可指定父页面 cid',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'title' => array('type' => 'string'),
                        'text' => array('type' => 'string'),
                        'slug' => array('type' => 'string'),
                        'markdown' => array('type' => 'boolean', 'default' => false),
                        'parent' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
                        'status' => array('type' => 'string', 'enum' => array('publish', 'draft', 'hidden'), 'default' => 'publish'),
                    ),
                    'required' => array('title'),
                ),
                'handler' => array('McpServer_ContentTool', 'createPage'),
            ),
            'update_page' => array(
                'description' => '按 cid 更新页面字段',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'cid' => array('type' => 'integer', 'minimum' => 1),
                        'title' => array('type' => 'string'),
                        'text' => array('type' => 'string'),
                        'slug' => array('type' => 'string'),
                        'markdown' => array('type' => 'boolean'),
                        'parent' => array('type' => 'integer', 'minimum' => 0),
                        'status' => array('type' => 'string', 'enum' => array('publish', 'draft', 'hidden')),
                        'order' => array('type' => 'integer'),
                    ),
                    'required' => array('cid'),
                ),
                'handler' => array('McpServer_ContentTool', 'updatePage'),
            ),
            'delete_page' => array(
                'description' => '删除独立页面 (危险操作)',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'cid' => array('type' => 'integer', 'minimum' => 1),
                        'confirm' => array('type' => 'boolean', 'default' => false),
                    ),
                    'required' => array('cid'),
                ),
                'handler' => array('McpServer_ContentTool', 'deletePage'),
            ),

            // ---- 分类与标签 ----
            'list_categories' => array(
                'description' => '列出全部分类 (含每类文章数)',
                'inputSchema' => array('type' => 'object', 'properties' => new stdClass),
                'handler' => array('McpServer_TaxonomyTool', 'listCategories'),
            ),
            'create_category' => array(
                'description' => '新建分类',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'name' => array('type' => 'string'),
                        'slug' => array('type' => 'string'),
                        'description' => array('type' => 'string'),
                        'parent' => array('type' => 'integer', 'minimum' => 0, 'default' => 0),
                    ),
                    'required' => array('name'),
                ),
                'handler' => array('McpServer_TaxonomyTool', 'createCategory'),
            ),
            'update_category' => array(
                'description' => '按 mid 更新分类',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'mid' => array('type' => 'integer', 'minimum' => 1),
                        'name' => array('type' => 'string'),
                        'slug' => array('type' => 'string'),
                        'description' => array('type' => 'string'),
                        'parent' => array('type' => 'integer', 'minimum' => 0),
                    ),
                    'required' => array('mid'),
                ),
                'handler' => array('McpServer_TaxonomyTool', 'updateCategory'),
            ),
            'delete_category' => array(
                'description' => '删除分类, 仍有文章的分类会被拒绝 (危险操作)',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'mid' => array('type' => 'integer', 'minimum' => 1),
                        'confirm' => array('type' => 'boolean', 'default' => false),
                    ),
                    'required' => array('mid'),
                ),
                'handler' => array('McpServer_TaxonomyTool', 'deleteCategory'),
            ),
            'list_tags' => array(
                'description' => '列出全部标签',
                'inputSchema' => array('type' => 'object', 'properties' => new stdClass),
                'handler' => array('McpServer_TaxonomyTool', 'listTags'),
            ),
            'delete_tag' => array(
                'description' => '删除标签 (危险操作)',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'mid' => array('type' => 'integer', 'minimum' => 1),
                        'confirm' => array('type' => 'boolean', 'default' => false),
                    ),
                    'required' => array('mid'),
                ),
                'handler' => array('McpServer_TaxonomyTool', 'deleteTag'),
            ),

            // ---- 评论 ----
            'list_comments' => array(
                'description' => '列出评论, 按状态过滤',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'page' => array('type' => 'integer', 'minimum' => 1, 'default' => 1),
                        'pageSize' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20),
                        'status' => array('type' => 'string', 'enum' => array('approved', 'waiting', 'spam')),
                        'cid' => array('type' => 'integer', 'minimum' => 1, 'description' => '只列出指定文章的评论'),
                    ),
                ),
                'handler' => array('McpServer_CommentTool', 'listComments'),
            ),
            'get_comment' => array(
                'description' => '按 coid 获取评论详情',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array('coid' => array('type' => 'integer', 'minimum' => 1)),
                    'required' => array('coid'),
                ),
                'handler' => array('McpServer_CommentTool', 'getComment'),
            ),
            'set_comment_status' => array(
                'description' => '审核通过 / 标记垃圾 / 移至待审',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'coid' => array('type' => 'integer', 'minimum' => 1),
                        'status' => array('type' => 'string', 'enum' => array('approved', 'waiting', 'spam')),
                    ),
                    'required' => array('coid', 'status'),
                ),
                'handler' => array('McpServer_CommentTool', 'setCommentStatus'),
            ),
            'reply_comment' => array(
                'description' => '以管理员身份回复评论',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'coid' => array('type' => 'integer', 'minimum' => 1),
                        'text' => array('type' => 'string'),
                    ),
                    'required' => array('coid', 'text'),
                ),
                'handler' => array('McpServer_CommentTool', 'replyComment'),
            ),
            'delete_comment' => array(
                'description' => '删除评论 (危险操作)',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'coid' => array('type' => 'integer', 'minimum' => 1),
                        'confirm' => array('type' => 'boolean', 'default' => false),
                    ),
                    'required' => array('coid'),
                ),
                'handler' => array('McpServer_CommentTool', 'deleteComment'),
            ),

            // ---- 附件 ----
            'upload_attachment' => array(
                'description' => '上传附件: base64 内容 + 文件名, 返回附件 cid 和 URL',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'filename' => array('type' => 'string', 'description' => '如 icon.png'),
                        'contentBase64' => array('type' => 'string'),
                        'cid' => array('type' => 'integer', 'minimum' => 1, 'description' => '关联的文章/页面 cid, 可选'),
                    ),
                    'required' => array('filename', 'contentBase64'),
                ),
                'handler' => array('McpServer_AttachmentTool', 'uploadAttachment'),
            ),
            'list_attachments' => array(
                'description' => '列出附件, 按时间倒序分页',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'page' => array('type' => 'integer', 'minimum' => 1, 'default' => 1),
                        'pageSize' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20),
                    ),
                ),
                'handler' => array('McpServer_AttachmentTool', 'listAttachments'),
            ),
            'delete_attachment' => array(
                'description' => '删除附件及其物理文件 (危险操作)',
                'inputSchema' => array(
                    'type' => 'object',
                    'properties' => array(
                        'cid' => array('type' => 'integer', 'minimum' => 1),
                        'confirm' => array('type' => 'boolean', 'default' => false),
                    ),
                    'required' => array('cid'),
                ),
                'handler' => array('McpServer_AttachmentTool', 'deleteAttachment'),
            ),
        );
    }

    /**
     * 工具清单 (供插件配置页"当前支持的能力"展示)
     *
     * @access public
     * @return array array(array('name' => ..., 'description' => ...))
     */
    public static function toolList()
    {
        $result = array();
        foreach (self::registry() as $name => $def) {
            $result[] = array('name' => $name, 'description' => $def['description']);
        }
        return $result;
    }

    /**
     * 处理单个 JSON-RPC 消息, 返回响应数组 (通知返回 NULL)
     *
     * @access public
     * @param string $rawBody php://input 原始内容
     * @return array|NULL
     */
    public static function handle($rawBody)
    {
        $message = json_decode($rawBody, true);
        if (NULL === $message || !is_array($message)) {
            return self::errorResponse(NULL, self::ERR_PARSE, 'Parse error: 请求体不是合法 JSON');
        }

        // 只支持单条请求 (batch 用不到, 按 invalid request 拒绝)
        if (isset($message[0])) {
            return self::errorResponse(NULL, self::ERR_INVALID_REQUEST, 'Batch requests are not supported');
        }

        $id = isset($message['id']) ? $message['id'] : NULL;
        $method = isset($message['method']) ? $message['method'] : NULL;
        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : array();

        // 通知 (无 id) 一律静默接受
        if (!isset($message['id'])) {
            return NULL;
        }

        if (!is_string($method)) {
            return self::errorResponse($id, self::ERR_INVALID_REQUEST, 'Invalid Request: 缺少 method');
        }

        switch ($method) {
            case 'initialize':
                return self::resultResponse($id, array(
                    'protocolVersion' => McpServer_Plugin::PROTOCOL_VERSION,
                    'capabilities' => array('tools' => new stdClass),
                    'serverInfo' => array(
                        'name' => 'typecho-mcp',
                        'version' => McpServer_Plugin::VERSION,
                    ),
                ));

            case 'ping':
                return self::resultResponse($id, new stdClass);

            case 'tools/list':
                $tools = array();
                foreach (self::registry() as $name => $def) {
                    $tools[] = array(
                        'name' => $name,
                        'description' => $def['description'],
                        'inputSchema' => $def['inputSchema'],
                    );
                }
                return self::resultResponse($id, array('tools' => $tools));

            case 'tools/call':
                return self::callTool($id, $params);

            default:
                return self::errorResponse($id, self::ERR_METHOD_NOT_FOUND, 'Method not found: ' . $method);
        }
    }

    /**
     * 分发工具调用
     *
     * @access private
     * @param mixed $id 请求 id
     * @param array $params 工具名与参数
     * @return array
     */
    private static function callTool($id, $params)
    {
        if (empty($params['name']) || !is_string($params['name'])) {
            return self::errorResponse($id, self::ERR_INVALID_PARAMS, 'Invalid params: 缺少 tools/call.name');
        }
        $name = $params['name'];
        $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : array();

        $registry = self::registry();
        if (!isset($registry[$name])) {
            return self::errorResponse($id, self::ERR_INVALID_PARAMS, 'Unknown tool: ' . $name);
        }

        try {
            $data = call_user_func($registry[$name]['handler'], $args);
            return self::resultResponse($id, array(
                'content' => array(
                    array('type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE)),
                ),
                'isError' => false,
            ));
        } catch (McpServer_ToolException $e) {
            return self::resultResponse($id, array(
                'content' => array(
                    array('type' => 'text', 'text' => $e->getMessage()),
                ),
                'isError' => true,
            ));
        } catch (Throwable $e) {
            // Throwable 而非 Exception: Typecho 1.3 大量使用类型声明,
            // 参数类型不符会抛 TypeError, 必须兜住并按业务错误返回。
            // 不向客户端回显内部细节 (类名/SQL), 完整堆栈只进服务端日志。
            error_log('McpServer tool "' . $name . '" error: ' . $e->getMessage()
                . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return self::resultResponse($id, array(
                'content' => array(
                    array('type' => 'text', 'text' => '内部错误, 详情已记录到服务器日志'),
                ),
                'isError' => true,
            ));
        }
    }

    /**
     * 设置 HTTP 状态码 (跨 1.1/1.2/1.3 兼容)
     *
     * Typecho 1.3 在输出缓冲回调里用 Response 实例的 status 统一发送状态行,
     * 直接 header('HTTP/1.1 ...') 会被覆盖, 必须同时设置实例状态。
     *
     * @access public
     * @param integer $code
     * @return void
     */
    public static function setHttpStatus($code)
    {
        if (class_exists('Typecho_Response') && method_exists('Typecho_Response', 'getInstance')) {
            $response = Typecho_Response::getInstance();
            if (is_object($response) && method_exists($response, 'setStatus')) {
                $response->setStatus($code);
            }
        }
        if (!headers_sent()) {
            $texts = array(
                200 => 'OK', 202 => 'Accepted', 401 => 'Unauthorized',
                404 => 'Not Found', 405 => 'Method Not Allowed',
            );
            header('HTTP/1.1 ' . $code . ' ' . (isset($texts[$code]) ? $texts[$code] : 'Error'), true, $code);
        }
    }

    /**
     * 构造 result 响应
     *
     * @access private
     * @param mixed $id
     * @param mixed $result
     * @return array
     */
    private static function resultResponse($id, $result)
    {
        return array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result);
    }

    /**
     * 构造 error 响应 (Action 的 405 等非 JSON-RPC 场景也复用)
     *
     * @access public
     * @param mixed $id
     * @param integer $code
     * @param string $message
     * @return array
     */
    public static function errorResponse($id, $code, $message)
    {
        return array(
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => array('code' => $code, 'message' => $message),
        );
    }
}
