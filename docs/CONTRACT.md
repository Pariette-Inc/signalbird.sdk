# Signalbird SDK - Diller Arası Davranış Sözleşmesi

Bu belge, `src/` altındaki **her** dil istemcisinin uyması gereken kuralları
tanımlar. Yeni bir dil eklerken tek referans budur; bir kural burada yoksa o
kural yoktur.

## 0. Beş yüzey

> **v2 - 1 Eyl 2026.** Dört anahtar ailesi (`sbr_*`, `sb_`, `sbw_pub_`,
> `sbp_live_`) ve 17 elemanlı scope listesi KALDIRILDI. Beş yüzeyin tamamı tek
> anahtar kullanır: alan adının anahtarı. Platform sözleşmesi:
> `../signalbird.api/docs/KEY_ARCHITECTURE_2026-09-01.md`.

| # | Yüzey | Kim kullanır | Anahtar | Diller |
|---|---|---|---|---|
| §1–7 | **Telsiz** (Radio) | müşterinin sunucusu ve sitesi | `sb_secret_live_…` / `sb_public_live_…` | Node, PHP, Python, Go, .NET, tarayıcı |
| §8 | **Gönderim** (Messaging) | müşterinin sunucusu | `sb_secret_live_…` | Node, PHP, Python, Go, .NET |
| §10 | **Yönetim** (Management) | müşterinin sunucusu / otomasyonu | `sb_secret_live_…` | Node, PHP, Python, Go, .NET |
| §11 | **Uygulama** (App) | müşterinin **müşterisi** | `sb_public_live_…` + ziyaretçi sırrı | TypeScript (web/RN), Swift, Kotlin |
| §12 | **Partner** | sözleşmeli platform (veribenim, submitcms) | `sb_secret_live_…` | Node, PHP, Python, Go, .NET |

Ayrım artık YÜZEYDE değil ANAHTARIN TÜRÜNDE: gizli anahtar sunucuda durur ve
her şeyi yapar; açık anahtar istemciye gömülür ve yalnız ziyaretçinin KENDİ
verisine dokunur. Beş ayrı anahtar ailesi tutmak, müşteriye anlatılamayan ve
her entegrasyonun ilk yarım saatini 403 ayıklamakla geçirten bir düzendi.

**İkinci bir kavram var ve gizli DEĞİLDİR: modül anahtarı.** Müşterinin panelde
açtığı kanalın adıdır (`penyuSatisBildirimi`), kodun içine gömülür ve domain
anahtarı olmadan hiçbir işe yaramaz. Domain anahtarına referans VERMEZ -
anahtar yenilendiğinde müşterinin kodu aynı kalsın diye.

`scripts/check-parity.mjs` beş kümeyi de denetler; bir dilde olup diğerinde
olmayan metot CI'ı kırar.

## 1. Uç noktalar

```
POST {baseUrl}/v1/radio/log
POST {baseUrl}/v1/radio/log/batch
```

Gövde:

```json
{ "key": "kritikApiHatasi", "message": "…", "level": "critical", "context": {}, "source": "api-01" }
```

`key` MODÜL ANAHTARIDIR (v2'de `channel` alanının yerini aldı): panelde açılan
kanalın adı. Tanımsız bir ad gönderilirse sunucu kanalı SESSİZ olarak açar -
kayıt düşmez ama bildirim de gitmez.

`level` ve `context` isteğe bağlıdır. `level` verilmezse **kanalın kendi
varsayılanı** geçerlidir - istemci burada bir varsayılan uydurmaz.

Kanal YALNIZ gövdedeki `key` alanından okunur; Telsiz uçları
`X-Signalbird-Module-Key` başlığına bakmaz.

`occurred_at` isteğe bağlıdır (31 Aralık 2026): olayın istemcideki zamanı,
ISO 8601 tarih ve saat (`2026-12-31T08:43:10.250Z`; saat dilimi yoksa UTC
sayılır). Toplu uçta her satır kendi değerini taşır. Kayıtları biriktirip
sonra gönderen her istemci bu alanı göndermelidir; yoksa sunucu alındığı anı
yazar ve panel olayı yanlış saatte gösterir. Sunucu değeri yalnız en çok 5
dakika ileride ve en çok 7 gün eskiyse kullanır; pencere dışı ya da okunamayan
değer kaydı düşürmez (422 dönmez), zaman alındığı an olur. Alanı tanımayan
eski sunucu onu yok sayar.

Gönderen diller: PHP (`SignalbirdClient::batch` satırındaki `occurred_at`,
metin ya da tarih nesnesi; `SignalbirdLogHandler` her satırda Monolog kaydının
zamanını gönderir). `log()` tek kaydı hemen yolladığı için alanı göndermez.
Node, tarayıcı (kuyruğu vardır), Python, Go, .NET, Swift ve Kotlin henüz
göndermiyor.

## 1.1 Kanalı bağlama (`radio()`) - sözdizimi şekeri

```php
Signalbird::radio('penyuCritical')->error('Ödeme düğümü öldü', $context);
```
```ts
signalbird().radio('penyuCritical').error('Ödeme düğümü öldü', context)
```

Kanal adını her satırda tekrar etmemek içindir; her metodu `log()`'a gider ve
gövde birebir aynıdır. **Yeni bir yüzey DEĞİLDİR** ve bu yüzden diller arası
parite denetiminden muaftır (§4): dilin kendi deyimi, API yüzeyi değil.

PHP ve TypeScript'te vardır; tarayıcı istemcisinde (`signalbird/browser`,
2.9.0) `radio(key)` yalnız `debug` · `info` · `warn` · `error` döner -
`critical` bilerek yoktur (istemci kodundan kritik alarm çaldırılmasın).
Python, Go, .NET, Swift ve Kotlin'de `log()` ve
seviye kısayolları zaten kanalı ilk argüman olarak alıyor; oralarda ek bir
sarmalayıcı okunurluk kazandırmıyor.

## 1.2 Gövdenin hazırlanması (2.9.0)

Sunucu satırları `key` ≤ 64, `message` ≤ 4000 (karakter, `mb_strlen`),
`level` ≤ 20, `source` ≤ 120 ile doğrular ve toplu uçta doğrulama **satır
satır değildir**: tek geçersiz satır bütün paketi 422 ile düşürür. Bu yüzden
her dil göndermeden önce:

- `message`'ı **4000 kod noktasına** kırpar (UTF-16 birimi ya da bayt değil -
  vekil çift/çok baytlı harf ortadan bölünürse sunucu gövdeyi ayrıştıramaz);
- `context`'i güvenle serileştirir: döngüsel başvuru `"[Circular]"`, hata
  nesnesi okunur yapı (TS: `{name, message, stack}`; PHP: `{class, message,
  code, file, line, trace[≤20], previous?}`), `BigInt` metin. Serileştirme
  hatası `NETWORK_ERROR` gibi görünmemeli, log da kaybolmamalı.

Uygulanan diller: Node, tarayıcı, PHP (`SignalbirdClient::log/batch` →
`SignalbirdLogHandler` dahil). Python, Go, .NET, Swift, Kotlin henüz
uygulamadı - sunucu sınırı onlarda 422 olarak görünür.

## 1.3 Tarayıcı: `sendBeacon` gövdesi

