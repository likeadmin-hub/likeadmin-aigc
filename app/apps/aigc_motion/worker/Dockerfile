FROM node:20-slim

# Install FFmpeg, headless Chromium, and CJK fonts for crisp 1080P/2K/4K Chinese rendering
RUN apt-get update && apt-get install -y --no-install-recommends \
    ffmpeg \
    chromium \
    fonts-noto-cjk \
    fonts-liberation \
    ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# Run as unprivileged user for container hardening
RUN groupadd -r motion && useradd -r -g motion -m motion

WORKDIR /app
COPY package.json ./
# Install playwright-core without downloading duplicate Chromium binaries
ENV PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1
RUN npm install --omit=dev --no-audit --no-fund
COPY src ./src

ENV NODE_ENV=production \
    PORT=4190 \
    WORK_ROOT=/work \
    CHROMIUM_PATH=/usr/bin/chromium \
    MAX_DURATION_MS=300000

RUN mkdir -p /work && chown -R motion:motion /work /app
USER motion

EXPOSE 4190
CMD ["node", "src/server.mjs"]
