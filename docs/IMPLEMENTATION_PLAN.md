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

## v5: "O'zini oqlaydimi?" — demontajning iqtisodiy asoslanishi

| Mavzu | Qaror | Asos |
|---|---|---|
| Hisob birligi | 1 fizik kabel-metr: olinadigan material qiymati (nazariy miqdor × omborga yetib borish % × narx) va demontaj xarajati (smeta satrlari / qoldiq kabel-m) | rahbariyat savoli "1 metr nima beradi, nima oladi" |
| Hisob joyi | `FeasibilityService` smeta versiyasining saqlangan ma'lumotidan (snapshot, satrlar, omborga topshirish prognozi) hisoblaydi; alohida natija saqlanmaydi, faqat kiritilgan farazlar (`dismantling_estimate_versions.feasibility`) | tasdiqlangan versiya o'zgarmaydi |
| Noma'lum qiymat | Oraliq mantiqi: qiymat pastki chegarasi + `complete`, xarajat `lo`/`hi`. Xulosa faqat noma'lumlar uni o'zgartira olmasa aniq ("o'zini oqlaydi" / "oqlamaydi"), aks holda "aniqlab bo'lmaydi". Zararsizlik nuqtasi va sezgirlik noma'lum materiallarsiz ham ko'rsatiladi, lekin faqat "yetarli" yo'nalishida ("hatto 100 % ham qoplamaydi" degan xulosa faqat tarkib to'liq ma'lum bo'lsa) | noma'lum hech qachon 0 emas |
| Xulosa chegarasi | Qoplash nisbati ±`FEASIBILITY_MARGIN_PERCENT` (standart 10 %, smetada o'zgartiriladi) — oraliqda "chegarada" | smeta aniqligi |
| Variantlar | A) o'z kuchimiz (smeta), B) pudratchi (1 kabel-metr narxi + manbasi majburiy, nazorat xarajati), C) birja savdosi (xaridor o'zi demontaj qiladi: maks. narx = qiymat − xaridor xarajati; boshlang'ich narx = maks. × (1 − xaridor foydasi); tushum = boshlang'ich − yig'im − bizning xarajat), D) joyida qoldirish (yillik nazorat × yil). Kiritilmagan variant "ma'lumot kiritilmagan", taqqoslanmaydi | |
| Tavsiya | Dominantlik: nomzodning eng yomon natijasi boshqalarning eng yaxshisidan kam emas; noma'lum material qiymati barcha variantlarga bir xil qo'shilgani uchun "qiyalik" (bizga tushadigan ulush: o'z kuchimiz 1, birja (1−foyda)(1−yig'im), qoldirish 0) hisobga olinadi. Xaridorga foydasiz birja lot va natijasi aniqlanmagan variant tavsiya qilinmaydi; teng natijada joyida qoldirish afzal | tavsiya noma'lumlar bilan o'zgarmasligi kerak |
| Birja savoli | Iqtisodiy javob (ha / shartli / yo'q / aniqlab bo'lmaydi) + reyestrdan tayyorlik ro'yxati: ishlatilmasligi tasdiqlangan, uzunlik aniqlangan, tarkib ma'lum, noaniq miqdor yo'q, murakkab uchastka, gaz quvuri yaqinidagi ishlar, narx tekshirilgan, smeta tasdiqlangan. Huquqiy tartib tizimdan tashqarida (ogohlantirish) | |
| Narxlar ma'lumotnomasi | `material_prices` — faqat qo'shiladi (narx, valyuta, amal qilish sanasi, manba majburiy); `organization_id` NULL = kompaniya bo'yicha (markaziy apparat), aks holda MGQBning o'z narxi. `material_prices.manage`: buxgalteriya — kompaniya va istalgan MGQB, MGQB mas'uli — faqat o'z tashkiloti; MGQB boshqa MGQB narxini ko'rmaydi. Smetada narx tashkilot → yuqori tashkilot → kompaniya tartibida olinadi (har darajada amal qilish sanasi eng kechi). Smetaning omborga topshirish prognozida bo'sh yoki ma'lumotnomadan olingan narx qayta hisoblashda yangilanadi, qo'lda kiritilgani saqlanadi; tasdiqlangandan keyin o'zgarmaydi | narx o'ylab topilmaydi |
| Eksport | PDF (iqtisodiy asoslash, landshaft, SMETA belgisi va imzo maydonlari), Excel (Xulosa, 1 metr, Variantlar, Birja, Uchastkalar, Sezgirlik), `Hisobotlar → Smetalar: o'zini oqlaydimi`; eksport audit jurnaliga yoziladi | |

## v6: komissiya bayonnomasi va buyruq

