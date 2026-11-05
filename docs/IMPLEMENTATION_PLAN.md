# Implementation plan va taxminlar

## Boshlang'ich holat
Repozitoriyda faqat talablar fayli bor edi — mavjud kod va Docker sozlamalari yo'q.
Shuning uchun stek qo'shni `*.urtg.uz` loyihalari (hr2, hujjat, at) standartiga moslab tanlandi:
Laravel 13 + Sanctum + spatie/laravel-permission + maatwebsite/excel + dompdf, PHP 8.3-FPM (alpine), MySQL 8.4, nginx.
Frontend: React 19 + TypeScript + Vite 8 + Mantine 9 + TanStack Query + Leaflet/Geoman.

## Asosiy arxitektura qarorlari
| Mavzu | Qaror | Asos |
|---|---|---|
| Uzunlik birligi | Bazada **metr**, `DECIMAL(12,2)`; UI'da km/m formatlash | float xatolarisiz, yagona qoida |
| Pul | `DECIMAL(18,2)` so'm | aniqlik |
| Geometriya | Uchastkada GeoJSON (`LineString`/`MultiLineString`, WGS84) JSON ustunda + bbox ustunlari (B-tree indeks) + hisoblangan geodezik uzunlik | MySQL spatial index faqat `NOT NULL` ustunda ishlaydi, geometriyasiz uchastkalar esa ruxsat etilgan; `GeometryService` abstraksiyasi keyin `LINESTRING SRID 4326` ga o'tishni bitta joyda o'zgartiradi |
| Liniya / uchastka | `cable_lines` 1—N `cable_segments`; statuslar uchastkada yuritiladi, liniyadagi statuslar uchastkalardan **hisoblanadi** (filtrlash uchun saqlanadi) | bitta haqiqat manbai |
| Auth | Sanctum SPA cookie (sessiya + CSRF), bir domen nginx orqali | tokenni JS'da saqlamaslik |
| RBAC | spatie/permission rollar + granular ruxsatlar, Policies; tashkilot kesimi `organizations.view_all` ruxsati bo'lmasa global scope bilan cheklanadi | IDOR'dan himoya serverda |
| Audit | `audit_logs` — faqat qo'shish; model darajasida update/delete taqiqlangan, MySQL trigger ham bloklaydi | o'zgartirib bo'lmaydigan iz |
| Nomuvofiqliklar | `alerts` jadvali: "tekshiruv talab qiladi" ko'rinishida, ayblovsiz | talab 6-bo'lim |
| O'chirish | Reyestr yozuvlari soft delete; tasdiqlangan/moliyaviy yozuvlar o'chirilmaydi — bekor qilish (void/cancel) sabab bilan | audit izi |
| Rangli metall | `cable_types` + versiyalangan `cable_metal_compositions` (tur → liniya → uchastka, eng aniq tasdiqlangan versiya), `metal_mass_calculations` (hisob-kitob tarixi), demontaj topshirig'ida dalolatnoma massalari; ombor massasi kirimlardan | uch ko'rsatkich bir-biriga yozilmaydi; NULL≠0; o'zgarishlar izi saqlanadi |
| O'g'irlik va kamomad | `cable_incidents` (liniya + uchastkaga majburiy bog'lanish, holat va tekshiruv holati alohida, trassa bo'ylab geometriya, kabel turi snapshot) + `cable_incident_reviews` (qarorlar tarixi); hujjatlar polimorf; `documents.issued_by` | tasdiqlangan o'g'irlik faqat hujjat + boshqa shaxs tekshiruvi bilan; demontaj/ombor yig'indilariga qo'shilmaydi; uchastkada ikki marta sanalmaydi |
| Fayllar | `local` private disk, faqat ruxsat tekshiruvli endpoint orqali yuklab olish, MIME/hajm/sha256 | URL orqali ochilmaydi |

## Jarayon zanjiri
Reyestr (liniya → uchastkalar, xarita geometriyasi) → Inventarizatsiya topshirig'i (komissiya, natijalar, farq sababi+hujjat, tasdiq) →
Demontaj topshirig'i (kelishuvlar, murakkab uchastka mutaxassis ko'rigi, holatlar mashinasi, dalolatnoma) →
Ombor kirimi (topshiruvchi ≠ qabul qiluvchi, deklaratsiya/qabul farqi, tasdiqlangan tuzatish, keyingi harakatlar) → Hisobotlar / Audit.
O'g'irlik/kamomad: kamomad yoki gumon → hujjatlar → tekshiruv (tasdiqlash / rad etish / qaytarish); uzunlik va metall alohida, demontaj va omborga qo'shilmaydi.
Rangli metall: kg/m (tasdiqlangan) × uzunlik → nazariy massa ↔ dalolatnoma massasi ↔ ombor massasi (farqlar ogohlantirishga tushadi).

