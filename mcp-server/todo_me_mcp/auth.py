"""Bearer token authentication for the HTTP transport.

Callers send their own Todo-Me API token. It is checked against the Todo-Me API on every
request (so revoking it takes effect at once) and then used for that caller's API calls.
"""

import re

import httpx
from mcp.server.auth.middleware.auth_context import get_access_token
from mcp.server.auth.provider import AccessToken

from .api_client import ApiError

_NAMED_TOKEN = re.compile(r"tm_[0-9a-f]{64}")


class TodoTokenVerifier:
    """Accepts named Todo-Me API tokens that the Todo-Me API accepts."""

    def __init__(self, base_url: str):
        self._url = f"{base_url.rstrip('/')}/api/v1/auth/me"

    async def verify_token(self, token: str) -> AccessToken | None:
        if not _NAMED_TOKEN.fullmatch(token):
            return None

        async with httpx.AsyncClient(timeout=10.0) as client:
            response = await client.get(self._url, headers={"Authorization": f"Bearer {token}"})

        if response.status_code == 401:
            return None

        # Anything but a genuine API success must not let the caller in
        response.raise_for_status()
        user_id = response.json()["data"]["id"]
        return AccessToken(token=token, client_id=user_id, scopes=[], subject=user_id)


def caller_token() -> str:
    """Return the token of the request being handled."""
    access_token = get_access_token()
    if access_token is None:
        raise ApiError("Authentication required.", status_code=401)
    return access_token.token
