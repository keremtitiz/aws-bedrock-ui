# aws-bedrock

Amazon Bedrock üzerindeki modellere (Anthropic Claude, Amazon Nova, Meta Llama, Mistral, Cohere, DeepSeek vb.)
tarayıcıdan veya REST API ile sorgu atmanızı sağlayan küçük bir uygulama. Tüm sorgular ve yanıtlar
SQLite veritabanında saklanır; arayüzden geçmişe dönüp arama yapabilir ve konuşmalara devam edebilirsiniz.

Bedrock'un **Converse API**'si kullanıldığı için tek arayüzle tüm sağlayıcıların sohbet modelleri çalışır.

## Sürümler

| | v1 · Python | v2 · PHP |
|---|---|---|
| Klasör | [aws-bedrock-backend/](aws-bedrock-backend/) | [aws-bedrock-backend-php/](aws-bedrock-backend-php/) |
| Teknoloji | FastAPI + Uvicorn + boto3 | PHP 8.4 + Apache + AWS SDK for PHP |
| Adres | <https://localhost:8080> | <https://localhost:8081> |
| Compose servisi | `aws-bedrock-backend` | `aws-bedrock-backend-php` |

İki sürüm **aynı API'yi, aynı arayüzü ([aws-bedrock-backend/static/](aws-bedrock-backend/static/)) ve aynı veritabanını** kullanır;
birbirinin yerine geçebilir. Ortak `aws-bedrock-data` volume'ü sayesinde geçmiş ve oturumlar ortaktır
(birinde giriş yapınca diğerinde de oturum açık olur, çerezler porttan bağımsızdır). Şifre hash biçimi de aynıdır.

Yalnızca birini çalıştırmak için:

```bash
docker compose up -d --build aws-bedrock-backend       # yalnızca v1 (Python)
docker compose up -d --build aws-bedrock-backend-php   # yalnızca v2 (PHP)
docker compose stop aws-bedrock-backend                # birini durdurmak için
```

PHP sürümünün yapısı:

```
aws-bedrock-backend-php/
├── Dockerfile            # composer aşaması + php:8.4-apache
├── composer.json         # aws/aws-sdk-php (yalnızca Bedrock servisleri tutulur)
├── docker/apache.conf    # front controller, statik dosya başlıkları, SSE için sıkıştırma kapalı
├── docker/php.ini        # çıktı tamponlama kapalı, opcache
├── public/index.php      # router
├── src/Api.php           # uç noktalar
├── src/Auth.php          # giriş, oturum, API anahtarı, hatalı deneme kilidi
├── src/Bedrock.php       # Converse / ConverseStream
├── src/Db.php            # SQLite (v1 ile aynı şema)
├── src/Costs.php         # maliyet raporu (v1'deki app/costs.py ile aynı hesap)
├── src/Http.php, Log.php
├── resources/openapi.json, docs.html   # /docs (Swagger UI)
└── bin/hash-password.php
```

## Kurulum

```bash
cp .env.example .env        # AWS kimlik bilgilerinizi, bölgeyi ve APP_USERNAME'i girin
./scripts/generate-certs.sh # self-signed TLS sertifikaları (certs/)
docker compose up -d --build

# Şifre hash'i üretip .env içindeki APP_PASSWORD_HASH satırına yapıştırın (ikisi de aynı biçimi üretir):
docker compose exec -it aws-bedrock-backend python -m app.auth hash-password
docker compose exec -it aws-bedrock-backend-php php bin/hash-password.php
docker compose up -d --force-recreate
```

Tarayıcıdan: <https://localhost:8080> (v1) veya <https://localhost:8081> (v2); giriş sayfası açılır.
CA'yı güvenilir yapana kadar tarayıcı sertifika uyarısı gösterir (bkz. [TLS](#tls)).
API dokümantasyonu (Swagger, giriş gerekir): `/docs`

## Güvenlik

