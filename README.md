# Aloqa kabel reyestri — Urganchtransgaz MCHJ

Magistral gaz quvurlari trassalari bo'ylab yotqizilgan eski aloqa kabel liniyalarining raqamli reyestri,
interaktiv GIS xaritasi, inventarizatsiya, demontaj, ombor va audit tizimi.

| Qatlam | Texnologiya |
|---|---|
| Backend | Laravel 13 (PHP 8.3-FPM), Sanctum (cookie SPA auth), spatie/laravel-permission, maatwebsite/excel, dompdf |
| Ma'lumotlar bazasi | MySQL 8.4 |
| Frontend | React 19 + TypeScript, Vite 8, Mantine 9, TanStack Query, React Router 7 |
| Xarita | Leaflet + OpenStreetMap (provayder sozlanadi), "Sun'iy yo'ldosh" va "Gibrid" asosiy qatlamlari, Geoman (chizish/tahrirlash), markercluster, WMS (GeoServer) qatlamlari |
| Infratuzilma | Docker Compose: `nginx`, `backend`, `queue`, `scheduler`, `mysql` (+ dev'da `frontend`) |

Batafsil arxitektura qarorlari: [docs/IMPLEMENTATION_PLAN.md](docs/IMPLEMENTATION_PLAN.md).

## Tez ishga tushirish (lokal)

```bash
cp .env.example .env
# APP_KEY yaratish va .env ga yozish:
docker compose run --rm --no-deps --entrypoint php backend artisan key:generate --show
#   → chiqqan qiymatni .env dagi APP_KEY= ga qo'ying

docker compose up -d --build
docker compose exec backend php artisan db:seed --force      # rollar + DEMO ma'lumotlar (production'da DEMO yuklanmaydi)
```

Ilova: <http://localhost:8090> (port `.env` dagi `APP_PORT`). Nginx `/api` va `/sanctum` so'rovlarini Laravel'ga,
qolganini React ilovasiga yo'naltiradi.

`RUN_MIGRATIONS=true` bo'lsa, `backend` konteyneri har ishga tushganda migratsiyalarni va rollar/ruxsatlar
sinxronizatsiyasini bajaradi. Qo'lda: `docker compose exec backend php artisan migrate --force`.

### DEMO foydalanuvchilar

Barchasining paroli: `Demo12345` (`DEMO_PASSWORD` bilan o'zgartiriladi). Barcha demo yozuvlar `DEMO` deb belgilangan,
xaritadagi demo trassalar shtrixli chiziq bilan ko'rsatiladi va **haqiqiy kabel trassasi emas**. Tasdiqlangan "A: butun liniya"
smetasida imzolangan DEMO bayonnoma (BN-…) va uning asosidagi buyruq loyihasi bor.

| E-pochta | Rol | Ko'rish doirasi |
|---|---|---|
| `admin@demo.aloqa.local` | Super Admin | hammasi |
| `rahbar@demo.aloqa.local` | Markaziy apparat / rahbariyat | barcha MGQB |
| `at@demo.aloqa.local` | AT xizmati | barcha MGQB |
| `mgqb1@demo.aloqa.local`, `mgqb2@demo.aloqa.local` | MGQB mas'uli (o'z smetalari, material narxlari, smeta bo'yicha bayonnoma va buyruq loyihasi) | o'z MGQBsi |
| `brigadir@demo.aloqa.local` | MGQB mas'uli (ish rahbari) | MGQB-1 |
| `komissiya@demo.aloqa.local` | Texnik komissiya | MGQB-1 |
| `xavfsizlik@demo.aloqa.local` | Ekspluatatsiya / sanoat xavfsizligi | MGQB-1 |
| `ombor@demo.aloqa.local` | Ombor moddiy javobgar shaxsi | MGQB-1 |
| `buxgalter@demo.aloqa.local` | Buxgalteriya (xarajatlarni tasdiqlaydi, smeta narxlarini tekshiradi, material narxlari ma'lumotnomasi, xarajat spravochniklari) | barcha MGQB |
| `auditor@demo.aloqa.local` | Auditor (faqat o'qish) | barcha MGQB |

## Development rejimi

```bash
docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build
```

- `frontend` — Vite dev server (HMR nginx orqali, <http://localhost:8090>);
- backend kodi bind-mount qilinadi (qayta build kerak emas), dev image test vositalari bilan;
- MySQL faqat `127.0.0.1:33070` da ochiladi.

### Frontendni hostda ishga tushirish (`npm run dev`)

Backend Docker'da ishlab turgan bo'lsa (`docker compose up -d`), frontendni hostda ham ishga tushirish mumkin:

```bash
cd frontend && npm install && npm run dev      # http://localhost:5173 (band bo'lsa 5174)
```

Vite `/api` va `/sanctum` so'rovlarini `http://localhost:8090` ga proxy qiladi (boshqa manzil: `VITE_API_PROXY=...`).
Login ishlashi uchun brauzerdagi manzil `.env` dagi `SANCTUM_STATEFUL_DOMAINS` ro'yxatida bo'lishi kerak
(standart: `localhost:5173`, `localhost:5174`). Ro'yxat o'zgarsa: `docker compose up -d backend queue scheduler`.

## Testlar

```bash
# Backend (MySQL'dagi alohida aloqa_test bazasida; asosiy bazaga tegmaydi — himoya TestCase'da)
docker compose -f docker-compose.yml -f docker-compose.dev.yml exec backend php vendor/bin/phpunit

# Frontend unit/komponent testlari, tip tekshiruvi, lint
cd frontend && npm ci && npm test && npx tsc -b && npm run lint

# E2E (ishlab turgan stekka qarshi; desktop va mobil ko'rinish, DEMO ma'lumotlar kerak)
cd frontend && npx playwright install chromium && E2E_BASE_URL=http://localhost:8090 npx playwright test
# yoki o'rnatilgan Google Chrome bilan:  E2E_CHANNEL=chrome npx playwright test
```

E2E har bir demo foydalanuvchi sessiyasini qayta ishlatadi — nginx'dagi login cheklovi (brute-force himoyasi) to'liq to'plamda
ham ishlamay qolmaydi. O'g'irlik/kamomad testlari demo ma'lumotlarni faqat o'qiydi (hodisalar o'chirilmaydi).
E2E xaritada trassa chizib saqlaydi, so'ng uni API orqali (sabab bilan, auditga yozilib) o'chiradi — testni qayta ishga
tushirish mumkin. DEMO holatni to'liq tiklash: `docker compose exec backend php artisan migrate:fresh --seed --force`
(faqat lokal muhitda!).

`aloqa_test` bazasi MySQL volume birinchi marta yaratilganda (`docker/mysql/init`) avtomatik yaratiladi.

## Production: aloqa.urtg.uz

```
Brauzer ─HTTPS─▶ reverse proxy (TLS, aloqa.urtg.uz) ─HTTP─▶ 127.0.0.1:8078 ─▶ nginx konteyneri ─▶ backend (php-fpm) ─▶ mysql
```

Ilova serverda faqat `127.0.0.1:8078` portida tinglaydi, unga tashqaridan faqat reverse proxy orqali kiriladi.
MySQL tashqariga port ochmaydi. Serverda Docker Engine va Compose v2, `aloqa.urtg.uz` uchun DNS A yozuvi kerak.

### 1. `.env`

```bash
cp .env.example .env && chmod 600 .env
openssl rand -hex 24      # DB_PASSWORD uchun; DB_ROOT_PASSWORD uchun yana bir marta
```

Quyidagi qiymatlarni o'zgartiring, qolganlari `.env.example` dagidek qoladi:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://aloqa.urtg.uz
APP_PORT=8078
APP_BIND=127.0.0.1
RUN_MIGRATIONS=true

DB_DATABASE=aloqa
DB_USERNAME=aloqa_app
DB_PASSWORD=<openssl rand -hex 24 natijasi>
DB_ROOT_PASSWORD=<boshqa openssl rand -hex 24 natijasi>

SESSION_SECURE_COOKIE=true
SANCTUM_STATEFUL_DOMAINS=aloqa.urtg.uz
CORS_ALLOWED_ORIGINS=
LOG_LEVEL=warning
```

`APP_KEY` yaratish:

```bash
docker compose run --rm --no-deps --entrypoint php backend artisan key:generate --show
#   → chiqqan base64:... qiymatini .env dagi APP_KEY= ga qo'ying
```

- Parollar hex bo'lsin: `$`, `'` va `#` belgilari Docker Compose va MySQL init skriptida xato beradi.
- `backend` konteyneri ishga tushmaydi, agar `APP_KEY` bo'sh, `APP_DEBUG=true`, `DB_USERNAME=root` yoki
  `DB_PASSWORD` 16 belgidan qisqa bo'lsa. Sababi `docker compose logs backend` da yoziladi.
- `aloqa_app` foydalanuvchisi va root paroli **faqat `mysql_data` volume birinchi marta yaratilganda** o'rnatiladi
  (`docker/mysql/init/01-app-user.sh`). Foydalanuvchi faqat `aloqa` bazasiga huquq oladi. Keyin `DB_USERNAME` yoki
  `DB_PASSWORD` o'zgarsa (masalan, avval `.env.example` dagi root/root bilan ishga tushirilgan bo'lsa), foydalanuvchini
  `.env` bilan sinxronlang. Ma'lumotlar saqlanib qoladi:

  ```bash
  docker compose up -d mysql
  docker compose exec mysql bash /docker-entrypoint-initdb.d/01-app-user.sh
  docker compose up -d
  ```

  `DB_ROOT_PASSWORD` ham faqat birinchi yaratishda o'rnatiladi: keyin uni `.env` da o'zgartirmang.
- Production'da konfiguratsiya ishga tushishda keshlanadi. `.env` o'zgarsa:
  `docker compose up -d --force-recreate backend queue scheduler`.

### 2. Ishga tushirish

```bash
docker compose up -d --build
docker compose ps                         # backend, mysql, nginx — healthy; queue, scheduler — running
curl -s http://127.0.0.1:8078/healthz     # ok
docker compose exec backend php artisan app:create-admin admin@urtg.uz --name="F.I.Sh."    # parol so'raladi
```

Migratsiyalar va rollar/ruxsatlar har ishga tushishda avtomatik bajariladi (`RUN_MIGRATIONS=true`).
Production'da DEMO ma'lumotlar yuklanmaydi: `db:seed` faqat rollarni yaratadi. Keyin administrator tizimda
tashkilotlar (MGQB), foydalanuvchilar, gaz quvurlari va kabel turlarini kiritadi.

### 3. Reverse proxy: aloqa.urtg.uz → 127.0.0.1:8078

**A. Host'dagi nginx (tavsiya etiladi).** `/etc/nginx/sites-available/aloqa.urtg.uz`:

```nginx
server {
    listen 80;
    server_name aloqa.urtg.uz;

    # Hujjatlar 50 MB gacha (DOCUMENT_MAX_KB=51200); ichki nginx ham 60M qabul qiladi
    client_max_body_size 60M;

    location / {
        proxy_pass http://127.0.0.1:8078;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        # Katta Excel/PDF hisobotlar uchun (ichki fastcgi_read_timeout ham 300)
        proxy_read_timeout 300;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/aloqa.urtg.uz /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d aloqa.urtg.uz     # TLS sertifikati va HTTP → HTTPS yo'naltirish
```

**B. Reverse proxy Docker konteynerida bo'lsa** (masalan, `urtg_proxy`). Konteyner ichida `127.0.0.1` konteynerning
o'zi, shuning uchun ilovani host'ning `docker0` manziliga bog'lang:

```bash
ip -4 addr show docker0                   # odatda 172.17.0.1
```

`.env` da `APP_BIND=172.17.0.1`, proxy konfiguratsiyasida `proxy_pass http://172.17.0.1:8078;`, qolgani A variantidagidek.
Bu manzilga konteynerlar yetadi, lokal tarmoqdan esa port ko'rinmaydi.

Ikkala variantda ham:

- Proxy `X-Forwarded-Proto: https` uzatishi shart. `SESSION_SECURE_COOKIE=true` bo'lgani uchun busiz login ishlamaydi.
- `APP_BIND=0.0.0.0` qilmang. Ichki nginx xususiy tarmoq manzillaridan kelgan `X-Forwarded-For` va `X-Forwarded-Proto`
  sarlavhalariga ishonadi, ochiq portda ular soxtalashtirilishi mumkin.

### 4. Tekshirish

```bash
curl -s https://aloqa.urtg.uz/healthz     # ok
curl -sI https://aloqa.urtg.uz/ | head -1 # 200
```

So'ng <https://aloqa.urtg.uz> da administrator bilan kiring.

| Belgi | Nimani tekshirish kerak |
|---|---|
| `✘ Container aloqa-backend-1 Error` / `dependency failed to start` | `docker compose logs backend --tail=50`. `[entrypoint] ERROR` qatori sababni va tuzatish buyrug'ini yozadi: `APP_KEY` bo'sh, `APP_DEBUG=true`, `DB_USERNAME=root`, qisqa parol yoki `Access denied` (1-bo'limdagi sinxronlash) |
| `aloqa-mysql-1` unhealthy | `DB_ROOT_PASSWORD` volume yaratilgandan keyin o'zgartirilgan: avvalgi qiymatni qaytaring |
| Login sahifasida qoladi yoki 419 xato | `.env` da `SANCTUM_STATEFUL_DOMAINS=aloqa.urtg.uz`; proxy `X-Forwarded-Proto https` uzatadimi |
| Hujjat yuklashda 413 | proxy'dagi `client_max_body_size` |
| 502 | `docker compose ps`; `ss -ltn` ro'yxatida 8078 port bormi |
| Katta hisobotda 504 | proxy'dagi `proxy_read_timeout` |
| `backend` qayta-qayta ishga tushadi | `docker compose logs backend`: entrypoint tekshiruvi sababni yozadi |

### 5. Yangilash

```bash
# yangi kodni serverga ko'chirgach, avval zaxira nusxa oling (6-bo'lim)
docker compose up -d --build              # migratsiyalar va rollar avtomatik
docker compose ps
```

Ma'lumotlar `mysql_data` va `backend_storage` volume'larida saqlanadi va yangilashda o'chmaydi.
Production'da `migrate:fresh`, `db:wipe` va `docker compose down -v` buyruqlarini hech qachon ishlatmang.

### 6. Zaxira nusxa

```bash
# Ma'lumotlar bazasi (audit triggerlari bilan)
docker compose exec -T mysql sh -c 'exec mysqldump --single-transaction --routines --triggers -uroot -p"$MYSQL_ROOT_PASSWORD" "$DB_DATABASE"' \
  | gzip > aloqa-db-$(date +%F).sql.gz
# Hujjatlar
docker run --rm -v aloqa_backend_storage:/data:ro -v "$PWD":/backup alpine:3 \
  tar czf /backup/aloqa-storage-$(date +%F).tar.gz -C /data .
```

Tiklash:

```bash
gunzip -c aloqa-db-YYYY-MM-DD.sql.gz | docker compose exec -T mysql sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$DB_DATABASE"'
docker run --rm -v aloqa_backend_storage:/data -v "$PWD":/backup alpine:3 tar xzf /backup/aloqa-storage-YYYY-MM-DD.tar.gz -C /data
```

Nusxani har kuni cron bilan oling va boshqa serverda saqlang.

### 7. Xarita provayderlari

OpenStreetMap tile serveri va standart sun'iy yo'ldosh qatlami (Esri World Imagery, `MAP_SATELLITE_URL`) yuqori yuklama
uchun mo'ljallanmagan. Production'da litsenziyalangan yoki korporativ tile/ortofoto serverini ulang. Buni
`Sozlamalar → Xarita provayderi` sahifasida yoki `MAP_*` o'zgaruvchilari bilan qilish mumkin. Tasvir URL bo'sh qoldirilsa,
sun'iy yo'ldosh va gibrid qatlamlar o'chadi.

## Asosiy qoidalar (qisqacha)

- **Uzunlik** bazada metrda (`DECIMAL(12,2)`), pul `DECIMAL(18,2)`; hisob-kitob `brick/math` bilan, float ishlatilmaydi.
- **Liniya ↔ uchastka**: liniya bir nechta uchastkadan iborat; holatlar uchastkada, liniyadagi holat hisoblanadi.
- **Geometriya**: GeoJSON `LineString`/`MultiLineString` (WGS84), serverda tekshiriladi (hudud, nuqtalar, lat/lng almashuvi),
  geodezik uzunlik va bbox saqlanadi. Koordinatasiz uchastka xaritada ko'rsatilmaydi — taxminiy koordinata uydirilmaydi.
- **Xarita qatlamlari**: o'ng yuqoridagi tugma orqali "Xarita", "Sun'iy yo'ldosh" yoki "Gibrid" (tasvir + joy nomlari)
  tanlanadi; tanlov brauzerda eslab qolinadi va barcha xaritalarga qo'llanadi. Tasvir ustida trassalar oq hoshiya bilan,
  tahrirlanayotgan geometriya esa sariq rangda chiziladi.
- **"Aloqa tizimida ishlatilmaydi"** — faqat dalil + hujjat bilan, tasdiqlangan inventarizatsiya orqali.
- **O'g'irlik va kamomad** (`O'g'irlik va kamomad` menyusi, liniya sahifasidagi tab, xarita qatlami): kabelning yo'qolgan qismi
  asosiy liniyaning uchastkasiga bog'lab alohida yozuv sifatida qayd etiladi — uzunligi, uchastka trassasi bo'ylab geometriyasi
  (trassadan `INCIDENT_MAX_OFFSET_M` dan uzoqlashmaydi), kabel turi, mas'ul shaxs, hujjatlari (turi, raqami, sanasi, bergan tashkilot).
  Uch holat aralashtirilmaydi: **aniqlashtirilishi kerak bo'lgan kamomad**, **gumon qilinayotgan o'g'irlik** va **hujjat bilan
  tasdiqlangan o'g'irlik**. Oxirgisiga faqat asoslovchi hujjat (hodisa / solishtirma dalolatnomasi, vakolatli organ javobi, qaror)
  ilova qilingach, yozuvni qayd etmagan vakolatli shaxs tekshiruvi bilan o'tiladi; har bir qaror sababi bilan saqlanadi. Uzunlik
  yoki ombor farqidan tizim o'zi "o'g'irlik" belgilamaydi. Yo'qolgan qism demontaj qilingan yoki omborga qabul qilingan miqdorga
  qo'shilmaydi, uchastkada ikki marta hisoblanmaydi (uzunlik uchastkaning qolgan qismidan oshmaydi; demontaj bilan ustma-ust
  tushsa — nomuvofiqlik), hisobiy metall miqdori alohida hisobotda. Hujjati yo'q yozuvlar nomuvofiqlik sifatida qayd etiladi.
- **Kabel turi** liniya kiritilganda `Kabel turlari va metall tarkibi` ma'lumotnomasidan majburiy tanlanadi (marka va tavsif
  qo'lda yozilmaydi; yangi liniyaga faqat faol tur). Tur o'zgarsa, nazariy massa hisob-kitob tarixiga yoziladi.
  Kabel turlari kesimidagi statistika — dashboard, `Hisobotlar → Kabel turlari kesimida` (Excel/CSV) va kabel turlari
  sahifasida; har doim foydalanuvchi ko'rish doirasidagi liniyalar bo'yicha.
- **Parallel kabellar**: bitta transheyada yonma-yon yotqizilgan kabellar uchastkada `parallel_cable_count` bilan, har biri
  alohida yozuv (`parallel_cable_instances`: nomi, turi, tomirlar soni, holati, demontaj holati). Xaritada trassa **bir marta**
  chiziladi. Ikki uzunlik hech qachon aralashtirilmaydi: **trassa uzunligi** (m/km) va **fizik kabel uzunligi**
  (kabel-m/kabel-km) = trassa × kabellar soni — qoida bitta joyda, `CableLengthService`da. Demontaj, ombor, metall va xarajat
  fizik uzunlik bo'yicha. Demontaj topshirig'iga kabellar alohida tanlanadi; bitta kabel olib tashlansa, qolgani joyida qoladi
  (uchastka "qisman bajarilgan"). Bir kabel bir vaqtda faqat bitta faol topshiriqda bo'ladi. Bajarilgan ish qaysi kabeldan
  chiqarilgani bilan qayd etiladi. Dashboard: "Jami trassa uzunligi (km)" va "Fizik kabel uzunligi (kabel-km)".
- **Kabel tarkibidagi materiallar** — spravochnik (`Sozlamalar → Material turlari`): alyuminiy, qo'rg'oshin, mis va administrator
  qo'shadigan har qanday material (masalan, po'lat zirh) kod o'zgartirmasdan hisob-kitob, hisobot ustunlari va omborga qo'shiladi.
  1 metrdagi miqdor kabel turi, liniya, uchastka yoki alohida kabel uchun versiya sifatida kiritiladi va **ikkinchi vakolatli
  shaxs tasdiqlagach** amalga kiradi; eski versiya o'chirilmaydi, manba, kim va qachon kiritgani, amal qilish sanasi saqlanadi.
  Har bir material uchun qiymat kabel → uchastka → liniya → kabel turi tartibida olinadi (yuqori darajada qayta belgilanmagan
  material meros bo'ladi). **`NULL` = noma'lum, `0` = tekshirilgan nol**: noma'lum hech qachon 0 deb olinmaydi, noma'lum qismi
  bor jami "to'liq emas". Nazariy miqdor = fizik kabel uzunligi × 1 metrdagi miqdor (aniq decimal). Nazariy, dalolatnoma
  bo'yicha va omborga qabul qilingan miqdor — uchta alohida ko'rsatkich, har bir material bo'yicha farq miqdorda va % da.
  Tarkib, uzunlik, kabellar soni yoki kabel turi o'zgarganda snapshot hisob-kitob tarixiga yoziladi.
- **Demontaj xarajatlari** (topshiriq sahifasi, `Hisobotlar → Demontaj xarajatlari`): toifa (ish haqi, avtotransport, YoMM,
  maxsus texnika, asbob-uskunalar, ehtiyot qismlar, sarflov materiallari, xizmat safari/logistika, boshqa — spravochnik),
  o'lchov birligi, miqdor, birlik narxi; **summa = miqdor × narx serverda** hisoblanadi (`DECIMAL`, valyuta `EXPENSE_CURRENCY`).
  Jarayon: qoralama → ko'rib chiqish → tasdiqlangan / bekor qilingan; kiritgan yoki yuborgan shaxs tasdiqlay olmaydi, tasdiqlash
  uchun asos hujjat (tabel/naryad, yo'l varaqasi, yoqilg'i cheki/hisob-faktura, xizmat dalolatnomasi, shartnoma, to'lov hujjati)
  kerak. Tasdiqlangan yozuv o'zgarmaydi — tuzatish alohida yozuv (manfiy miqdor bilan storno). Taqsimlash: bitta uchastka/kabelga,
  demontaj qilingan kabel-metrga mutanosib (yangi ish kiritilganda qayta hisoblanadi) yoki qo'lda ulush (yig'indi aniq 100 %;
  yaxlitlash qoldig'i eng katta ulushga). Joyi aniqlanmagan summa "taqsimlanmagan" deb alohida ko'rsatiladi.
  **1 kabel-metr tannarxi** = tasdiqlangan xarajat / demontaj qilingan kabel-metr; uzunlik nol yoki noma'lum bo'lsa
  "hisoblab bo'lmaydi" (hech qachon 0 emas). Summalar faqat `expenses.view` huquqi bilan ko'rinadi (MGQB mas'uli kiritadi,
  buxgalteriya va rahbariyat tasdiqlaydi, auditor ko'radi); metall va material qiymatlariga qo'shilmaydi.
- **Kabel qoldig'i (ledger)** — yagona `CableBalanceService`; hisoblagich sifatida saqlanmaydi, har safar manba yozuvlardan
  har bir parallel kabel bo'yicha hisoblanadi: boshlang'ich (trassa uzunligi) − tasdiqlangan tarixiy demontaj − platformadagi
  demontaj − hujjat bilan tasdiqlangan o'g'irlik/yo'qotish − boshqa asoslangan kamaytirish = joyida mavjud; joyida qoldirilgan
  kabelda demontaj uchun qoldiq 0. Tasdiqlanmagan yozuvlar, gumon/kamomad, kabelga biriktirilmagan miqdor va ortiqcha chegirma —
  "noaniq" ustunida, qoldiqdan ayirilmaydi. Liniya sahifasida "Kabel qoldig'i" tabi, `Hisobotlar → Kabel qoldig'i balansi`
  (trassa-m va kabel-m alohida). Yangi demontaj topshirig'i rejasi ham qoldiq bo'yicha (avval olingan kabel qayta rejalashtirilmaydi).
- **Tarixiy demontaj reyestri** (`/historical`): platformagacha demontaj qilingan yoki boshqa sabab bilan yo'q bo'lgan kabel qismlari,
  har bir kabel nusxasi bo'yicha: sana (yoki oy/yil aniqligida, yoki "noma'lum"), trassa bo'ylab oraliq, trassa-m va kabel-m, xaritadagi
  geometriya, bajaruvchi/manba, dalolatnoma, buyruq, ombor hujjati. Holat: hujjatlari to'liq emas → tasdiq kutilmoqda → tasdiqlangan /
  rad etilgan. Qoldiqqa faqat tasdiqlangan va uzunligi ma'lum yozuv ta'sir qiladi; tasdiqlash — boshqa shaxs (`historical.approve`),
  asos hujjat bilan. Shu kabelda oraliq ustma-ust tushsa yoki dalolatnoma takrorlansa — "tekshiruv talab qiladi" va ogohlantirish;
  kabel uzunligidan ortiq chegirma rad etiladi. Tasdiqlangan yozuv faqat sabab + hujjat bilan qayta ko'rib chiqiladi (audit).
  Excel shabloni bo'yicha ommaviy import: avval tekshirish (saqlanmaydi), keyin import; har bir satr — qabul / rad / tekshiruv.
  Xaritada alohida "Tarixiy demontaj qatlami" (kulrang shtrix), faol trassa o'zgarmaydi.
- **Demontaj smetalari va prognoz** (`/estimates`): demontajdan oldin liniya, uchastka, kabel yoki butun MGQB bo'yicha taxminiy hisob —
  faqat qoldiq kabel bo'yicha. Ikki mustaqil qism: (1) xarajat satrlari — toifa, birlik, miqdor (qo'lda yoki tasdiqlangan norma ×
  kabel-m/trassa-m, formula va manbasi bilan), birlik narxi (manbasi va sanasi bilan; kiritilmagan narx "narx kiritilmagan", 0 emas),
  toifa bo'yicha va jami summa, 1 fizik kabel-metr xarajati. Trassa-metr normasi (qazish, ekskavator) **ish trassasiga** qo'llanadi:
  har uchastkada trassa × undagi kabellarning eng katta qoldiq ulushi (parallel kabellar bitta transheyada; kabeli qolmagan uchastka
  qo'shilmaydi). Qo'lda kiritilgan miqdor qaysi hajm (kabel-m) uchun kiritilgani saqlanadi: variant yoki yangi versiyada hajm
  o'zgarsa, miqdor avtomatik o'zgartirilmaydi — satr "Miqdorni tekshiring" deb belgilanadi va u ochib saqlanmaguncha smeta tekshiruvga
  yuborilmaydi (oynada "hajmga mutanosib" hisoblash tugmasi bor). Satr, material prognozi, variant ma'lumotlari va haqiqiy xarajat
  oynalarida hisob-kitob yozib turilganda bosqichma-bosqich ko'rsatiladi (miqdor = norma × metr, summa = miqdor × narx, 1 metrga),
  server bilan bir xil yaxlitlash qoidasida; norma "1 kishi-kun necha metrga yetadi" ko'rinishida ham kiritiladi; (2) omborga topshirish prognozi — kabel (butun) va har bir material
  bo'yicha nazariy miqdor, foydalanuvchi kiritgan qaytarish %, buxgalteriya bahosi bo'lsa qiymat. Sof natija faqat ikkala tomon to'liq
  baholangan, narxlar tekshirilgan va bir valyutada bo'lsa alohida ko'rsatiladi (kabel butun va tarkibidagi metall birga baholanmaydi).
  Jarayon: qoralama → tekshiruvda (texnik tekshiruv — AT xizmati/komissiya, narx tekshiruvi — buxgalteriya; tayyorlovchidan boshqa
  shaxslar) → tasdiqlangan (rahbariyat) yoki qaytarilgan. Hisob-kitob snapshot sifatida saqlanadi: tasdiqlangan versiya keyingi reyestr,
  tarkib yoki narx o'zgarishida o'zgarmaydi; yangi hisob — yangi versiya. Variantlar alohida smetalar, taqqoslash sahifasi bor.
  Smetaga demontaj topshiriqlari bog'lanadi — "Smeta va fakt" (xarajat, kabel-m, dalolatnoma va ombor miqdori, farq sababi).
  PDF/Excel eksport "SMETA / TAXMINIY HISOB-KITOB" belgisi, versiya, sana, manbalar, ogohlantirishlar va imzo maydonlari bilan.
  Hisobotlar: smetalar, omborga topshirish prognozi va fakt, smeta va fakt taqqoslash.
- **O'zini oqlaydimi? Variantlar va xulosa** (smeta sahifasining birinchi tabi): 1 metr kabeldan nima olinadi (har bir material:
  1 m dagi miqdor, omborga yetib borish %, narx, so'm/m va xarajatning qancha qismini qoplashi) va 1 metrni demontaj qilishga nima
  sarflanadi (xarajat toifalari bo'yicha). Xulosa — "o'zini oqlaydi" / "chegarada" (±`FEASIBILITY_MARGIN_PERCENT`, smetada
  o'zgartiriladi) / "oqlamaydi" / "aniqlab bo'lmaydi". To'rt variant: o'z kuchimiz bilan, pudratchi orqali (1 kabel-metr narxi va
  manbasi), birja savdosi (xaridor o'zi demontaj qiladi: xaridor to'lashi mumkin bo'lgan eng yuqori narx, boshlang'ich narx, bizga
  tushum) va joyida qoldirish (yillik nazorat xarajati × yil); tavsiya faqat noma'lum qiymatlar uni o'zgartira olmasa beriladi.
  Zararsizlik nuqtasi (1 metrga ruxsat etiladigan eng katta xarajat, narxlar qancha o'zgarishi, omborga yetib borishi kerak bo'lgan
  ulush), narx va xarajat ±% sezgirlik jadvali, uchastkalar kesimi, "Birja savdosiga chiqarish mumkinmi?" javobi va reyestrdan
  tayyorlik ro'yxati, yozma xulosa. Noma'lum tarkib yoki narx 0 deb olinmaydi: raqamlar "kamida" deb ko'rsatiladi, xulosa faqat
  aniq bo'lsa chiqariladi. PDF (iqtisodiy asoslash, imzo maydonlari bilan) va Excel eksport, `Hisobotlar → Smetalar: o'zini
  oqlaydimi`, taqqoslash sahifasida variantlar bo'yicha natija. Birja savdosining huquqiy tartibi tizimdan tashqarida hal qilinadi.
- **Bayonnoma va buyruq** (smeta sahifasidagi tab, `decisions.manage` — rahbariyat va MGQB mas'uli): smetaning o'zini oqlash
  tahlilidan komissiya bayonnomasi loyihasi tuziladi — kun tartibi, "Eshitildi" va tanlangan variant bo'yicha qaror bandlari
  smeta raqamlaridan yoziladi; komissiya tarkibi, majlis sanasi va joyi, variant (tizim tavsiyasi belgilangan) kiritiladi, matn
  tahrirlanadi. Imzolangan deb qayd etish uchun: smeta tasdiqlangan, raqamlar bayonnoma tuzilgandan keyin o'zgarmagan (aks holda
  "Smeta raqamlaridan yangilash"), bitta rais, kotib, kamida 3 kishi, qarshi a'zoning alohida fikri, tavsiyadan farqli qarorga sabab
  va imzolangan skan ("Komissiya bayonnomasi") — sahifada qolgan shartlar ro'yxati ko'rinadi. Imzolangan bayonnoma asosida buyruq
  loyihasi yaratiladi: bandlar bayonnoma qarorlaridan, mas'ul va muddatlar to'ldiriladi; imzolangan buyruq skani bilan raqami va
  sanasi kiritilib ro'yxatga olinadi. Ikkalasining PDF nusxasi bor; loyihalar o'chirilmaydi — sabab bilan bekor qilinadi.
- **Material narxlari** (`Sozlamalar → Material narxlari`, `material_prices.manage`): har bir material uchun 1 birlik narxi, valyuta,
  amal qilish sanasi va manba (majburiy); yozuvlar o'chirilmaydi, yangi narx yangi yozuv. **Har bir MGQB o'z narxlarini kiritadi**
  (mahalliy xaridor taklifi, o'z shartnomasi) — faqat o'zi uchun; markaziy apparat (buxgalteriya) kompaniya bo'yicha narxni va istalgan
  MGQB narxini kiritadi. MGQB smetasida avval shu MGQBning o'z narxi, bo'lmasa kompaniya bo'yicha narx olinadi; umumlashtirilgan
  (markaziy) smeta faqat kompaniya narxlari bilan. MGQB boshqa MGQB narxlarini ko'rmaydi (server tomonida). Smetani qayta hisoblashda
  omborga topshirish prognozidagi bo'sh yoki ma'lumotnomadan olingan narx joriy narx bilan yangilanadi (manba "Narxlar
  ma'lumotnomasi (DEMO MGQB-2): …" yoki "(kompaniya bo'yicha)"), qo'lda kiritilgan narx saqlanadi; tasdiqlangan smeta o'zgarmaydi.
  MGQB smetasini (xarajat satrlari, normalar, tariflar, omborga yetib borish %, variant ma'lumotlari) MGQB mas'uli o'zi tuzadi;
  narxlarni buxgalteriya smetaning narx tekshiruvida ko'radi.
- **Xarita fon qatlami**: "Map data not yet available" tile'lari so'ralmaydi — har bir qatlamda tile serverining haqiqiy chuqurligi
  (`MAP_MAX_NATIVE_ZOOM`, `MAP_SATELLITE_MAX_NATIVE_ZOOM`, ArcGIS uchun hudud bo'yicha avtomatik aniqlash) dan yaqinroqda tile
  kattalashtiriladi. Tile xatosi, internet yo'qligi, API xatosi va "hududda trassa yo'q" alohida xabar bilan ko'rsatiladi; overlay
  xatosi fon xaritani yashirmaydi, oldin yuklangan trassalar ko'rinib turadi; bbox so'rovlari debounce va bekor qilish bilan.
- **Demontajga ruxsat** — xavfsizlik va ekspluatatsiya kelishuvi, naryad-dopusk, murakkab uchastkada mutaxassislar ko'rigi;
  yakunlash — demontaj dalolatnomasi; joyida qoldirish — qaror + hujjat. Dastur ruxsatni o'zi bermaydi.
- **Vazifalarni ajratish**: natijani yuborgan uni tasdiqlay olmaydi; demontajni bajargan/rahbarlik qilgan materialni qabul qila olmaydi;
  qabul qiluvchi farq bo'yicha qaror qabul qila olmaydi; tuzatish so'ragan uni tasdiqlay olmaydi.
- **Nomuvofiqliklar** (uzunlik/material farqi, hujjat yetishmasligi, tasdiqsiz holat o'zgarishi, takroriy topshiriq,
  shubhali geometriya) ayblov sifatida emas, "tekshiruv talab qiladi" deb qayd etiladi.
- **Audit** — faqat qo'shiladi: model darajasida va MySQL triggerlari bilan o'zgartirish/o'chirish bloklangan.
- **Hujjatlar** private diskda, faqat ruxsat tekshiruvli endpoint orqali; MIME kontent bo'yicha aniqlanadi, sha256 saqlanadi,
  o'chirilmaydi — sabab bilan bekor qilinadi.

## Loyiha tuzilmasi

```
backend/            Laravel API (app/Services — biznes mantiq, app/Policies — ruxsatlar, app/Reports — hisobotlar)
frontend/           React SPA (src/pages, src/components/map — xarita, src/components/common — dizayn tizimi)
docker/nginx/       nginx konfiguratsiyalari (prod: default.conf, dev: dev.conf)
docker/mysql/init/  MySQL birinchi ishga tushirish skripti
docs/               Implementation plan va qarorlar
```

## Ma'lum cheklovlar

- Interfeys hozircha faqat o'zbek (lotin) tilida; rus tili uchun tuzilma tayyor (`frontend/src/i18n`, `backend/lang`).
- Geometriya JSON + bbox ustunlarida saqlanadi; juda katta hajmlarda MySQL spatial ustunlariga o'tish
  `GeometryService` va xarita so'rovida bajariladi.
- Haqiqiy kg/m normativlari yuklanmagan: DEMO qiymatlar namunaviy; ishga tushirishda kabel pasportlari asosida kiritilishi kerak.
- Kabel-metrga mutanosib xarajat taqsimoti uchastka darajasida; uchastka ko'rsatilmasdan kiritilgan bajarilgan ish (bir nechta
  uchastkali topshiriqda) taxmin qilinmaydi — unga to'g'ri keladigan summa "taqsimlanmagan" bo'lib qoladi.
- Xarajatlar bitta valyutada (`EXPENSE_CURRENCY`); valyuta kursi va konvertatsiya yo'q. 1 trassa-metr tannarxi hisoblanmaydi
  (parallel kabellarda bu ko'rsatkich chalg'itadi) — faqat 1 kabel-metr tannarxi.
- Mavjud ma'lumotlar migratsiyasida har bir uchastka uchun bitta kabel yaratiladi; parallel kabellar sonini reyestrda
  qo'lda kiritish kerak.
- Tarixiy demontaj geometriyasi faol trassani kesmaydi: olib tashlangan qism alohida qatlamda trassa ustiga chiziladi (parallel kabel
  qolgan bo'lsa trassa baribir faol). Platformadagi bajarilgan ish yozuvlarida trassa oralig'i yo'q, shuning uchun tarixiy va
  platforma demontajining ustma-ust tushishi oraliq bo'yicha emas, kabel uzunligi (sig'im) bo'yicha nazorat qilinadi.
- Smetadagi normalar va narxlar foydalanuvchi kiritadi; tizimda normativ baza yo'q va narx o'ylab topilmaydi.
- "Butun kabel" sifatida topshirish narxi material ma'lumotnomasida bitta (kabel markasi bo'yicha farqlanmaydi); markalar narxi
  har xil bo'lsa, qiymatni "metallarga ajratib" usulida hisoblang. Iqtisodiy asoslashda xarajat smetaning barcha uchastkalariga
  1 kabel-metr bo'yicha teng taqsimlanadi; murakkab uchastka uchun alohida smeta (variant) tuzing.
- PDF shablonlar (bayonnoma, dalolatnoma) Blade fayllarda — `backend/resources/views/pdf`; tahrirlash uchun UI muharriri yo'q.
- Bildirishnomalar tizim ichida (bell); e-pochta/SMS yuborish ulanmagan.
