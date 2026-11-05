# Claude Code Prompt v4 --- Urganchtransgaz kabel liniyalari reyestri, GIS xarita, demontaj smetasi va tarixiy hisobi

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
uzunlik. - Demontaj qilingan uzunlik. - Oldin demontaj qilingan tarixiy uzunlik. - Joriy demontaj uchun mavjud qoldiq fizik kabel uzunligi. - Tasdiqlangan o'g'irlangan/yo'qolgan qismlar. - Faol smetalar soni va tasdiqlangan smetalar bo'yicha taxminiy xarajatlar (ruxsatga qarab). - Omborga topshirilgan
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


**Demontaj boshlanishidan oldingi smeta va omborga topshirish prognozi (rahbariyat uchun alohida modul/hisobot):**
- Demontaj ishlari boshlanmasidan oldin reestrga kiritilgan mavjud kabel liniyalari va uchastkalari asosida taxminiy hisob-kitob shakllantirish mumkin bo'lsin. Foydalanuvchi bitta liniya, bir nechta liniya, alohida uchastka, MGQB yoki barcha tashkilotlar bo'yicha tanlov qila olsin. Hisob faqat tanlangan obyektlarning **joriy demontaj qilish mumkin bo'lgan qoldiq fizik kabel uzunligi** asosida tuzilsin; avval demontaj qilingan yoki hujjat bilan tasdiqlangan o'g'irlangan/yo'qolgan qismlar qayta smetaga kiritilmasin.
- Smeta kamida ikki mustaqil bo'limdan iborat bo'lsin va ularni bitta tushunarsiz summaga birlashtirma:
  1. **Demontaj ishlari xarajatlari smetasi** — ish haqi, avtotransport, yoqilg'i-moylash materiallari, maxsus texnika, asbob-uskunalar, materiallar, logistika va boshqa xarajatlar.
  2. **Demontaj natijasida olinishi kutilayotgan materiallar va omborga topshirish prognozi** — kabelning butun holatda olinadigan uzunligi, kabel tarkibidagi alyuminiy, qo'rg'oshin, mis va admin qo'shgan boshqa materiallarning nazariy miqdori, shuningdek ularning omborga topshirilishi kutilayotgan miqdori.
