"""Shared fail-closed privacy gate + safe stdlib HTTP opener.

Used by every worker HTTP client that talks to local sidecars/services
(Ollama, CLIP, faces). External AI endpoints and public internet hosts are
rejected before any socket is opened.

Privacy gate rules:
* Credentials, query strings and fragments are rejected.
* Strict standard IPv4/IPv6 literals are allowed only when loopback/private
  (127/8, 10/8, 172.16/12, 192.168/16, 169.254/16, ::1, fc00::/7, fe80::/10).
* Ambiguous/numeric host forms (decimal/octal/hex IPv4, shorthand, numeric
  labels, 0x-prefixed labels) are rejected before any resolver call.
* Hostnames are resolved with ``socket.getaddrinfo`` (injectable for tests)
  and EVERY resolved address must be loopback/private or explicitly
  allowlisted; resolution failure or any public resolved address is rejected.
* Requests use a private opener with environment proxies disabled, HTTP
  redirects rejected (never followed), and default TLS certificate verification
  enabled.

Residual risk (documented, not fully pinned): DNS resolution happens during
validation and the opener resolves the hostname again when connecting, so a
malicious/compromised DNS server could return a private address during
validation and a public address at connect time (DNS rebinding / TOCTOU).
Deployments should keep service names inside the private Docker/private
network and avoid untrusted DNS for allowed hostnames. See
``docs/operations-runbook.md`` and ``deploy/STORAGE_GATE.md``.
"""
from __future__ import annotations

