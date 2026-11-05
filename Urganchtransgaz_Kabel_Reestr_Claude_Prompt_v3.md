# Claude Code Prompt --- Urganchtransgaz kabel liniyalari reyestri va interaktiv GIS xaritasi

## 1. Loyiha maqsadi

`Urganchtransgaz` MCHJ tasarrufidagi magistral gaz quvurlari trassalari
bo'ylab yotqizilgan eski aloqa kabel liniyalarini inventarizatsiya
qilish, raqamli reyestrini yuritish, xaritada ko'rsatish, demontaj
jarayonini bosqichma-bosqich nazorat qilish va barcha material-hujjat
harakatini shaffof qayd etish uchun zamonaviy web-dastur ishlab chiq.

Bu loyiha oddiy CRUD emas. U ko'p tashkilotli, xarita/GIS asosidagi
aktivlar reyestri, demontaj monitoringi va audit tizimi bo'lishi kerak.
Hozirgi loyiha repozitoriysini avval tekshir: mavjud kod, papkalar,
coding standard va Docker konfiguratsiyasi bilan tanish. Ishlayotgan
funksiyalarni buzma; keyin bosqichma-bosqich amalga oshir.

## 2. Texnologik stek

-   **Backend:** Laravel (repozitoriydagi versiyani tekshir; mavjud
    loyiha bo'lmasa, barqaror zamonaviy Laravel versiyasidan foydalan).
-   **Database:** MySQL.
-   **Frontend:** React.js + TypeScript.
-   **UI:** Mantine UI, Mantine hooks va Mantine form/notifications
    komponentlari.
-   **Xarita:** Leaflet + OpenStreetMap tile layer. Xarita provayderi
    URL va attribution sozlamalari orqali almashtiriladigan bo'lsin.
    Kelajakda korporativ GIS/GeoServer ulashga tayyor arxitektura tuz.
-   **API:** Laravel REST API, request validation, API resources,
    pagination, filter/sort, standart xatolik javoblari.
-   **Containerlar:** Docker Compose.
-   **Reverse proxy:** Nginx.
-   **Frontend build:** Vite.
-   **Backend test:** Laravel/PHPUnit yoki repozitoriyda mavjud test
    framework.
-   **Frontend test:** mavjud test infratuzilmasiga mos ravishda.
-   **Kod sifati:** type safety, modular tuzilma, qayta ishlatiladigan
    komponentlar, xavfsiz validatsiya va tushunarli README.

Agar repozitoriyda boshqa mos texnologiya allaqachon ishlatilayotgan
bo'lsa, avval uni tahlil qilib, keraksiz qayta yozishdan qoch.

## 3. Docker va konfiguratsiya

Docker Compose orqali quyidagi servislarni ishga tushir:

1.  `nginx` --- reverse proxy, frontend static build va Laravel API
    routing.
2.  `frontend` --- React/Vite development profili yoki production build
    jarayoni.
3.  `backend` --- Laravel PHP-FPM.
4.  `mysql` --- MySQL ma'lumotlar bazasi.
5.  Zarur bo'lsa, `queue` va `scheduler` uchun alohida Laravel worker
    servislar.

Muhim talablar: - Barcha maxfiy qiymatlar `.env` orqali boshqarilsin. -
Foydalanuvchi bergan boshlang'ich lokal sozlamalar: `DB_USERNAME=root`,
`DB_PASSWORD=root`. Ularni faqat local development uchun qo'llash;
production uchun alohida cheklangan DB foydalanuvchisi va kuchli parol
talab qilinsin. - `.env` Git'ga kiritilmasin; `.env.example`
yaratilishi/yangilanishi kerak. - MySQL ma'lumotlari named volume'da
saqlansin. - Healthcheck, restart policy va servislar orasidagi ichki
tarmoq sozlansin. - Nginx `/api` so'rovlarini Laravel backend'ga,
frontend yo'llarini React ilovasiga yo'naltirsin. - Laravel storage va
cache kataloglari uchun to'g'ri permission sozlansin. - Production'da
debug o'chiq bo'lsin; portlarni zarurat bo'lmasa tashqariga ochma. -
`docker compose up -d --build` orqali ishga tushirish va migratsiya/seed
bajarish bo'yicha aniq README yoz. - Development va production
konfiguratsiyalarini imkon qadar alohida profillar yoki fayllar bilan
ajrat.

## 4. Asosiy modullar

### 4.1. Dashboard

Bosh sahifada Mantine UI asosida zamonaviy dashboard yaratiladi. KPI
kartalari: - Jami kabel liniyalari. - Jami trassa uzunligi (km). - Parallel kabellar sonini hisobga olgan jami fizik kabel uzunligi (kabel-km). -
Inventarizatsiya qilingan uzunlik. - Demontaj rejalashtirilgan
uzunlik. - Demontaj qilingan uzunlik. - Omborga topshirilgan
materiallar. - Tekshiruv talab qiladigan uchastkalar. - Hujjatlari
to'liq bo'lmagan yozuvlar. - Xavfli/murakkab uchastkalar. - MGQBlar
kesimida bajarilish foizi.

Diagrammalar: statuslar bo'yicha taqsimot, MGQB kesimida uzunlik, oylar
bo'yicha demontaj dinamikasi. Raqamlar faqat bazadagi haqiqiy
ma'lumotlardan hisoblansin; demo ma'lumotlar real ma'lumot sifatida
ko'rsatilmasin.

### 4.2. Kabel liniyalari reyestri

Har bir kabel liniyasi va uning uchastkasi uchun quyidagi maydonlarni
qo'llab-quvvatla: - Unikal ID va avtomatik reyestr raqami. - Kabel
nomi/turi, markasi, tomirlar soni (ma'lum bo'lsa). - Yotqizilgan yil
(1960-yillar yoki noma'lum bo'lishi mumkin). - Balans saqlovchi
tashkilot va mas'ul MGQB. - Magistral gaz quvuri/obyekt nomi. -
**Kabelning 1 metriga to'g'ri keladigan metall va boshqa ajratib olinadigan materiallar tarkibi:** alyuminiy, qo'rg'oshin, mis va foydalanuvchi/admin tomonidan qo'shiladigan boshqa dinamik material turlari. Har bir tarkib turi uchun 1 metrga miqdor, o'lchov birligi (masalan kg/m), manba hujjati va izoh saqlansin. Turlar kodga qattiq bog'lanmasin, alohida ma'lumotnoma orqali qo'shish va faolsizlantirish mumkin bo'lsin. Tarkib kabel markasi/turi bo'yicha yoki zarur bo'lsa aniq liniya, uchastka va parallel kabel nusxasi bo'yicha alohida kiritilsin. -
Boshlanish va tugash nuqtalari. - Loyiha bo'yicha uzunlik va aniqlangan
uzunlik. - Inventar raqami, boshlang'ich qiymati, jamg'arilgan
amortizatsiya, qoldiq qiymati (moliyaviy maydonlar ruxsat bilan
ko'rilsin). - Texnik holat va aloqa tizimida foydalanish holati. - Kabel
turi: yer osti, kanal, yo'l kesishmasi, bino/uy yaqinidan o'tuvchi,
boshqa. - Taxminiy chuqurlik (ma'lum bo'lsa). - GPS
koordinatalari/geometriyasi. - Hujjatlar: texnik pasport, eski sxema,
dalolatnoma, buyruq, foto va boshqa fayllar. - Xavf darajasi, tekshiruv
holati, izoh. - Demontaj holati: rejalashtirilmagan, ko'rik kutilmoqda,
kelishuv kutilmoqda, demontajga ruxsat berilgan, jarayonda, qisman
bajarilgan, to'liq bajarilgan, joyida qoldirish bo'yicha qaror
kutilmoqda, joyida qoldirilgan, to'xtatilgan. -
Yaratilgan/o'zgartirilgan vaqt va foydalanuvchi audit maydonlari.

**Muhim:** bitta kabel liniyasi bir nechta uchastkadan iborat bo'lishi
mumkin. Liniya va uchastkani alohida entity/table sifatida modellashtir.
Bir liniya uchun ko'p geometriya segmentlarini qo'llab-quvvatla.


**Parallel yotqizilgan kabellarni hisobga olish (muhim biznes qoidasi):**
- Bitta trassa/yo'nalish bo'ylab bir nechta kabel parallel yotqizilgan bo'lishi mumkin. Masalan, xaritadagi trassa uzunligi 1 000 metr va shu trassada 2 ta alohida kabel parallel yotqizilgan bo'lsa, xaritadagi yo'nalish uzunligi 1 000 m, fizik kabel uzunligi esa 2 000 kabel-metr hisoblanadi.
- Xarita geometriyasi trassa/yo'nalish uzunligini ifodalasın; fizik kabel miqdori esa shu uchastkadagi parallel kabellar soni va har bir kabelning individual ma'lumotlari asosida hisoblansin. Geometriyani parallel kabellar soniga ko'paytirib xaritada ikki marta chizma.
- Har bir kabel uchastkasi uchun `parallel_cable_count` (yoki unga teng aniq nomli maydon) saqlansin. Agar parallel kabellar turi, markasi, metall tarkibi yoki texnik holati bir-biridan farq qilsa, har birini alohida child yozuv (`cable_segment_instances`/`parallel_cables`) sifatida yuritish imkoniyati bo'lsin.
- Kamida quyidagi ko'rsatkichlar alohida hisoblanishi shart: trassa uzunligi (route meters), parallel kabel soni, fizik kabel uzunligi (physical cable meters). Bir xil turdagi kabellar uchun fizik uzunlik = trassa uzunligi × parallel kabel soni. Kabellar uchastka bo'ylab turlicha tugasa yoki soni o'zgarsa, uchastkalarni alohida segmentlarga bo'l.
- Demontaj reja/fakti, omborga topshirilgan kabel uzunligi, metall miqdori va 1 metr kabelga xarajat hisobida **fizik kabel uzunligi** asosiy birlik bo'lsin. Zarur hisobotlarda trassa uzunligi ham alohida ko'rsatilsin. Bir birlikni ikkinchisi bilan aralashtirma.
- Parallel kabellardan faqat bittasi demontaj qilinsa, qolgan kabel(lar) foydalanishda/qoldirilgan holatda qolishi kerak. Demontaj miqdori har bir kabel nusxasi/instansiyasi bo'yicha alohida qayd etilsin; butun trassa avtomatik demontaj qilingan deb belgilanmasin.
- Misol: 1 km trassada 2 ta parallel kabel mavjud; umumiy fizik uzunlik 2 000 kabel-metr. Ulardan 600 kabel-metr demontaj qilinsa, demontaj fakti 600 m bo'ladi, trassa bo'yicha qamrab olingan masofa esa kabel joylashuviga qarab alohida hisoblanadi. Hisobotlarda 1 000 m trassa va 2 000 m fizik kabelni bir ko'rsatkich sifatida qo'shib yuborma.



**O'g'irlangan kabel qismlarini alohida qayd etish:**
- Agar kabelning butun liniyasi emas, faqat ma'lum qismi o'g'irlangan bo'lsa, ushbu qismni asosiy kabel liniyasiga bog'langan alohida uchastka/hodisa sifatida reestrda qayd etish imkoniyati bo'lsin.
- Alohida yozuvda kabel liniyasi, uchastka va MGQB, hodisa aniqlangan sana, boshlanish/tugash nuqtalari, GIS geometriyasi, uzunligi (m), kabel turi/markasi, izoh, mas'ul foydalanuvchi va tekshiruv holati saqlansin.
- O'g'irlangan qismga tegishli hujjatlar alohida biriktirilsin. Mavjud bo'lsa, hodisa/dalolatnoma, inventarizatsiya yoki solishtirma dalolatnoma, vakolatli organlarga yuborilgan murojaat va javoblar, qarorlar/rasmiy xatlar, foto hamda boshqa tasdiqlovchi fayllar ilova qilinsin.
- Hujjat mavjud bo'lmasa, tizim uni mavjud deb ko'rsatmasin; hujjat yetishmasligi haqida ogohlantirsin. "Hujjat bilan tasdiqlangan o'g'irlik" statusiga o'tkazish uchun kamida bitta asoslovchi hujjat ilova qilinishi va vakolatli rol tomonidan tekshirilishi shart. Dastlabki/gumon holatini hujjatlar hali yig'ilayotgan paytda qayd etish mumkin, ammo bu holat hujjat bilan tasdiqlangan o'g'irlik bilan aralashtirilmasin. Hujjat turi, raqami, sanasi, hujjatni bergan tashkilot va izohni alohida saqlash imkoniyati bo'lsin.
- Faqat uzunlik yoki ombor miqdoridagi tafovut asosida avtomatik ravishda "o'g'irlangan" statusi berilmasin. "Hujjat bilan tasdiqlangan o'g'irlik", "gumon qilinayotgan holat" va "aniqlashtirilishi kerak bo'lgan kamomad" alohida holatlar bo'lsin.
- Qisman o'g'irlangan uchastkaning geometriyasi asosiy liniya trassasi bilan bog'langan bo'lsin. Asosiy kabel liniyasining umumiy tarixi va dastlabki geometriyasi saqlansin; o'zgarishlar audit jurnaliga yozilsin.
- O'g'irlangan qism demontaj qilingan yoki omborga topshirilgan material sifatida avtomatik hisoblanmasin. Uning uzunligi va hisobiy metall miqdori alohida ko'rsatilsin; umumiy statistika va hisobotlarda ikki marta hisoblashga yo'l qo'yilmasin.

### 4.3. Interaktiv online xarita

Asosiy imkoniyatlardan biri --- kabel liniyalarini xaritada chizish,
ko'rish va tahrirlash.

Talablar: - Leaflet xaritasi, OSM tile layer va zarur attribution. -
Kabel trassasini **polyline** sifatida xaritada qo'lda chizish. -
Boshlanish/tugash nuqtalarini marker bilan belgilash. - Liniya bo'ylab
bir nechta segment va oraliq nuqtalarni qo'llab-quvvatlash. -
Marker/polyline geometriyasini tahrirlash, saqlash va bekor qilish. -
GeoJSON import/export; koordinatalar va geometriyani backend'da
tekshirish. - Har bir liniya/uchastkaga xaritada noyob rang yoki
statusga qarab rang berish. - Legend: foydalanish holati, texnik holat,
demontaj statusi, xavf darajasi. - MGQB, gaz quvuri, status, yil,
uzunlik va demontaj holati bo'yicha filtrlar. - Qidiruv: reyestr raqami,
kabel ID, gaz quvuri, MGQB, manzil/uchastka. - Liniyani bosganda yon
panelda qisqacha ma'lumot va "Batafsil", "Tahrirlash", "Hujjatlar",
"Demontaj tarixi" amallari. - Marker klasterlash yoki ko'p obyektlarda
xarita unumdorligini oshiradigan usul. - Xarita geometriyasi va reyestr
ma'lumotlari bir-biriga bog'langan bo'lsin. - Koordinatalar bo'lmasa,
obyektni xaritada "geometriya kiritilmagan" deb ko'rsat; joylashuvni
taxminan uydirma koordinata bilan to'ldirma. - OSM foydalanish shartlari
va attribution'ni hurmat qil; yuqori yuklama uchun tile provayderini
sozlanadigan qil. - Xarita mobil va desktop ekranda moslashuvchan
ishlasin.

**Xarita zoom darajasi va tile/API xatolarini tuzatish (muhim):**
- Yaqinlashtirish vaqtida paydo bo'layotgan `Map data not yet available` xabarining qayerdan kelayotganini aniqlab, sababini bartaraf et. Bazaviy xarita tile serveri va kabel overlay/API ma'lumotlarini alohida tekshir.
- Tile provider URL, attribution, `maxZoom` va `maxNativeZoom` qiymatlarini provider hujjatlariga muvofiq sozla. Mavjud bo'lmagan zoom darajalariga tile so'rovi yuborma; provider qo'llasa `maxNativeZoom` orqali yuqori zoom'da tile masshtablanishini yoq.
- 404, 429/rate limit, CORS, HTTPS/mixed-content, noto'g'ri URL, tarmoq uzilishi va GIS API xatolarini browser Network/console orqali diagnostika qil. Tile provayderi sozlamalari konfiguratsiya orqali almashtiriladigan bo'lsin; OpenStreetMap tile siyosatiga rioya qil.
- Agar kabel overlay ma'lumotlari zoom yoki viewport bo'yicha yuklansa, `moveend`/`zoomend` hodisalarida bounding box asosida so'rov yubor; debounce/cancel ishlat va eskirgan javoblar yangi viewport natijasini bosib ketmasin. Overlay API xatosi bazaviy xaritani yashirmasin.
- Bazaviy tile xatosi, kabel geometriyasi topilmagani, API xatosi va internet aloqasi yo'qligi uchun alohida holat/xabar ko'rsat. `Map data not yet available` umumiy xabari haqiqiy sababni yashirmasin. Oldin yuklangan geometriya imkon qadar ko'rinishda qolsin.
- Test: viloyat, tuman, obyekt va provider qo'llaydigan eng yuqori zoom darajalarida tekshir. Yuqori zoom'da tile/API xatolari yo'qligi va kabel polylinelari yo'qolmasligi tasdiqlansin.

Geo ma'lumotlar uchun boshlanishida JSON/GeoJSON saqlash mumkin, ammo
ma'lumotlar bazasidagi yechimni toza abstraksiya orqali tashkil et.
MySQL versiyasi va mavjud GIS imkoniyatlarini tekshir; geometriya
ustunlari qo'llansa, migration va query'lar shu versiyaga mos bo'lsin.

### O'g'irlangan qismlarni xaritada ko'rsatish

Xaritada o'g'irlangan deb hujjat asosida qayd etilgan kabel qismlari alohida legend/status bilan ajratilsin. Gumon qilinayotgan holatlar va aniqlashtirilayotgan kamomadlar hujjat bilan tasdiqlangan o'g'irlikdan vizual jihatdan farqlansin. Xarita filtrlari orqali ushbu holatlarni alohida ko'rish va yon paneldan hodisa tafsilotlari hamda biriktirilgan hujjatlarni ochish mumkin bo'lsin. Xarita geometriyasi faqat dalil yoki tekshirilgan ma'lumot asosida kiritilsin; koordinatalarni uydirma tarzda yaratma.

### 4.4. Inventarizatsiya va texnik ko'rik

-   Inventarizatsiya topshirig'i yaratish.
-   MGQB va uchastka bo'yicha tekshiruv tayinlash.
-   Tekshiruv natijasi, sana, komissiya a'zolari va izohlar.
-   Foto/video ilovalar.
-   Hisobdagi uzunlik va joyida aniqlangan uzunlikni alohida saqlash.
-   Farq mavjud bo'lsa, sabab va tasdiqlovchi hujjat talab qilish.
-   "Aloqa tizimida ishlatilmaydi" degan status dalil va mas'ul
    tasdig'isiz avtomatik belgilanmasin.
-   Tekshiruv natijasi keyingi bosqichga o'tishi uchun tegishli rol
    tasdig'i talab qilinsin.

### 4.5. Demontajni rejalashtirish va kuzatish

-   Demontaj topshirig'i, ish reja raqami, buyruq raqami/sanasi.
-   Ish bajaruvchi brigada, ish rahbari, mas'ul MGQB va tegishli
    xavfsizlik/ekspluatatsiya kelishuvlari.
-   Rejalashtirilgan va amalda bajarilgan sanalar.
-   Rejalashtirilgan uzunlik va amalda chiqarilgan uzunlik.
-   Demontaj statusi va bosqichlar tarixi.
-   Murakkab joylar uchun alohida belgi: bino/uy yaqinida yoki ostida,
    yo'l ostida, chuqur, boshqa kommunikatsiya kesishmasi, gaz quvuriga
    yaqin, noma'lum joylashuv.
-   Murakkab/xavfli uchastkalar tegishli mutaxassislar ko'rigi va rasmiy
    kelishuvsiz "ishga ruxsat berildi" holatiga o'tmasin.
-   Ishni to'xtatish sababi, hodisa yoki nomuvofiqlik qaydi.
-   Ish tugagach, demontaj dalolatnomasi va tegishli ilovalar
    biriktirilsin.
-   O'g'irlangan deb qayd qilingan kabel qismlari demontaj jarayonidan alohida hisobga olinsin. Ularning uzunligi demontaj qilingan uzunlikka, metall miqdori esa omborga qabul qilingan miqdorga avtomatik qo'shilmasin.

**Xavfsizlik chegarasi:** dastur xavfsizlik ruxsatini o'zi bermaydi va
qazish usulini avtomatik belgilamaydi. U faqat vakolatli shaxslar
tomonidan kiritilgan ko'rik, kelishuv va ruxsatlarni qayd etadi.
Magistral gaz quvuri yaqinidagi ishlar amaldagi xavfsizlik talablari va
ekspluatatsiya qiluvchi tashkilot tartiblariga muvofiq bajarilishi
kerak.

**Demontaj xarajatlari va tannarx hisobi (alohida modul):**
- Har bir demontaj topshirig'i, bajarilgan ish bosqichi va zarur bo'lsa aniq kabel uchastkasiga xarajat satrlarini kiritish imkoniyati bo'lsin.
- Har bir xarajat satrida quyidagi maydonlar bo'lsin: xarajat turi/kategoriyasi, xarajat tavsifi, o'lchov birligi, birlik narxi, miqdori, valyuta (boshlang'ich sozlama UZS), jami summa, sana, tegishli tashkilot/MGQB, demontaj topshirig'i, kabel liniyasi/uchastkasi, mas'ul shaxs va izoh. Jami summa serverda `miqdor × birlik narxi` formulasi bilan hisoblanib, frontend yuborgan summaga ishonilmasin.
- Xarajat turlari oldindan sozlanadigan ma'lumotnoma bo'lsin; foydalanuvchi vakolatiga qarab yangi tur qo'sha olsin. Boshlang'ich kategoriyalar: ish haqi/mehnat xarajatlari, avtotransport xizmati, yoqilg'i-moylash materiallari, maxsus texnika va mexanizmlar, asbob-uskunalar, ehtiyot qismlar, materiallar va sarflov materiallari, xizmat safari/transport-logistika, boshqa xarajatlar. Ro'yxat kodga qattiq bog'lanmasin.
- O'lchov birliklari ham sozlanadigan bo'lsin: soat, ish kuni, kishi-kun, km, litr, dona, komplekt, kg, tonna, m, m², xizmat va boshqa. Birlik tanlovi xarajat turiga mos bo'lishi uchun boshqaruv va validatsiya qoidalari bo'lsin.
- Ish haqi masalan kishi-soat × stavka yoki kishi-kun × stavka; avtotransport km × tarif yoki mashina-soat × tarif; yoqilg'i litr × narx shaklida alohida satrlar bilan kiritilsin. Bir nechta xarajat turini bitta umumiy summa sifatida yozishga majbur qilma.
- Xarajatlar tasdiqlovchi hujjatlar bilan bog'lansin: tabel/naryad, yo'l varaqasi, yoqilg'i cheki yoki hisob-faktura, xizmat ko'rsatish dalolatnomasi, shartnoma, to'lov hujjati va boshqa ilovalar. Hujjat turi, raqami, sanasi va fayli saqlansin.
- Xarajatlar bo'yicha draft, tekshiruvda, tasdiqlangan va bekor qilingan holatlari, tasdiqlovchi foydalanuvchi, sana-vaqt va bekor qilish sababi audit bilan yuritilsin. Tasdiqlangan xarajatni tarixsiz o'zgartirish/o'chirish taqiqlansin; tuzatish alohida correction yozuvi bilan amalga oshirilsin.
- Bir demontaj topshirig'ida bir nechta uchastka bo'lsa, umumiy xarajatlarni uchastkalarga taqsimlash usuli tanlansin: bevosita uchastkaga biriktirish, fizik demontaj qilingan kabel-metrga mutanosib taqsimlash yoki qo'lda tasdiqlangan ulush. Har bir xarajat faqat bir marta hisobga olinsin; taqsimlanmagan xarajatlar alohida ko'rsatilsin.
- **1 metr kabel demontaj tannarxi** alohida hisoblanishi shart: tasdiqlangan demontaj xarajatlari jami / amalda demontaj qilingan fizik kabel uzunligi (kabel-metr). Parallel kabellar bo'lsa, maxraj trassa uzunligi emas, fizik kabel uzunligi bo'lsin. Nol yoki noma'lum demontaj uzunligida bir metr tannarxini 0 deb chiqarmasdan, `hisoblab bo'lmaydi` deb ko'rsat.
- Hisobotda xarajat turi kesimida alohida summa, barcha xarajatlar jami, amalda demontaj qilingan fizik uzunlik, 1 kabel-metrga to'g'ri keladigan xarajat va zarur bo'lsa 1 trassa-metrga to'g'ri keladigan xarajat alohida ko'rsatilsin. Masalan: 1 metr fizik kabel demontaji uchun ish haqi, avtotransport, yoqilg'i va boshqa xarajatlar alohida satr/ustunlarda aks etsin.
- Hisobotlarni demontaj topshirig'i, kabel turi/markasi, uchastka, MGQB, sana oralig'i, xarajat kategoriyasi va mas'ul tashkilot bo'yicha filtrlash; Excel/PDF shaklida eksport qilish imkoniyati bo'lsin.
- Xarajatlar kabelning metall tarkibi qiymatlaridan alohida saqlansin. Xarajatlarni metall qiymati yoki omborga topshirilgan material qiymati bilan aralashtirma. Moliyaviy hisobotlarda faqat tegishli ruxsatga ega foydalanuvchilar narx va summalarni ko'rsin.

### 4.6. Materiallar va ombor nazorati

Demontajdan olingan kabel/materiallarning harakati alohida modulda
yuritilsin: - Material turi: kabel butunligi, kabel bo'lagi, alyuminiy,
qo'rg'oshin, mis, boshqa metall chiqindi va boshqa materiallar. - Miqdor,
o'lchov birligi (m, kg, dona), tortish/o'lchash sanasi. - Qaysi liniya,
uchastka va demontaj topshirig'idan olinganligi. - Topshiruvchi va qabul
qiluvchi shaxs. - Ombor kirim hujjati raqami va sanasi. - Saqlash joyi. -
Keyingi topshirish/realizatsiya/utilizatsiya hujjati. - Foto va
tarozi/o'lchov dalillari. - Hisoblangan, demontaj qilingan va omborga
qabul qilingan miqdorlar orasidagi farq. - Farq bo'lsa, sabab,
tushuntirish va tasdiqlash jarayoni. - Miqdorlarni avtomatik
"tenglashtirib" yuborma; nomuvofiqlikni ko'rsat va tasdiqlangan tuzatish
izini saqla.

**Metall va boshqa material tarkibini hisoblash (dinamik):**
- Har bir kabel turi/markasi yoki zarur bo'lsa individual uchastka/parallel kabel uchun 1 metr kabel tarkibidagi materiallar alohida satrlarda kiritilsin. Boshlang'ich ro'yxatda alyuminiy, qo'rg'oshin va mis bo'lsin, ammo tizim faqat shu uch tur bilan cheklanmasin.
- Admin material/metall turlari ma'lumotnomasiga yangi turlarni qo'sha olsin (nomi, kodi, kategoriyasi, standart o'lchov birligi, faol/faol emas holati). Masalan, boshqa rangli metall yoki kabeldan ajratib olinadigan boshqa material turlari qo'shilishi mumkin. Yangi tur qo'shish uchun kodni o'zgartirish talab qilinmasin.
- Kabel tarkibi `material_type_id`, 1 metrga miqdor, o'lchov birligi (masalan kg/m), manba hujjati, izoh, amal qilish sanasi va tasdiqlash holati bilan normalizatsiyalangan jadvalda saqlansin. Bitta kabelda bir nechta material tarkibi bo'lishi mumkin.
- Liniya/uchastkaning hisob-kitob uzunligi metrga o'tkazilib, har bir material bo'yicha nazariy massa/miqdor `fizik_kabel_uzunligi_m × birlik_miqdor_per_meter` formulasi bilan hisoblab ko'rsatilsin. Agar material o'lchov birligi kg/m bo'lsa, natija kg'da chiqsin. Boshqa birliklar uchun mos natija birligi ishlatilsin.
- Har bir dinamik material turi bo'yicha nazariy miqdor, dalolatnoma bo'yicha amalda olingan miqdor va omborga haqiqatan qabul qilingan miqdor alohida ko'rsatilsin; ular bir-birining ustiga yozilmasin. Farq miqdor va foizda hisoblansin.
- `NULL`/bo'sh qiymat "ma'lumot noma'lum" degani, `0` esa "tekshirilgan va tarkib mavjud emas" degani bo'lsin. Noma'lum ko'rsatkichni 0 deb avtomatik to'ldirma va noma'lum qiymatlarda nazariy miqdorni ishonchli hisoblangan sifatida ko'rsatma.
- Tarkib qiymatining manbasi (kabel pasporti, marka bo'yicha normativ ma'lumot yoki tasdiqlovchi hujjat), kiritgan shaxs va kiritilgan sana qayd etilsin. Oldingi tarkib qiymatlari o'zgarganda tarix saqlansin.

**Vazifalarni ajratish:** demontajni bajargan shaxs materialni omborga
qabul qiluvchi yagona shaxs bo'la olmasin. Rol va vakolatlar orqali
topshiruvchi/qabul qiluvchi ajratilsin.

### 4.7. Hujjatlar va dalolatnomalar

-   O'ztransgaz AJ buyrug'i.
-   Urganchtransgaz MCHJ ichki buyrug'i.
-   Komissiya tarkibi va bayonnomasi.
-   Texnik ko'rik/xulosa.
-   Ishga ruxsat va kelishuv hujjatlari.
-   Demontaj dalolatnomasi.
-   Ombor kirim hujjati.
-   Hisobdan chiqarish hujjatlari.
-   Murakkab uchastkani joyida qoldirish bo'yicha qaror va asos.
-   O'g'irlangan deb qayd qilingan kabel qismlariga oid mavjud hujjatlar: hodisa/dalolatnoma, inventarizatsiya yoki solishtirma hujjatlar, vakolatli organlarga yuborilgan murojaat va javoblar, tegishli qarorlar va rasmiy xatlar, foto hamda boshqa tasdiqlovchi materiallar. Har bir fayl tegishli kabel liniyasi, uchastka va hodisaga bog'lansin.
-   Foto/video ilovalar.

Fayllar xavfsiz saqlansin, fayl turi/hajmi tekshirilsin, faqat vakolatli
foydalanuvchilar ko'rsin. PDF/Excel eksporti uchun backend servislaridan
foydalan. Hujjat shablonlarini keyinchalik tahrirlash mumkin bo'ladigan
qilib tuz.

### 4.8. Hisobotlar

-   MGQB kesimida kabel uzunligi va holati.
-   Kabel liniyalari reyestri.
-   Xatlov natijalari va farqlar.
-   Demontaj reja/fakt.
-   Materiallar: demontaj qilingan va omborga qabul qilingan.
-   Hujjatlari to'liq bo'lmagan uchastkalar.
-   Xavfli/murakkab uchastkalar.
-   Joyida qoldirilgan kabel va qaror asoslari.
-   O'g'irlangan deb alohida qayd etilgan kabel qismlari reyestri: MGQB, asosiy liniya, hodisa sanasi, uzunlik, xaritadagi joylashuv, tekshiruv holati va hujjatlar to'liqligi kesimida.
-   O'g'irlangan qismlarning hisobiy metall miqdori alohida hisobotda ko'rsatilsin; ular demontaj va ombor kirimi statistikalariga qo'shib yuborilmasin.
-   Sana oralig'i, MGQB, status va boshqa filtrlar.
-   Excel/CSV eksporti; eksportga faqat foydalanuvchi vakolati
    doirasidagi ma'lumotlar kirsin.

## 5. Rollar va ruxsatlar (RBAC)

Laravel Policies/Gates yoki loyiha uchun mos RBAC paketi orqali server
tomonida ruxsatlarni tekshir. Faqat frontend'da tugmani yashirish
xavfsizlik uchun yetarli emas.

Tavsiya etilgan rollar: 1. **Super Admin** --- tizim konfiguratsiyasi,
foydalanuvchilar va barcha tashkilotlar. 2. **Markaziy apparat /
rahbariyat** --- barcha MGQBlar bo'yicha ko'rish, tasdiqlash va
hisobotlar. 3. **AT xizmati** --- kabel/aloqa ma'lumotlari, xarita
geometriyasi, texnik reyestr va tekshiruv natijalari; o'z vakolati bilan
cheklangan. 4. **MGQB mas'uli** --- o'z tashkiloti uchastkalari va ish
ma'lumotlarini yuritish. 5. **Texnik komissiya** --- ko'rik, xulosa,
foto va dalolatnomalarni kiritish/tasdiqlash. 6. **Ekspluatatsiya/sanoat
xavfsizligi** --- tegishli kelishuvlar va xavfsizlik tekshiruvlarini
qayd etish. 7. **Ombor moddiy javobgar shaxsi** --- materiallarni qabul
qilish/kirim qilish; demontaj ma'lumotlarini o'zboshimchalik bilan
o'zgartira olmasin. 8. **Buxgalteriya** --- balans qiymati,
amortizatsiya va hisobdan chiqarish hujjatlari. 9. **Auditor / faqat
o'qish** --- audit va hisobotlarni ko'rish, yozuvlarni o'zgartirmaslik.

Tashkilotlar bo'yicha ma'lumot ajratilishi serverda qat'iy tekshirilsin.
Oddiy foydalanuvchi boshqa MGQB ma'lumotlarini URL yoki API parametrini
o'zgartirish orqali ko'ra olmasin. Kritik tasdiqlar uchun foydalanuvchi,
sana-vaqt va qaror sababi qayd etilsin.

## 6. Audit va kamomadni aniqlash

Har qanday muhim o'zgarish audit jurnaliga yozilsin: - kim; - qachon; -
qaysi obyekt; - eski qiymat/yangi qiymat; - amal turi; - izoh yoki
sabab; - IP/session ma'lumotlari --- qonuniy va xavfsizlik siyosatiga
muvofiq.

Audit log oddiy foydalanuvchi tomonidan o'zgartirilmasin yoki o'chirib
yuborilmasin.

Avtomatik ogohlantirishlar: - hisobdagi va chiqarilgan uzunlik farqi; -
chiqarilgan va omborga qabul qilingan miqdor farqi; - majburiy hujjat
yetishmasligi; - tasdiqsiz status o'zgartirishga urinish; - bir
foydalanuvchining o'zaro ajratilishi kerak bo'lgan amallarni bajarishga
urinishi; - bir uchastkaga takroriy demontaj topshirig'i; - geometriya
yoki uzunlikdagi shubhali o'zgarish; o'g'irlangan hodisasi yozuvida kerakli tasdiqlovchi hujjatlar yetishmasligi; o'g'irlangan, demontaj qilingan va omborga qabul qilingan miqdorlar/statuslar noto'g'ri aralashtirilishi.

Tizim "o'g'irlik sodir bo'ldi" deb avtomatik ayblov chiqarmasin; faqat
**nomuvofiqlik yoki tekshiruv talab qiladigan holat** sifatida qayd
etsin.

## 7. Zamonaviy UI/UX talablari

React + Mantine asosida professional enterprise UI yaratilishi kerak: -
Soddalashtirilgan, toza va zamonaviy interfeys. - Responsive layout:
desktop, tablet va mobil. - Chap sidebar navigatsiya, yuqori panel,
breadcrumb va profil menyusi. - Dashboard KPI kartalari va tushunarli
grafiklar. - Katta reyestr jadvallari uchun server-side pagination,
sorting, filtering, column visibility va qidiruv. - Xarita va jadvalni
yonma-yon ko'rsatish yoki "Xarita/Jadval" rejimlari. - Xarita obyektini
tanlaganda reyestrdagi tegishli qator ham tanlansin va aksincha. -
Statuslar uchun izchil ranglar va matnli label; rangning o'zi yagona
ma'no tashuvchisi bo'lmasin. - Formlarda aniq validation, foydali xato
xabarlari, loading/empty/error states. - Saqlashdan oldin tasdiqlash
dialoglari, ayniqsa kritik amallar uchun. - Toast notifications,
skeleton loading va foydalanuvchi uchun tushunarli empty state. -
Accessibility: klaviatura bilan boshqarish, kontrast, label va fokus
holatlari. - Uzbek Latin asosiy til; arxitekturani keyinchalik rus
tiliga tarjima qilishga tayyor qil. - Mantine komponentlarini yagona
design system orqali ishlat: ranglar, spacing, radius, typography va
button variantlari. - Tasodifiy ranglar, ortiqcha gradientlar va haddan
tashqari bezaklardan qoch; professional korporativ ko'rinish yarat.

Asosiy menyu: 1. Dashboard 2. Kabel liniyalari reyestri 3. Interaktiv
xarita 4. Inventarizatsiya 5. Demontaj topshiriqlari 6. Materiallar va
ombor 7. Hujjatlar 8. Hisobotlar 9. Foydalanuvchilar va rollar 10. Audit
jurnali 11. Sozlamalar

## 8. Ma'lumotlar bazasi va biznes qoidalari

Toza normalizatsiyalangan schema ishlab chiq. Boshlang'ich entity'lar:
- organizations, users, roles, permissions;
- cable_types (kabel markasi/turi va tavsifi);
- material_types (metall va boshqa ajratib olinadigan material turlari ma'lumotnomasi);
- cable_material_compositions (kabel turi/markasi, cable_segment yoki parallel cable instance, material_type_id, 1 metrga miqdor, o'lchov birligi, manba_hujjati va kiritish/tasdiqlash metama'lumotlari);
- cable_lines, cable_segments (route_length_m, parallel_cable_count, physical_cable_length_m yoki hisoblanadigan qiymat);
- parallel_cable_instances (parallel kabellar markasi, material tarkibi, texnik holati yoki demontaj statusi farq qilganda har bir kabelni alohida yuritish uchun);
- cable_incidents (o'g'irlangan deb tasdiqlangan qismlar, gumon holatlari va aniqlashtirilayotgan kamomad uchun tur/status, sana, uzunlik, geometriya, asosiy liniya/uchastka va mas'ul foydalanuvchi);
- gas_pipeline_assets, inspections, dismantling_orders, dismantling_events;
- measurement_units (o'lchov birliklari ma'lumotnomasi);
- dismantling_expense_categories (ish haqi, avtotransport va boshqalar uchun sozlanadigan xarajat turlari);
- dismantling_expenses (xarajat turi, o'lchov birligi, birlik narxi, miqdor, summa, valyuta, sana, tasdiq holati, hujjatlar va bog'lanishlar);
- dismantling_expense_allocations (umumiy xarajatlarni uchastka yoki kabel-metrga taqsimlash, taqsimot usuli va takroriy hisobni oldini olish);
- material_receipts, material_items, warehouse_transactions;
- documents/attachments (faylni kabel liniyasi, uchastka, hodisa, demontaj topshirig'i yoki xarajat satriga bog'lash uchun aniq FK/polymorphic yechim);
- approvals, audit_logs, notifications.

Kerakli foreign key, unique index, query index va soft delete siyosatini
asoslab tanla. Moliyaviy yoki tasdiqlangan yozuvlarni shunchaki o'chirib
yuborish o'rniga audit izi bilan bekor qilish/tuzatish oqimini yarat.
Uzunliklar uchun bir xil o'lchov qoidasi ishlat: bazada aniq standart
birlik tanla, UI'da km/m ko'rsatishni to'g'ri konvertatsiya qil.
Floating-point xatolaridan qochish uchun uzunlik, pul qiymatlari va kg/m
ko'rsatkichlariga mos `DECIMAL` turlaridan foydalan. Metall miqdori uchun
kamida 4 ta kasr xonasini saqlash imkoniyatini ko'zda tut; haqiqiy precision
va scale biznes ma'lumotlari bilan tekshirilsin. Nazariy massa, amaldagi
massa va ombor massasi bo'yicha hisob-kitoblar server tomonida ham
tekshirilsin. Kabel uzunligi va tarkib qiymati o'zgarsa, oldingi hisob-kitob
natijalarini audit tarixida saqla yoki hisob-kitob versiyasi bilan bog'la.

Parallel kabellar uchun route length va physical cable length alohida saqlansin yoki deterministik hisoblanadigan maydon bo'lsin; `physical_cable_length_m = route_length_m × parallel_cable_count` qoidasi bir joyda (backend domain service) markazlashtirilsin. Turli individual kabellar bo'lsa, har bir instance uzunligi alohida jamlansin. Xarita geometriyasi route length bilan, metall miqdori va demontaj tannarxi esa fizik kabel uzunligi bilan ishlasin.

Xarajatlar uchun pul qiymatlari `DECIMAL` bilan saqlansin; miqdor, birlik narxi va summa precision/scale'i tanlansin. `line_total = quantity × unit_price` serverda hisoblanadi. Tasdiqlangan xarajatlar yig'indisi / amalda demontaj qilingan fizik kabel-metr = bir kabel-metr demontaj tannarxi. Xarajat taqsimoti umumiy xarajat summasining 100 foizini qoplashi, yaxlitlash farqlari nazorat qilinishi va bir xarajatning turli hisobotlarda ikki marta qo'shilmasligi shart.

## 9. API va xavfsizlik

-   Barcha kirish ma'lumotlari serverda validate qilinsin.
-   Authentication uchun loyihaning mavjud yechimini tekshir; mavjud
    bo'lmasa, React SPA uchun Laravel Sanctum kabi mos usulni tanla.
-   CSRF/CORS/cookie sozlamalarini deployment modeliga mosla.
-   SQL injection, XSS, IDOR va fayl upload xavflaridan himoyalan.
-   Rate limiting va login urinishlari nazorati.
-   Parollar faqat xavfsiz hash ko'rinishida saqlansin.
-   Muhim o'zgarishlar audit qilinsin.
-   Maxfiy kalitlar va DB parollarini kodga yozma.
-   Production'da HTTPS reverse proxy ortida ishlashga tayyorla.
-   Hujjatlar URL orqali ruxsatsiz ochilmasin.
-   Katta fayllar uchun hajm va format cheklovlari bo'lsin.

## 10. Seed va demo ma'lumotlar

Development uchun aniq `Demo` yoki `TEST` deb belgilangan seed
ma'lumotlar yarat: - bir nechta MGQB; - kabel liniyalari va
segmentlar; - xaritada haqiqiy emas, demo ekanligi ko'rsatilgan
namunaviy geometriyalar; - inventarizatsiya; - demontaj topshiriqlari; -
ombor kirimlari; - turli ruxsat darajasidagi test foydalanuvchilar.

Demo koordinatalarni haqiqiy kabel trassasi sifatida taqdim etma. Real
ma'lumotlar import qilinganda koordinatalar tekshirilishi va manbasi
qayd etilishi kerak.

## 11. Testlar va qabul mezonlari

Quyidagilarni tekshiradigan testlar yoz:
- autentifikatsiya va role/organization ruxsatlari;
- kabel liniyasi va segment CRUD, GeoJSON/geometriya validatsiyasi, reyestr filtrlari va pagination;
- o'g'irlangan kabel qismini asosiy liniyaga bog'lab alohida qayd etish, geometriya/uzunligi va hujjatlarini saqlash;
- o'g'irlangan qismni demontaj/ombor miqdorlariga qo'shmaslik va statistikada ikki marta sanamaslik;
- inventarizatsiya, demontaj statuslari va tasdiqlash oqimi;
- parallel kabellar soni bo'yicha fizik uzunlikni hisoblash (1 000 m trassa × 2 parallel kabel = 2 000 kabel-metr), parallel kabellardan faqat bittasi demontaj qilinganda qolgan kabelni saqlab qolish;
- dinamik material/metall turini qo'shish, tahrirlash/faolsizlantirish va turli kabel tarkiblarini saqlash; faqat alyuminiy/mis/qo'rg'oshin bilan cheklanmaslik;
- fizik kabel uzunligidan barcha material turlari bo'yicha nazariy miqdorlarni hisoblash, noma'lum (`NULL`) qiymatni nol deb hisoblamaslik, hisobiy/amaldagi/ombor miqdorlarini farqlash;
- demontaj xarajatlari satrlarini yaratish, `miqdor × birlik narxi` summasini serverda hisoblash, kategoriya va birliklarni dinamik boshqarish;
- umumiy xarajatlarni uchastkalarga taqsimlash, taqsimotning 100 foizga tengligini tekshirish va bir xarajatni ikki marta sanamaslik;
- 1 fizik kabel-metr demontaj tannarxini hisoblash; nol yoki noma'lum uzunlikda noto'g'ri nol qiymat qaytarmaslik;
- xarajat hujjatlari, tasdiqlash va tasdiqlangan xarajatlarning audit tarixini tekshirish;
- xarita tile provider sozlamalari, barcha qo'llab-quvvatlanadigan zoom darajalari, yuqori zoom'da tile/API xatolari va `Map data not yet available` muammosi bartaraf etilganini tekshirish;
- omborga kirim va miqdor farqlarini aniqlash, audit log, faylga ruxsatsiz kirishni taqiqlash, hisobot eksporti, mobil layout va xarita/jadval o'zaro bog'lanishi.

Qabul mezonlari:
1. Docker orqali loyiha README bo'yicha ishga tushadi.
2. React UI Nginx orqali ochiladi, `/api` Laravel'ga boradi.
3. Login va rollar ishlaydi.
4. Kabel liniyasini reyestrga qo'shish, tahrirlash, filtrlash va ko'rish mumkin.
5. Xaritada liniyani chizish/tahrirlash va bazaga saqlash ishlaydi.
6. Xaritadagi obyekt reyestrdagi obyekt bilan bir xil yozuvga bog'langan.
7. Inventarizatsiya, demontaj, demontaj xarajatlari va ombor jarayonlari o'zaro bog'langan.
8. Miqdorlar farqi yashirilmaydi, auditga tushadi.
9. Ruxsatsiz foydalanuvchi boshqa tashkilot ma'lumotlariga kira olmaydi.
10. Kabel tarkibi dinamik material turlari bo'yicha yuritiladi; alyuminiy, qo'rg'oshin va mis boshlang'ich turlar sifatida bor, yangi turlar admin tomonidan kodni o'zgartirmasdan qo'shiladi.
11. Parallel kabellar uchun 1 km trassada 2 ta kabel bo'lsa, 1 km route length va 2 km physical cable length alohida va to'g'ri ko'rsatiladi; qisman demontajda faqat demontaj qilingan kabel nusxasi/uzunligi hisobga olinadi.
12. Demontaj xarajatlari xarajat turi, o'lchov birligi, birlik narxi, miqdori va jami summasi bo'yicha alohida kiritiladi; ish haqi, avtotransport, yoqilg'i va boshqa xarajatlar ajratiladi va hujjatlashtiriladi.
13. 1 fizik kabel-metr demontaj tannarxi tasdiqlangan xarajatlar va amalda demontaj qilingan fizik kabel uzunligi asosida hisoblanadi.
14. Xarita tanlangan tile provayderi qo'llaydigan zoom darajalarida ishlaydi; yuqori zoom'dagi `Map data not yet available` muammosi sababini bartaraf etish test bilan tasdiqlanadi.
15. Noma'lum material tarkibi qiymatlari nol sifatida qabul qilinmaydi.
16. O'g'irlangan kabel qismi alohida reyestr yozuvi va xarita geometriyasiga ega bo'ladi; mavjud tasdiqlovchi hujjatlar shu yozuvga ilova qilinadi.
17. Hujjat bilan tasdiqlanmagan kamomad avtomatik o'g'irlik deb belgilanmaydi; o'g'irlangan qism demontaj/ombor miqdorlariga kiritilmaydi va umumiy hisobotlarda ikki marta sanalmaydi.
18. Muhim biznes jarayonlari testlar bilan qoplangan.

## 12. Ishni bajarish tartibi

Quyidagi tartibda ishlagin: 1. Repozitoriy, mavjud kod va Docker
sozlamalarini tahlil qil. 2. Qisqa implementation plan va taxminlarni
yoz. 3. Database schema va migratsiyalarni yarat. 4. Laravel modellar,
servislar, policies, API endpointlar va testlarni amalga oshir. 5.
React + Mantine layout, auth, dashboard va reyestr sahifalarini yarat.
6. Leaflet xarita va GeoJSON chizish/tahrirlash funksiyalarini, tile provider va keng zoom diapazonidagi ishlashini integratsiya qil. 7. Inventarizatsiya, demontaj, demontaj xarajatlari/tannarx hisoboti, parallel kabel hisoblari, ombor, hujjatlar va audit oqimini ulab chiq. 8. Docker/Nginx konfiguratsiyasini tekshir. 9.
Testlar, lint/build va migratsiyalarni bajar; aniqlangan xatolarni
tuzat. 10. README, `.env.example`, demo seed va ishga tushirish
yo'riqnomasini yangila. 11. Yakunda yaratilgan funksiyalar, bajarilgan
testlar, ishga tushirish buyruqlari va hali bajarilmagan ishlarni qisqa
hisobot qil.

Har bir bosqichda avval mavjud fayllarni tekshir. Fayllarni keraksiz
to'liq qayta yozma. TODO yoki soxta ishlaydigan tugmalar qoldirma. Agar
funksiyani to'liq amalga oshira olmasang, cheklovni ochiq yoz va ishga
tushadigan eng kichik to'liq yechimni yarat.

**Yakuniy maqsad:** Urganchtransgaz MCHJ uchun zamonaviy, xavfsiz, audit
qilinadigan, xaritada online kabel trassalarini ko'rsatadigan va
reyestr--inventarizatsiya--demontaj--ombor jarayonlarini birlashtirgan
ishlab turgan web-platforma.