- Xarajatlar smetasida har bir satr uchun xarajat turi, tavsifi, o'lchov birligi, birlik narxi, miqdori, summasi, hisoblash usuli/asosi, narx manbasi, amal qilish sanasi, izoh va mas'ul tashkilot saqlansin. Masalan, ish haqi kishi-kun × tarif, avtotransport mashina-soat yoki km × tarif, yoqilg'i litr × narx bo'yicha alohida satrlar bilan hisoblanadi. Xarajat kategoriyalari va o'lchov birliklari sozlanadigan ma'lumotnomalardan olinsin.
- Smetadagi miqdorlar foydalanuvchi tomonidan qo'lda kiritilishi yoki tasdiqlangan normativ/ish hajmi asosida hisoblanishi mumkin. Har bir hisoblangan miqdor yonida formula va manba ko'rsatilsin. Tizim asossiz normativ, tarif yoki narxni o'zi o'ylab topmasin. Narx kiritilmagan satr `narx kiritilmagan` deb belgilansin; uni 0 so'm deb talqin qilma.
- **1 fizik kabel-metr uchun taxminiy demontaj xarajati** har bir xarajat kategoriyasi bo'yicha va jami alohida ko'rsatilsin. Umumiy taxminiy smeta / tanlangan qoldiq fizik kabel-metr formulasi ishlatilsin. Parallel kabellarda trassa-metrni fizik kabel-metr bilan almashtirib yuborma. Bir nechta kabel instansiyasi bo'lsa, har birining qoldiq uzunligi alohida hisobga olinsin.
- Omborga topshirish prognozida kabel tarkibidagi material miqdori tegishli kabel/parallel kabel tarkibi bo'yicha `qoldiq fizik kabel uzunligi × 1 metrga material miqdori` formulasi bilan hisoblab chiqilsin. Nazariy olinadigan miqdor, amalda demontajda ajratib olingan miqdor va ombor tomonidan haqiqatda qabul qilingan miqdor alohida ustunlarda yuritilsin. Ushbu uch ko'rsatkich bir-birining o'rnida ishlatilmasin.
- Ombor materiallari bo'yicha pul qiymati faqat buxgalteriya/ombor tomonidan tasdiqlangan yoki vakolatli foydalanuvchi kiritgan birlik bahosi mavjud bo'lsa hisoblab ko'rsatilsin. Bahoning manbasi, sanasi va valyutasi saqlansin. Narx bo'lmasa faqat miqdor prognozi ko'rsatilsin. Demontaj xarajati va omborga qabul qilingan material qiymati alohida hisobot bo'lsin; **sof iqtisodiy natija** faqat ikkala tomonning tasdiqlangan, taqqoslanadigan pul qiymatlari mavjud bo'lgandagina alohida ko'rsatilsin. Ombor qiymatini avtomatik ravishda demontaj xarajatidan chegirma qilma.
- Rahbariyatga taqdim etish uchun bitta smeta hisobotida quyidagilar bo'lsin: tanlangan MGQB/liniyalar/uchastkalar; trassa uzunligi; parallel kabellar soni; fizik kabel uzunligi; oldin demontaj qilingan miqdor; o'g'irlangan/yo'qolgan deb alohida qayd etilgan miqdor; demontaj qilinishi mumkin bo'lgan qoldiq miqdor; xarajat kategoriyalari bo'yicha smeta; umumiy xarajat; 1 fizik kabel-metr uchun taxminiy xarajat; materiallar bo'yicha kutilayotgan miqdor; omborga topshirish prognozi; foydalanilgan narx va tarkib ma'lumotlari manbasi; hisob-kitob sanasi va versiyasi.
- Smeta bir nechta muqobil variantda saqlansin: masalan, faqat tanlangan uchastka, butun liniya, tanlangan parallel kabel(lar) yoki bosqichma-bosqich demontaj. Variantlar bir-biridan mustaqil bo'lsin va rahbariyatga taqqoslash imkonini bersin.
- Smeta natijasini PDF va Excel shaklida, bosmaga tayyor rasmiy jadval ko'rinishida eksport qil. Hisobotda `SMETA / TAXMINIY HISOB-KITOB` belgisi aniq ko'rinsin; uni amalda bajarilgan xarajat yoki ombor kirimi sifatida ko'rsatma. Hisobotda hisob-kitobni tuzgan, tekshirgan va tasdiqlagan shaxslar hamda sanalar uchun maydonlar bo'lsin.
- Smeta tasdiqlanganda uning hisoblash paytidagi kabel uzunligi, parallel kabel nusxalari, material tarkibi, birlik narxlari va formulalari snapshot sifatida saqlansin. Keyinchalik reyestrdagi ma'lumot yoki tarif o'zgarsa ham oldin rahbariyatga taqdim etilgan smeta o'zgarib ketmasin. Yangi hisob kerak bo'lsa yangi versiya yaratiladi.
- Smeta va amaldagi natijalarni keyinchalik taqqoslash imkoniyati bo'lsin: rejalashtirilgan va fakt xarajatlar, rejalashtirilgan va amalda demontaj qilingan fizik uzunlik, kutilgan va haqiqatda omborga qabul qilingan materiallar, farq miqdori va farq sababi alohida ko'rsatilsin.
- Hisobotni shakllantirishda tanlangan obyektlarda uzunlik, parallel kabellar soni, material tarkibi yoki narxlar noma'lum bo'lsa, bu kamchiliklar hisobotning o'zida ogohlantirish sifatida ko'rsatilsin. Noma'lum qiymatni nolga aylantirib, smetani sun'iy ravishda to'liq yoki aniq ko'rsatma.

