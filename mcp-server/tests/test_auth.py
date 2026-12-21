"""Tests for bearer token authentication on the HTTP transport.

Requests go through the real MCP HTTP app, which talks to a fake Todo-Me API.
"""

import asyncio
import importlib
import json
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import httpx
import pytest

from todo_me_mcp import config, server

ALICE = "tm_" + "a" * 64
BOB = "tm_" + "b" * 64
REVOKED = "tm_" + "c" * 64
SERVER_KEY = "tm_" + "d" * 64


class FakeTodoApi(ThreadingHTTPServer):
    """Accepts ALICE and BOB, and reports which token each request carried."""

    def __init__(self):
        super().__init__(("127.0.0.1", 0), _Handler)
        self.requests: list[dict] = []
        self.broken = False

    @property
    def url(self) -> str:
        return f"http://127.0.0.1:{self.server_port}"


class _Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        token = (self.headers.get("Authorization") or "").removeprefix("Bearer ")
        self.server.requests.append(
            {"path": self.path, "token": token, "cookie": self.headers.get("Cookie")}
        )
        if self.server.broken:
            return self._reply(503, {"success": False})
        if token not in (ALICE, BOB):
            return self._reply(401, {"success": False})
        if self.path == "/api/v1/auth/me":
            return self._reply(200, {"success": True, "data": {"id": f"user-{token[3]}"}})
        time.sleep(0.05)  # let concurrent requests overlap
        return self._reply(200, {"success": True, "data": {"seen": token}})

    def _reply(self, status: int, body: dict):
        payload = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(payload)))
        self.send_header("Set-Cookie", "PHPSESSID=someones-session; path=/")
        self.end_headers()
        self.wfile.write(payload)

    def log_message(self, *args):
        pass


@pytest.fixture
def todo_api():
    fake = FakeTodoApi()
    threading.Thread(target=fake.serve_forever, daemon=True).start()
    yield fake
    fake.shutdown()
    fake.server_close()


@pytest.fixture
def http_server(monkeypatch, todo_api):
    """The server module loaded in HTTP mode, with a server-side key that must go unused."""
    with monkeypatch.context() as env:
        env.setenv("MCP_TRANSPORT", "http")
        env.setenv("MCP_HOST", "0.0.0.0")
        env.setenv("TODO_API_URL", todo_api.url)
        env.setenv("TODO_API_KEY", SERVER_KEY)
        importlib.reload(config)
        yield importlib.reload(server)
    importlib.reload(config)
    importlib.reload(server)


async def _call(http_server, *requests: tuple[str | None, str, dict]) -> list[httpx.Response]:
    """Send (token, method, params) JSON-RPC requests concurrently."""
    app = http_server.mcp.streamable_http_app()
    transport = httpx.ASGITransport(app=app, raise_app_exceptions=False)
    async with http_server.mcp.session_manager.run():
        async with httpx.AsyncClient(transport=transport, base_url="http://mcp") as client:
            return await asyncio.gather(*(
                client.post(
                    "/mcp",
                    json={"jsonrpc": "2.0", "id": 1, "method": method, "params": params},
                    headers={"Accept": "application/json, text/event-stream"}
                    | ({"Authorization": f"Bearer {token}"} if token is not None else {}),
                )
                for token, method, params in requests
            ))


LIST_TOOLS = ("tools/list", {})
GET_TODAY = ("tools/call", {"name": "get_today", "arguments": {}})


@pytest.mark.parametrize("token", [None, "", "nonsense", ALICE + "a", ALICE.upper(), REVOKED])
async def test_rejects_bad_tokens(http_server, token):
    [response] = await _call(http_server, (token, *LIST_TOOLS))
    assert response.status_code == 401
    assert "list_todos" not in response.text
    assert "resource_metadata" not in response.headers["www-authenticate"]


async def test_malformed_token_is_not_sent_to_the_api(http_server, todo_api):
    await _call(http_server, ("nonsense", *LIST_TOOLS))
    assert todo_api.requests == []


async def test_fails_closed_when_the_api_is_down(http_server, todo_api):
    todo_api.broken = True
    [response] = await _call(http_server, (ALICE, *LIST_TOOLS))
    assert response.status_code == 500
    assert "list_todos" not in response.text


async def test_valid_token_lists_tools(http_server):
    [response] = await _call(http_server, (ALICE, *LIST_TOOLS))
    assert response.status_code == 200
    assert "list_todos" in response.text


async def test_each_caller_uses_their_own_token(http_server, todo_api):
    tokens = [ALICE, BOB] * 5
    responses = await _call(http_server, *((token, *GET_TODAY) for token in tokens))
    for token, response in zip(tokens, responses):
        assert token in response.text
    assert SERVER_KEY not in {request["token"] for request in todo_api.requests}


async def test_cookies_are_not_kept_between_calls(http_server, todo_api):
    await _call(http_server, (ALICE, *GET_TODAY))
    await _call_again(http_server)
    assert len(todo_api.requests) > 2
    assert {request["cookie"] for request in todo_api.requests} == {None}


async def _call_again(http_server):
    # The session manager only runs once per instance; the shared API client is what matters here
    http_server.mcp._session_manager = None
    await _call(http_server, (BOB, *GET_TODAY))


async def test_health_needs_no_token(http_server):
    transport = httpx.ASGITransport(app=http_server.mcp.streamable_http_app())
    async with httpx.AsyncClient(transport=transport, base_url="http://mcp") as client:
        response = await client.get("/health")
    assert response.status_code == 200
