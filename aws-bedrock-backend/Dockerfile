FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    DB_PATH=/data/bedrock.db

WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

COPY app ./app
COPY static ./static

RUN useradd -m -u 1000 appuser && mkdir -p /data && chown appuser:appuser /data
USER appuser

EXPOSE 8000
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s \
  CMD python -m app.healthcheck

# TLS 1.2 için Mozilla "intermediate" şifre takımları (TLS 1.3 takımları ayrıca ve her zaman açık).
# Python'un TLS alt sınırı zaten 1.2'dir.
ENV SSL_CIPHERS=ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305

# SSL_CERTFILE / SSL_KEYFILE tanımlıysa yalnızca HTTPS sunar (docker-compose.yml'de tanımlı).
CMD ["sh", "-c", "exec uvicorn app.main:app --host 0.0.0.0 --port 8000 --proxy-headers ${SSL_CERTFILE:+--ssl-certfile \"$SSL_CERTFILE\" --ssl-keyfile \"$SSL_KEYFILE\" --ssl-ciphers \"$SSL_CIPHERS\"}"]