**Avval demontaj qilingan kabellarni tarixiy hisobga olish va qoldiq uzunlikni aniqlash:**
- Dastur ishga tushirilgunga qadar, ya'ni oldingi yillarda yoki buyruq asosida avval demontaj qilingan kabel liniyalari va ularning qismlarini ham reestrga kiritish imkoniyati bo'lsin. Bunday yozuvlar `tarixiy demontaj` (`historical/legacy`) turi bilan belgilanib, yangi platformada bajarilgan demontajdan farqlansin.
- Tarixiy demontaj yozuvida asosiy kabel liniyasi va uchastkasi, demontaj qilingan sana yoki sana noma'lumligi, boshlanish/tugash joyi, xaritadagi geometriya yoki qamrab olingan masofa, kabel turi/markasi, parallel kabel nusxasi, trassa-metr va fizik kabel-metr miqdori, tashkilot/MGQB, bajaruvchi yoki ma'lumot manbasi, dalolatnoma/buyruq raqami va sanasi, omborga topshirish hujjatlari, izoh va ilovalar saqlansin.
- Tarixiy demontaj bo'yicha dalolatnoma, buyruq, ombor kirim hujjati, hisobdan chiqarish hujjati, foto va boshqa tasdiqlovchi fayllar biriktirilsin. Hujjatlar mavjud bo'lmasa, yozuv `hujjatlari to'liq emas` yoki `tasdiqlanishi kutilmoqda` holatida qolsin. Hujjatsiz ma'lumotni tasdiqlangan tarixiy fakt sifatida ko'rsatma.
- Tarixiy demontajlarni jadval/Excel shabloni orqali ommaviy import qilish imkoniyati bo'lsin. Importdan oldin xatolar, takroriy yozuvlar, bir-birini qoplaydigan geometriya/uzunliklar va parallel kabel instansiyalariga mos kelmasliklar tekshirilsin. Import natijasi bo'yicha qabul qilingan, rad etilgan va tekshiruv talab qiladigan satrlar hisoboti berilsin.
- **Umumiy tarixiy uzunlik va bugungi qoldiq uzunlik alohida ko'rsatilsin.** Boshlang'ich/buxgalteriya yoki inventarizatsiya bilan tasdiqlangan kabel uzunligi tarixiy bazaviy miqdor sifatida saqlansin. Undan tasdiqlangan oldingi demontaj miqdori ayrilib, joriy mavjud kabel qoldig'i aniqlansin. O'g'irlangan yoki boshqa sabab bilan joyida mavjud bo'lmagan qismlar ham alohida harakat/status sifatida ko'rsatilib, joriy demontaj uchun mavjud qoldiqni hisoblashda ikki marta ayrilmasin.
- Hisob-kitobni yagona backend servis/ledger orqali yurit. Tavsiya etiladigan balans ko'rsatkichlari: `boshlang'ich qayd etilgan fizik uzunlik`; `platformada avval demontaj qilingan`; `platformagacha tarixiy demontaj qilingan`; `hujjat bilan tasdiqlangan o'g'irlangan/yo'qolgan`; `boshqa asoslangan kamaytirishlar`; `joriy joyida mavjud deb tasdiqlangan`; `demontaj qilish uchun qoldiq`; `noaniq/tekshiruv talab qiladigan miqdor`. Barcha ko'rsatkichlar alohida ko'rsatilsin.
- Bazaviy uzunlikdan ayirish faqat tegishli kabel instansiyasi va geografik oralig'i bo'yicha tasdiqlangan, takrorlanmaydigan harakatga nisbatan bajarilsin. Bir xil uchastka yoki fizik kabel qismi uchun tarixiy demontaj yozuvi va yangi platformadagi demontaj yozuvi ikki marta ayrilmasin. Qoplanayotgan/ustma-ust tushadigan hodisalar saqlashdan oldin aniqlansin va vakolatli foydalanuvchi tekshiruviga yuborilsin.
- Parallel kabellar uchun tarixiy demontaj har bir kabel instansiyasi bo'yicha qayd etilsin. Masalan, 1 km trassada 2 ta parallel kabel (2 000 fizik kabel-metr) bo'lib, oldin ulardan bittasining 700 metri demontaj qilingan bo'lsa, qolgan miqdor mos instansiyalar kesimida hisoblanadi; butun 1 km trassani avtomatik ravishda 700 metrga kamaytirma yoki ikkala kabeldan ham bir xil miqdor ayirma.
- Oldin demontaj qilingan qism xaritada o'chirib yuborilmasin: tarixiy qatlamda alohida rang/uslub bilan ko'rsatilsin. Joriy mavjud kabel geometriyasi va tarixiy demontaj geometriyasi bir-biridan ajratilsin. Qisman demontaj bo'lsa, faol geometriya faqat qolgan kabel qismini ifodalasin; tarixiy geometriya esa demontaj qilingan qism tarixini saqlasin.
- Tarixiy demontaj miqdori reyestrdagi joriy qoldiqdan ayrilsin va yangi smeta, reja, demontaj topshirig'i hamda ombor prognozida qayta hisobga olinmasin. Shu bilan birga, tarixiy demontaj alohida hisobotda va jami tarixiy bajarilgan ishlar statistikasida ko'rinsin.
- Sana yoki aniq uzunlik noma'lum bo'lgan tarixiy yozuvlarni majburan taxmin bilan to'ldirma. Ularni noaniq statusda saqla va qoldiq hisobiga ta'siri faqat vakolatli tasdiqdan keyin qo'llanilsin. Buxgalteriya ma'lumotlari, inventarizatsiya va dalolatnomalar o'rtasidagi farqlar alohida qayd etilsin.
- Tarixiy ma'lumotni tahrirlash/o'chirish audit bilan cheklansin. Tasdiqlangan tarixiy harakatni o'zgartirishda sabab, asoslovchi hujjat va tasdiqlovchi foydalanuvchi talab qilinsin.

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

