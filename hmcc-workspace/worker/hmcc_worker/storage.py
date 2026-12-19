"""Read-only ResourceSpace storage access (previews + originals).

Path layout mirrors ResourceSpace core ``get_resource_path()``:

* folder: ``<root>/<scrambled ref digits>/<lastdigit>_<md5(ref_key)[:15]>/``
* preview: ``<ref><size>_<md5(ref+size+key)[:15]>.<ext>``
* original: ``<ref>_<md5(ref+key)[:15]>.<ext>``

When ``scramble_key`` is empty the unscrambled ResourceSpace names
(``<ref><size>.<ext>`` / ``<ref>.<ext>``) are used. Previews always come from
the local filestore (read-only). Originals are read from the local filestore
or from an S3-compatible bucket when configured. The worker never writes to
either location.

S3 originals use the ResourceSpace community ``s3_storage`` plugin key layout:
the object key is the path relative to ``$storagedir`` (filestore), e.g.
``6_cce.../6_<hash>.jpg`` (or ``6/0/4_<hash>/406_<hash>.jpg`` with evenspread),
optionally prepended with ``HMCC_S3_PREFIX`` (default empty, matching the
plugin which stores objects at the filestore-relative path with no
``original/`` prefix). ``HMCC_S3_REGION`` (default ``us-east-1``) and
``HMCC_S3_ADDRESSING_STYLE`` (``path`` default, or ``virtual``/``auto``) are
passed to the boto3 SigV4 client.
"""
from __future__ import annotations

import hashlib
import io
import re
from abc import ABC, abstractmethod
from pathlib import Path
from typing import Any, BinaryIO, Callable

ResourceMetadataProvider = Callable[[int], dict[str, Any] | None]


def md5_15(value: str) -> str:
    return hashlib.md5(value.encode("utf-8")).hexdigest()[:15]


def folder_parts(
    resource_id: int, scramble_key: str = "", evenspread: bool = True
) -> tuple[str, ...]:
    digits = str(int(resource_id))
    if evenspread:
        digits = digits[::-1]
    parts = list(digits)
    if scramble_key:
        parts[-1] = parts[-1] + "_" + md5_15(f"{resource_id}_{scramble_key}")
    return tuple(parts)


class Storage(ABC):
    @abstractmethod
    def preview_path(self, resource_id: int, size: str = "scr") -> Path:
        """Return the local filesystem path of a ResourceSpace preview."""

    @abstractmethod
    def open_original(self, resource_id: int) -> BinaryIO:
        """Open the original capture file read-only."""


class LocalFilestoreStorage(Storage):
    def __init__(
        self,
        root: Path | str,
        scramble_key: str = "",
        evenspread: bool = True,
        metadata_provider: ResourceMetadataProvider | None = None,
    ):
        self.root = Path(root)
        self.scramble_key = scramble_key or ""
        self.evenspread = evenspread
        self._metadata_provider = metadata_provider

    # -- helpers ---------------------------------------------------------
    def _metadata(self, resource_id: int) -> dict[str, Any]:
        if self._metadata_provider is None:
            return {}
        try:
            meta = self._metadata_provider(resource_id)
        except Exception:
            return {}
        return meta or {}

    def _candidate_dir(self, resource_id: int, evenspread: bool) -> Path:
        return self.root.joinpath(*folder_parts(resource_id, self.scramble_key, evenspread))

    def _resource_dir(self, resource_id: int) -> Path:
        candidate = self._candidate_dir(resource_id, self.evenspread)
        if candidate.is_dir():
            return candidate
        # Tolerate a mismatch between configured and actual evenspread layout.
        alternate = self._candidate_dir(resource_id, not self.evenspread)
        if alternate.is_dir():
            return alternate
        # Fallback discovery (e.g. key not configured). Only searches one level
        # of digit folders to avoid scanning the whole filestore.
        if self.scramble_key == "":
            prefix = f"{int(resource_id)}_"
            for match in self.root.rglob(f"{prefix}*"):
                if match.is_dir():
                    return match
        return candidate

    def _preview_name(self, resource_id: int, size: str, ext: str = "jpg") -> str:
        if self.scramble_key:
            digest = md5_15(f"{resource_id}{size}{self.scramble_key}")
            return f"{resource_id}{size}_{digest}.{ext}"
        return f"{resource_id}{size}.{ext}"

    def _original_name(self, resource_id: int, ext: str) -> str:
        if self.scramble_key:
            digest = md5_15(f"{resource_id}{self.scramble_key}")
            return f"{resource_id}_{digest}.{ext}"
        return f"{resource_id}.{ext}"

    # -- Storage API -----------------------------------------------------
    def preview_path(self, resource_id: int, size: str = "scr") -> Path:
        directory = self._resource_dir(resource_id)
        return directory / self._preview_name(resource_id, size, "jpg")

    def _find_original(self, resource_id: int) -> Path:
        meta = self._metadata(resource_id)
        directory = self._resource_dir(resource_id)
        ext = str(meta.get("file_extension") or "").strip().lstrip(".").lower()
        if ext:
            candidate = directory / self._original_name(resource_id, ext)
            if candidate.is_file():
                return candidate
        # Scan the already-resolved resource directory for an original file,
        # excluding known derived preview suffixes.
        if directory.is_dir():
            derived = ("scr", "pre", "thm", "col", "lpr", "snapshot")
            pattern = re.compile(
                rf"^{int(resource_id)}(?:_[0-9a-f]{{15}})?\.[A-Za-z0-9]+$"
            )
            for entry in sorted(directory.iterdir()):
                if not entry.is_file():
                    continue
                if any(entry.name.startswith(f"{resource_id}{tag}") for tag in derived):
                    continue
                if pattern.match(entry.name):
                    return entry
        if ext:
            return directory / self._original_name(resource_id, ext)
        raise FileNotFoundError(f"Original not found for resource {resource_id}")

    def open_original(self, resource_id: int) -> BinaryIO:
        path = self._find_original(resource_id)
        return open(path, "rb")


