"""Worker execution context shared by job handlers."""
from __future__ import annotations

from dataclasses import dataclass
from typing import Any

from .config import Config
from .storage import Storage


@dataclass
class WorkerContext:
    config: Config
    storage: Storage
    conn: Any
    worker_id: str = ""

    def __post_init__(self) -> None:
        if not self.worker_id:
            self.worker_id = self.config.worker_id