-   **Demontajdan oldingi taxminiy smeta (rahbariyat uchun):** tanlangan mavjud kabel liniyalari/uchastkalari bo'yicha joriy qoldiq fizik uzunlik, parallel kabellar, oldin demontaj qilingan va o'g'irlangan/yo'qolgan qismlar hisobga olingan holda demontaj xarajatlari prognozi. Ish haqi, avtotransport, yoqilg'i, maxsus texnika va boshqa kategoriyalar o'lchov birligi, birlik narxi, miqdori va summasi bilan alohida ko'rsatilsin.
-   **Omborga topshirish prognozi:** har bir material turi bo'yicha nazariy olinadigan miqdor, taxminiy ombor qabul miqdori, amaldagi demontajdan olingan miqdor va ombor tasdiqlagan fakt miqdori alohida ko'rsatilsin. Birlik bahosi mavjud bo'lsa, material qiymati alohida chiqarilsin; narx mavjud bo'lmasa pul qiymati uydirilmasin.
-   **Smeta va fakt taqqoslash:** rejalashtirilgan xarajat/uzunlik/material miqdori bilan haqiqiy xarajat, demontaj fakti va ombor kirimi o'rtasidagi farqlar hamda izohlar.
-   **Tarixiy demontaj reyestri:** platforma ishga tushishidan oldin demontaj qilingan kabel qismlari, sanasi, liniya/uchastkasi, parallel kabel nusxasi, miqdori, hujjatlari va ombor topshirish holati.
-   **Kabel qoldig'i balansi:** boshlang'ich qayd etilgan uzunlik, avvalgi tarixiy demontaj, platformada bajarilgan demontaj, o'g'irlangan/yo'qolgan qismlar, joriy joyida mavjud miqdor va demontaj uchun qoldiq uzunlik. Trassa-metr va fizik kabel-metr alohida ko'rsatilsin.
-   Smeta hisobotlari PDF/Excel shaklida rahbariyatga taqdim etishga tayyor formatda, hisob-kitob versiyasi, sana, foydalanilgan narxlar va ma'lumotlar manbasi bilan eksport qilinsin.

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

**Smeta jarayoni uchun vakolatlar:** smeta tuzuvchi rol tanlangan liniya/uchastkalar va ruxsat etilgan tariflar asosida draft smeta yaratadi; buxgalteriya birlik narxlari va material baholarining manbasini tekshiradi; texnik mas'ul uzunlik, parallel kabel soni va material tarkibini tekshiradi; rahbariyat smetani tasdiqlaydi yoki qaytaradi. Har bir tashkilot faqat o'ziga tegishli smetalarni tuzishi mumkin, markaziy rahbariyat esa umumlashtirilgan smetalarni ko'rishi/tasdiqlashi mumkin. Smetani tasdiqlagan foydalanuvchi uni tarixsiz o'zgartira olmasin; o'zgarish yangi versiya sifatida yaratiladi.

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
xarita 4. Inventarizatsiya 5. Demontaj topshiriqlari 6. Demontaj smetalari
va prognoz 7. Tarixiy demontaj reyestri 8. Materiallar va ombor
9. Hujjatlar 10. Hisobotlar 11. Foydalanuvchilar va rollar 12. Audit
jurnali 13. Sozlamalar

