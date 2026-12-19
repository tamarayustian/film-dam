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
* Requests use a private opener with environment proxies disabled and HTTP
  redirects rejected (never followed).

Transport/HTTP/JSON-envelope failures raise ``OllamaError`` (transient, so
the queue retries). Configuration/privacy violations raise ``ActionConfigError``
before any network call is attempted.
"""
from __future__ import annotations

import base64
import ipaddress
import json
import re
import socket
from typing import Any, Callable, Iterable
from urllib.error import HTTPError, URLError
from urllib.parse import urlparse
from urllib.request import (
    HTTPRedirectHandler,
    ProxyHandler,
    Request,
    build_opener,
)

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
_AMBIGUOUS_LABEL_RE = re.compile(r"^(?:[0-9]+|0x[0-9a-f]+)$", re.IGNORECASE)


class ActionConfigError(ValueError):
    """Action worker configuration/privacy validation failure."""


class OllamaError(RuntimeError):
    """Local Ollama transport/HTTP/response failure (transient -> retry)."""


class _NoRedirectHandler(HTTPRedirectHandler):
    """Reject every HTTP redirect instead of following it."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise OllamaError(
            f"Ollama endpoint returned a redirect (HTTP {code}); redirects are disabled"
        )


def _build_safe_opener():
    # Explicit empty proxy dict ignores HTTP_PROXY/HTTPS_PROXY/ALL_PROXY env vars.
    return build_opener(ProxyHandler({}), _NoRedirectHandler()).open


def _default_resolver(host: str) -> list[str]:
    infos = socket.getaddrinfo(host, None, type=socket.SOCK_STREAM)
    addresses: list[str] = []
    for info in infos:
        sockaddr = info[4] if len(info) > 4 else None
        if sockaddr and isinstance(sockaddr[0], str):
            address = sockaddr[0].split("%", 1)[0]
            if address not in addresses:
                addresses.append(address)
    return addresses


def _ip_is_local_private(address: ipaddress._BaseAddress) -> bool:
    if isinstance(address, ipaddress.IPv4Address):
        return any(address in net for net in _ALLOWED_V4_NETWORKS)
    if isinstance(address, ipaddress.IPv6Address):
        return any(address in net for net in _ALLOWED_V6_NETWORKS)
    return False


def _looks_ambiguous_numeric_host(host: str) -> bool:
    """True for decimal/octal/hex IP shorthands and numeric-only labels."""
    lowered = host.lower()
    if lowered.startswith("0x") or lowered.startswith("0"):
        # Leading-zero octal IPv4 or 0x-prefixed forms are never valid hostnames.
        if all(_AMBIGUOUS_LABEL_RE.match(label) for label in lowered.split(".")):
            return True
        if lowered.startswith("0x"):
            return True
    labels = lowered.split(".")
    if any(_AMBIGUOUS_LABEL_RE.match(label) for label in labels):
        # Numeric-only labels and 0x-prefixed hex labels are ambiguous numeric
        # IPv4 forms (e.g. 2130706433, 127.1, 0177.0.0.1, 0x7f.0.0.1).
        return True
    return False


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

    # 1. Strict standard IP literal gate (loopback/private only, or explicit
    #    allowlist entry). Non-canonical numeric forms fail ip_address().
    try:
        address = ipaddress.ip_address(host)
    except ValueError:
        address = None
    if address is not None:
        if _ip_is_local_private(address) or host in allow:
            return raw.rstrip("/")
        raise ActionConfigError(
            f"Ollama endpoint host {host!r} is not a local/private address"
        )

    # 2. Reject ambiguous/numeric host forms BEFORE resolution.
    if ":" in host or "%" in host or any(ch.isspace() for ch in host):
        raise ActionConfigError(f"invalid Ollama endpoint host: {host!r}")
    if _looks_ambiguous_numeric_host(host):
        raise ActionConfigError(
            f"ambiguous numeric Ollama endpoint host {host!r} is not allowed"
        )

    # 3. Resolve hostname and require ALL addresses to be local/private or
    #    explicitly allowlisted (hostname or resolved IP entry).
    resolve_fn = resolver or _default_resolver
    try:
        resolved = resolve_fn(host)
    except Exception as exc:
        raise ActionConfigError(
            f"could not resolve Ollama endpoint host {host!r}: {exc}"
        ) from exc
    addresses = list(resolved) if resolved is not None else []
    if not addresses:
        raise ActionConfigError(
            f"Ollama endpoint host {host!r} did not resolve to any address"
        )
    host_allowlisted = host in allow
    for raw_address in addresses:
        address_text = str(raw_address).strip().split("%", 1)[0]
        try:
            resolved_address = ipaddress.ip_address(address_text)
        except ValueError as exc:
            raise ActionConfigError(
                f"Ollama endpoint host {host!r} resolved to invalid address {raw_address!r}"
            ) from exc
        if (
            _ip_is_local_private(resolved_address)
            or host_allowlisted
            or address_text in allow
        ):
            continue
        raise ActionConfigError(
            f"Ollama endpoint host {host!r} resolves to non-local/private address "
            f"{address_text}"
        )
    return raw.rstrip("/")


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
