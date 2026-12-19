"""Shared fixtures/helpers for synthetic media and fake DB connections."""
from __future__ import annotations

import copy
import hashlib
import subprocess
from pathlib import Path

import cv2
import numpy as np
import pytest


def scramble_folder(ref: int, key: str, evenspread: bool = True) -> str:
    digits = str(ref)
    if evenspread:
        digits = digits[::-1]
    parts = list(digits)
    parts[-1] = parts[-1] + "_" + hashlib.md5(f"{ref}_{key}".encode()).hexdigest()[:15]
    return "/".join(parts)


def file_hash(ref: int, size: str, key: str) -> str:
    return hashlib.md5(f"{ref}{size}{key}".encode()).hexdigest()[:15]


class LocalLayout:
    """Build/write files using the same scramble layout as ResourceSpace."""

    def __init__(self, root: Path, key: str = "test-scramble-key", evenspread: bool = True):
        self.root = Path(root)
        self.key = key
        self.evenspread = evenspread

    def resource_dir(self, ref: int) -> Path:
        return self.root / scramble_folder(ref, self.key, self.evenspread)

    def preview_path(self, ref: int, size: str = "scr", ext: str = "jpg") -> Path:
        folder = self.resource_dir(ref)
        folder.mkdir(parents=True, exist_ok=True)
        return folder / f"{ref}{size}_{file_hash(ref, size, self.key)}.{ext}"

    def original_path(self, ref: int, ext: str) -> Path:
        folder = self.resource_dir(ref)
        folder.mkdir(parents=True, exist_ok=True)
        return folder / f"{ref}_{file_hash(ref, '', self.key)}.{ext}"


def _run(cmd: list[str]) -> subprocess.CompletedProcess:
    return subprocess.run(cmd, check=True, capture_output=True, text=True, timeout=60)


