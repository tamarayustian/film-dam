"""S3 worker configuration/key-layout/signing tests (no network)."""
from __future__ import annotations

import hashlib
import io

import pytest

from conftest import LocalLayout, file_hash, scramble_folder


def test_config_s3_region_and_addressing_style_defaults_and_parsing():
    from hmcc_worker.config import Config

    defaults = Config.from_env({})
    assert defaults.s3_region == "us-east-1"
    assert defaults.s3_addressing_style == "path"
    assert defaults.s3_prefix == ""

    parsed = Config.from_env(
        {
            "HMCC_S3_REGION": "ap-southeast-1",
            "HMCC_S3_ADDRESSING_STYLE": "Virtual",
            "HMCC_S3_PREFIX": "original/",
        }
    )
    assert parsed.s3_region == "ap-southeast-1"
    assert parsed.s3_addressing_style == "virtual"
    assert parsed.s3_prefix == "original/"

    assert (
        Config.from_env({"HMCC_S3_ADDRESSING_STYLE": "auto"}).s3_addressing_style
        == "auto"
    )
    # Empty values fall back to defaults.
    blank = Config.from_env(
        {"HMCC_S3_REGION": "  ", "HMCC_S3_ADDRESSING_STYLE": " "}
    )
    assert blank.s3_region == "us-east-1"
    assert blank.s3_addressing_style == "path"


def test_config_rejects_invalid_s3_addressing_style():
    from hmcc_worker.config import Config

    with pytest.raises(ValueError, match="HMCC_S3_ADDRESSING_STYLE"):
        Config.from_env({"HMCC_S3_ADDRESSING_STYLE": "dns-only"})


def test_s3_storage_key_mapping_matches_resource_space_filestore_layout(tmp_path):
    from hmcc_worker.storage import S3Storage

    key = "staging-scramble-key"
    layout = LocalLayout(tmp_path / "filestore", key=key, evenspread=True)
    ref = 406
    ext = "JPG"

    # Plugin stores the original at the filestore-relative scrambled folder path.
    expected_folder = scramble_folder(ref, key, evenspread=True)
    expected_name = f"{ref}_{file_hash(ref, '', key)}.jpg"
    expected_key = f"{expected_folder}/{expected_name}"

    s3 = S3Storage(
        filestore_root=layout.root,
        bucket="hmcc-staging-originals",
        scramble_key=key,
        evenspread=True,
        metadata_provider=lambda rid: {"file_extension": ext},
        client=object(),
    )
    assert s3._original_key(ref) == expected_key
    assert s3._original_key(ref) == "6/0/4_" + hashlib.md5(
        f"{ref}_{key}".encode()
    ).hexdigest()[:15] + f"/{expected_name}"

    # Non-evenspread layout uses most-significant digit first.
    plain = S3Storage(
        filestore_root=layout.root,
        bucket="bucket",
        scramble_key=key,
        evenspread=False,
        metadata_provider=lambda rid: {"file_extension": "jpg"},
        client=object(),
    )
    folder = (
        "4/0/6_" + hashlib.md5(f"406_{key}".encode()).hexdigest()[:15]
    )
    assert plain._original_key(ref) == f"{folder}/406_{file_hash(ref, '', key)}.jpg"

    # Optional bucket prefix is normalized with exactly one slash.
    for prefix in ("original/", "original", "/original/", "original//"):
        prefixed = S3Storage(
            filestore_root=layout.root,
            bucket="bucket",
            scramble_key=key,
            evenspread=True,
            prefix=prefix,
            metadata_provider=lambda rid: {"file_extension": "jpg"},
            client=object(),
        )
        assert prefixed._original_key(ref) == f"original/{expected_key}"

    # Unscrambled names use the same relative folder/file layout.
    unscrambled = S3Storage(
        filestore_root=layout.root,
        bucket="bucket",
        scramble_key="",
        evenspread=False,
        metadata_provider=lambda rid: {"file_extension": "jpg"},
        client=object(),
    )
    assert unscrambled._original_key(6) == "6/6.jpg"

    # Explicit metadata s3_key still overrides the computed layout.
    override = S3Storage(
        filestore_root=layout.root,
        bucket="bucket",
        scramble_key=key,
        metadata_provider=lambda rid: {
            "file_extension": "jpg",
            "s3_key": "custom/key.jpg",
        },
        client=object(),
    )
    assert override._original_key(ref) == "custom/key.jpg"


def test_s3_storage_open_original_uses_scrambled_key_with_prefix(tmp_path):
    from hmcc_worker.storage import S3Storage

    key = "abc123"
    layout = LocalLayout(tmp_path / "filestore", key=key, evenspread=True)
    calls = []

    class FakeClient:
        def get_object(self, Bucket, Key):
            calls.append((Bucket, Key))
            return {"Body": io.BytesIO(b"original-bytes")}

    store = S3Storage(
        filestore_root=layout.root,
        bucket="hmcc-staging-originals",
        scramble_key=key,
        evenspread=True,
        prefix="originals",
        metadata_provider=lambda rid: {"file_extension": "jpg"},
        client=FakeClient(),
    )
    assert store.open_original(123).read() == b"original-bytes"
    expected = (
        f"originals/{scramble_folder(123, key, evenspread=True)}/"
        f"123_{file_hash(123, '', key)}.jpg"
    )
    assert calls == [("hmcc-staging-originals", expected)]


def test_s3_storage_builds_boto3_client_with_region_and_addressing_style(monkeypatch):
    boto3 = pytest.importorskip("boto3")
    from hmcc_worker.storage import S3Storage

    captured = {}

    def fake_client(service_name, **kwargs):
        captured["service_name"] = service_name
        captured["kwargs"] = kwargs
        return object()

    monkeypatch.setattr(boto3, "client", fake_client)
    store = S3Storage(
        filestore_root="/var/www/resourcespace/filestore",
        bucket="hmcc-originals",
        endpoint_url="https://s3.ap-southeast-1.wasabisys.com",
        access_key="ak",
        secret_key="sk",
        region_name="ap-southeast-1",
        addressing_style="virtual",
    )
    assert store.region_name == "ap-southeast-1"
    assert store.addressing_style == "virtual"
    assert captured["service_name"] == "s3"
    kwargs = captured["kwargs"]
    assert kwargs["endpoint_url"] == "https://s3.ap-southeast-1.wasabisys.com"
    assert kwargs["aws_access_key_id"] == "ak"
    assert kwargs["aws_secret_access_key"] == "sk"
    assert kwargs["region_name"] == "ap-southeast-1"
    config = kwargs["config"]
    assert config.signature_version == "s3v4"
    assert config.s3 == {"addressing_style": "virtual"}

    # Default path-style MinIO client.
    captured.clear()
    S3Storage(
        filestore_root="/var/www/resourcespace/filestore",
        bucket="hmcc-staging-originals",
        endpoint_url="http://minio:9000",
        access_key="ak",
        secret_key="sk",
    )
    assert captured["kwargs"]["region_name"] == "us-east-1"
    assert captured["kwargs"]["config"].s3 == {"addressing_style": "path"}


def test_s3_storage_rejects_invalid_addressing_style(tmp_path):
    from hmcc_worker.storage import S3Storage

    with pytest.raises(ValueError, match="addressing_style"):
        S3Storage(
            filestore_root=tmp_path,
            bucket="bucket",
            addressing_style="bogus",
            client=object(),
        )