## Demontaj holatlari mashinasi
`draft → pending_review → pending_agreement → approved → in_progress → partially_completed → completed`
qo'shimcha: `suspended` (sabab majburiy), `leave_in_place_pending → left_in_place` (qaror + hujjat), `cancelled`.
`approved` ga o'tish: xavfsizlik va ekspluatatsiya kelishuvlari tasdiqlangan bo'lishi, murakkab uchastkada mutaxassis ko'rigi ham bo'lishi shart.
`completed`: demontaj dalolatnomasi biriktirilgan bo'lishi shart.

## Taxminlar
- Demo ma'lumotlar `DEMO`/`TEST` belgisi bilan, demo geometriya `geometry_source = demo` bo'lib xaritada alohida belgilanadi.
- Ruscha tarjima uchun i18n tuzilma tayyor, hozir faqat o'zbek (lotin) matnlari.
- Hujjat shablonlari (PDF) Blade fayllarda: `backend/resources/views/pdf/*` — kodni o'zgartirmasdan tahrirlanadi.

## v3: parallel kabellar, dinamik materiallar, demontaj xarajatlari, xarita zoom

| Mavzu | Qaror | Asos |
|---|---|---|
| Trassa va fizik uzunlik | Uchastka uzunligi (`measured ?? design`) — **trassa metri**. `cable_segments.parallel_cable_count` va har bir kabel uchun `parallel_cable_instances` (tartib raqami, kabel turi, tomirlar, texnik/foydalanish/demontaj holati). Fizik uzunlik = trassa × parallel kabel soni — faqat `CableLengthService` da hisoblanadi | xarita geometriyasi bitta trassa; metall, demontaj va tannarx fizik kabel-metr bilan |
| Qisman demontaj | Demontaj topshirig'i aniq kabel nusxalarini oladi (`dismantling_order_cables`), bajarilgan ish kabel nusxasiga yoziladi; uchastka holati uning kabellaridan hisoblanadi | bitta kabel olinsa, ikkinchisi foydalanishda qoladi |
| Material turlari | `material_types` ma'lumotnomasi (kod, nom, kategoriya, standart birlik, tarkibda hisoblanadimi, faol). Al/Pb/Cu — boshlang'ich yozuvlar; ombor kirimi ham shu ma'lumotnomaga bog'lanadi | yangi tur kodni o'zgartirmasdan qo'shiladi |
| Tarkib versiyalari | `cable_metal_compositions` — versiya (manba, holat, tasdiq, amal qilish sanasi); `cable_material_compositions` — versiyadagi satrlar (material turi, 1 metrga miqdor, birlik). Har bir material uchun eng aniq daraja: kabel nusxasi → uchastka → liniya → kabel turi. Satr yo'q — yuqori darajadan meros; satr `NULL` — shu darajada noma'lum (meros olinmaydi); `0` — tekshirilgan nol | dinamik turlar uchun har bir materialni alohida ustun qilib bo'lmaydi |
| Dalolatnoma va ombor | Dalolatnoma bo'yicha miqdorlar `dismantling_act_materials` da; ombor — material turi va standart birlik bo'yicha | uch ko'rsatkich har bir material uchun alohida |
| Xarajatlar | `measurement_units`, `dismantling_expense_categories` (+ ruxsat etilgan birliklar), `dismantling_expenses` (draft → tekshiruvda → tasdiqlangan / bekor qilingan; tasdiqlangani o'zgarmaydi — tuzatish alohida yozuv), `dismantling_expense_allocations` (bevosita / kabel-metrga mutanosib / qo'lda ulush; yig'indi summaning 100 % i, yaxlitlash qoldig'i eng katta ulushga) | `jami = miqdor × narx` serverda; tannarx = tasdiqlangan xarajat / demontaj qilingan fizik kabel-metr, nol uzunlikda "hisoblab bo'lmaydi" |
| Xarita zoom | "Map data not yet available" — Esri World Imagery'ning tasvir yo'q darajadagi zaglushka tile'i (HTTP 200). Xorazmda tasvir z17 gacha. Tasvir qatlami ArcGIS `tilemap` xizmati orqali ko'rinib turgan hudud uchun mavjud eng chuqur darajani aniqlaydi va undan yuqorida `maxNativeZoom` bilan kattalashtiradi; aniqlab bo'lmasa sozlamadagi qiymat (standart 17). Sxema qatlamiga ham `max_native_zoom` (OSM — 19) | mavjud bo'lmagan darajaga so'rov yuborilmaydi |
| Xarita xatolari | Fon tile xatosi, internet yo'qligi, trassalar API xatosi va hududda trassa yo'qligi — alohida xabarlar; oldingi trassalar ekranda qoladi; eskirgan so'rovlar bekor qilinadi | umumiy xabar sababni yashirmasin |

