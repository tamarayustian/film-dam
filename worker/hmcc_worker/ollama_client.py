"""Privacy-gated stdlib HTTP client for the local Ollama vision endpoint.

Release 1 allows ONLY church-controlled local/private Ollama endpoints: no
public internet hosts/IPs, no API keys, no external AI SDKs. Requests send
only the configured model, fixed prompt text and a base64-encoded image; no
metadata, filenames, face data or person names are included.

Transport/HTTP/JSON-envelope failures raise ``OllamaError`` (transient, so
the queue retries). Configuration/privacy violations raise ``ActionConfigError``
before any network call is attempted.
"""
from __future__ import annotations

import base64
import ipaddress
import json
from typing import Any, Callable, Iterable
from urllib.error import HTTPError, URLError
from urllib.parse import urlparse
from urllib.request import Request, urlopen

_ALLOWED_V4_NETWORKS = (
    ipaddress.ip_network("127.0.0.0/8"),
    ipaddress.ip_network("10.0.0.0/8"),
    ipaddress.ip_network("172.16.0.0/12"),
    ipaddress.ip_network("192.168.0.0/16"),
    ipaddress.ip_network("169.254.0.0/16"),
)
_ALLOWED_V6_NETWORKS = (
    ipaddress.ip_network("::1/128"),
    ipaddress.ip_network("fc00::/7"),
    ipaddress.ip_network("fe80::/10"),
)
_LOCAL_HOSTNAMES = frozenset({"localhost", "host.docker.internal"})
_LOCAL_SUFFIXES = (".localhost", ".local", ".internal")


class ActionConfigError(ValueError):
    """Action worker configuration/privacy validation failure."""


class OllamaError(RuntimeError):
    """Local Ollama transport/HTTP/response failure (transient -> retry)."""


def _ip_is_local_private(address: ipaddress._BaseAddress) -> bool:
    if isinstance(address, ipaddress.IPv4Address):
        return any(address in net for net in _ALLOWED_V4_NETWORKS)
    if isinstance(address, ipaddress.IPv6Address):
        return any(address in net for net in _ALLOWED_V6_NETWORKS)
    return False


def validate_ollama_endpoint(
    endpoint: str, *, allowed_hosts: Iterable[str] = ()
) -> str:
    """Validate an Ollama base URL is local/private (R11 privacy gate).

    Returns the normalised endpoint (trailing slash removed). Raises
    ``ActionConfigError`` for empty/invalid URLs, credentials in URLs, query
    strings/fragments, public IPs or public multi-label hostnames not in the
    explicit allowlist.
    """
    if not isinstance(endpoint, str) or not endpoint.strip():
        raise ActionConfigError("HMCC_OLLAMA_URL is not configured")
    raw = endpoint.strip()
    try:
        parsed = urlparse(raw)
    except ValueError as exc:
        raise ActionConfigError(f"invalid Ollama endpoint URL: {raw!r}") from exc
    if parsed.scheme not in ("http", "https"):
        raise ActionConfigError("Ollama endpoint must use http:// or https://")
    if not parsed.hostname:
        raise ActionConfigError("Ollama endpoint must include a hostname")
    if parsed.username is not None or parsed.password is not None:
        raise ActionConfigError("Ollama endpoint must not include credentials")
    if parsed.query or parsed.fragment:
        raise ActionConfigError("Ollama endpoint must not include a query or fragment")
    try:
        _ = parsed.port
    except ValueError as exc:
        raise ActionConfigError(f"invalid Ollama endpoint port: {raw!r}") from exc

    allow = {str(host).strip().lower() for host in allowed_hosts if str(host).strip()}
    host = parsed.hostname.lower().rstrip(".")
    if not host:
        raise ActionConfigError("Ollama endpoint hostname is empty")
    if host in allow:
        return raw.rstrip("/")

    # Literal IP gate (loopback, RFC1918 private, link-local, IPv6 ULA/loopback).
    try:
        address = ipaddress.ip_address(host)
    except ValueError:
        address = None
    if address is not None:
        if _ip_is_local_private(address):
            return raw.rstrip("/")
        raise ActionConfigError(
            f"Ollama endpoint host {host!r} is not a local/private address"
        )

    if host in _LOCAL_HOSTNAMES:
        return raw.rstrip("/")
    if any(host.endswith(suffix) for suffix in _LOCAL_SUFFIXES):
        return raw.rstrip("/")
    # Single-label internal service names (e.g. "ollama", "gpu-worker").
    if "." not in host:
        return raw.rstrip("/")
    raise ActionConfigError(
        f"Ollama endpoint host {host!r} is external/public; "
        "only local/private Ollama endpoints are allowed"
    )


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
            endpoint, allowed_hosts=allowed_hosts
        )
        self.model = model.strip()
        self.timeout_s = timeout_value
        self._opener = opener or urlopen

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