def make_jpeg(
    path: Path,
    width: int = 1200,
    height: int = 800,
    *,
    exif_datetime: str | None = "2026:04:05 16:20:25",
    blurred: bool = False,
    uniform: bool = False,
) -> Path:
    """Create a synthetic (optionally sharp/blurred/EXIF-tagged) JPEG."""
    if uniform:
        img = np.full((height, width, 3), 128, dtype=np.uint8)
    else:
        # High-frequency checkerboard gives strong Laplacian variance (sharp).
        ys, xs = np.mgrid[0:height, 0:width]
        cells = ((xs // 16 + ys // 16) % 2).astype(np.uint8)
        pattern = np.where(cells == 0, 40, 215).astype(np.uint8)
        img = np.stack([pattern, pattern, pattern], axis=-1)
        if blurred:
            img = cv2.GaussianBlur(img, (101, 101), 35)
        else:
            # Add mild deterministic noise for natural sensor-like detail.
            rng = np.random.default_rng(7)
            noise = rng.integers(-12, 13, size=img.shape, dtype=np.int16)
            img = np.clip(img.astype(np.int16) + noise, 0, 255).astype(np.uint8)
    path.parent.mkdir(parents=True, exist_ok=True)
    assert cv2.imwrite(str(path), img, [cv2.IMWRITE_JPEG_QUALITY, 90])
    if exif_datetime is not None:
        _run(["exiftool", "-overwrite_original", f"-DateTimeOriginal={exif_datetime}", str(path)])
    return path


def make_mp4(
    path: Path,
    *,
    creation_time: str | None = "2026-03-15T03:33:08Z",
    width: int = 640,
    height: int = 360,
    duration: float = 1.2,
) -> Path:
    """Create a tiny H.264 MP4 with optional UTC creation_time metadata."""
    path.parent.mkdir(parents=True, exist_ok=True)
    cmd = [
        "ffmpeg",
        "-y",
        "-v",
        "error",
        "-f",
        "lavfi",
        "-i",
        f"testsrc2=size={width}x{height}:rate=10:duration={duration}",
        "-c:v",
        "libx264",
        "-pix_fmt",
        "yuv420p",
    ]
    if creation_time is not None:
        cmd += ["-metadata", f"creation_time={creation_time}"]
    cmd.append(str(path))
    _run(cmd)
    return path


@pytest.fixture
def local_layout(tmp_path: Path) -> LocalLayout:
    return LocalLayout(tmp_path / "filestore")


@pytest.fixture
def temp_media(tmp_path: Path) -> Path:
    d = tmp_path / "media"
    d.mkdir()
    return d


# ---------------------------------------------------------------------------
# Lightweight fake MySQL connection (no network/server required)
# ---------------------------------------------------------------------------
class FakeCursor:
    def __init__(self, db: "FakeConnection"):
        self.db = db
        self.result_rows: list[dict] = []
        self.rowcount = 0

    def execute(self, sql: str, params=None):
        self.db.queries.append((sql, params))
        self.db.events.append(("sql", sql))
        self.result_rows = self.db.handle(sql, params)
        return None

    def fetchone(self):
        return self.result_rows[0] if self.result_rows else None

    def fetchall(self):
        return list(self.result_rows)

    def close(self):
        pass


class FakeConnection:
    """Minimal DB-API-like fake that tracks hmcc_item/hmcc_job mutations."""

    def __init__(self, *, job: dict | None = None, item: dict | None = None):
        self.job = job
        self.item = item
        self.queries: list[tuple[str, object]] = []
        self.events: list[tuple[str, object]] = []
        self.commits = 0
        self.rollbacks = 0
        self.transactions = 0
        self.item_updates: list[dict] = []
        self.batch_updates: list[tuple[str, object]] = []
        self.job_upserts: list[dict] = []
        self._tx_snapshot = None

    def cursor(self, dictionary: bool = False):
        return FakeCursor(self)

    def start_transaction(self):
        self.transactions += 1
        self.events.append(("begin", None))
        if self._tx_snapshot is None:
            self._tx_snapshot = (
                copy.deepcopy(self.job),
                copy.deepcopy(self.item),
                list(self.item_updates),
                list(self.batch_updates),
                list(self.job_upserts),
            )

    def commit(self):
        self.commits += 1
        self.events.append(("commit", None))
        self._tx_snapshot = None

    def rollback(self):
        self.rollbacks += 1
        self.events.append(("rollback", None))
        if self._tx_snapshot is not None:
            job, item, item_updates, batch_updates, job_upserts = self._tx_snapshot
            self.job = job
            self.item = item
            self.item_updates = item_updates
            self.batch_updates = batch_updates
            self.job_upserts = job_upserts
        self._tx_snapshot = None

    def close(self):
        pass

    def handle(self, sql: str, params):
        norm = " ".join(sql.split())
        low = norm.lower()
        if low.startswith("select") and "from hmcc_job" in low:
            return [dict(self.job)] if self.job else []
        if low.startswith("select") and "from hmcc_item" in low:
            if self.item is None:
                return []
            return [dict(self.item)]
        if low.startswith("select") and "from hmcc_batch" in low and "for update" in low:
            return [{"id": int(params[0])}]
        if low.startswith("update hmcc_item set captured_at"):
            keys = [
                "captured_at",
                "captured_at_raw",
                "time_source",
                "flags_json",
                "analysis_state",
                "analysis_error",
                "id",
            ]
            values = dict(zip(keys, params))
            self.item_updates.append(values)
            if self.item is not None:
                self.item.update({k: v for k, v in values.items() if k != "id"})
            return []
        if low.startswith("update hmcc_batch"):
            self.batch_updates.append((norm, params))
            return []
        if low.startswith("insert into hmcc_job"):
            self.job_upserts.append({"sql": norm, "params": params})
            return []
        if low.startswith("update hmcc_job set status = 'running'"):
            if self.job:
                self.job["status"] = "running"
                self.job["locked_by"] = params[0]
                self.job["attempts"] = int(self.job.get("attempts", 0)) + 1
            return []
        if low.startswith("update hmcc_job set status = 'succeeded'"):
            if self.job:
                self.job["status"] = "succeeded"
                self.job["result_json"] = params[0]
                self.job["locked_at"] = None
                self.job["locked_by"] = None
                self.job["finished_at"] = "now"
            return []
        if low.startswith("update hmcc_job set status = 'queued'"):
            if self.job:
                self.job["status"] = "queued"
                self.job["last_error"] = params[0]
                self.job["retry_delay_seconds"] = params[1]
                self.job["available_at"] = f"now+{params[1]}s"
                self.job["locked_at"] = None
                self.job["locked_by"] = None
                self.job["finished_at"] = None
                self.job["result_json"] = None
            return []
        if low.startswith("update hmcc_job set status = 'failed'"):
            if self.job:
                self.job["status"] = "failed"
                self.job["last_error"] = params[0]
                self.job["locked_at"] = None
                self.job["locked_by"] = None
                self.job["finished_at"] = "now"
            return []
        return []