## v4: kabel qoldig'i ledgeri, tarixiy demontaj, demontajdan oldingi smeta

| Mavzu | Qaror | Asos |
|---|---|---|
| Qoldiq ledgeri | `CableBalanceService` — yagona domen servisi; har bir kabel nusxasi bo'yicha manba yozuvlardan hisoblaydi (alohida counter yo'q): boshlang'ich = trassa uzunligi (aniqlangan ?? loyiha); − tasdiqlangan tarixiy demontaj; − platformadagi demontaj (bekor qilinmagan topshiriqlar progress yozuvlari); − hujjat bilan tasdiqlangan o'g'irlik/yo'qotish; − tasdiqlangan boshqa asoslangan kamaytirish = joyida mavjud. Demontaj uchun qoldiq = mavjud (joyida qoldirilgan kabelda 0). Kabelga biriktirilmagan miqdorlar, tasdiqlanmagan yozuvlar, gumon/kamomad va ortiqcha chegirma — "noaniq" ustunida, qoldiqdan ayirilmaydi | balans tenglamasi: boshlang'ich = mavjud + demontaj + yo'qotish + boshqa (+ ortiqcha) |
| Tarixiy demontaj | `historical_dismantlings` (turi: demontaj / boshqa kamaytirish; kabel nusxasi, sana yoki "noma'lum", trassa bo'ylab oraliq `from_m`–`to_m`, trassa-m va kabel-m, geometriya, manba, dalolatnoma/buyruq, ombor hujjati). Holat: hujjatlari to'liq emas → tasdiq kutilmoqda → tasdiqlangan / rad etilgan. Qoldiqqa faqat tasdiqlangani ta'sir qiladi; tasdiq: uzunlik ma'lum, asos hujjat, boshqa shaxs, sig'im oshmaydi | hujjatsiz ma'lumot fakt sifatida ko'rsatilmaydi |
| Ustma-ust tushish | Saqlashda: shu kabeldagi boshqa tarixiy yozuv bilan oraliq kesishsa yoki dalolatnoma raqami/sanasi takrorlansa — `review_flags`, ogohlantirish; tasdiqlash uchun hal qilish izohi majburiy. Tasdiqlashda va platformada demontaj kiritilganda kabel bo'yicha jami chegirma boshlang'ichdan oshmasligi tekshiriladi | bitta kabel qismi ikki marta chegirilmaydi |
| Import | Excel shablon; `dry_run` bilan oldindan tekshirish; har bir satr: qabul qilindi / rad etildi (xato) / tekshiruv talab qiladi (ustma-ust, takror). Import qilingan yozuv hech qachon avtomatik tasdiqlanmaydi | |
| Tarixiy qatlam | Tarixiy yozuv geometriyasi xaritada alohida qatlam (kulrang shtrix); faol trassa geometriyasi o'zgartirilmaydi | geometriya kesish keyingi bosqich (cheklov) |
| Smeta | `dismantling_estimates` (variant: nom, MGQB yoki markaziy) → `dismantling_estimate_versions` (tanlov, snapshot, tekshiruv/tasdiq) → `dismantling_estimate_lines` (xarajat satrlari: miqdor qo'lda yoki norma × kabel-m / trassa-m, narx `NULL` = "narx kiritilmagan") va `warehouse_recovery_estimates` (material bo'yicha nazariy miqdor, foydalanuvchi kiritgan qaytarish %, narx bo'lsa qiymat). Tasdiqlangan versiya o'zgarmaydi — yangi versiya | snapshot: keyingi reyestr/narx o'zgarishi eski smetani o'zgartirmaydi |
| Smeta jarayoni | qoralama → tekshiruvda (texnik tekshiruv + narx tekshiruvi, tayyorlovchidan boshqa shaxslar) → tasdiqlangan / qaytarilgan | vazifalarni ajratish |
| Smeta va fakt | Smetaga demontaj topshiriqlari bog'lanadi; reja (tasdiqlangan versiya) va fakt (tasdiqlangan xarajatlar, chiqarilgan kabel-m, dalolatnoma va ombor miqdorlari) farqi va sabab izohi | |
