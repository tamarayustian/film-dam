FROM davidloe/resourcespace-clip:10.6

RUN apt-get update && apt-get install -y --no-install-recommends \
        build-essential python3-dev \
    && pip install --no-cache-dir "cython==0.29.36" \
        "insightface==0.7.3" onnxruntime opencv-python-headless \
    && apt-get purge -y build-essential python3-dev \
    && apt-get autoremove -y \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /usr/src/app/scripts
ENTRYPOINT ["python3", "/usr/src/app/scripts/faces_service.py"]