* **Giriş:** Arayüz, `/docs` ve tüm `/api/*` uç noktaları kimlik doğrulama ister (yalnızca `/api/health` açık).
* **Şifre** `.env` içinde PBKDF2-SHA256 (600.000 tur) hash'i olarak durur; düz metin şifre saklanmaz.
  Şifreyi değiştirmek için hash komutunu tekrar çalıştırıp `.env`'i güncelleyin ve container'ı yeniden oluşturun.
* **Oturum:** Rastgele token, `HttpOnly` + `SameSite=Lax` çerezde taşınır; veritabanında yalnızca SHA-256'sı tutulur.
  Süresi `SESSION_HOURS` (varsayılan 12 saat). "Çıkış" oturumu sunucuda da geçersiz kılar.
  Tüm oturumları kapatmak için `APP_USERNAME`'i değiştirmek ya da `sessions` tablosunu boşaltmak yeterli.
* **Kaba kuvvet koruması:** Aynı IP'den `LOGIN_MAX_FAILURES` (5) hatalı denemeden sonra `LOGIN_LOCKOUT_SECONDS` (15 dk) kilit.
  v1 (Python) kilidi bellekte tutar, container yeniden başlatılınca sıfırlanır. v2 (PHP) kilidi veritabanındaki
  `login_failures` tablosunda tutar; yeniden başlatmada kalır, süre dolunca kendiliğinden kalkar.
* **Tarayıcı başlıkları:** CSP, `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy`.
* **TLS:** Her iki sürüm de yalnızca HTTPS sunar (TLS 1.2 / 1.3, modern şifre takımları); oturum çerezi `Secure`.
  Ayrıntılar aşağıda.

## TLS

Sertifikalar `./scripts/generate-certs.sh` ile `certs/` klasörüne üretilir (`.gitignore` ve `.dockerignore` kapsamında):

| Dosya | Açıklama |
|---|---|
| `ca.crt` / `ca.key` | Yerel kök sertifika ("aws-bedrock Local CA", 10 yıl). `ca.key` container'lara **bağlanmaz**. |
| `server.crt` / `server.key` | Sunucu sertifikası (EC P-256, 397 gün), CA ile imzalı. SAN: `localhost`, `127.0.0.1`, `::1`, makine adı. |

Betik var olan CA'yı korur, yalnızca sunucu sertifikasını yeniler. Böylece CA'ya bir kez güvenmeniz yeterlidir.

```bash
./scripts/generate-certs.sh                          # sunucu sertifikasını yenile
./scripts/generate-certs.sh sunucu.local 192.168.1.20  # ağdan erişim için ek ad / IP
./scripts/generate-certs.sh --new-ca                 # CA'yı da sıfırdan üret
docker compose up -d --force-recreate                # yeni sertifikayı yükle
```

**Tarayıcı uyarısını kaldırmak (macOS):** CA'yı anahtar zincirine güvenilir kök olarak ekleyin (şifre ister):

```bash
security add-trusted-cert -r trustRoot -k ~/Library/Keychains/login.keychain-db certs/ca.crt
```

Chrome ve Safari macOS anahtar zincirini kullanır; Firefox kendi deposunu kullanır
(Ayarlar → Gizlilik ve Güvenlik → Sertifikaları Göster → Yetkililer → İçe Aktar → `certs/ca.crt`).
Kaldırmak için: Anahtar Zinciri Erişimi'nde "aws-bedrock Local CA" kaydını silin.

**curl / betikler:** CA'yı açıkça verin: `curl --cacert certs/ca.crt https://localhost:8080/...`
(Python `requests`: `verify="certs/ca.crt"`).

Sağlık kontrolleri de container içinde HTTPS ile ve sertifikayı CA'ya karşı doğrulayarak yapılır.

### AWS tarafı gereksinimler

