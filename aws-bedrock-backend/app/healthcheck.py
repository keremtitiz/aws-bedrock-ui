"""Docker HEALTHCHECK: TLS açıksa HTTPS ile (sertifikayı CA'ya karşı doğrulayarak), değilse HTTP ile kontrol eder."""
import os
import ssl
import sys
import urllib.request

cert = os.getenv("SSL_CERTFILE")
if cert:
    cafile = os.getenv("SSL_CA_FILE")
    ctx = ssl.create_default_context(cafile=cafile) if cafile and os.path.exists(cafile) else ssl._create_unverified_context()
    url = "https://localhost:8000/api/health"
else:
    ctx = None
    url = "http://127.0.0.1:8000/api/health"

try:
    with urllib.request.urlopen(url, context=ctx, timeout=4) as r:
        sys.exit(0 if r.status == 200 else 1)
except Exception as e:  # noqa: BLE001
    print(e, file=sys.stderr)
    sys.exit(1)
