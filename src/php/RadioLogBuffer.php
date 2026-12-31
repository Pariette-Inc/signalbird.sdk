<?php

namespace Signalbird\Sdk;

/**
 * Log satırlarının tamponu: biriktirir, zamanında gönderir, kaybı söyler.
 *
 * `SignalbirdLogHandler` satırları buraya verir. Monolog'a bağlı DEĞİLDİR:
 * kurallar burada durur ki Monolog ve Laravel olmadan sınanabilsin.
 *
 * ── TAMPON NE ZAMAN BOŞALIR ───────────────────────────────────────────────
 *
 *  1. `error` ya da `critical` satır yazılınca: hemen. Hata tamponda beklemez.
 *  2. Tampon 100 satıra ulaşınca (toplu ucun sınırı).
 *  3. Yeni satır yazılırken en eski satır 10 saniyeden yaşlıysa. Uzun süren
 *     komutlar için.
 *  4. `flush()` çağrılınca: istek sonu, iş sonu (`flushAll()`), kapanış.
 *
 * 2.11.0'a kadar yalnız 2 ve 4 vardı. Uzun yaşayan kuyruk işçisinde (Horizon)
 * istek sonu yoktur; bir işin satırları sonraki işe ya da işçi durana kadar
 * bellekte kalıyordu. Ölçüldü: bir siparişin logu beş gün sonra geldi.
 *
 * ── GÖNDERİLEMEYEN SATIR SESSİZCE KAYBOLMAZ ───────────────────────────────
 *
 * Gönderim uygulamayı asla düşürmez. Ama paket gönderilemezse PHP'nin
 * `error_log`'una TEK satır yazılır: kaç satır, hangi seviyeler, hangi kod.
 * Mesaj gövdesi ve bağlam yazılmaz (kişisel veri taşıyabilir).
 *
 * Yeniden deneme yalnız BİR kez ve yalnız isteğin sunucuya hiç ulaşmadığı
 * kesinse yapılır (ad çözülemedi, bağlantı kurulamadı). Zaman aşımında ve
 * sunucu hatasında denenmez: kayıt yazılmış olabilir, ikinci gönderim aynı
 * alarmı iki kez çaldırır (CONTRACT §7).
 *
 * ── TELSİZ'E ULAŞILAMIYORSA UYGULAMA BEKLETİLMEZ ──────────────────────────
 *
 * Paket gönderilemezse 30 saniye boyunca "hemen gönder" kuralları (1 ve 3)
 * durur; satırlar birikir ve 2 ya da 4 ile gider. Yoksa arka arkaya gelen her
 * hata satırı ayrı bir zaman aşımı bekler ve isteği dakikalarca tutardı.
 * Kuyruk işinin sonundaki boşaltma da bu süreye uyar (`flushAll(false)`):
 * yoksa kesinti boyunca her iş, bitince bir zaman aşımı beklerdi. İstek sonu,
 * işçinin durması ve elle `flush()` süreye bakmaz.
 *
 * ── ANAHTAR YOKSA SESSİZDİR ───────────────────────────────────────────────
 *
 * `SIGNALBIRD_DOMAIN_KEY` boşsa (yerel geliştirme, testler) Telsiz bilerek
 * kapalıdır: satırlar atılır, hiçbir şey yazılmaz. İstemci başka bir sebeple
 * kurulamıyorsa (yanlış anahtar türü) bu süreç başına bir kez söylenir.
 */
class RadioLogBuffer
{
    /** Telsiz'in toplu ucunun tek çağrıda aldığı en fazla olay. */
    public const FLUSH_AT = 100;

    /** En eski satır bundan yaşlıysa yeni satır yazılırken tampon boşalır (saniye). */
    public const MAX_AGE_SECONDS = 10;

    /** Başarısız gönderimden sonra "hemen gönder" kurallarının durduğu süre (saniye). */
    public const BACKOFF_SECONDS = 30;

    /** Bu seviyeler tamponda beklemez. */
    private const IMMEDIATE_LEVELS = ['error', 'critical'];

    /** Müşteri kanalı kapatmıştır: satır bilerek yazılmaz, kayıp sayılmaz. */
    private const EXPECTED_ROW_CODES = ['MODULE_KEY_DISABLED'];

    /**
     * Yaşayan bütün tamponlar. WeakMap nesneyi hayatta tutmaz: tampon
     * bırakılınca kayıt da gider, bellek sızmaz.
     *
     * @var \WeakMap<self, true>|null
     */
    private static ?\WeakMap $live = null;