Sekme kapanırken son paket `navigator.sendBeacon` ile gider. Beacon CORS ön
kontrolü yapamaz; cross-origin beacon'da "basit" olmayan içerik türü
(`application/json`) taşıyan istek tarayıcı tarafından GÖNDERİLMEZ. Gövde bu
yüzden `text/plain;charset=UTF-8` Blob olarak gider (içerik yine JSON'dur) ve
anahtar `?k=` sorgu dizesindedir (yalnız açık anahtar). Sunucu Telsiz log
uçlarında `text/plain` gövdeyi JSON olarak ayrıştırır (signalbird.api, Eki 2026 -
bu değişiklik yayına çıkmadan beacon paketi 422 alır). Normal `fetch` yolu
`application/json` kalır.

## 2. Kimlik

| Ortam | Başlık | Anahtar biçimi |
|---|---|---|
| Sunucu | `X-Signalbird-Key: <key>` (ya da `Authorization: Bearer`) | `sb_secret_live_…` |
| Tarayıcı / mobil | `X-Signalbird-Key: <key>` | `sb_public_live_…` |
| Tarayıcı (yalnız `sendBeacon`) | `?k=<key>` | `sb_public_live_…` |
| Kanal - Uygulama (`/v1/sdk/*`) ve `email/send` gönderici kanalı | `X-Signalbird-Module-Key: <slug>` (ya da gövdede `module_key`) | gizli değil |
| Kanal - Telsiz (`/v1/radio/log*`) | gövdede `key` (başlık OKUNMAZ) | gizli değil |

**Origin matrisi güvenliğin kendisidir.** Tarayıcı her cross-origin isteğe
`Origin` koyar ve sayfa JavaScript'i bunu silemez:

| Anahtar | `Origin` var | `Origin` yok |
|---|---|---|
| gizli | **401** `SECRET_KEY_IN_BROWSER` | kabul |
| açık · web | `allowed_origins` eşleşmeli | **403** `ORIGIN_REQUIRED` |
| açık · app | **403** `APP_KEY_IN_BROWSER` | kabul |

**Gizli anahtar sorgu dizesine KONMAZ** ve sunucu bunu reddeder
(`SECRET_KEY_IN_QUERY`): sorgu dizeleri erişim günlüklerine düşer.

Sunucu istemcisi `sb_public_live_` ile başlayan anahtarı kabul etmez ve kurulum
anında hata verir. Sessizce çalışıp `ORIGIN_REQUIRED` alması, hatanın haftalar
sonra fark edilmesi demektir.

## 3. baseUrl

Varsayılan `https://live.signalbird.io/api`. Kullanıcının kendi kurulumu olabileceği
için serbest `baseUrl` **kabul edilir** (eski sözleşmede yasaktı; kendi
kurulumunu yapan müşteriyi dışarıda bırakıyordu).

## 4. Ortak yüzey

Her dil istemcisi şu metotları sunar:

| Metot | Anlamı |
|---|---|
| `log(key, message, level?, context?)` | Temel çağrı - `key` modül anahtarı (kanal adı) |
| `debug` `info` `warn` `error` `critical` | Seviye kısayolları |
| `batch(events)` | En fazla 100 kayıt, satır satır sonuç |

Seviye kümesi tam olarak: `debug`, `info`, `warn`, `error`, `critical`.
Fazlası eklenmez - beş seviye kanal ayarını anlaşılır tutar.

## 5. Hata davranışı

Varsayılan **sessiz hata**: ağ ya da sunucu hatasında istisna fırlatılmaz,
`ok: false` + `code` döner. Log göndermek uygulamanın asıl işi değildir.

`throwOnError` açıksa istisna fırlatılır. Bu bayrak geliştirme içindir.

Başarı yalnız HTTP durumundan okunmaz: panelde kapatılmış kanal
(`MODULE_KEY_DISABLED`) **202 + `ok: false`** döner (kabul edildi ama
yazılmadı; tekrar denenmez). İstemci bunu `ok: false` + kod olarak raporlar -
Node 2.9.0'a kadar başarı sayıyordu.

## 6. Zaman aşımı

Varsayılan 5 saniye. Bir log çağrısı, kullanıcının isteğini bekletmemeli.

## 7. Toplu gönderim

Kısmi başarı normaldir (kota tam ortada dolabilir). Yanıt tek bir durum değil,
indeks → sonuç eşlemesidir. İstemci başarısız satırları yeniden denemez:
yeniden deneme kararı çağıranındır, çünkü aynı logu iki kez yazmak da bir
maliyettir.

İstek tümüyle başarısızsa PHP `batch()` sonucu eski anahtarlara
(`accepted`, `total`, `results`) ek olarak `ok: false` ve `code` taşır.
`retryable: true` yalnız isteğin sunucuya **hiç ulaşmadığı** kesinse döner
(ad çözülemedi, bağlantı kurulamadı; cURL 6 ve 7). Zaman aşımı ve 5xx
`retryable` değildir: kayıt yazılmış olabilir.

### 7.1 PHP log kanalı (`SignalbirdLogHandler`) - tampon ne zaman boşalır

Monolog kanalı satırları biriktirir ve `batch()` ile gönderir. Tampon şu
anlarda boşalır (31 Aralık 2026; kurallar `RadioLogBuffer` içindedir):

| An | Açıklama |
|---|---|
| `error` ya da `critical` satır | Hemen. Hata tamponda beklemez; bekleyen düşük seviyeli satırlar da aynı pakette gider. |
| 100 satır | Toplu ucun sınırı. |
| En eski satır 10 saniyeden yaşlı | Yeni satır yazılırken bakılır (`RadioLogBuffer::MAX_AGE_SECONDS`). Uzun süren komutlar için. |
| İstek sonu | Monolog `close()`. |
| Kuyruk işinin sonu | `SignalbirdServiceProvider` `JobProcessed`, `JobFailed` ve `JobExceptionOccurred` olaylarını dinler ve `flushAll(false)` çağırır. |
| İşçi dururken, iş zaman aşımına uğrayınca | `WorkerStopping` ve `JobTimedOut` olaylarında `flushAll()`. |

Son iki satır olmadan önce uzun yaşayan kuyruk işçisinde (Horizon) bir işin
satırları sonraki işe ya da işçi durana kadar bellekte kalıyordu (ölçüldü:
beş gün). Hiçbir olay gelmeden öldürülen işçide (SIGKILL, bellek sınırı) o
ana kadar gitmemiş satırlar kaybolur: bunlar düşük seviyeli satırlardır ve,
Telsiz'e ulaşılamayan bekleme süresindeyse, hata satırlarıdır.

`SignalbirdLogHandler::flushAll(bool $force = true)` genel bir metottur:
Laravel kuyruğu dışındaki uzun yaşayan süreçlerde (kendi döngünüz, Octane)
işin sonunda çağrılır. Hiç kanal kurulmadıysa hiçbir şey yapmaz; istisna
fırlatmaz. `$force = false` aşağıdaki bekleme süresine uyar.

Olaylar olay dağıtıcısına bağlanır, kuyruk sürücüsüne değil: `sync`
sürücüsünde de gelirler ve tampon o işin sonunda boşalır.

Her satır `occurred_at` taşır (§1).

**Gönderilemeyen paket.** Kanal uygulamayı asla düşürmez. Paket
gönderilemezse PHP'nin `error_log`'una tek satır yazılır: kaç satır, hangi
seviyeler, hangi kod. Mesaj gövdesi ve bağlam yazılmaz. Sunucunun yazmadığı
satırlar (kota gibi) da aynı biçimde söylenir; kapatılmış kanal
(`MODULE_KEY_DISABLED`) kayıp sayılmaz.

**Yeniden deneme: tek ve dar istisna.** Kanal paketi yalnız `retryable: true`
ise ve yalnız **bir kez** yeniden gönderir: istek sunucuya ulaşmadığı için
çift kayıt ve çift alarm olamaz. Zaman aşımında, 5xx'te ve satır düzeyindeki
retlerde yeniden deneme yoktur. İstemcinin kendisi (`batch()`, `log()`)
hiçbir durumda yeniden denemez.

**Telsiz'e ulaşılamıyorsa.** Başarısız gönderimden sonra 30 saniye
(`RadioLogBuffer::BACKOFF_SECONDS`) "hemen gönder" kuralları (hata satırı,
yaş) ve kuyruk işinin sonundaki boşaltma durur; satırlar birikir. Yoksa arka
arkaya gelen her hata satırı ve biten her iş ayrı bir zaman aşımı bekler,
isteği ve kuyruğu tutardı. 100 satır sınırı, istek sonu, işçinin durması, iş
zaman aşımı ve elle `flush()` bu süreye bakmaz. Bedeli: "hata hemen gider"
kuralı kesinti sırasında en çok 30 saniye gecikir.

**Anahtar yoksa.** `SIGNALBIRD_DOMAIN_KEY` boşsa (`NO_KEY`) Telsiz bilerek
kapalıdır: satırlar atılır, `error_log`'a hiçbir şey yazılmaz. İstemci başka
bir sebeple kurulamıyorsa (`WRONG_KEY_TYPE`) bu süreç başına bir kez yazılır.
`SignalbirdClient` kurucusu artık bu iki kodu istisnada taşır (diğer
istemcilerle aynı).

---

## 8. Gönderim (Messaging) istemcisi

Telsiz'den ayrı ikinci bir yüzeydir: **aynı gizli domain anahtarıyla**
(`sb_secret_live_…`) e-posta / SMS / push gönderir, kişi ve liste yönetir,
kampanya açar, mesaj durumlarını okur. Anahtar aynı; kapı ve kota farklı -
Telsiz istemcisiyle karışmaz. Yalnız **sunucuda** çalışır; tarayıcı girişi yoktur.

| Dil | Sınıf |
|---|---|
| Node | `SignalbirdMessaging` (`signalbird`) |
| PHP | `Signalbird\Sdk\Messaging\MessagingClient` - Laravel: `Signalbird::messaging()` |

### 8.1 Kurucu

| Alan | Varsayılan | Not |
|---|---|---|
| `domainKey` | - | `sb_secret_live_` ile başlamalı. Açık anahtar (`sb_public_live_`) verilirse **kurulum anında** `WRONG_KEY_TYPE`; boşsa `NO_KEY` |
| `baseUrl` | `https://live.signalbird.io/api` | sondaki `/` kırpılır |
| `timeout` | 15 s | toplu kişi yükleme uzun sürebilir |
| `throwOnError` | `false` | açıksa `SignalbirdError` / `SignalbirdException` |

Kimlik: `X-Signalbird-Key: <sb_secret_live_…>` - her istekte (`Authorization:
Bearer` de kabul edilir).

### 8.2 Sonuç biçimi

Her metot aynı zarfı döner (PHP'de dizi):

```
{ ok: true,  status, data }
{ ok: false, status, code, message, data? }
```

Kod eşlemesi (dil bağımsız): sunucu `{code}` verdiyse o; 422 ve kodsuz →
`VALIDATION_ERROR`; 401 ve kodsuz → `API_KEY_INVALID`; diğer → `HTTP_<durum>`;
ağ hatası → `NETWORK_ERROR` (status 0); zaman aşımı → `TIMEOUT` (status 0).
`message` sunucunun `message` alanı, yoksa `HTTP <durum>`.

`throwOnError` açıkken istisna `code`, `status` ve ham `body` taşır
(Node: `SignalbirdError.code/status/body`; PHP: `getErrorCode()/getStatus()/getBody()`).

### 8.3 Metot kümesi

Adlar iki dilde de **birebir aynıdır** (camelCase); `check-parity.mjs` bunu
denetler. Alan adları API ile aynıdır (snake_case) - SDK yeniden adlandırmaz.

| Alan | Metot | HTTP |
|---|---|---|
| e-posta | `sendEmail({to, class, subject?, body?, template?, template_id?, vars?, sending_domain_id?, sending_address_id?, module_key?, contact_id?, from_name?, reply_to?, attachments?, visible_to?})` - `attachments`: en çok 5 × `{filename, mime?, content_b64}`, toplam çözülmüş 7 MB (`ATTACHMENTS_TOO_LARGE`); `visible_to`: iletinin GÖRÜNEN `To:` başlığı (en çok 10 yalın adres, tekrarsız; `to` listede olmalı → yoksa 422 `VISIBLE_TO_MISSING_RECIPIENT`; yalnız `transactional` → ticaride 422 `VISIBLE_TO_COMMERCIAL`; biçim → 422 `VISIBLE_TO_INVALID`/doğrulama hatası). Zarf, mesaj kaydı ve izleme yine tek `to`'dur - liste her alıcının isteğine ayrı ayrı konur (§8.8 Laravel taşıyıcısı); `module_key`: gönderici KANALI, From adresini panelde adrese bağlı `email` kanalı seçer (v2.3.0) | `POST /v1/email/send` |
| SMS | `sendSms({to, class, body?, template?, template_id?, vars?, brand_id?, contact_id?, sender?})` - `body` (≤1600) ya da şablon zorunlu; `sender` onaylı gönderici adı (≤11); gönderici kanalı (`module_key`) SMS'te yoktur · `previewSms(body)` | `POST /v1/sms/send` · `POST /v1/sms/preview` |
| push | `sendPush({to, class, subject, body, vars?, contact_id?})` - `to`: token, `contact:<id>`, `external:<id>` | `POST /v1/push/send` |
| olay | `track({event, contact:{email?|phone?|external_id?}, data?})` - kendi sistemindeki olayı bildirir ve eşleşen otomasyon akışını tetikler; kişi yoksa açılır, `data` şablon değişkeni olur | `POST /v1/events` |
| kişiler | `listContacts(q)` · `createContact(c)` · `updateContact(id, c)` · `deleteContact(id)` · `bulkContacts({contacts[], list_id?, consent_source?, consent_text?})` | `/v1/contacts…` |
| listeler | `listContactLists()` · `createContactList({name, description?})` · `deleteContactList(id)` | `/v1/contact-lists…` |
| kampanyalar | `listCampaigns(q)` · `createCampaign({name, channel, domain_id, list_id?|segment_id?, subject?, body, template_hash?, sending_domain_id?, brand_id?, scheduled_at?, from_name?, reply_to?, metadata?, external_ref?})` - `domain_id` TXT ile doğrulanmış müşteri domaini (zorunlu); hedef liste VEYA segment · `getCampaign(id)` · `cancelCampaign(id)` · `listCampaignMessages(id, q)` · `iterateCampaignMessages(id, q)` (yardımcı, sayfa sayfa gezer) | `/v1/campaigns…` |
| mesajlar | `listMessages(q)` · `getMessage(id)` | `/v1/messages…` |

`class` (`transactional` | `commercial`) zorunludur ve **varsayılanı yoktur** -
hukuki kapı çağıranın elindedir.

**Şablon seçimi** iki biçimde olur ve biri yeterlidir: `template` (panelde
yazan AD, büyük/küçük harfe duyarsız) ya da `template_id` (sayı).
`template_hash` e-posta ucunda **yoktur** - API onu doğrulama listesinde
taşımadığı için sessizce düşürür; Node `SendEmailInput.template_hash` 2.9.0'da
`@deprecated` oldu ve gövdeye konmaz (başka alana da eşlenmez). Kampanya ucu
(`createCampaign`) `template_hash`'i hâlâ kabul eder. Şablon
verilmediyse `subject` ve `body` zorunludur (`required_without_all`); şablon
verildiğinde ikisi de isteğe bağlıdır: konu şablondan gelir, ama
istekte konu varsa **çağıranınki kazanır**. Bulunamayan şablon 422
`TEMPLATE_NOT_FOUND` döner - yok sayılıp gövdesiz posta gönderilmez.

### 8.3.1 PHP: `Signalbird::mail()`

Laravel kurulumunda aynı uca zincirlenebilir bir yüz vardır:

```php
Signalbird::mail()
    ->to($user->email)
    ->template('Sipariş Onayı')
    ->vars(['ad' => $user->name])
    ->fromName('Penyu Destek')
    ->replyTo('destek@penyu.io')
    ->transactional()
    ->send();
```

`transactional()` / `commercial()` demek **zorunludur** - sınıfın varsayılanı
yoktur. Uygulamanın mevcut `Mailable` sınıfları için bu gerekmez:
`MAIL_MAILER=signalbird` ile hepsi zaten Signalbird'den çıkar (§8.8).

**Gönderici kanalı ve ekler (v2.3.x):** `Signalbird::sendMail('noReply')` =
`mail()->channel('noReply')` - kanal `module_key` olarak gövdede gider (Node:
`sendEmail({ …, module_key: 'noReply' })`; ayrı metot yoktur, parite bozulmaz), From
adresini panelde adresle birlikte açılan `email` kanalı seçer (Telsiz'in
`radio('kanal')` modeli; yeni anahtar üretilmez). `->attach(filename, content,
mime?)` / `->attachFile(path)` ekler; `->body(...)` = `html(...)`. Taşıyıcı
(§8.8) kanalı mailer tanımından alır:
`'signalbird' => ['transport' => 'signalbird', 'channel' => 'noreply']` -
kanal adı sır değildir, KODA yazılır. Taşıyıcı düz ekleri de taşır; CID/inline
gömme reddedilir (görsel https ile barındırılır).

### 8.4 Toplu kişi yükleme

`bulkContacts` girdiyi **1000'lik parçalara** böler ve SIRAYLA gönderir
(paralel değil - aynı e-posta iki parçada da varsa yarış olmasın). Sonuç tek
zarfta birleşir: `{imported, updated, skipped[]}`. Bir parça başarısız olursa
o noktada durulur; `ok:false` + o parçanın kodu döner, `data` o ana kadar
biriken sayımları taşır. Boş liste istek atmaz, sıfırlarla döner.

### 8.5 Sorgu dizesi

`null`/`undefined` alanlar atlanır; diziler `key[]=` biçiminde gider; boole
`true`/`false` metnine çevrilir. Yol parçaları URL-kodlanır.

### 8.6 Webhook doğrulama

Mesaj olay webhook'ları (`message.*`, `campaign.*`) `X-Signalbird-Signature:
sha256=<hex hmac-sha256(raw_body, secret)>` taşır. Her dil sabit zamanlı
karşılaştıran bir doğrulayıcı sunar:

| Dil | İmza |
|---|---|
| Node | `verifyWebhook(rawBody, signatureHeader, secret): boolean` |
| PHP | `Signalbird\Sdk\Messaging\Webhook::verify(string $rawBody, ?string $header, string $secret): bool` |

Kurallar: yalnız `sha256=` öneki kabul edilir; başlık ya da sır boşsa `false`;
doğrulama **ham gövde** üzerinde yapılır (JSON'u yeniden serileştirmek imzayı
bozar). Yeniden gönderimlere karşı `id` (`evt_…`) alanıyla tekilleştirme
çağıranındır.

### 8.7 Retry

Yoktur. Aynı iletiyi iki kez göndermek hiç göndermemekten pahalıdır;
yeniden deneme kararı çağıranındır (Telsiz ile aynı ilke).

### 8.8 Laravel posta taşıyıcısı - `MAIL_MAILER=signalbird`

`config/mail.php` içine tek bir satır:

```php
'signalbird' => ['transport' => 'signalbird'],
```

Bundan sonra uygulamanın **her** `Mailable`'ı (Blade görünümleriyle birlikte)
Signalbird'den çıkar ve orada kayda geçer; hiçbir çağrı yeri değişmez.

İki yolun ayrımı şudur: taşıyıcıda **gövde uygulamada** üretilir,
`Signalbird::mail()`'de **gövde panelde** durur. Onlarca Mailable'ı tek tek
SDK çağrısına çevirmek hem çok iş hem de kaçınılmaz olarak eksik kalır -
biri unutulur ve o posta kayıtlarda hiç görünmez.

Taşıyıcının sınırları:

- **Alıcı başına ayrı istek**: Signalbird'de her alıcı ayrı bir kayıttır
  (açılma/tıklama/bounce alıcıya bağlıdır). Toplu olan kampanyadır.
- **Görünür alıcı listesi** (14 Kas 2026): iletide birden çok To/Cc alıcısı
  varsa her To/Cc isteğine `visible_to` = To+Cc adresleri (tekrarsız) eklenir;
  alıcı `To:` başlığında herkesi görür, "tümünü yanıtla" herkese gider. **Bcc
  listeye asla girmez** ve Bcc alıcısının isteğine liste konmaz. Tek görünür
  alıcıda, ticari sınıfta, 10'dan fazla adreste ya da başlığa olduğu gibi
  yazılamayan adreste alan gönderilmez (davranış eskisi gibi). Yalnız PHP
  taşıyıcısında - diğer dillerde `sendEmail` yükü serbesttir, alanı çağıran
  kendisi verir; yeni metot yoktur, parite değişmez.
- **Ek dosya taşınmaz** ve sessizce düşürülmez: `TransportException` fırlatılır.
  Gönderdiğini sandığın fatura hiç gitmesin diye.
- **Sınıf yapılandırmadan gelir** (`SIGNALBIRD_MAIL_CLASS`, varsayılan
  `transactional`). Bu taşıyıcıdan ticari toplu posta çıkmaz.

## 9. Tarayıcı widget'ı (`signalbird.js`)

Üçüncü yüzey: müşterinin sitesine tek `<script>` ile gömülen canlı sohbet +
push kayıt istemcisi. npm paketine girmez; `https://signalbird.io/sdk/v1/signalbird.js`
adresinden servis edilir (`scripts/publish-web.mjs` çıktıyı
`signalbird.web/public/sdk/v1/` altına kopyalar). Şimdilik tek dil (TS → IIFE,
global `Signalbird`); iOS/Android SDK'ları geldiğinde aynı sözleşmeye uyar.

### 9.1 Kimlik

| Başlık | Değer |
|---|---|
| `X-Signalbird-Key` | `sb_public_live_…` (açık domain anahtarı; origin kısıtlı) |
| `X-Signalbird-Module-Key` | sohbet/push kanalının adı (gizli değil) |
| `X-Signalbird-Visitor` | ziyaretçi sırrı - `POST /v1/sdk/chat/session` **yalnız oluşturma anında** döner |

Ziyaretçi `localStorage['sb_visitor']` içinde `{id, secret, appKey, name?, email?}`
olarak saklanır; `appKey` uyuşmazsa yok sayılır. Sunucu `VISITOR_INVALID`
(401) dönerse yerel kimlik silinir ve yeni oturum açılır.

### 9.2 Yükleme akışı

1. `POST /v1/sdk/bootstrap` → `app.chat_enabled` değilse **hiçbir şey çizilmez**.
2. Balon çizilir (Shadow DOM, sayfa CSS'inden izole; `app.chat.color`,
   `position`, `launcher_text`, `logo_url`, `theme`, `launcher_icon`).

   **Marka panelden gelir, gömme etiketinden değil** (29 Ağu 2026): müşteri
   rengini ya da logosunu değiştirdiğinde sitesindeki tek satır aynı kalır.
   `theme` yalnız widget'ın kendi yüzeyini boyar (`light` | `dark` | `auto`);
   `auto` ziyaretçinin `prefers-color-scheme` tercihini CANLI izler.
   `launcher_icon` = `bird` | `chat` | `logo`; `logo` seçilip adres boşsa
   kuşa düşülür.

2a. **Balon her zaman çizilmeyebilir** (`launcher_mode`, 30 Ağu 2026).

   `always` (varsayılan) bugüne kadarki davranıştır. `manual` seçildiğinde
   balon HİÇ çizilmez: sohbeti sitenin kendi düğmesi `Signalbird.chat.open()`
   ile açar. Balon üç durumda görünür olur ve üçü de tek bir gerekçeye dayanır,
   ziyaretçinin okumadığı bir yanıt ortada kalmasın:

   * panel açıkken,
   * sohbet SÜRERKEN (pencere kapatılmış olabilir; ajan yazınca ışık ve ses
     balonda çıkar),
   * okunmamış mesaj varken.

   Ziyaretçi sohbeti BİTİRDİĞİNDE balon yeniden gizlenir. Bu yalnız görüntü
   değil: ziyaretçinin kapattığı konuşmaya sunucu ajanın yazmasına da izin
   vermez (409 `CONVERSATION_ENDED_BY_VISITOR`), yani beklenen bir yanıt
   gerçekten yoktur.

   Bu gizleme, ziyaretçinin kendi `dismiss` kararından AYRIDIR: biri site
   sahibinin ayarı, diğeri o cihazdaki kişinin tercihi.

2c. **Panelin biçimi: `layout`** (30 Ağu 2026). `bubble` (varsayılan) köşedeki
   küçük penceredir; `sidebar` ekran boyu, kenara yaslı çekmecedir; `inline`
   sayfanın içindedir (bkz. 2e). `position`
   ikisinde de geçerlidir. Çekmecede taşıma ve boyutlandırma KAPALIDIR: kenara
   yaslı ve ekran boyu bir paneli birkaç piksel oynatmak tercih değil kazadır.

2e. **Sayfa içi sohbet: `layout: 'inline'`** (5 Eyl 2026). Panel sayfanın
   AKIŞINA girer: verilen kabın içine çizilir, balon/kapatma/sürükleme yoktur
   ve sohbet kendiliğinden açıktır. Kap sırayla şuradan çözülür:
   `init({container})` → kanal ayarındaki `inline_selector` → `#signalbird-chat`.
   Kap bulunamazsa istek DÜŞÜRÜLÜR ve balona dönülür: yanlış bir seçici
   yüzünden sohbetin hiç görünmemesi en kötü sonuçtur.

   **Aynı sitede iki biçim birden kullanılabilir.** Kanal ayarı sitenin
   VARSAYILANIDIR; sayfa onu ezer:

   ```html
   <!-- her sayfada balon -->
   <script async src="…/signalbird.js" data-key="sb_public_live_…" data-channel="destek"></script>

   <!-- destek sayfasında ayrıca sayfa içi sohbet -->
   <div id="destek" style="height:640px"></div>
   <script>Signalbird.inline('#destek')</script>
   ```

   `Signalbird.inline(target, options?)` anahtarları son `init()` çağrısından
   devralır; aynı kaba ikinci kez çizmez. Tek satırlık kurulumda
   `data-layout="inline" data-container="#destek"` de aynı işi görür.

2f. **Ziyaretçinin gördüğü ajan adı KANALA aittir** (`agent_display_name`,
   5 Eyl 2026). Doluysa o kanaldan çıkan her ajan mesajında, devam
   e-postasında, dökümde ve ziyaretçi push'unda bu ad görünür; ajanın gerçek
   adı ya da profil takma adı ziyaretçiye HİÇ çıkmaz. Sıra: kanal adı →
   kullanıcının takma adı → gerçek adın kısaltması. Çözüm SUNUCUDADIR
   (`ChatPresenter`); widget bir ad hesaplamaz.

2d. **Metinler dile göre**: `texts` = `{ "tr": {greeting, offline_message,
   launcher_text, review_label}, "en": {…} }`. Çözüm SUNUCUDA yapılır
   (`App::chatSettingsFor`): widget'a tek dilli alanlar zaten doldurulmuş
   gelir, bir dil sözlüğü taşımaz. Ziyaretçinin dili için karşılık yoksa tek
   dilli eski alan kullanılır, yani bugün tek dille kurulmuş her widget
   çalışmaya devam eder.

2b. **Panelin ölçüsü ve konumu ZİYARETÇİNİNDİR.** Başlık sürüklenerek panel
   taşınır, dış üst köşedeki tutamakla boyutlandırılır; ikisi de
   `localStorage['sb_geometry']` içinde saklanır ve ekran küçüldüyse atılır.
   `position` ayarı bir BAŞLANGIÇTIR, kural değil. Mobilde (≤640 px) ikisi de
   kapalıdır - panel zaten tam ekrandır ve sürükleme kaydırmayı çalardı.
3. İlk açılışta ziyaretçi yoksa ve `prechat.name|email` açıksa ön-form; sonra
   `POST /v1/sdk/chat/session`.
4. Konuşma ilk mesajla açılır: `POST /v1/sdk/chat/conversations {body, client_id}`.
5. Polling: panel açıkken 3 s (`?after=<son mesaj id>`; her 5. tur tam liste),
   kapalıyken 20 s ×3 → 60 s ×2 → 180 s; yeni veri merdiveni sıfırlar;
   sekme gizliyken tur atlanır, `visibilitychange`/`online` sıfırlar.

### 9.2b Çeviri hangi tarafta gösterilir

`message.translation` HEDEF dile çevrilmiş metindir ve hedef, mesajı
**okuyacak** tarafın dilidir. Bu yüzden her arayüz yalnız **karşı tarafın**
mesajında çeviriyi gösterir; kendi mesajında **orijinali** gösterir.

Bu kural bir tercih değil doğruluk meselesidir: 29 Ağu 2026'da widget
koşulsuz `translation.body` bastığı için ziyaretçi, kendi yazdığı İngilizce
cümleyi sayfayı tazeledikten sonra Türkçeye çevrilmiş buluyordu. Canlıda fark
edilmiyordu - soket mesajı çeviri bitmeden getirip orijinali basıyor, hata
ancak geçmiş yeniden çekilince ortaya çıkıyordu.

Sunucu tarafında ikinci bir kapı var: sağlayıcı kaynak dili hedefle **aynı**
bildirirse çeviri hiç saklanmaz (`ChatTranslationService`). Ziyaretçi dilini
seçmemişse ipucu boştur ve "aynı dil" ancak cevap geldikten sonra anlaşılır.

### 9.2b-2 `updated` işareti - imleci atla

Yayın gövdesinde `updated: true` varsa VAR OLAN bir mesaj değişmiştir (çeviri
yetişti, mesaj düzenlendi); yeni mesaj eklenmemiştir. İstemci o tur imleci
(`?after=`) ATLAMAK ZORUNDADIR: imleçli çekim zaten görülmüş bir mesajı bir
daha getirmez, dolayısıyla değişiklik ekrana hiç yansımaz.

29 Ağu 2026'da canlıda: ajan Türkçe yazdı, müşteriye önce Türkçesi düştü ve
İngilizce çevirisi ancak sayfa yenilenince geldi. Çeviri bilerek asenkrondur
(mesaj onu beklemez) ama tamamlandığında haber verilmezse ekranda yanlış dil
kalır.

Soketi olmayan istemciler aynı sonuca periyodik TAM turla ulaşır (widget: her
5. tur; ajan uygulaması: 30 sn).

### 9.2c Kapanmış konuşma geri açılmaz

Ziyaretçi sohbeti bitirdikten sonra paneli yeniden açtığında **sıfırdan
başlar**. Kapalı konuşma ne bootstrap'ten benimsenir ne de yoklama listesinden
seçilir (`status === 'open'` şartı); eski yazışma "bu sohbet kapatıldı"
bandıyla geri gelmez. `resolved` bunun DIŞINDADIR: onu ajan işaretler,
ziyaretçi hâlâ yazabilir.

### 9.3 Genel API

```
Signalbird.init({ appKey, baseUrl?, locale?, user?, identityHash?, debug? })
Signalbird.identify({ external_id?, identityHash?, email?, name?, phone?, attributes? })
Signalbird.chat.open() | close() | toggle() | isOpen()
Signalbird.chat.on('unread' | 'open' | 'close', fn) | off(event, fn)
Signalbird.push.register({ token, platform, provider?, external_id?, device_name?, app_version?, locale? })
Signalbird.destroy()
Signalbird.version
```

`identityHash` ve captcha davranışı: §15.

`<script data-app-key data-base-url? data-locale? data-external-id? data-identity-hash? data-debug?>` verilirse
widget kendini başlatır. Hiçbir genel çağrı ev sahibi sayfaya **istisna
fırlatmaz**; hata konsola yazılır ve yutulur. `init` öncesi kaydedilen
`on()` dinleyicileri ve `identify()` çağrısı başlatınca uygulanır.

### 9.4 Davranış

- **İyimser gönderim.** Mesaj `client_id` (UUID) ile anında listeye düşer;
  sunucu aynı `client_id` ile var olanı dönerse (200) yerel kopya onunla
  değiştirilir. Başarısızsa kabarcık kırmızıya döner, tıklayınca yeniden dener.
- **Uzunluk tavanı (2 Eyl 2026).** Tek mesaj en fazla
  `channel.chat.max_message_chars` karakter (varsayılan **420**) - iki taraf
  için de. Widget `maxlength` ile kırpar, son 60 karakterde sayaç gösterir ve
  tavan aşılıysa göndermez; sunucu da aynı tavanı uygular (422
  `MESSAGE_TOO_LONG`). Sayı SUNUCUDAN gelir, widget'a gömülü değildir.
- **Ekler** önce `POST …/{id}/attachments` (multipart `file`) ile yüklenir,
  sonra mesajla gönderilir. İzinli türler `channel.chat.attachment_mimes`
  ile gelir; varsayılan küme jpeg/png/gif/webp/avif + pdf + düz metin.
  **Joker `image/*` YOKTUR ve bu bir güvenlik kararıdır:** `image/svg+xml`
  betik çalıştırabilen bir belgedir, görsel değil. Boyut
  `app.chat.max_attachment_mb` (varsayılan 10). Sürükle-bırak ve panoya
  yapıştırma desteklenir; en fazla 5 dosya. MIME sunucuda dosyanın
  İÇERİĞİNDEN okunur - uzantı ya da istemci beyanı yetmez.
- **Yazıyor**: ilk tuşta `is_typing:true`, 2.5 s hareketsizlikte `false`;
  aynı yönde 4 s'den sık gönderilmez. Ajanın yazıyor durumu `agent_typing`
  alanından okunur.
- **Okundu**: panel açık ve sekme görünürken gelen mesajlar için
  `POST …/read {last_message_id}`; ✓ = gönderildi, ✓✓ = teslim/okundu (mavi).
- **Okunmamış**: balon rozeti + balonda sessiz nabız + sekme gizliyken
  `document.title` yanıp söner + (`app.chat.sound`) WebAudio bip.
- **Fark ettirme (2 Eyl 2026).** Üç ayrı sinyal, üç ayrı iş:
  *karşılama kartı* (`sb_teaser`) - ziyaretçi paneli bu tarayıcıda hiç
  açmadıysa 11 sn sonra bir kez, kapatılırsa bir daha çıkmaz;
  *mesaj önizlemesi* - panel kapalıyken gelen ajan mesajının gövdesi balonun
  üstünde 9 sn görünür (rozet "bir şey var" der, önizleme NE olduğunu söyler);
  *yaylanma* - yeni mesajda balon iki kez zıplar. `launcher_mode:'manual'`
  ise karşılama kartı hiç çizilmez.
- **Düzenle/sil** yalnız kendi mesajı ve 15 dk içinde; **tepki** emoji ile
  toggle; **yanıtla** alıntı gösterir.
- **Puanlama**: "Sohbeti bitir" → 1–5 yıldız + yorum → `rate` + `close`. Ajan
  çözdüyse (`resolved`) panel kapatılırken bir kez sorulur; aynı konuşma için
  tekrar sorulmaz (`localStorage['sb_rated_<id>']`).
- **Çalışma saatleri**: `within_hours=false` ise `offline_message` bandı.
- **Boş ekran**: form değil davet - marka avatarı, karşılama cümlesi, yanıt
  süresi vaadi ve `topics`ten türeyen hazır başlangıç çipleri (en fazla 4).
  Çipe dokunmak o metni MESAJ olarak gönderir ve konuşmayı açar.
- **Gruplama**: aynı gönderenin 5 dakika içindeki ardışık mesajları tek öbek -
  avatar ve saat yalnız öbeğin son satırında.
- **Dil iki ayrı şeydir (2 Eyl 2026).** `locale` alanında sunucuya ziyaretçinin
  HAM tarayıcı etiketi gider (`navigator.languages[0]`, örn. `de-DE`);
  widget'ın ARAYÜZ dili (`resolveLocale` → `tr`/`en`) bundan bağımsızdır ve
  sunucuya hiç gitmez. Daraltılmış değeri göndermek, Almanca bir tarayıcıyı
  sunucuya `en` diye tanıtıyor ve çeviri o dili hiç göremiyordu.
- **Bağlantılar**: gövdedeki `http(s)://` adresleri tıklanır yapılır. `innerHTML`
  KULLANILMAZ; parçalar düğüm olarak eklenir, yazılan hiçbir şey biçimlendirme
  olarak yorumlanmaz.
- **Mobil**: ≤640 px'de panel tam ekran (`100dvh`), güvenli alan boşlukları
  (`env(safe-area-inset-*)`), klavye açılınca panel `visualViewport` ile kısalır
  (kompozitör klavyenin üstünde kalır), arkadaki sayfa kaydırma kilidi altında,
  tepedeki tutamak aşağı sürüklenerek panel kapatılır, yazı alanı 16px
  (iOS altında sayfayı yakınlaştırır). **Dil**: `locale` → `app.chat.locale`
  → `navigator.language`; `tr` dışı her şey `en`.
- **Boyut**: < 40 KB gzip (ölçüm: `gzip -c dist/signalbird.js | wc -c`).

---

## 10. Yönetim (Management) istemcisi

Dördüncü değil **üçüncü sunucu yüzeyi**: müşterinin panelde tıklayarak yaptığı
her şeyi kodla yapar. Kanal (modül anahtarı) açar, olay akışını okur, sohbet
gelen kutusunu işler, push cihaz listesini okur.

**Bu bir ADMIN yüzeyi DEĞİLDİR.** Anahtar tek bir takıma bağlıdır ve yalnız o
takımın kayıtlarına dokunur; başka takımın kaydı 404 döner (varlık sızdırılmaz).
Kullanıcı yönetimi, faturalama, abonelik ve plan işlemleri SDK'da YOKTUR ve
olmayacaktır - onlar panelin ve şirket sahibinin işidir.

| Dil | Sınıf |
|---|---|
| Node | `SignalbirdManagement` (`signalbird`) |
| PHP | `Signalbird\Sdk\Management\ManagementClient` - Laravel: `Signalbird::management()` |
| Python | `signalbird.SignalbirdManagement` |
| Go | `signalbird.Management` |
| .NET | `Signalbird.Sdk.ManagementClient` |

### 10.1 Kurucu

Gönderim istemcisiyle (§8.1) **aynı** kuralları taşır: `sb_secret_live_` dışı
anahtar kurulum anında `WRONG_KEY_TYPE`, boş anahtar `NO_KEY`; `baseUrl`
serbest, sondaki `/` kırpılır; `timeout` 15 s; `throwOnError` varsayılan
`false`.

Kapsam (scope) yoktur (v2): gizli domain anahtarı Yönetim uçlarının hepsine
erişir; açık anahtar 403 `SECRET_KEY_REQUIRED` alır. Tek ek onay gömme
jetonudur (`can_issue_embed`, §10.4).

### 10.2 Sonuç biçimi

§8.2 ile birebir aynıdır - aynı zarf, aynı kod eşlemesi. İki yüzey aynı kapıyı
(`X-Signalbird-Key: sb_secret_live_…`) kullanır; hata kodlarının ayrışması müşterinin
tek bir hata işleyicisi yazmasını imkânsız kılardı.

### 10.3 Metot kümesi - 36 metot

Adlar diller arasında birebir aynıdır; her dil kendi yazım geleneğini korur
(`createModuleKey` / `create_module_key` / `CreateModuleKey` /
`CreateModuleKeyAsync` aynı metottur). Alan adları API ile aynıdır
(snake_case) - SDK yeniden adlandırmaz.

**Telsiz okuma + modül anahtarları (8)**

| Metot | HTTP |
|---|---|
| `radioSummary()` | `GET /v1/radio/summary` |
| `radioEvents(query?)` | `GET /v1/radio/events` |
| `listModuleKeys(module, query?)` | `GET /v1/modules/{module}/keys` |
| `getModuleKey(module, id)` | `GET /v1/modules/{module}/keys/{id}` |
| `createModuleKey(module, input)` | `POST /v1/modules/{module}/keys` |
| `updateModuleKey(module, id, input)` | `PATCH /v1/modules/{module}/keys/{id}` |
| `deleteModuleKey(module, id)` | `DELETE /v1/modules/{module}/keys/{id}` |
| `listModuleKeyDevices(module, id, query?)` | `GET …/keys/{id}/devices` |

`module` ∈ `logger` · `email` · `sms` · `push` · `chat`. Beş modülün gövdesi
aynıdır; ayrı metot kümeleri yazmak, altıncı modül geldiğinde altıncısını
yazmak demekti.

**Telsiz projesi/kanalı ve uygulama metotları v2'de KALDIRILDI** (16 metot).
Proje kavramını domain, kanal kavramını modül anahtarı devraldı; "uygulama"
diye ayrı bir kayıt yok. Anahtar döndürme de yok: döndürülen şey DOMAIN
anahtarıdır ve panelden yönetilir.

Modül anahtarının `key` alanı güncellemede **DEĞİŞTİRİLEBİLİR** (v1'de
değişmezdi): eski ad 30 gün daha kabul edilir (`previous_key`), böylece
üretimdeki kod bir sonraki deploya kadar kayıt kaybetmez. `keep_previous:
false` eski adı anında kapatır.

**Sohbet - ajan tarafı (27)**

| Metot | HTTP |
|---|---|
| `chatSummary()` · `chatUpdates()` | `GET /v1/chat/summary` · `/updates` |
| `listConversations(query?)` · `getConversation(id)` | `GET /v1/chat/conversations[/{id}]` |
| `listConversationMessages(id, query?)` | `GET …/{id}/messages` |
| `startConversation({visitor_id\|contact_id, body})` | `POST /v1/chat/conversations` |
| `updateConversation(id, input)` · `setConversationStatus(id, status)` | `PATCH …/{id}` · `POST …/{id}/status` |
| `assignConversation(id, userId?)` · `readConversation(id, lastId?)` · `setTyping(id, bool)` | `POST …/{id}/{assign\|read\|typing}` |
| `reply(id, input)` · `editChatMessage(id, mid, body)` · `deleteChatMessage(id, mid)` · `reactToChatMessage(id, mid, emoji)` | `…/{id}/messages…` |
| `getVisitor(id)` · `updateVisitor(id, input)` · `banVisitor(id)` | `/v1/chat/visitors/{id}…` |
| `listCannedReplies()` · `createCannedReply(input)` · `updateCannedReply(id, input)` · `deleteCannedReply(id)` | `/v1/chat/canned-replies…` |
| `listChatTriggers()` · `createChatTrigger(input)` · `updateChatTrigger(id, input)` · `deleteChatTrigger(id)` | `/v1/chat/triggers…` |
| `chatReport(range?)` - `7d` \| `30d` \| `90d` | `GET /v1/chat/reports` |

**Tetikleyiciler** ("şu olduğunda şunu yap") kural kaydıdır: üç olay
(`conversation.created`, `visitor.message`, `no_reply`), koşul listesi ve beş
eylem (`reply`, `internal_note`, `tag`, `priority`, `assign`). Otomatik yanıt
`system` göndericisiyle yazılır, ajan olarak DEĞİL - ajan gibi görünseydi
`first_response_at` damgası yalan söyler ve SLA raporu bozulurdu.

**Rapor** ortalama değil **ortanca + p90** döner ve veri yoksa süreler `null`
olur, `0` değil: "0 saniyede yanıtlıyoruz" rapor ekranındaki en tehlikeli
yalandır.

"Ajan" **anahtarı üreten kullanıcıdır**. Sahipsiz anahtar (miras kayıt) yazma
yapamaz: gelen kutusundaki her satırın bir sahibi olmalı, yoksa liste okunmaz
hâle gelir. `reply` içinde `is_internal: true` verilen mesaj bir iç nottur ve
ziyaretçiye **asla** gitmez.

**Uygulama metotları KALDIRILDI** (v2): sohbet widget'ı ve push kanalı birer
modül anahtarıdır - `listModuleKeys('chat')`, `listModuleKeys('push')`.


### 10.4 Gömme jetonu - kendi panelinizde Signalbird ekranı

| Metot | HTTP |
|---|---|
| `embedToken(input)` | `POST /v1/embed/tokens` |

Girdi: `module` (`chat` · `monitoring` · `campaigns` · `contacts` · `radio` ·
`messages` · `topics` · `members`), `user_id?`, `locale?`, `theme?`, `accent?`.
Dönen `url` doğrudan bir `<iframe>`'e verilir (ya da `signalbird/embed` yüzeyi
kullanılır, §13).

Üç kural:

- **120 saniye ve TEK KULLANIM.** Jeton URL'de gider; `Referer` başlığına ve
  sunucu loglarına düşer. Saklanmaz, istendiği an kullanılır.
- **Anahtar `embed:issue` kapsamı ister** ve bu kapsam geri-uyum listesinde
  yoktur. Sebebi: jeton 60 dakikalık bir **panel oturumuna** çevrilir ve o
  oturum, seçilen kullanıcının panelde yapabildiği her şeyi yapar. Dar
  kapsamlı bir anahtarın bunu üretebilmesi, kapsam kısıtını tek çağrıyla
  aşmak olurdu.
- **`user_id` takımın üyesi olmalıdır**; verilmezse anahtarın sahibi kullanılır.
  Yetkiler kişinin kendi yetkileridir, anahtarın değil.

Partner yüzeyindeki karşılığı `createEmbedToken` (§12): tek fark kimliğin
`user_external_id` ile verilmesidir.

### 10.5 Retry

Yoktur (§8.7 ile aynı ilke). Bir kanalı iki kez açmak ya da bir mesajı iki kez
göndermek, hiç yapmamaktan pahalıdır.

---

## 11. Uygulama (App) istemcisi - son kullanıcı

Müşterinin **müşterisi** için: canlı sohbet ve push cihaz kaydı. Açık uygulama
anahtarı (`sb_public_live_…`) taşır ve istemciye gömülür; güvenliği gizlilikten değil
kısıttan gelir - yalnız izinli kökenden çalışır ve yalnız ziyaretçinin KENDİ
verisine dokunur. Gönderim yapmaz, kişi listesi okumaz, kota harcamaz (konuşma
açmak hariç).

| Dil | Sınıf | Giriş |
|---|---|---|
| TypeScript | `SignalbirdApp`, `ChatSession` | `signalbird/app` |
| React / Next.js | `SignalbirdProvider`, `useChat` | `signalbird/react` |
| Vue 3 | `signalbirdPlugin`, `useChat` | `signalbird/vue` |
| Angular | `SignalbirdService`, `provideSignalbird` | `signalbird/angular` |
| React Native / Expo | `useNativeChat`, `asyncStorageAdapter` | `signalbird/react-native` |
| Swift (iOS) | `SignalbirdApp` | SPM `Signalbird` |
| Kotlin (Android) | `SignalbirdApp` | Maven `io.signalbird:signalbird-sdk` |
| Kod yazmadan | global `Signalbird` | `<script src=…/sdk/v1/signalbird.js>` (§9) |

### 11.1 Kimlik ve saklama

Üç başlık: `X-Signalbird-Key: sb_public_live_…`, `X-Signalbird-Module-Key: <kanal>`
ve `X-Signalbird-Visitor: <sır>`.
Sır **yalnız** `startSession` yanıtında döner.

**Kanal yola göre seçilir.** İstemci yapılandırması iki kanal taşır: `chatKey`
(`chat` modülü) ve `pushKey` (`push` modülü). `/v1/sdk/devices…` ve
`/v1/sdk/push/…` istekleri `pushKey`'i, geri kalan her `/v1/sdk/*` isteği
`chatKey`'i `X-Signalbird-Module-Key` olarak gönderir; ilgili kanal verilmemişse
başlık gönderilmez ve API 400 `MODULE_KEY_MISSING` döner. Kural bütün uygulama
istemcilerinde aynıdır (TypeScript `src/app/client.ts`, Swift ve Kotlin
`SignalbirdApp`; Swift/Kotlin 2.10.0'a kadar başlığı hiç göndermiyordu, yani
bu iki dille sohbet ve cihaz kaydı çalışmıyordu).

Her dil bir **saklama katmanı** ister ve bu isteğe bağlı değildir: sır cihazda
kalmazsa kullanıcı uygulamayı her açtığında sohbet geçmişini kaybeder.

| Dil | Varsayılan | Değiştirilebilir |
|---|---|---|
| TypeScript (web) | `localStorage` | `storage` seçeneği |
| React Native | - (verilmesi ZORUNLU) | `asyncStorageAdapter(AsyncStorage)` |
| Swift | `UserDefaults` | `SignalbirdStorage` uyarlaması (ör. Keychain) |
| Kotlin | bellek (yalnız test için) | `SharedPreferences` sarmalayıcısı |

Saklanan kayıt `{id, secret, appKey}` taşır. **`appKey` uyuşmazsa kayıt yok
sayılır**: uygulama anahtarı döndürüldüğünde eski sırla yapılan her çağrı 401
alırdı ve sohbet sessizce ölürdü. Sunucu `VISITOR_INVALID` (401) dönerse yerel
kimlik silinir ve bir sonraki çağrı yeni oturum açar.

### 11.2 Metot kümesi - 18 metot

| Metot | HTTP |
|---|---|
| `bootstrap()` | `POST /v1/sdk/bootstrap` |
| `startSession(input?)` · `identify(input)` · `signOut()` | `POST /v1/sdk/chat/session` · `/v1/sdk/identify` · (yerel) |
| `listConversations()` · `getConversation(id, {after?, limit?})` | `GET /v1/sdk/chat/conversations[/{id}]` |
| `startConversation({body, client_id})` · `sendMessage(convId, input)` | `POST …/conversations[/{id}/messages]` |
| `editMessage` · `deleteMessage` · `reactToMessage` | `…/{id}/messages/{mid}[…/reactions]` |
| `setTyping(id, bool)` · `markRead(id, lastId?)` | `POST …/{id}/typing` · `…/{id}/read` |
| `closeConversation(id)` · `rateConversation(id, rating, comment?)` | `POST …/{id}/close` · `…/{id}/rate` |
| `registerDevice(input)` · `unregisterDevice(token)` | `POST /v1/sdk/devices` · `DELETE …/{token}` |
| `socketAuth(socketId, channel)` | `POST /v1/sdk/chat/socket/auth` - canlı bağlantı kanal imzası. Ziyaretçinin oturumu yoktur; hangi kanalı dinleyebileceğine SUNUCU karar verir ve yalnız kendi `visitor.<id>` kanalını imzalar. Soket servisi kimseyi tanımaz, imzayı doğrular. Bağlantı başına bir kez çağrılır |
| `reportPushOpened(messageId)` | `POST /v1/sdk/push/opened` - bildirime dokunuldu; push'ta açılmayı YALNIZCA uygulama bilir (FCM/APNs "teslim ettim" der, "dokunuldu" demez). Bildirim yükündeki `data.sb_message_id` geri gönderilir |

`startSession`, `identify` ve `registerDevice` girdisi `identity_hash` taşıyabilir
(§15.2); ziyaretçi nesnesi `verified` ve `identity_verified` alanlarını, bootstrap
`captcha` alanını taşır ve uygulama yüzeyleri bunlara yalnız tolerans gösterir
(captcha göndermezler, §15.1).

`uploadAttachment` **sözleşmede yoktur**: dosya her platformda farklı bir tip
ister (`Blob` / `Data` / `Uri`) ve tek imzada birleşmiyor. Desteklendiği dilde
o dilin belgesinde durur.

### 11.3 Sohbet oturumu (`ChatSession`) - yalnız TypeScript

Ham uçların üstünde bir durum katmanı: mesaj listesi, okunmamış sayısı, yazıyor
durumu, iyimser gönderim ve yoklama merdiveni. React, Vue, Angular ve React
Native uyarlamaları **bu sınıfa abone olur** - dördünde aynı mantığı yeniden
yazmak, dört ayrı hata takımı üretmek demekti.

- **İyimser gönderim.** Mesaj `client_id` ile listeye ANINDA düşer; sunucu
  cevabı gelince yerel kopya onunla değiştirilir, başarısızsa `failed`
  işaretlenir.
- **Yoklama merdiveni** (§9.2 ile aynı): panel açıkken 3 s, kapalıyken
  20 s ×3 → 60 s ×2 → 180 s. Yeni veri merdiveni sıfırlar; arka plandaki
  sekme/uygulama tur atlar. WebSocket yoktur - imleçli yoklama bağlantı
  kopmasında kendi kendini toparlar ve mobil ağda pil yakmaz.
- **İmleç yalnız sunucu kimliğidir.** İyimser kayıtlar `after=` imlecine
  girmez; girseydi sunucu onları tanımaz ve liste boş dönerdi.

### 11.4 Hata davranışı

Hiçbir metot istisna FIRLATMAZ (kurucudaki anahtar denetimi hariç). Sohbet
balonunun hatası müşterinin ödeme sayfasını çökertmemeli - §9'daki widget
kuralının aynısı, artık dört dilde geçerli.

---

## 12. Partner istemcisi

**Beşinci yüzey.** Signalbird'ü kendi ürününün içinde satan sözleşmeli platform
(veribenim, submitcms) müşterisini bununla sağlar ve yetkilendirir.

| Dil | Sınıf |
|---|---|
| Node | `SignalbirdPartner` (`signalbird`) |
| PHP | `Signalbird\Sdk\Partner\PartnerClient` - Laravel: `Signalbird::partner()` |
| Python | `signalbird.SignalbirdPartner` |
| Go | `signalbird.Partner` |
| .NET | `Signalbird.Sdk.PartnerClient` |

Sunucu sözleşmesi: `signalbird.api/docs/PARTNER_PLATFORM_2026-08-20.md`.

### 12.1 Neden kuralın istisnası

`CLAUDE.md` "Admin yüzeyi OLMAYACAK: kullanıcı yönetimi, faturalama, abonelik,
plan, şirket/takım CRUD" der. Partner yüzeyi bunu **bilerek** deler.

Kural, müşterinin kendi anahtarıyla şirket açamaması içindi ve o kural
aynen duruyor: `sb_` anahtarı hâlâ tek takıma bağlıdır. Partner **farklı bir
taraftır** - sözleşmesi vardır, müşterisini kendi panelinden yönetir ve
Signalbird onun için bir alt sistemdir. Bu yüzden ayrı anahtar türü, ayrı
tablo, ayrı kapı taşır.

Partner **süper yönetici DEĞİLDİR**: yalnız KENDİ açtığı company'lere erişir;
başka partnerin ya da self-servis müşterinin kaydı **404** döner.

### 12.2 Kurucu

Gönderim (§8.1) ile aynı kurallar: `sb_secret_live_` dışı anahtar kurulum anında
`WRONG_KEY_TYPE`, boş anahtar `NO_KEY`; `baseUrl` serbest, sondaki `/` kırpılır;
`timeout` 15 s; `throwOnError` varsayılan `false`. Zarf ve kod eşlemesi §8.2 ile
birebir aynıdır.

Anahtar **tarayıcıya İNMEZ**. Gömme jetonunu partner'ın kendi sunucusu üretir;
tarayıcı yalnız o kısa ömürlü jetonu görür (§12.5).

### 12.3 Metot kümesi - 23 metot

| Alan | Metot |
|---|---|
| müşteri | `createCompany(input)` · `listCompanies(q?)` · `getCompany(ext)` · `updateCompany(ext, input)` · `suspendCompany(ext)` · `rotateKey(ext, 'api'\|'app')` |
| domain | `addDomain(companyExt, input)` · `listDomains(companyExt)` · `getDomain(ext)` · `verifyDomain(ext)` · `removeDomain(ext)` |
| izleme | `domainUptime(ext, range?)` · `companyUptime(companyExt, range?)` |
| modül | `listModules(companyExt)` · `grantModule(companyExt, input)` · `revokeModule(companyExt, module)` |
| kullanıcı | `createUser(companyExt, input)` · `listUsers(companyExt)` · `removeUser(companyExt, userExt)` |
| mesaj | `listMessages(companyExt, query?)` · `getMessage(companyExt, messageId)` · `messageSummary(companyExt, range?)` |
| gömme | `createEmbedToken(companyExt, input)` |

`range`: `24h` \| `7d` \| `30d` (uptime'da varsayılan `24h`, mesaj özetinde `7d`).

Mesaj uçları **salt okurdur** ve partner yüzeyinin tek okuma kümesidir
(signalbird.api/docs/MESSAGING_UNIFICATION_2026-08-25.md §5.1). Alıcı MASKELİ
döner, gövde hiç dönmez - gövde zaten saklanmıyor (`template_hash` + `vars`).

### 12.4 Idempotens

Her yazma işlemi partner'ın kendi kimliğiyle (`external_id`) yapılır ve
**idempotenttir**: aynı kimlikle ikinci çağrı yeni kayıt açmaz, `created:false`
ile var olanı döner. Partner'ın webhook'u iki kez tetiklenebilir, kuyruğu
yeniden deneyebilir - SDK bunu gizlemez, sunucu garanti eder.

`createCompany` yanıtındaki `keys` (`api_key`, `app_key`) **yalnız ilk
oluşturmada** gelir. Kaybedilirse `rotateKey` yenisini üretir; eskisini geri
veren yol yoktur.

### 12.5 Gömme jetonu

`createEmbedToken` 120 saniye yaşayan, **tek kullanımlık** bir jeton döner.
Tarayıcı `url` alanını `<iframe>`e koyar; panel ekranı partner'ın sayfasında
kabuğu olmadan çizilir.

Kısa ömür ve tek kullanım isteğe bağlı değildir: jeton URL'de gider, yani
tarayıcı geçmişine, sunucu loglarına ve `Referer` başlığına düşer.

### 12.6 TXT kuralı

`addDomain` ile açılan domain `verified_via:'partner'` ile doğar. Bu **izleme,
sohbet ve push** için yeter; **e-posta/SMS kampanyası** için yetmez
(`can_send_campaigns:false`). Yanıttaki `dns` kaydını yayınlayıp
`verifyDomain` çağırmak kapıyı açar.

Gerekçe: gönderim zarfı Signalbird havuzundan çıkar, yani itibar bizimdir.
"Bu domain adına gönderebilir" kararı partner'ın beyanına bırakılamaz.

### 12.7 Retry

Yoktur - §8.7 ile aynı ilke.

---

## 13. Gömme (Embed) yüzeyi - `signalbird/embed`

**Altıncı yüzey ve tek TARAYICI yüzeyi.** Partner, Signalbird panel ekranını
KENDİ panelinin içinde çalıştırır; ekranı yeniden yazmaz.

KARAR 2026-08-27 (Ahmet): *"submitcms paneline chat modülü yazmayalım, SDK
içinde doğrudan chat modülünü render edecek bir yapı geliştirelim; nereye
çakarsak orda çalışsın, Stripe sanal posu gibi."* Sonuç: ev sahibi bir `<div>`
verir, SDK gerisini yapar.

| Ortam | Erişim |
|---|---|
| npm | `import { createEmbed } from 'signalbird/embed'` |
| `<script>` | `Signalbird.embed({...})` (widget betiği; `init()` gerekmez) |

Diğer dillerde karşılığı **yoktur ve olmayacaktır**: bu yüzey DOM'a bağlıdır.
Sunucu tarafının payı jeton üretmektir (§12.5, `createEmbedToken`).

### 13.1 Sözleşme

```ts
const handle = createEmbed({
  module: 'chat',            // chat | monitoring | campaigns | contacts | radio | messages
  mint,                      // () => Promise<{url}>  - EV SAHİBİNİN SUNUCUSU
  theme: 'auto',             // auto | light | dark   (auto: ev sahibi sayfayı izler)
  locale: 'tr',
  accent: '#4f46e5',
  height: 'auto',            // 'auto' | number(px)
  minHeight: 640,
})

await handle.mount('#sb-chat')
```

`handle`: `mount(target)` · `refresh()` · `setTheme(t)` · `destroy()` ·
`on(event, fn)` / `off(...)` - olaylar `ready`, `error`, `height`.

### 13.2 Jetonu SDK üretmez

`mint` ev sahibinin kendi ucudur ve partner anahtarı orada kalır. SDK yalnız
sonucu okur; `{url}`, `{data:{url}}` ve düz string kabul edilir (partner'ın API
zarfını soyması gerekmesin diye).

Jeton **tek kullanımlıktır**: her `mount()` / `refresh()` / `setTheme()` YENİ
jeton alır. `url` seçeneği doğrudan verilirse yalnız ilk kurulum çalışır.

### 13.3 Yükseklik ve köken

Gömülü ekran `postMessage` ile `signalbird:ready` ve `signalbird:height`
bildirir. SDK gönderen çerçeveyi `event.source` ile doğrular - sayfadaki başka
bir iframe çerçeveyi büyütemez. `height:'auto'` bildirilen yüksekliği uygular,
`minHeight`in altına inmez.

### 13.4 Modül kapısı SDK'da DEĞİLDİR

Müşterinin o modülü satın alıp almadığını ev sahibinin satış kaydı bilir;
Signalbird de kendi yetki kaydını (`MODULE_DISABLED`, 403) uygular. SDK
üçüncü bir kapı koymaz, `mint` hatasının mesajını gösterir.

## 14. Sürüm bildirimi - `X-Signalbird-Sdk` (2.6.0)

Paketleri müşterinin kilit dosyası sabitler; Signalbird onları dışarıdan
güncelleyemez. Yapabildiği şey kimin eski sürümde olduğunu görmek ve haber
vermektir. Bunun için her dil, her istekte kendi sürümünü bildirir.
Sunucu tarafı: `signalbird.api` → `App\Services\SdkVersionService`.

### 14.1 İstek başlığı

```
X-Signalbird-Sdk: <platform>/<sürüm>
```

Sürüm kilitli `VERSION` dosyasındandır; elle yazılmaz (`sync-version.mjs`,
TypeScript'te tsup `define`). Platform adları sabittir:

| Platform | Kaynak |
|---|---|
| `node` | `src/node` (Telsiz, Gönderim, Yönetim, Partner) |
| `browser` | `src/browser` - `sendBeacon` başlık taşıyamadığı için `?sdk=browser/<sürüm>` |
| `app` | `src/app` ve üstüne oturan `react`, `vue`, `angular` (tarayıcıda) |
| `react-native` | `src/app`, `navigator.product === 'ReactNative'` iken |
| `widget` | `src/widget` (`signalbird.js`) |
| `php` · `python` · `go` · `dotnet` · `swift` · `kotlin` | ilgili `src/<dil>` |

Başlık kimlik DEĞİLDİR ve hiçbir kapıyı açmaz; eksik ya da bozuk olması
isteği düşürmez, API onu "sürüm bilinmiyor" sayar.

### 14.2 Yanıt başlıkları

Yayında bir SDK sürümü varsa her `domain-key` yanıtı şunları taşır:

```
Signalbird-Sdk-Latest: 2.7.0
Signalbird-Sdk-Status: current | outdated | unsupported
```

`unsupported`: kurulu sürüm, yayındaki sürümün `min_supported_version`
değerinden eski. Karşılaştırma sayısaldır (2.10.0 > 2.6.0). Tarayıcıdan
okunabilmeleri için API CORS'ta `exposed_headers` olarak açar.

### 14.3 Davranış

- `outdated` ya da `unsupported` görülünce SDK **süreç başına BİR KEZ**
  uyarı yazar: TS `console.warn`, PHP `error_log`, Python `signalbird`
  logger'ı, Go `log.Printf`, .NET `Console.Error`, Kotlin `System.err`,
  Swift yalnız `DEBUG` derlemede `print`.
- Uyarı **hata değildir**: istek sonucu değişmez, istisna fırlatılmaz,
  `throwOnError` bunu etkilemez.
- **Widget uyarı yazmaz.** CDN'den her zaman son sürümle gelir ve konsolu
  ziyaretçinindir; başlığı yine gönderir (önbellekte kalmış eski kopya görünsün).
- SDK sürüm yüzünden **isteği engellemez**. Desteklenmeyen sürümü reddetmek
  gerekirse bu karar sunucudadır.

### 14.4 Bildirim sunucudadır

Eski sürümdeki takıma panel bildirimi API'den gider (`php artisan
sdk:release <sürüm>`); SDK'nın buna katkısı yalnız başlıktır.

**Durum dile göredir (15 Eki 2026).** `sdk:release --platforms=swift,kotlin`
sürümün yalnız bu dilleri değiştirdiğini kaydeder. `Signalbird-Sdk-Latest` ve
`Signalbird-Sdk-Status` isteğin platformunu DEĞİŞTİREN en yeni sürüme göre
hesaplanır: 2.10.0 yalnız Swift/Kotlin'i değiştirdiyse `php/2.9.1` `current`
alır, `swift/2.9.1` `outdated`. Desteklenen taban (`min_supported`) dili
kapsayan bütün sürümlerin en yükseğidir. Panel şeridi ve bildirim dil başına
kurulu → son sürümü ve güncelleme komutunu gösterir. Sürüm
yayınlandıktan sonra `sdk:release` çalıştırılmazsa kimse haberdar olmaz:
yayın adımlarının parçasıdır (RELEASE.md).

---

## 15. Güvenlik: captcha ve kimlik doğrulaması (2.7.0)

Faz 5 (25 Eyl 2026). Açık anahtar (`sb_public_live_…`) sayfanın kaynağında
durur; onu kopyalayan biri kendi betiğinden ziyaretçi ve konuşma üretebilir,
ya da `external_id`'ye başkasının kimliğini yazıp o kişinin kişi kaydına ve
cihazlarına bağlanabilirdi. İki önlem, ikisi de sunucuda karar verir; SDK
yalnız gerekeni taşır. Sunucu tarafı: `signalbird.api` (aynı gün).

### 15.1 Captcha - Cloudflare Turnstile (yalnız widget)

`POST /v1/sdk/bootstrap` yanıtı üst düzeyde `captcha` taşır:

```json
"captcha": { "provider": "turnstile", "site_key": "0x4AAA…", "mode": "managed" }
```

`null` = gerekmez: kanalda kapalı, Origin taşımayan (mobil/uygulama) anahtar
ya da ziyaretçi zaten doğrulanmış (`verified`).

| Çağrı | Ne zaman jeton | Turnstile `action` |
|---|---|---|
| `POST /v1/sdk/chat/session` | ziyaretçi sırrı HENÜZ YOKSA (yeni ziyaretçi) | `chat_session` |
| `POST /v1/sdk/chat/conversations` | ziyaretçi `verified:false` ise | `chat_start` |

Jeton `X-Signalbird-Captcha: <jeton>` başlığıyla gider. **Jeton tek
kullanımlıktır**: her çağrı için yenisi alınır, biri ikinci isteğe taşınmaz.

Hatalar:

- 403 `CAPTCHA_REQUIRED` / `CAPTCHA_INVALID` → widget jeton alır ve aynı
  çağrıyı **BİR KEZ** yeniden dener. İkinci hata ziyaretçiye "kullanılamıyor"
  olarak düşer. (Bu, "istemcide otomatik retry yok" kuralının istisnası
  DEĞİLDİR: ilk istek sunucuda hiçbir şey yaratmadan reddedilmiştir; ikinci
  istek başka bir istektir.)
- 429 `CONVERSATION_RATE_LIMITED` → nazik, yerelleştirilmiş bir bant
  ("Kısa sürede çok fazla sohbet başlatıldı…"); yeniden deneme yok.

Widget kuralları:

- Betik (`https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit`)
  **tembel** yüklenir: yalnız `captcha` doluysa VE widget ilk kez
  AÇILDIĞINDA (ya da jeton gerçekten gerektiğinde). Sohbeti hiç açmayan
  ziyaretçiye üçüncü taraf betik indirilmez.
- Görünüm `interaction-only`: Cloudflare etkileşim istemedikçe ziyaretçi
  hiçbir şey görmez. İsterse kutu panelin İÇİNDE çizilir - Shadow DOM'a
  `<slot name="captcha">` ile yansıtılan, ev sahibi elemanın ışık-DOM
  çocuğu bir kaba (Turnstile iframe'i belge düzeyinde bulunabilsin diye).
- Captcha gerekiyorsa, sırrı olmayan ziyaretçi için panel hiç açılmadan
  (örn. `init({user})` ile) oturum AÇILMAZ; kimlik saklanır ve panel açılıp
  oturum gerçekten gerektiğinde gider.
- Betik yüklenemezse ya da jeton alınamazsa çağrı jetonsuz gider; sunucunun
  cevabı belirleyicidir. Hiçbir durumda ev sahibi sayfaya istisna fırlamaz.
- Widget bağımlılık almaz; Turnstile çalışma anında Cloudflare'den gelir.

**Uygulama yüzeyleri** (`src/app`, React/Vue/Angular/RN, Swift, Kotlin)
captcha GÖNDERMEZ: mobil anahtar Origin taşımaz ve sunucu onları muaf tutar.
Yalnız yeni alanlara (`captcha`, `verified`, `identity_verified`) tolerans
gösterirler. Aynı TS istemcisini tarayıcıda kullanan (`signalbird/react` vb.)
ve kanalında captcha açık olan müşteri, jetonu kendisi alıp `fetchImpl`
üzerinden başlığa ekleyebilir; SDK bunu kendisi yapmaz.

Ziyaretçi nesneleri iki alan kazanır: `verified` (captcha geçti) ve
`identity_verified` (geçerli `identity_hash` ile tanıtıldı).

### 15.2 Kimlik doğrulaması - `identity_hash`

`POST /v1/sdk/chat/session`, `POST /v1/sdk/identify` ve `POST /v1/sdk/devices`
`external_id`'nin yanında `identity_hash` kabul eder. Geçerli hash YOKSA
sunucu `external_id`/`email`'i **DOĞRULANMAMIŞ** sayar:

- kişi kaydına (contact) bağlama yapılmaz,
- cihaz, o kullanıcıya push hedefi olarak bağlanmaz,
- kanal ajanının araçları (tools) bu değerleri güvenilir ziyaretçi kimliği
  olarak değil, yalnız `visitor.unverified` altında görür.

Algoritma (her dilde birebir):

```
key           = lowercase_hex( SHA-256( sb_secret_live_… ) )
identity_hash = lowercase_hex( HMAC-SHA256( key, trim(external_id) ) )
```

**Kırpma kuralı:** imzalanan değer `external_id`'nin baştaki ve sondaki
boşluklardan arındırılmış hâlidir. Sunucu gelen metni her zaman kırpılmış alır
(Laravel `TrimStrings`); kırpmadan imzalayan istemcinin, boşluklu bir kimlikte
imzası tutmazdı. Beş dilin yardımcısı da kırpar. İstemci yüzeyleri
(`external_id` gönderen widget/app) değeri olduğu gibi gönderebilir.

Anahtar gizli anahtarın KENDİSİ değil SHA-256 özetidir: sunucu anahtarı düz
saklamaz, yalnız özetini tutar. Hash **sunucuda** üretilir ve sayfaya
kullanıcının `external_id`'siyle birlikte yazılır; gizli anahtar asla
istemciye inmez.

Test vektörü:

```
secret        = sb_secret_live_example0000000000
external_id   = user_42
key           = 39bc3cee186b40c7fea73ca718c319410505088f071a51b21957bce00266396e
identity_hash = b802f38c59cb0f0c9283d6a8091c692c6c70db549acab1083c630426e2916258
```

**Sunucu yardımcıları** (gizli anahtarı tutan istemcide, Telsiz istemcisiyle
aynı sınıf - ayrı kurulum gerekmez):

| Dil | Çağrı |
|---|---|
| Node | `new SignalbirdClient({domainKey}).identityHash(externalId)` |
| PHP | `Signalbird::identityHash($externalId)` (cephe + `SignalbirdClient::identityHash`) |
| Python | `client.identity_hash(external_id)` |
| Go | `client.IdentityHash(externalID)` |
| .NET | `client.IdentityHash(externalId)` (senkron; `Async` soneki yok) |

`check-parity.mjs` bu metodu ayrı bir küme olarak (Kimlik, 1 metot) denetler.

**İstemci yüzeyleri** hash'i taşır, üretmez:

| Yüzey | Nasıl |
|---|---|
| Widget | `init({ user: {external_id}, identityHash })`, `identify({ external_id, identityHash })` (`identity_hash` da kabul), `<script data-external-id data-identity-hash>` |
| `signalbird/app` ve uyarlamalar | `startSession` / `identify` / `registerDevice` girdisinde `identity_hash` (ya da `identityHash`) |
| Swift | sözlük girdisinde `"identity_hash"`; `registerDevice(…, identityHash:)` |
| Kotlin | map girdisinde `"identity_hash"`; `registerDevice(…, identityHash =)` |

Widget, bildiği hash'i `session`, `identify` ve `push.register` çağrılarına
kendisi ekler (push girdisinde `external_id` aynıysa).

### 15.3 Kimlik iddiası kanıtlanır; çıkışta `reset()` (2.8.0, 2.8.1)

25 Eyl 2026 güvenlik düzeltmesi. Ürün kullanıcıyı çıkış yaptırdığında
tarayıcıdaki ziyaretçi sırrı (`localStorage['sb_visitor']`) kalıyordu;
kimliksiz gelen sonraki oturum sunucuda doğrulamayı ve eski `external_id`'yi
koruyor, kanal ajanının araçlarına "doğrulanmış kullanıcı A" gidiyordu. Aynı
tarayıcıyı kullanan sonraki kişi A'nın hesap bilgisini sorabiliyordu.

**Sunucu** (`signalbird.api`, `ChatService::requireFreshIdentity`, 2.8.1 ile
netleşti): doğrulanmış ziyaretçinin `session` ya da `bootstrap` isteği FARKLI
bir `external_id` taşıyorsa ya da aynı `external_id`'yi geçerli
`identity_hash` olmadan taşıyorsa (gizli anahtarlı istek hariç) doğrulama ve
bağlı kimlik (`external_id`, e-posta, ad, telefon, kişi bağı) düşer.
**Kimlik taşımayan istek ziyaretçiye DOKUNMAZ**: uygulama SDK'ları açılışta
sırrı kimliksiz gönderir; her açılışta doğrulamayı silmek onları bozardı.

**Widget:**

- `bootstrap` gövdesine bilinen kullanıcının `external_id` + `identity_hash`'i
  eklenir (yalnız ikisi birlikte biliniyorsa).
- İmzalı kimlikle doğrulanmış ziyaretçi yerelde `identified_as` ile işaretlenir.
  Sonraki `init` BAŞKA bir `external_id` ile gelirse o sır kullanılmaz; yeni
  anonim ziyaretçi açılır. Kimliksiz `init` dokunmaz (belgelenen "önce init,
  sonra identify()" düzeni her sayfada kimliksiz init'tir).
- **`Signalbird.reset()`**: ziyaretçi sırrını, konuşma durumunu ve bilinen
  kimliği siler, widget'ı aynı anahtar/kanalla ANONİM olarak yeniden kurar.
  Sayfa içi (`inline`) sohbetler kaldırılır; gerekiyorsa yeniden çağrılır.

**Uygulama istemcileri** (`signalbird/app`, Kotlin, Swift): `bootstrap()`
isteğe bağlı `external_id` + `identity_hash` alır (Kotlin/Swift
`bootstrap(externalId, identityHash)`); çıkışta `signOut()`.

**Ürünlerin yükümlülüğü:** kullanıcı çıkış yaptığında `Signalbird.reset()`
ÇAĞRILIR (uygulama istemcisinde `client.signOut()`). **Çıkışı ancak istemci
yapabilir**: sunucu kimliksiz isteği anonim ziyaretçiden ayıramaz. `reset()`
çağrılmazsa aynı tarayıcıdaki sonraki kişi önceki kullanıcının sohbet
geçmişini ve doğrulanmış ziyaretçisini devralır.

**2.8'den eski widget (`reset()` yok):** ürünler 2.8.1'e YÜKSELTMELİDİR.
Eski widget çıkışta sırrı silmez, ziyaretçi işaretini tutmaz ve açılışta
kimlik göndermez; sunucu yalnız farklı ya da imzasız kimlik iddiasında
kimliği siler. Yükseltene kadar ürün çıkışta `localStorage['sb_visitor']`
anahtarını kendisi silmelidir.

```js
async function logout() {
  await api.logout();
  window.Signalbird?.reset();
}
```
