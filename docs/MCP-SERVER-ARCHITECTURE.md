# MCP Server Architecture

How the MCP server in `mcp-server/` works. For installing it and connecting a client, see [mcp-server/README.md](../mcp-server/README.md).

## Overview

The server is a thin Python (FastMCP) layer that turns MCP tool calls into Todo-Me REST API requests. It never touches the database and stores nothing, so validation, ownership, token permissions and rate limits all stay in the API.

| Transport | For | Token |
|-----------|-----|-------|
| `stdio` (default) | Claude Desktop and Claude Code on your own machine | `TODO_API_KEY` in the client's config |
| `http` (Streamable HTTP) | claude.ai connectors and other remote clients | Each caller sends their own in the `Authorization` header |

```
 claude.ai / remote client             Claude Desktop / Claude Code
          |                                       |
          | HTTPS, Bearer tm_...                  | starts a local process
          v                                       v
 host nginx  /todo-me/mcp/                MCP server (stdio)
          |                                       |
          v                                       | HTTPS, Bearer tm_...
 todo-mcp container (127.0.0.1:8084)              |
          |                                       |
          | http://web:80, caller's token         |
          v                                       v
 +------------------------ Todo-Me REST API ------------------------+
```

## Authentication

Both transports use named API tokens (`tm_` prefix), created in **Settings > API Tokens**. Login tokens are not accepted over HTTP. A token's scopes decide what it can do; see [SECURITY.md](SECURITY.md#named-api-tokens-and-scopes).

### HTTP transport

The MCP server holds no credentials of its own. For every request it:

1. Rejects anything that isn't shaped like a named token (`tm_` + 64 hex characters) with a 401.
2. Checks the token with `GET /api/v1/auth/me`. A 401 is passed on; any other failure also refuses the request.
3. Makes the tool's API calls with that same token, so expiration, scopes, ownership and rate limits are enforced by the existing API.

The check isn't cached, so a revoked token stops working at once. The transport is stateless, and the shared HTTP client keeps no cookies, so nothing carries over from one caller to another. See `mcp-server/todo_me_mcp/auth.py`.

### Why not OAuth

claude.ai custom connectors can send a fixed request header, and named tokens already provide scopes, expiration and revocation. OAuth would add an authorization server for no gain on a self-hosted instance. Revisit it if a client you need can't send a header.

## Nginx Configuration

Add to the host's Nginx config. This block must appear alongside the existing `^~ /todo-me/` location block. The longer prefix (`/todo-me/mcp/`) takes priority automatically under Nginx's `^~` matching rules.

> **Prerequisite:** The `api_limit` rate limit zone must be defined in the `http` block. For example: `limit_req_zone $binary_remote_addr zone=api_limit:10m rate=10r/s;`. Without it, leave out the `limit_req` line.

```nginx
# MCP Server (Streamable HTTP)
location ^~ /todo-me/mcp/ {
    limit_req zone=api_limit burst=20 nodelay;

    proxy_pass http://127.0.0.1:8084/;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header Connection "";

    proxy_buffering off;
    proxy_cache off;
}
```

## Tools

### Core

| MCP Tool | API Endpoint | Method | Notes |
|----------|-------------|--------|-------|
| `list_todos` | `/api/v1/tasks` | GET | Filters: status, priority (1-5), due dates, project_ids, tag_ids, search |
| `get_todo` | `/api/v1/tasks/{id}` | GET | Returns full task with subtask counts |
| `create_todo` | `/api/v1/tasks` | POST | Support natural language via `?parse_natural_language=true` |
| `update_todo` | `/api/v1/tasks/{id}` | PATCH | Title, description, priority (1-5), due_date, project_id, tag_ids |
| `complete_todo` | `/api/v1/tasks/{id}/status` | PATCH | Body: `{"status": "completed"}` (generic status endpoint) |
| `delete_todo` | `/api/v1/tasks/{id}` | DELETE | Hard delete (60s undo token returned via Redis) |
| `list_tags` | `/api/v1/tags` | GET | Required for tag-aware task creation/updates |

**Task statuses:** `pending`, `in_progress`, `completed`
**Priority:** Integer 1-5 (1 = lowest, 5 = urgent). API uses `priority_min`/`priority_max` for filtering.

> **Note:** The API's `GET /api/v1/tasks` defaults to `exclude_subtasks=true`. Subtasks are hidden unless explicitly requested. Use `list_subtasks` for direct access to a task's subtasks.

### Extended

| MCP Tool | API Endpoint | Method | Notes |
|----------|-------------|--------|-------|
| `undo` | `/api/v1/undo` | POST | Execute undo using token from mutation tools (60s TTL, single-use) |
| `get_today` | `/api/v1/tasks/today` | GET | Today + overdue daily view |
| `get_overdue` | `/api/v1/tasks/overdue` | GET | Overdue tasks only |
| `get_upcoming` | `/api/v1/tasks/upcoming` | GET | Tasks due in next N days (1-90, default 7) |
| `search` | `/api/v1/search` | GET | Global full-text search across tasks, projects, tags |
| `list_projects` | `/api/v1/projects` | GET | Project list with task counts for context discovery |
| `reschedule_todo` | `/api/v1/tasks/{id}/reschedule` | PATCH | Natural language ("next Monday") or ISO date rescheduling |
| `list_subtasks` | `/api/v1/tasks/{id}/subtasks` | GET | Subtasks of a parent task |
| `create_subtask` | `/api/v1/tasks/{id}/subtasks` | POST | Create subtask (max 1 level nesting, inherits parent project) |

### Undo Tokens

The API returns `undoToken` values on `update_todo`, `delete_todo`, `complete_todo`, and `reschedule_todo` operations. These tokens expire after 60 seconds and allow single-use reversal. The `undo` tool executes the reversal via `POST /api/v1/undo` with `{"token": "..."}`.

### Pagination

The API paginates with `page` and `limit` parameters (default limit: 20, max: 100). List tools expose both. Response metadata includes `total`, `page`, `limit`, and `totalPages` for navigation.

## API Client

- `TODO_API_URL` includes any path prefix (`https://todo.example.com/todo-me`); API paths are appended to it.
- The API's response envelope is unwrapped: tools return `data`. List results contain `items` and `meta` (`total`, `page`, `limit`, `totalPages`).
- Failures become short error messages without internal details. The [README](../mcp-server/README.md#troubleshooting) lists them.

## Operations

- **Deploying:** `scripts/deploy/update-web.sh` builds and starts the container along with the rest of the app.
- **Health check:** `GET /health` needs no token. It only shows that the server is running.
- **Logs:** `docker logs todo-mcp`. Failed API calls log the method, path, status and a body snippet, never the token. The app logs each request made with a named token, including the token's ID.
- **Checking access control:** a request without a token must get a 401:
  ```bash
  curl -s -o /dev/null -w '%{http_code}\n' -X POST https://todo.example.com/todo-me/mcp/mcp
  ```
- **Dependencies:** direct dependencies are pinned in `requirements.txt` and updated by Dependabot. CI runs `pip-audit` and scans the image.
