FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ffmpeg \
        libimage-exiftool-perl \
        libglib2.0-0 \
        libgomp1 \
        ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /scratch

WORKDIR /app

COPY pyproject.toml ./
COPY hmcc_worker ./hmcc_worker
RUN pip install --no-cache-dir --upgrade pip==24.3.1 \
    && pip install --no-cache-dir . pytest==8.3.4

COPY tests ./tests

CMD ["python", "-m", "hmcc_worker.main"]