import ipaddress
import re
import socket
import ssl
from typing import Any, Callable, Iterable, TypeVar
from urllib.error import HTTPError, URLError
from urllib.parse import urlparse
from urllib.request import (
    HTTPRedirectHandler,
    HTTPSHandler,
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

ErrorT = TypeVar("ErrorT", bound=Exception)


class LocalEndpointError(ValueError):
    """Local service endpoint configuration/privacy validation failure."""


def default_resolver(host: str) -> list[str]:
    infos = socket.getaddrinfo(host, None, type=socket.SOCK_STREAM)
    addresses: list[str] = []
    for info in infos:
        sockaddr = info[4] if len(info) > 4 else None
        if sockaddr and isinstance(sockaddr[0], str):
            address = sockaddr[0].split("%", 1)[0]
            if address not in addresses:
                addresses.append(address)
    return addresses


def ip_is_local_private(address: ipaddress._BaseAddress) -> bool:
    if isinstance(address, ipaddress.IPv4Address):
        return any(address in net for net in _ALLOWED_V4_NETWORKS)
    if isinstance(address, ipaddress.IPv6Address):
        return any(address in net for net in _ALLOWED_V6_NETWORKS)
    return False


def looks_ambiguous_numeric_host(host: str) -> bool:
    """True for decimal/octal/hex IP shorthands and numeric-only labels."""
    lowered = host.lower()
    if lowered.startswith("0x") or lowered.startswith("0"):
        if all(_AMBIGUOUS_LABEL_RE.match(label) for label in lowered.split(".")):
            return True
        if lowered.startswith("0x"):
            return True
    labels = lowered.split(".")
    if any(_AMBIGUOUS_LABEL_RE.match(label) for label in labels):
        return True
    return False


def validate_local_endpoint(
    endpoint: str,
    *,
    service: str,
    allowed_hosts: Iterable[str] = (),
    resolver: Callable[[str], Iterable[str]] | None = None,
    error_cls: type[ErrorT] = LocalEndpointError,
) -> str:
    """Validate a base URL is local/private (fail-closed).

    Returns the normalised endpoint (trailing slash removed). Raises
    ``error_cls`` for empty/invalid URLs, credentials, query/fragment,
    ambiguous numeric host forms, public IPs, unresolvable hostnames, or any
    resolved address that is not local/private/allowlisted.
    """

    def fail(message: str) -> ErrorT:
        return error_cls(message)

    if not isinstance(endpoint, str) or not endpoint.strip():
        raise fail(f"{service} endpoint is not configured")
    raw = endpoint.strip()
    try:
        parsed = urlparse(raw)
    except ValueError as exc:
        raise fail(f"invalid {service} endpoint URL: {raw!r}") from exc
    if parsed.scheme not in ("http", "https"):
        raise fail(f"{service} endpoint must use http:// or https://")
    if not parsed.hostname:
        raise fail(f"{service} endpoint must include a hostname")
    if parsed.username is not None or parsed.password is not None:
        raise fail(f"{service} endpoint must not include credentials")
    if parsed.query or parsed.fragment:
        raise fail(f"{service} endpoint must not include a query or fragment")
    try:
        _ = parsed.port
    except ValueError as exc:
        raise fail(f"invalid {service} endpoint port: {raw!r}") from exc

    allow = {str(host).strip().lower() for host in allowed_hosts if str(host).strip()}
    host = parsed.hostname.lower().rstrip(".")
    if not host:
        raise fail(f"{service} endpoint hostname is empty")

    # 1. Strict standard IP literal gate (loopback/private only, or explicit
    #    allowlist entry). Non-canonical numeric forms fail ip_address().
    try:
        address = ipaddress.ip_address(host)
    except ValueError:
        address = None
    if address is not None:
        if ip_is_local_private(address) or host in allow:
            return raw.rstrip("/")
        raise fail(f"{service} endpoint host {host!r} is not a local/private address")

    # 2. Reject ambiguous/numeric host forms BEFORE resolution.
    if ":" in host or "%" in host or any(ch.isspace() for ch in host):
        raise fail(f"invalid {service} endpoint host: {host!r}")
    if looks_ambiguous_numeric_host(host):
        raise fail(
            f"ambiguous numeric {service} endpoint host {host!r} is not allowed"
        )

    # 3. Resolve hostname and require ALL addresses to be local/private or
    #    explicitly allowlisted (hostname or resolved IP entry).
    resolve_fn = resolver or default_resolver
    try:
        resolved = resolve_fn(host)
    except Exception as exc:
        raise fail(
            f"could not resolve {service} endpoint host {host!r}: {exc}"
        ) from exc
    addresses = list(resolved) if resolved is not None else []
    if not addresses:
        raise fail(f"{service} endpoint host {host!r} did not resolve to any address")
    host_allowlisted = host in allow
    for raw_address in addresses:
        address_text = str(raw_address).strip().split("%", 1)[0]
        try:
            resolved_address = ipaddress.ip_address(address_text)
        except ValueError as exc:
            raise fail(
                f"{service} endpoint host {host!r} resolved to invalid address "
                f"{raw_address!r}"
            ) from exc
        if (
            ip_is_local_private(resolved_address)
            or host_allowlisted
            or address_text in allow
        ):
            continue
        raise fail(
            f"{service} endpoint host {host!r} resolves to non-local/private address "
            f"{address_text}"
        )
    return raw.rstrip("/")


class _NoRedirectHandler(HTTPRedirectHandler):
    """Reject every HTTP redirect instead of following it."""

    def __init__(self, error_cls: type[Exception], service: str):
        super().__init__()
        self._error_cls = error_cls
        self._service = service

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise self._error_cls(
            f"{self._service} endpoint returned a redirect (HTTP {code}); "
            "redirects are disabled"
        )


def build_safe_opener(
    *,
    service: str,
    redirect_error: type[Exception],
):
    """Build a urllib opener ignoring env proxies/redirects with TLS verify."""
    context = ssl.create_default_context()
    opener = build_opener(
        ProxyHandler({}),
        _NoRedirectHandler(redirect_error, service),
        HTTPSHandler(context=context),
    )
    return opener.open


def is_http_error(exc: BaseException) -> bool:
    return isinstance(exc, HTTPError)


def is_transport_error(exc: BaseException) -> bool:
    return isinstance(exc, (URLError, OSError, TimeoutError, ValueError))


__all__ = [
    "LocalEndpointError",
    "build_safe_opener",
    "default_resolver",
    "ip_is_local_private",
    "looks_ambiguous_numeric_host",
    "validate_local_endpoint",
]