| Mavzu | Qaror | Asos |
|---|---|---|
| Hujjat zanjiri | Smeta tahlili → komissiya bayonnomasi (`estimate_protocols`) → buyruq (`estimate_directives`). Bayonnoma smeta versiyasiga bog'lanadi (versiyaga bitta amaldagi bayonnoma); buyruq faqat imzolangan bayonnomadan, bayonnomaga bitta amaldagi buyruq | qaror raqamlarga, buyruq qarorga asoslanadi |
| Matn qayerdan | Kun tartibi, "Eshitildi" (tayyorlovchi ma'lumoti: 1 m qiymati va xarajati, qoplash, zararsizlik, birja javobi, variantlar natijasi, tavsiya) va qaror bandlari `FeasibilityService` natijasidan yoziladi; tanlangan variant bo'yicha bandlar (o'z kuchimiz / pudratchi / birja / joyida qoldirish), oxirida "buyruq loyihasi tayyorlansin". Tahlil bayonnoma bilan saqlanadi (sezgirlik jadvalisiz). Hammasi tahrirlanadi | raqamlar o'ylab topilmaydi |
| Imzolash shartlari | Smeta versiyasi tasdiqlangan; raqamlar bayonnoma tuzilgandan keyin o'zgarmagan (1 m ko'rsatkichlari, variantlar natijasi va bahosi, tavsiya taqqoslanadi; o'zgargan bo'lsa "Smeta raqamlaridan yangilash"); komissiya: bitta rais, kamida bitta kotib, jami ≥ 3, qarshi a'zoning alohida fikri yozilgan; variant tanlangan va ma'lumoti bor; tavsiyadan farqli qarorga sabab (≥ 10 belgi); qaror bandlari bor; "Komissiya bayonnomasi" turidagi imzolangan skan biriktirilgan. Imzolangandan keyin o'zgarmaydi | qog'ozdagi imzo — asosiy, tizim uni qayd etadi |
| Buyruq | Bandlar — bayonnoma qarorlari ("buyruq tayyorlansin" bandisiz) + nazorat bandi; har bandga mas'ul va muddat. Sarlavha, kirish qismi, asos, imzolovchi (MGQB — boshqarma boshlig'i, markaziy — rahbar) tayyorlanadi. Raqam va sana imzolangan nusxani ro'yxatga olishda kiritiladi: sana majlis sanasidan oldin va bugundan keyin emas, raqam tashkilot va yil ichida takrorlanmaydi; imzolovchi F.I.Sh., bandlar va "Kompaniya buyrug'i" / "Uztransgaz buyrug'i" skani majburiy | buyruq raqami kanselyariyada beriladi |
| Bekor qilish | Faqat loyiha holatida, sabab bilan; o'chirilmaydi. Keyin yangi loyiha tayyorlash mumkin | audit |
| Huquq | `decisions.manage` — rahbariyat va MGQB mas'uli (faqat o'z MGQB smetalari); ko'rish — `estimates.view` + smeta ko'rinishi. Hujjatlar bayonnoma/buyruq orqali shu qoidalar bilan | tashkilot izolyatsiyasi |
| Eksport | Bayonnoma va buyruq PDF (imzolanmagan/ro'yxatga olinmagan nusxada "LOYIHA" belgisi); eksport va har bir holat o'zgarishi audit jurnaliga yoziladi | |

## v6.1: xarajat hisob-kitobini tekshirish va kiritishni soddalashtirish

| Mavzu | Qaror | Asos |
|---|---|---|
| Ish trassasi | Trassa-metr normasi `work_route_m` ga qo'llanadi: har uchastkada trassa × max(kabel qoldig'i / kabel boshlang'ich uzunligi), 1 dan oshmaydi; kabeli qolmagan (to'liq demontaj qilingan yoki joyida qoldirilgan) uchastka 0; uzunlik noma'lum bo'lsa natija noma'lum. To'liq trassa (`route_m`) ma'lumot uchun saqlanadi; eski snapshotlarda `work_route_m` bo'lmasa `route_m` olinadi | oldin 5 km trassaning 101 m qoldig'i uchun ekskavator butun 5 km ga hisoblanardi |
| Qo'lda kiritilgan miqdor | `dismantling_estimate_lines.quantity_scope_m` — miqdor kiritilgan (tasdiqlangan) paytdagi qoldiq kabel-m. Variant/yangi versiyaga ko'chirilganda o'zi bilan boradi; joriy qoldiqdan farq qilsa — ogohlantirish, satrda belgi, `submit` 422 (`manual_quantity_review`). Satr saqlanganda joriy hajm yoziladi. Miqdor avtomatik masshtablanmaydi | oldin "faqat 1-uchastka" varianti butun liniya uchun kiritilgan 12 reys va 900 l yoqilg'i bilan hisoblanardi |
| Formula matni | Satr formulasi birliklar bilan: "0,03 kishi-kun × 10 068 kabel-m = 302,04 kishi-kun", qo'lda — "12 reys (qo'lda kiritilgan)"; PDF/Excel eksportda ham | tekshiruvchi o'qib tekshira olishi |
| Oldindan ko'rish | Formalarda hisob-kitob paneli; `lib/decimal.ts` — BigInt asosidagi aniq o'nlik ko'paytirish/bo'lish/qo'shish, server kabi HALF_UP; float ishlatilmaydi | 0,1 × 3, 1,005 kabi holatlarda tiyin farqi bo'lmasligi |