* Bedrock konsolunda **Model access** bölümünden kullanmak istediğiniz modelleri etkinleştirin.
* Kimliğin şu izinlere ihtiyacı var:
  `bedrock:ListFoundationModels`, `bedrock:ListInferenceProfiles`,
  `bedrock:InvokeModel`, `bedrock:InvokeModelWithResponseStream`.
* Bazı yeni modeller doğrudan model ID ile değil, **inference profile** ile çağrılır
  (ör. `us.anthropic.claude-...`). Listede "(profil)" etiketiyle görünürler. Hata alırsanız modelin profil sürümünü seçin.

## Maliyet sayfası

`/costs` (kenar çubuğunda **💲 Maliyet**) bu uygulamadan yapılan Bedrock çağrılarının **tahmini** maliyetini gösterir:

* **Özet:** toplam maliyet (isteğe bağlı USD→TL kuru ile), sorgu sayısı, giriş/çıkış token, fiyatı bilinmeyen sorgular
* **Günlük maliyet grafiği** (UTC günleri; AWS faturası da UTC ile çalışır) ve tablo görünümü
* **Oturumlar:** her giriş ayrı satır (başlangıç, kullanıcı, IP, tarayıcı, token, maliyet); API anahtarıyla yapılan istekler ayrı satırda
* **Konuşmalar** ve **modeller**; model satırından fiyat elle girilebilir / AWS fiyatına dönülebilir
* Tarih aralığı: bugün, son 7 / 30 gün, bu ay, tümü

Maliyet = `giriş_token / 1M × giriş_fiyatı + çıkış_token / 1M × çıkış_fiyatı`. Her Bedrock çağrısı `usage_log` tablosuna yazılır;
**konuşma silinse de maliyet kaydı kalır** (tabloda "silinmiş konuşma" olarak görünür).

### Fiyatlar

Fiyatlar [pricing/bedrock-prices.json](pricing/bedrock-prices.json) dosyasındadır; AWS'nin herkese açık **Price List API**'sinden
(`AmazonBedrock`, `AmazonBedrockFoundationModels`, `AmazonBedrockService`) alınıp hesaptaki model ID'leriyle eşlenir:

