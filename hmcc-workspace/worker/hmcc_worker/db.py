"""Database connection and read-only metadata helpers."""
from __future__ import annotations

from typing import Any

from .config import Config


def connect(config: Config):
    """Open a MySQL/MariaDB connection (autocommit disabled)."""
    import mysql.connector

    return mysql.connector.connect(
        host=config.db_host,
        port=config.db_port,
        user=config.db_user,
        password=config.db_password,
        database=config.db_name,
        autocommit=False,
        charset="utf8mb4",
    )


def get_resource_metadata(conn, resource_id: int) -> dict[str, Any]:
    """Read-only lookup of a ResourceSpace resource row (never writes)."""
    cursor = conn.cursor(dictionary=True)
    try:
        cursor.execute(
            "SELECT ref, file_extension, file_path, file_checksum FROM resource WHERE ref = %s",
            (int(resource_id),),
        )
        row = cursor.fetchone()
        return dict(row) if row else {}
    finally:
        cursor.close()