    /** "İstemci kurulamadı" süreç başına bir kez yazılır. */
    private static bool $warnedNoClient = false;

    /** @var list<array<string, mixed>> */
    private array $events = [];

    /** En eski bekleyen satırın tampona girdiği an (saniye). */
    private ?float $oldestAt = null;

    /** Son başarısız gönderimin anı (saniye); başarılı gönderimde silinir. */
    private ?float $failedAt = null;

    /** Gönderim sürerken yeni gönderim başlamaz (iç içe çağrı koruması). */
    private bool $sending = false;

    /** @var (callable(list<array<string, mixed>>): mixed)|null */
    private $sender;

    /** @var (callable(): float)|null */
    private $clock;

    /** @var (callable(string): void)|null */
    private $reporter;

    /**
     * Üç parametre de testler içindir; verilmezse gerçek davranış geçerlidir.
     *
     * @param  (callable(list<array<string, mixed>>): mixed)|null  $sender  Paketi gönderir; `SignalbirdClient::batch` sonucunu döner.
     * @param  (callable(): float)|null  $clock  Şimdiki zaman, saniye.
     * @param  (callable(string): void)|null  $reporter  Kayıp satırını yazar.
     */
    public function __construct(?callable $sender = null, ?callable $clock = null, ?callable $reporter = null)
    {
        $this->sender = $sender;
        $this->clock = $clock;
        $this->reporter = $reporter;

        self::$live ??= new \WeakMap();
        self::$live[$this] = true;
    }

    /**
     * Bir satırı tampona koyar; gerekiyorsa tamponu boşaltır.
     *
     * @param  array{key: string, message: string, level?: ?string, context?: ?array, occurred_at?: ?string}  $event
     */
    public function add(array $event): void
    {
        $now = $this->now();

        $this->events[] = $event;
        $this->oldestAt ??= $now;

        if (count($this->events) >= self::FLUSH_AT) {
            $this->flush();

            return;
        }

        // Telsiz'e az önce ulaşılamadı: her satırda yeniden beklemeyiz.
        if ($this->backingOff($now)) {
            return;
        }

        if (in_array($event['level'] ?? null, self::IMMEDIATE_LEVELS, true)
            || $now - $this->oldestAt >= self::MAX_AGE_SECONDS) {
            $this->flush();
        }
    }

    /**
     * Bekleyen satırları gönderir. Asla istisna fırlatmaz.
     *
     * `$force = false`: Telsiz'e az önce ulaşılamadıysa (son 30 saniye)
     * gönderim denenmez, satırlar tamponda kalır. Sık çağrılan yerler içindir
     * (her kuyruk işinin sonu).
     */
    public function flush(bool $force = true): void
    {
        // Gönderim sırasında yazılan satır tamponda kalır, sonraki boşaltmada
        // gider. Burada yeniden gönderime girilseydi döngü sonsuz olabilirdi.
        if ($this->sending || $this->events === []) {
            return;
        }

        if (! $force && $this->backingOff($this->now())) {
            return;
        }

        $events = $this->events;
        $this->events = [];
        $this->oldestAt = null;
        $this->sending = true;

        try {
            foreach (array_chunk($events, self::FLUSH_AT) as $chunk) {
                $this->send($chunk);
            }
        } catch (\Throwable) {
            // Log gönderememek uygulamayı öldürmez.
        } finally {
            $this->sending = false;
        }
    }

    /** Bekleyen satır sayısı. */
    public function count(): int
    {
        return count($this->events);
    }

    /**
     * Yaşayan bütün tamponları boşaltır. Kuyruk işinin sonunda çağrılır.
     * Hiç tampon yoksa hiçbir şey yapmaz; asla istisna fırlatmaz.
     * `$force` için `flush()` açıklamasına bakın.
     */
    public static function flushAll(bool $force = true): void
    {
        if (self::$live === null) {
            return;
        }

        // Önce kopya: boşaltma sırasında liste değişebilir.
        $buffers = [];

        foreach (self::$live as $buffer => $_) {
            $buffers[] = $buffer;
        }

        foreach ($buffers as $buffer) {
            try {
                $buffer->flush($force);
            } catch (\Throwable) {
                // Bir tamponun hatası diğerlerini durdurmaz.
            }
        }
    }