* Standart on-demand metin token fiyatları kullanılır (batch, önbellek, priority/flex, uzun bağlam hariç).
* `global.` profilleri global fiyatı, diğerleri (`us.`, `eu.`, öneksiz) bölgesel fiyatı kullanır
  (ör. Claude'da bölgesel fiyat globalden %10 yüksek).
* AWS listesinde fiyatı bulunmayan modeller (görsel/embedding modelleri, listede henüz olmayan sürümler) "Fiyat yok" olarak
  işaretlenir; arayüzden elle fiyat girilebilir. Elle girilen fiyat AWS fiyatının önüne geçer.

Fiyatları güncellemek için (bölge `AWS_REGION`'dan alınır; dosya iki sürüm tarafından da okunur):

```bash
docker compose exec aws-bedrock-backend python -m app.prices update
```

> Bu bir **tahmindir**: vergi, kur farkı, önbellek/batch indirimleri ve bu uygulama dışındaki kullanım dahil değildir.
> Kesin tutar için AWS Billing / Cost Explorer'a bakın.

## Veri

Geçmiş `aws-bedrock-data` adlı Docker volume'ünde (`/data/bedrock.db`) tutulur; konteyner silinse de kalır.

```bash
docker compose down        # veriyi korur
docker compose down -v     # veriyi de siler
```

## API

İki kimlik doğrulama yolu var:

1. **API anahtarı (betikler için önerilen):** `.env` içinde `APP_API_KEY` tanımlayın (`openssl rand -hex 32`),
   isteklerde `X-API-Key: <anahtar>` veya `Authorization: Bearer <anahtar>` gönderin.
2. **Oturum çerezi:** `/api/auth/login` ile giriş yapıp dönen çerezi kullanın:
   ```bash
   curl -s --cacert certs/ca.crt -c cookies.txt https://localhost:8080/api/auth/login -H 'Content-Type: application/json' \
        -d '{"username":"admin","password":"..."}'
   curl -s --cacert certs/ca.crt -b cookies.txt https://localhost:8080/api/models
   ```

| Yöntem | Yol | Açıklama |
|---|---|---|
| POST | `/api/auth/login` | Kullanıcı adı/şifre ile giriş (oturum çerezi döner) |
| POST | `/api/auth/logout` | Oturumu kapat |
| GET | `/api/auth/me` | Oturumdaki kullanıcı |
| GET | `/api/models` | Kullanılabilir modeller ve inference profilleri (`?refresh=true`) |
| POST | `/api/chat` | Sorgu gönder (yeni konuşma veya `conversation_id` ile devam) |
| GET | `/api/conversations` | Konuşma listesi (`?q=` ile arama) |
| GET | `/api/conversations/{id}` | Konuşma ve tüm mesajları |
| PATCH | `/api/conversations/{id}` | Başlık / model / sistem talimatı güncelle |
| DELETE | `/api/conversations/{id}` | Konuşmayı sil |
| GET | `/api/history` | Atılan tüm sorguların düz listesi (`?q=` ile arama) |
| GET | `/api/costs` | Tahmini maliyet: toplam, gün, model, konuşma, oturum (`?from=&to=` Unix zaman damgası) |
| GET | `/api/prices` | Fiyat listesi (USD / 1M token) ve elle girilen fiyatlar |
| POST | `/api/prices` | Fiyatı elle gir: `{"model_id", "input_per_mtok", "output_per_mtok"}`; ikisi `null` ise siler |

### Örnekler

```bash
KEY="X-API-Key: <APP_API_KEY değeri>"

# Model listesi
curl -s --cacert certs/ca.crt -H "$KEY" https://localhost:8080/api/models | jq '.models[].id'

# Tek seferlik sorgu (yanıt JSON)
curl -s --cacert certs/ca.crt -H "$KEY" https://localhost:8080/api/chat -H 'Content-Type: application/json' -d '{
  "model_id": "us.amazon.nova-lite-v1:0",
  "message": "Merhaba! Kendini bir cümleyle tanıt.",
  "system": "Türkçe yanıt ver."
}'

# Aynı konuşmaya devam (önceki mesajlar bağlam olarak gider)
curl -s --cacert certs/ca.crt -H "$KEY" https://localhost:8080/api/chat -H 'Content-Type: application/json' -d '{
  "model_id": "us.amazon.nova-lite-v1:0",
  "conversation_id": "<önceki yanıttaki conversation_id>",
  "message": "Bir önceki cevabını kısalt."
}'

# Akış (Server-Sent Events)
curl -N --cacert certs/ca.crt -H "$KEY" https://localhost:8080/api/chat -H 'Content-Type: application/json' -d '{
  "model_id": "us.amazon.nova-lite-v1:0", "message": "1den 10a say", "stream": true
}'
```

`/api/chat` gövde alanları: `message`, `model_id` (zorunlu); `conversation_id`, `system`, `max_tokens`,
`temperature`, `top_p`, `use_history` (varsayılan `true`), `stream` (varsayılan `false`).
`temperature`/`top_p` boş bırakılırsa gönderilmez (bazı yeni modeller bu parametreleri kabul etmez).

## Ağdan erişim

Varsayılan olarak uygulama yalnızca `127.0.0.1` üzerinde dinler. Başka cihazlardan erişmek için `.env`
içinde `APP_BIND=0.0.0.0` yapın ve diğer cihazların kullanacağı ad/IP'yi sertifikaya ekleyin
(`./scripts/generate-certs.sh <ad-veya-ip>`); o cihazlarda da `certs/ca.crt` güvenilir yapılmalıdır. Not: Docker Desktop'ta tüm istekler container'a aynı ağ geçidi
IP'sinden geldiği için hatalı giriş kilidi pratikte herkes için ortak çalışır.
