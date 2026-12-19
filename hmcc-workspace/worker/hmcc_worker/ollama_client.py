"""Privacy-gated stdlib HTTP client for the local Ollama vision endpoint.

Release 1 allows ONLY church-controlled local/private Ollama endpoints: no
public internet hosts/IPs, no API keys, no external AI SDKs. Requests send
only the configured model, fixed prompt text and a base64-encoded image; no
metadata, filenames, face data or person names are included.

Privacy gate (fail-closed):
* Credentials, query strings and fragments are rejected.
* Strict standard IPv4/IPv6 literals are allowed only when loopback/private
  (127/8, 10/8, 172.16/12, 192.168/16, 169.254/16, ::1, fc00::/7, fe80::/10).
* Ambiguous/numeric host forms (decimal/octal/hex IPv4, shorthand, numeric
  labels, 0x-prefixed labels) are rejected before any resolver call.
* Hostnames are resolved with ``socket.getaddrinfo`` (injectable for tests)
  and EVERY resolved address must be loopback/private or explicitly
  allowlisted; resolution failure or any public resolved address is rejected.
* Requests use a private opener with environment proxies disabled, HTTP
  redirects rejected (never followed) and TLS verification enabled (shared
  fail-closed gate in ``local_http.py``; DNS-rebinding/TOCTOU residual is
  documented there and in the operations runbook / STORAGE_GATE).

Transport/HTTP/JSON-envelope failures raise ``OllamaError`` (transient, so
the queue retries). Configuration/privacy violations raise ``ActionConfigError``
before any network call is attempted.
"""
from __future__ import annotations

import base64
import json
from typing import Any, Callable, Iterable
from urllib.error import HTTPError, URLError
from urllib.request import Request

from .local_http import (
    LocalEndpointError,
    build_safe_opener as _shared_safe_opener,
    validate_local_endpoint,
)


class ActionConfigError(LocalEndpointError):
    """Action worker configuration/privacy validation failure."""


class OllamaError(RuntimeError):
    """Local Ollama transport/HTTP/response failure (transient -> retry)."""


def validate_ollama_endpoint(
    endpoint: str,
    *,
    allowed_hosts: Iterable[str] = (),
    resolver: Callable[[str], Iterable[str]] | None = None,
) -> str:
    """Validate an Ollama base URL is local/private (R11 privacy gate).

    Returns the normalised endpoint (trailing slash removed). Raises
    ``ActionConfigError`` for empty/invalid URLs, credentials, query/fragment,
    ambiguous numeric host forms, public IPs, unresolvable hostnames, or any
    resolved address that is not local/private/allowlisted.
    """
    return validate_local_endpoint(
        endpoint,
        service="Ollama",
        allowed_hosts=allowed_hosts,
        resolver=resolver,
        error_cls=ActionConfigError,
    )


def _build_safe_opener():
    # Shared opener: empty proxy dict ignores HTTP_PROXY/HTTPS_PROXY/ALL_PROXY
    # env vars, redirects are rejected, and TLS verification stays enabled.
    return _shared_safe_opener(service="Ollama", redirect_error=OllamaError)


class OllamaClient:
    """Minimal JSON client for Ollama ``/api/chat`` with a local-only gate."""

    def __init__(
        self,
        endpoint: str,
        model: str,
        timeout_s: float = 120.0,
        *,
        allowed_hosts: Iterable[str] = (),
        opener: Callable[..., Any] | None = None,
        resolver: Callable[[str], Iterable[str]] | None = None,
    ):
        if not isinstance(model, str) or not model.strip():
            raise ActionConfigError("HMCC_ACTION_MODEL is not configured")
        try:
            timeout_value = float(timeout_s)
        except (TypeError, ValueError) as exc:
            raise ActionConfigError("action timeout must be numeric") from exc
        if not timeout_value > 0:
            raise ActionConfigError("action timeout must be positive")
        self.endpoint = validate_ollama_endpoint(
            endpoint, allowed_hosts=allowed_hosts, resolver=resolver
        )
        self.model = model.strip()
        self.timeout_s = timeout_value
        self._opener = opener if opener is not None else _build_safe_opener()

    @property
    def chat_url(self) -> str:
        return self.endpoint + "/api/chat"

    def chat(self, prompt: str, image_bytes: bytes) -> str:
        """POST prompt + base64 image to ``/api/chat`` and return content."""
        if not isinstance(prompt, str) or not prompt.strip():
            raise ActionConfigError("action prompt must be non-empty")
        if not isinstance(image_bytes, (bytes, bytearray)) or not image_bytes:
            raise ActionConfigError("image bytes must be non-empty")
        encoded_image = base64.b64encode(bytes(image_bytes)).decode("ascii")
        payload = {
            "model": self.model,
            "stream": False,
            "messages": [
                {
                    "role": "user",
                    "content": prompt,
                    "images": [encoded_image],
                }
            ],
        }
        body = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode(
            "utf-8"
        )
        request = Request(
            self.chat_url,
            data=body,
            method="POST",
            headers={
                "Content-Type": "application/json",
                "Content-Length": str(len(body)),
            },
        )
        try:
            with self._opener(request, timeout=self.timeout_s) as response:
                status = int(getattr(response, "status", 200))
                raw = response.read()
        except OllamaError:
            raise
        except HTTPError as exc:
            raise OllamaError(f"Ollama request failed: HTTP {exc.code}") from exc
        except (URLError, OSError, TimeoutError, ValueError) as exc:
            raise OllamaError(f"Ollama request failed: {exc}") from exc
        if status != 200 or not raw:
            raise OllamaError(f"Ollama request failed: HTTP {status}")
        try:
            decoded = json.loads(raw.decode("utf-8"))
        except (UnicodeDecodeError, ValueError) as exc:
            raise OllamaError("Ollama response is not valid JSON") from exc
        if not isinstance(decoded, dict):
            raise OllamaError("Ollama response must be a JSON object")
        message = decoded.get("message")
        if not isinstance(message, dict):
            raise OllamaError("Ollama response is missing message")
        content = message.get("content")
        if not isinstance(content, str):
            raise OllamaError("Ollama response message.content must be a string")
        return content