class S3Storage(LocalFilestoreStorage):
    """Previews from local filestore, originals from a read-only S3 bucket."""

    def __init__(
        self,
        *,
        filestore_root: Path | str,
        bucket: str,
        scramble_key: str = "",
        evenspread: bool = True,
        metadata_provider: ResourceMetadataProvider | None = None,
        prefix: str = "",
        region_name: str = "us-east-1",
        addressing_style: str = "path",
        client: Any | None = None,
        endpoint_url: str | None = None,
        access_key: str = "",
        secret_key: str = "",
    ):
        super().__init__(
            root=filestore_root,
            scramble_key=scramble_key,
            evenspread=evenspread,
            metadata_provider=metadata_provider,
        )
        self.bucket = bucket
        self.prefix = (prefix or "").strip("/")
        if self.prefix:
            self.prefix += "/"
        self.region_name = (region_name or "").strip() or "us-east-1"
        style = (addressing_style or "").strip().lower() or "path"
        if style not in ("path", "virtual", "auto"):
            raise ValueError(
                "addressing_style must be one of path, virtual, auto "
                f"(got {addressing_style!r})"
            )
        self.addressing_style = style
        if client is None:
            import boto3
            from botocore.config import Config as BotoConfig

            client = boto3.client(
                "s3",
                endpoint_url=endpoint_url,
                aws_access_key_id=access_key,
                aws_secret_access_key=secret_key,
                region_name=self.region_name,
                config=BotoConfig(
                    signature_version="s3v4",
                    s3={"addressing_style": self.addressing_style},
                ),
            )
        self._client = client

    def _original_key(self, resource_id: int) -> str:
        meta = self._metadata(resource_id)
        if meta.get("s3_key"):
            return str(meta["s3_key"])
        ext = str(meta.get("file_extension") or "bin").strip().lstrip(".").lower()
        name = self._original_name(resource_id, ext)
        folder = "/".join(
            folder_parts(resource_id, self.scramble_key, self.evenspread)
        )
        return f"{self.prefix}{folder}/{name}"

    def open_original(self, resource_id: int) -> BinaryIO:
        key = self._original_key(resource_id)
        response = self._client.get_object(Bucket=self.bucket, Key=key)
        body = response["Body"]
        # Return the S3 streaming body as a read-only file-like wrapper so the
        # worker never buffers an entire (potentially multi-GB) original in
        # memory. Callers copy in chunks/read incrementally and close via the
        # context manager, which closes the underlying HTTP stream.
        if isinstance(body, (bytes, bytearray, memoryview)):
            return io.BytesIO(bytes(body))
        if hasattr(body, "read"):
            return _S3StreamingBody(body)
        raise OSError("S3 get_object returned a body that is not readable")


class _S3StreamingBody:
    """Read-only streaming wrapper around a boto3/S3 response body."""

    def __init__(self, body: Any):
        self._body = body
        self._closed = False

    def read(self, size: int = -1) -> bytes:
        if self._closed:
            raise ValueError("I/O operation on closed S3 stream")
        if size is None:
            return self._body.read()
        if int(size) < 0:
            return self._body.read()
        return self._body.read(int(size))

    def close(self) -> None:
        if self._closed:
            return
        self._closed = True
        close = getattr(self._body, "close", None)
        if callable(close):
            close()

    def __enter__(self) -> "_S3StreamingBody":
        return self

    def __exit__(self, exc_type, exc, tb) -> bool:
        self.close()
        return False

    def __iter__(self):
        return self

    def __next__(self) -> bytes:
        chunk = self.read(1024 * 1024)
        if not chunk:
            raise StopIteration
        return chunk

    def __del__(self):
        try:
            self.close()
        except Exception:
            pass
