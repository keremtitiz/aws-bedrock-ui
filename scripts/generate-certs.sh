#!/usr/bin/env bash
# aws-bedrock için self-signed TLS sertifikaları üretir.
#
#   ./scripts/generate-certs.sh                       # localhost, 127.0.0.1, ::1 ve bu makinenin adı
#   ./scripts/generate-certs.sh sunucu.local 192.168.1.20   # ek ad / IP'ler (ağdan erişim için)
#
# Üretilenler (certs/):
#   ca.crt / ca.key         Yerel kök sertifika (10 yıl). Bir kez güvenilir yapılırsa tarayıcı uyarısı kalkar.
#                           Varsa YENİDEN ÜRETİLMEZ (güven ayarınız bozulmasın diye). Sıfırlamak için: --new-ca
#   server.crt / server.key Sunucu sertifikası (397 gün), CA ile imzalı. Her çalıştırmada yenilenir.
#
# ca.key container'lara bağlanmaz; yalnızca bu makinede kalır.
set -euo pipefail

cd "$(dirname "$0")/.."
DIR=certs
mkdir -p "$DIR"
chmod 700 "$DIR"

NEW_CA=0
HOSTS=()
for a in "$@"; do
  if [[ "$a" == "--new-ca" ]]; then NEW_CA=1; else HOSTS+=("$a"); fi
done

# ---- SAN listesi
SAN="DNS:localhost,IP:127.0.0.1,IP:::1"
LOCAL_NAME="$(scutil --get LocalHostName 2>/dev/null || hostname -s 2>/dev/null || true)"
if [[ -n "$LOCAL_NAME" ]]; then
  SAN="$SAN,DNS:$LOCAL_NAME,DNS:$LOCAL_NAME.local"
fi
for h in ${HOSTS[@]+"${HOSTS[@]}"}; do
  if [[ "$h" =~ ^[0-9.]+$ || "$h" == *:* ]]; then SAN="$SAN,IP:$h"; else SAN="$SAN,DNS:$h"; fi
done

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# ---- CA
if [[ $NEW_CA -eq 1 || ! -f "$DIR/ca.key" || ! -f "$DIR/ca.crt" ]]; then
  echo "Yeni CA üretiliyor…"
  cat > "$TMP/ca.cnf" <<EOF
[req]
distinguished_name = dn
x509_extensions    = v3_ca
prompt             = no
[dn]
CN = aws-bedrock Local CA
O  = aws-bedrock (self-signed)
[v3_ca]
basicConstraints       = critical, CA:TRUE, pathlen:0
keyUsage               = critical, keyCertSign, cRLSign
subjectKeyIdentifier   = hash
authorityKeyIdentifier = keyid:always
EOF
  openssl ecparam -name prime256v1 -genkey -noout -out "$DIR/ca.key"
  openssl req -x509 -new -key "$DIR/ca.key" -sha256 -days 3650 -config "$TMP/ca.cnf" -out "$DIR/ca.crt"
else
  echo "Var olan CA kullanılıyor ($DIR/ca.crt)."
fi

# ---- Sunucu sertifikası
echo "Sunucu sertifikası üretiliyor: $SAN"
cat > "$TMP/server.cnf" <<EOF
[req]
distinguished_name = dn
prompt             = no
[dn]
CN = localhost
O  = aws-bedrock (self-signed)
[v3_server]
basicConstraints       = critical, CA:FALSE
keyUsage               = critical, digitalSignature
extendedKeyUsage       = serverAuth
subjectAltName         = $SAN
subjectKeyIdentifier   = hash
authorityKeyIdentifier = keyid,issuer
EOF
openssl ecparam -name prime256v1 -genkey -noout -out "$DIR/server.key"
openssl req -new -key "$DIR/server.key" -config "$TMP/server.cnf" -out "$TMP/server.csr"
# 397 gün: tarayıcıların kabul ettiği en uzun sunucu sertifikası süresi
openssl x509 -req -in "$TMP/server.csr" -CA "$DIR/ca.crt" -CAkey "$DIR/ca.key" -CAcreateserial \
  -CAserial "$TMP/ca.srl" -sha256 -days 397 -extfile "$TMP/server.cnf" -extensions v3_server -out "$DIR/server.crt"

chmod 600 "$DIR/ca.key"
# Container içindeki uygulama kullanıcısı (uid 1000) okuyabilsin diye 644; klasör 700 olduğu için
# bu makinedeki diğer kullanıcılar yine erişemez.
chmod 644 "$DIR/server.key" "$DIR/server.crt" "$DIR/ca.crt"

openssl verify -CAfile "$DIR/ca.crt" "$DIR/server.crt"
echo
openssl x509 -in "$DIR/server.crt" -noout -subject -issuer -enddate
echo
echo "Tamam. Container'ları yeniden başlatın:  docker compose up -d --force-recreate"
echo "Tarayıcı uyarısını kaldırmak için CA'yı güvenilir yapın (bkz. README > TLS)."
