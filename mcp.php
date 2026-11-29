<?php
declare(strict_types=1);

/**
 * MCP 入口（Streamable HTTP）。
 * 地址：https://你的域名/mcp.php
 * 鉴权：Authorization: Bearer <在「我的 API Key」创建的 Key>
 */

if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['jsonrpc' => '2.0', 'id' => null,
        'error' => ['code' => -32000, 'message' => '系统尚未安装']]);
    exit;
}

require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/api.php';
require __DIR__ . '/app/mcp.php';
/*
 * 系统 Key 的共用工具（2.7.0）。必须显式加载：
 * api.php 那条路是 api.php → app/sysapi.php → require sysapi_lib.php，
 * 而 MCP 这条路不经过 app/sysapi.php（那是 REST 路由，这里面是 mcp_sys.php），
 * 少了这一行，mcp_sys.php 里所有 sysapi_bool() / sysapi_guard() 调用都会
 * 「Call to undefined function」→ 整条 MCP 系统工具链 500。
 */
require_once __DIR__ . '/app/sysapi_lib.php';
// 系统 Key 的 MCP 工具集（2.7.0）。必须排在 mcp.php 之后：
// mcp_sys_handle() 要用 mcp.php 里的 mcp_respond/mcp_error/mcp_result 那批协议函数。
require __DIR__ . '/app/mcp_sys.php';

mcp_handle();
