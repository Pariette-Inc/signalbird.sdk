<?php

namespace Signalbird\Sdk;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Laravel/Monolog kanalı - uygulamanın log akışı Telsiz'e.
 *
 * `config/logging.php` içine:
 *
 *   'signalbird' => [
 *       'driver' => 'monolog',
 *       'handler' => \Signalbird\Sdk\SignalbirdLogHandler::class,
 *       'with' => ['key' => 'laravel', 'level' => 'info'],
 *   ],
 *
 * Sonra `LOG_STACK=single,signalbird`. Mevcut `Log::error()` satırları
 * değişmeden çalışır; ayrı bir çağrı yazılmaz.
 *
 * ── TOPLANIR, AMA BEKLETİLMEZ ─────────────────────────────────────────────
 *
 * Her satırı anında POST etmek, tek bir isteği onlarca HTTP çağrısına
 * çevirirdi: `debug` seviyesinde bu, sayfanın kendisinden uzun sürer.
 * Kayıtlar bellekte birikir ve `batch()` ile tek çağrıda gider. Tampon şu
 * anlarda boşalır (kurallar `RadioLogBuffer` içindedir):
 *
 *   1. `error` ve üstü satırda: hemen. Hata tamponda beklemez.
 *   2. Tampon 100 satıra ulaşınca (toplu ucun sınırı).
 *   3. Yeni satır yazılırken en eski satır 10 saniyeden yaşlıysa.
 *   4. İstek biterken (Monolog `close()`'u kapanışta çağırır).
 *   5. Her kuyruk işinin sonunda: `SignalbirdServiceProvider` iş olaylarını
 *      dinler ve `flushAll()` çağırır. Kuyruk işçisi uzun yaşar, "istek sonu"
 *      yoktur; bu olmadan bir işin satırları günlerce bellekte kalıyordu.
 *
 * Her satır kendi zamanını taşır (`occurred_at`, Monolog kaydının zamanı):
 * tampon geç boşalsa da panel olayın olduğu saati gösterir.
 *
 * Arka plan iş parçacığı YOKTUR (SDK kuralı): gönderim yine aynı süreçte olur.
 *
 * ── HATA YUTULUR AMA SÖYLENİR ─────────────────────────────────────────────
 *
 * Log gönderememek, asıl işin (ödeme, kayıt) çökmesi için geçerli bir sebep
 * değildir: bu sınıf asla istisna fırlatmaz. Gönderilemeyen paket için PHP'nin
 * `error_log`'una tek satır yazılır (sayı, seviye, kod; mesaj gövdesi yok).
 */
class SignalbirdLogHandler extends AbstractProcessingHandler
{
    private RadioLogBuffer $buffer;

    /**
     * `key`, `level`, `bubble` adları `config/logging.php` içindeki `with`
     * dizisinden adla gelir; değiştirilmez. `$buffer` testler içindir.
     */
    public function __construct(
        private string $key = 'laravel',
        int|string|Level $level = Level::Error,
        bool $bubble = true,
        ?RadioLogBuffer $buffer = null,
    ) {
        parent::__construct($level, $bubble);

        $this->buffer = $buffer ?? new RadioLogBuffer();
    }

    protected function write(LogRecord $record): void
    {
        $this->buffer->add([
            'key' => $this->key,
            'message' => $record->message,
            'level' => $this->mapLevel($record->level),
            'context' => $record->context ?: null,
            'occurred_at' => RadioPayload::occurredAt($record->datetime),
        ]);
    }

    /** Monolog kapanışta çağırır; `Log::` kullanan her istekte bir kez çalışır. */
    public function close(): void
    {
        $this->flush();

        parent::close();
    }

    /** Bekleyen satırları şimdi gönderir. Asla istisna fırlatmaz. */
    public function flush(): void
    {
        // Kurucu yarıda kaldıysa (geçersiz seviye) tampon yoktur.
        if (isset($this->buffer)) {
            $this->buffer->flush();
        }
    }

    /**
     * Yaşayan BÜTÜN log kanallarının tamponunu boşaltır.
     *
     * Uzun yaşayan süreçte (kuyruk işçisi, kendi döngünüz) işin sonunda
     * çağırın. Laravel kuyruğu için gerekmez: servis sağlayıcı iş olaylarını
     * kendisi dinler. Hiç kanal kurulmadıysa hiçbir şey yapmaz.
     *
     * `$force = false`: Telsiz'e son 30 saniyede ulaşılamadıysa denemez,
     * satırlar bekler. Çok sık çağırıyorsanız bunu kullanın.
     */
    public static function flushAll(bool $force = true): void
    {
        RadioLogBuffer::flushAll($force);
    }

    public function __destruct()
    {
        $this->flush();
    }

    /**
     * Monolog seviyeleri Telsiz seviyelerine eşlenir. `emergency`/`alert` gibi
     * ayrımlar korunmaz: Telsiz'de beş seviye vardır ve fazlası kanal ayarını
     * karmaşıklaştırmaktan başka işe yaramaz.
     */
    private function mapLevel(Level $level): string
    {
        return match (true) {
            $level->value >= Level::Critical->value => 'critical',
            $level->value >= Level::Error->value => 'error',
            $level->value >= Level::Warning->value => 'warn',
            $level->value >= Level::Info->value => 'info',
            default => 'debug',
        };
    }
}