    /** @param  list<array<string, mixed>>  $chunk */
    private function send(array $chunk): void
    {
        $outcome = $this->attempt($chunk);

        if ($outcome['retryable']) {
            $outcome = $this->attempt($chunk);
        }

        if ($outcome['code'] !== null) {
            $this->failedAt = $this->now();

            if (! $outcome['silent']) {
                $this->report($chunk, count($chunk), $outcome['code']);
            }

            return;
        }

        $this->failedAt = null;

        // İstek ulaştı; sunucu bazı satırları yazmamış olabilir (kota gibi).
        // Bunlar yeniden denenmez (CONTRACT §7), yalnız söylenir.
        $rejected = [];
        $codes = [];

        foreach ($outcome['results'] as $index => $row) {
            if (! is_array($row) || ($row['ok'] ?? true) !== false) {
                continue;
            }

            $code = (string) ($row['code'] ?? 'UNKNOWN');

            if (in_array($code, self::EXPECTED_ROW_CODES, true) || ! isset($chunk[$index])) {
                continue;
            }

            $rejected[] = $chunk[$index];
            $codes[$code] = ($codes[$code] ?? 0) + 1;
        }

        if ($rejected !== []) {
            $this->report($rejected, count($chunk), $this->tally($codes));
        }
    }

    /**
     * Paketi bir kez gönderir.
     *
     * @param  list<array<string, mixed>>  $chunk
     * @return array{code: ?string, retryable: bool, silent: bool, results: array<int|string, mixed>}  `code` null ise istek sunucuya ulaştı ve kabul edildi.
     */
    private function attempt(array $chunk): array
    {
        $failed = fn (string $code, bool $retryable = false, bool $silent = false) => [
            'code' => $code, 'retryable' => $retryable, 'silent' => $silent, 'results' => [],
        ];

        $sender = $this->sender;

        if ($sender === null) {
            try {
                $client = app(SignalbirdClient::class);
            } catch (\Throwable $e) {
                // Boş anahtar: Telsiz bilerek kapalı, sessiz. Başka sebep
                // (yanlış anahtar türü, Laravel yok) bir kez söylenir.
                $code = $e instanceof SignalbirdException ? ($e->getErrorCode() ?? 'NO_CLIENT') : 'NO_CLIENT';
                $silent = $code === 'NO_KEY' || self::$warnedNoClient;
                self::$warnedNoClient = self::$warnedNoClient || $code !== 'NO_KEY';

                return $failed($code, false, $silent);
            }

            $sender = fn (array $events) => $client->batch($events);
        }

        try {
            $result = $sender($chunk);
        } catch (\Throwable $e) {
            // `throwOnError` açık bir istemci.
            return $failed($e instanceof SignalbirdException ? ($e->getErrorCode() ?? 'UNKNOWN') : 'EXCEPTION');
        }

        if (is_array($result) && ($result['ok'] ?? true) === false) {
            return $failed((string) ($result['code'] ?? 'UNKNOWN'), ($result['retryable'] ?? false) === true);
        }

        return [
            'code' => null,
            'retryable' => false,
            'silent' => false,
            'results' => is_array($result) && is_array($result['results'] ?? null) ? $result['results'] : [],
        ];
    }

    /**
     * Kayıp satırı: yalnız sayı, seviye ve kod. Mesaj ve bağlam YAZILMAZ.
     *
     * @param  list<array<string, mixed>>  $lost
     */
    private function report(array $lost, int $total, string $reason): void
    {
        $levels = [];

        foreach ($lost as $event) {
            $level = (string) ($event['level'] ?? 'default');
            $levels[$level] = ($levels[$level] ?? 0) + 1;
        }

        $line = sprintf(
            '[signalbird] %d/%d log satırı Telsiz\'e yazılamadı (%s). Seviyeler: %s.',
            count($lost),
            $total,
            $reason,
            $this->tally($levels),
        );

        try {
            if ($this->reporter !== null) {
                ($this->reporter)($line);
            } else {
                error_log($line);
            }
        } catch (\Throwable) {
            // Kaybı yazamamak da uygulamayı öldürmez.
        }
    }

    /** @param  array<string, int>  $counts */
    private function tally(array $counts): string
    {
        ksort($counts);

        return implode(', ', array_map(
            fn (string $name, int $count) => "{$name}={$count}",
            array_keys($counts),
            $counts,
        ));
    }

    private function backingOff(float $now): bool
    {
        return $this->failedAt !== null && $now - $this->failedAt < self::BACKOFF_SECONDS;
    }

    private function now(): float
    {
        return $this->clock !== null ? (float) ($this->clock)() : microtime(true);
    }
}
