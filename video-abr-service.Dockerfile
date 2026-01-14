# Use a lightweight Python image
FROM python:3.12-slim

# -----------------------
# Install required packages
# -----------------------
RUN apt-get update && \
    apt-get install -y --no-install-recommends \
        ffmpeg \
        bash \
        wget \
        ca-certificates \
        && apt-get clean && rm -rf /var/lib/apt/lists/*

# -----------------------
# Set environment
# -----------------------
ENV PYTHONUNBUFFERED=1

# -----------------------
# Set working directory
# -----------------------
WORKDIR /app

# -----------------------
# Copy scripts into container
# -----------------------
COPY processVideo.py watch_and_process.py /app/

# -----------------------
# Install Python dependencies
# -----------------------
RUN pip install --no-cache-dir watchdog

# -----------------------
# Make scripts executable
# -----------------------
RUN chmod +x /app/processVideo.py /app/watch_and_process.py

# -----------------------
# Default command: run watcher
# -----------------------
CMD ["python3", "/app/watch_and_process.py"]