## 8. Ma'lumotlar bazasi va biznes qoidalari

Toza normalizatsiyalangan schema ishlab chiq. Boshlang'ich entity'lar:
- organizations, users, roles, permissions;
- cable_types (kabel markasi/turi va tavsifi);
- material_types (metall va boshqa ajratib olinadigan material turlari ma'lumotnomasi);
- cable_material_compositions (kabel turi/markasi, cable_segment yoki parallel cable instance, material_type_id, 1 metrga miqdor, o'lchov birligi, manba_hujjati va kiritish/tasdiqlash metama'lumotlari);
- cable_lines, cable_segments (route_length_m, parallel_cable_count, physical_cable_length_m yoki hisoblanadigan qiymat);
- parallel_cable_instances (parallel kabellar markasi, material tarkibi, texnik holati yoki demontaj statusi farq qilganda har bir kabelni alohida yuritish uchun);
- cable_incidents (o'g'irlangan deb tasdiqlangan qismlar, gumon holatlari va aniqlashtirilayotgan kamomad uchun tur/status, sana, uzunlik, geometriya, asosiy liniya/uchastka va mas'ul foydalanuvchi);
- gas_pipeline_assets, inspections, dismantling_orders, dismantling_events (event_origin: platform/legacy_import, approval_status, cable_instance_id, route_span/geometry, physical_cable_length_m, source documents);
- dismantling_estimates, dismantling_estimate_versions, dismantling_estimate_lines (smeta sarlavhasi, tanlangan liniya/uchastka/kabel instansiyalari, hisoblash snapshoti, formula, birlik narxi, miqdor, summa, valyuta, versiya va tasdiq holati);
- warehouse_recovery_estimates (kutilayotgan material turi/miqdori, manba tarkibi, birlik bahosi mavjud bo'lsa uning sanasi va manbasi, smeta versiyasi);
- cable_balance_movements yoki ekvivalent event-ledger (boshlang'ich balans, tarixiy/platforma demontaji, tasdiqlangan o'g'irlik/yo'qotish, tuzatishlar va tasdiqlar);
- measurement_units (o'lchov birliklari ma'lumotnomasi);
- dismantling_expense_categories (ish haqi, avtotransport va boshqalar uchun sozlanadigan xarajat turlari);
- dismantling_expenses (xarajat turi, o'lchov birligi, birlik narxi, miqdor, summa, valyuta, sana, tasdiq holati, hujjatlar va bog'lanishlar);
- dismantling_expense_allocations (umumiy xarajatlarni uchastka yoki kabel-metrga taqsimlash, taqsimot usuli va takroriy hisobni oldini olish);
- material_receipts, material_items, warehouse_transactions;
- documents/attachments (faylni kabel liniyasi, uchastka, hodisa, demontaj topshirig'i yoki xarajat satriga bog'lash uchun aniq FK/polymorphic yechim);
- approvals, audit_logs, notifications.

Kabel qoldig'i hisobini bir nechta joyda mustaqil yangilanadigan counter sifatida yuritma; boshlang'ich balans va tasdiqlangan harakatlardan yagona backend ledger/domain service orqali hisobla. Tarixiy demontaj va platformada bajarilgan demontaj uchun origin maydoni bo'lsin. Smeta versiyasi hisoblash paytidagi kabel qoldig'i, parallel kabel instansiyalari, material tarkibi, birlik narxlari va formulalarni snapshot sifatida saqlasin. Tasdiqlanmagan tarixiy yozuv qoldiqni kamaytirmasin; tasdiqlangan va geografik/instansiya bo'yicha mos yozuvgina qoldiqqa ta'sir qilsin. Bir-birini qoplaydigan demontaj yoki yo'qotish harakatlari ikki marta chegirilmasin.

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

- demontaj boshlanishidan oldin bir yoki bir nechta kabel liniyasi/uchastkasi bo'yicha smeta yaratish, smeta versiyasini saqlash va PDF/Excel eksportini tekshirish;
- smetada ish haqi, avtotransport, yoqilg'i va boshqa xarajat kategoriyalarini alohida birlik/narx/miqdor/summa bilan hisoblash, narx noma'lum bo'lsa nolga aylantirmaslik;
- smeta hisobida faqat joriy demontaj uchun mavjud qoldiq fizik kabel uzunligini ishlatish; tarixiy demontaj va tasdiqlangan o'g'irlangan/yo'qolgan qismlarni qayta smetaga qo'shmaslik;
- materiallar bo'yicha demontaj oldi nazariy miqdor prognozi, amalda olingan miqdor va ombor tasdiqlagan qabul miqdorini alohida ko'rsatish; material narxi bo'lmasa pul qiymatini chiqarmaslik;
- smeta snapshoti: reyestr, tarkib yoki narx keyin o'zgarganda oldin tasdiqlangan smeta natijasi o'zgarmasligini tekshirish;
- tarixiy demontaj yozuvlarini qo'lda kiritish va Excel orqali import qilish, hujjat biriktirish, tekshiruv/tasdiqlash holatlarini tekshirish;
- tasdiqlangan tarixiy demontaj qoldiq fizik uzunlikdan to'g'ri ayrilishi, tasdiqlanmagan tarixiy yozuv ayrilmasligi va tarixiy yozuvlar alohida hisobotda qolishini tekshirish;
- bir xil uchastka yoki kabel instansiyasi bo'yicha ustma-ust/takroriy demontaj harakatlari ikki marta chegirilmasligi;
- parallel kabeldan faqat bittasi oldin demontaj qilingan holatda boshqa parallel kabelning qoldig'i noto'g'ri kamaymasligi;
- tarixiy demontaj qilingan geometriya xaritada tarixiy qatlamda qolishi va faol kabel geometriyasidan ajralishini tekshirish;
- boshlang'ich uzunlik = joriy mavjud + tasdiqlangan demontaj + tasdiqlangan yo'qotish/o'g'irlik + boshqa tasdiqlangan kamaytirishlar balansini tekshirish; noaniq yozuvlar alohida qoldirilishi.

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
19. Demontaj boshlanishidan oldin mavjud kabel liniyalari bo'yicha taxminiy smeta tuzish, xarajatlarni kategoriyalar bo'yicha alohida ko'rish va rahbariyat uchun PDF/Excel hisobot olish mumkin.
20. Smeta demontaj xarajatlari bilan omborga topshirish prognozini alohida ko'rsatadi; nazariy material miqdori, amaldagi ajratib olingan miqdor va ombor qabul qilgan miqdor aralashtirilmaydi.
21. Smeta versiyasi hisoblash paytidagi uzunliklar, material tarkibi va narxlarni snapshot sifatida saqlaydi; keyingi o'zgarish oldingi hisobotni o'zgartirmaydi.
22. Avval demontaj qilingan kabellar tarixiy demontaj sifatida qayd etiladi, tasdiqlangan miqdor joriy qoldiqdan ayriladi, ammo tarixiy hisobotda saqlanadi.
23. Tarixiy va yangi demontaj yozuvlari bir xil kabel qismiga nisbatan ikki marta chegirilmaydi; parallel kabellar kesimida alohida hisoblanadi.
24. Reyestrda boshlang'ich uzunlik, tarixiy demontaj, platformada bajarilgan demontaj, o'g'irlangan/yo'qolgan va joriy qoldiq alohida ko'rsatiladi.

## 12. Ishni bajarish tartibi

Quyidagi tartibda ishlagin: 1. Repozitoriy, mavjud kod va Docker
sozlamalarini tahlil qil. 2. Qisqa implementation plan va taxminlarni
yoz. 3. Database schema va migratsiyalarni yarat. 4. Laravel modellar,
servislar, policies, API endpointlar va testlarni amalga oshir. 5.
React + Mantine layout, auth, dashboard va reyestr sahifalarini yarat.
6. Leaflet xarita va GeoJSON chizish/tahrirlash funksiyalarini, tile provider va keng zoom diapazonidagi ishlashini integratsiya qil. 7. Inventarizatsiya, demontaj, demontajdan oldingi smeta/prognoz, tarixiy demontaj va kabel qoldig'i ledgeri, demontaj xarajatlari/tannarx hisoboti, parallel kabel hisoblari, ombor, hujjatlar va audit oqimini ulab chiq. 8. Docker/Nginx konfiguratsiyasini tekshir. 9.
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
