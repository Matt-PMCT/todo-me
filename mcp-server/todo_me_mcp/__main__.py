"""Entry point for ``python -m todo_me_mcp``."""

import logging
import sys

from .config import MCP_LOG_LEVEL, MCP_TRANSPORT, TODO_API_KEY

logging.basicConfig(level=MCP_LOG_LEVEL.upper(), stream=sys.stderr)

# Over HTTP every caller sends their own token, so there is no server-side key
if MCP_TRANSPORT != "http" and not TODO_API_KEY:
    print(
        "ERROR: TODO_API_KEY is required. Set it in your environment or .env file.",
        file=sys.stderr,
    )
    sys.exit(1)

from .server import mcp  # noqa: E402 — import after validation

mcp.run(transport="streamable-http" if MCP_TRANSPORT == "http" else "stdio")
