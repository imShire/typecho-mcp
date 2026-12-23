# Typecho MCP (McpServer)

Typecho 的 [MCP (Model Context Protocol)](https://modelcontextprotocol.io) 服务端插件。在站点上暴露 `POST /mcp` 端点,让 Claude Code、Claude Desktop 等 MCP 客户端通过标准协议管理站点内容——用自然语言发文章、管分类、审评论、传附件。

- 协议: MCP 2025-03-26 Streamable HTTP (JSON-RPC 2.0)
- 鉴权: 固定 Bearer Token (`Authorization: Bearer <token>`)
- 兼容: Typecho 1.1 / 1.2 / 1.3,PHP 7.0+
- 工具: 26 个(站点、文章、页面、分类、标签、评论、附件)

## 安装

1. 从 [Releases](https://github.com/imShire/typecho-mcp/releases) 下载 `McpServer.zip`,解压后确保目录名为 `McpServer`
2. 上传到 `usr/plugins/`
3. 后台 → 插件 → 启用 McpServer
4. 进入插件设置:点 **生成随机 Token** 并保存(配置页会列出全部 26 个工具的能力清单)

## MCP 客户端接入

端点: `POST {站点地址}/mcp`,请求头 `Authorization: Bearer <token>`。

**Claude Code** (`~/.claude.json` 或 `claude mcp add`):

```json
{
  "mcpServers": {
    "typecho": {
      "type": "http",
      "url": "https://your-site.com/mcp",
      "headers": { "Authorization": "Bearer <token>" }
    }
  }
}
```

**Claude Desktop** (`claude_desktop_config.json`):

```json
{
  "mcpServers": {
    "typecho": {
      "transport": "http",
      "url": "https://your-site.com/mcp",
      "headers": { "Authorization": "Bearer <token>" }
    }
  }
}
```

## 工具清单

| 分组 | 工具 |
|---|---|
| 站点 | `get_site_info` `update_site_options` |
| 文章 | `list_posts` `get_post` `create_post` `update_post` `delete_post` |
| 页面 | `list_pages` `get_page` `create_page` `update_page` `delete_page` |
| 分类标签 | `list_categories` `create_category` `update_category` `delete_category` `list_tags` `delete_tag` |
| 评论 | `list_comments` `get_comment` `set_comment_status` `reply_comment` `delete_comment` |
| 附件 | `upload_attachment` `list_attachments` `delete_attachment` |

## 安全说明

- **只用 HTTPS + Authorization 请求头传 token**,切勿拼在 URL 上(会写进访问日志)
- Token 即全站内容管理权,请使用至少 20 位随机串(配置页可一键生成)
- 删除类工具必须显式传 `confirm: true`,防止 LLM 客户端误操作
- 附件上传受站点"允许的文件类型"白名单约束(默认仅图片),落盘文件名随机重命名
- 全部数据库操作走查询构造器参数绑定;请求体有 16MB 硬上限;分类/标签数量有上限
- 内部错误详情只记录服务器日志,不回显给客户端

## 测试

```bash
# 本地/任意环境集成测试 (33 项断言)
bash tests/integration-test.sh http://127.0.0.1:8080/mcp <token>

# 线上冒烟 (自包含读写闭环, 不触碰真实内容)
bash tests/live-smoke-test.sh https://your-site.com/mcp <token>
```

## License

GPL-2.0 (与 Typecho 保持一致)
