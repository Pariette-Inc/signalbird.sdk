<?php

namespace Signalbird\Sdk\Tests;

use PHPUnit\Framework\TestCase;
use Signalbird\Sdk\RadioLogBuffer;
use Signalbird\Sdk\SignalbirdException;

/**
 * Log tamponu: satır ne zaman gider, gönderilemezse ne olur.
 *
 * Sınanan şey sayaç değil, satırın GERÇEKTEN gönderene ulaşmasıdır. Eski
 * tampon yalnız istek sonunda boşalıyordu; kuyruk işçisinde istek sonu
 * olmadığı için bir siparişin logu beş gün bellekte kaldı ve bunu hiçbir test
 * yakalamadı.
 */
class RadioLogBufferTest extends TestCase
{
    /** @var list<list<array<string, mixed>>> Gönderene ulaşan paketler. */
    private array $sent = [];

    /** @var list<string> `error_log` yerine toplanan kayıp satırları. */
    private array $reported = [];

    private float $now = 1000.0;

    /** @var list<mixed> Sıradaki gönderimlerin sonucu; boşsa hepsi kabul edilir. */
    private array $answers = [];

    protected function setUp(): void
    {
        // Önceki testten kalan tamponlar `flushAll()` sayımını bozmasın.
        gc_collect_cycles();
    }

    private function buffer(): RadioLogBuffer
    {
        return new RadioLogBuffer(
            function (array $events) {
                $this->sent[] = $events;
                $answer = array_shift($this->answers);

                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer ?? ['accepted' => count($events), 'total' => count($events), 'results' => [], 'ok' => true];
            },
            fn () => $this->now,
            function (string $line) {
                $this->reported[] = $line;
            },
        );
    }

    private function line(string $level, string $message = 'x'): array
    {
        return ['key' => 'laravel', 'message' => $message, 'level' => $level, 'context' => null];
    }

    public function test_bilgi_satiri_tamponda_bekler(): void
    {
        $buffer = $this->buffer();

        $buffer->add($this->line('info'));
        $buffer->add($this->line('warn'));
        $buffer->add($this->line('debug'));

        $this->assertSame([], $this->sent);
        $this->assertSame(3, $buffer->count());
    }

    /** Hata satırı tamponda beklemez; önceki satırlar da sırasıyla aynı pakette gider. */
    public function test_hata_satiri_hemen_gider(): void
    {
        foreach (['error', 'critical'] as $level) {
            $this->sent = [];
            $buffer = $this->buffer();

            $buffer->add($this->line('info', 'iş başladı'));
            $buffer->add($this->line($level, 'ödeme düştü'));

            $this->assertCount(1, $this->sent, "{$level} satırı beklememeli.");
            $this->assertSame(['iş başladı', 'ödeme düştü'], array_column($this->sent[0], 'message'));
            $this->assertSame(0, $buffer->count());
        }
    }

    public function test_tampon_100_satirda_bosalir(): void
    {
        $buffer = $this->buffer();

        for ($i = 0; $i < 100; $i++) {
            $buffer->add($this->line('info'));
        }

        $this->assertCount(1, $this->sent);
        $this->assertCount(100, $this->sent[0]);
        $this->assertSame(0, $buffer->count());
    }

    /** Yaş koruması: en eski satır 10 saniyeden yaşlıysa yeni satır tamponu boşaltır. */
    public function test_en_eski_satir_10_saniyeyi_gecince_tampon_bosalir(): void
    {
        $buffer = $this->buffer();

        $buffer->add($this->line('info', 'bir'));

        $this->now += 9.9;
        $buffer->add($this->line('info', 'iki'));
        $this->assertSame([], $this->sent, 'Süre dolmadan gönderilmemeli.');

        $this->now += 0.2;
        $buffer->add($this->line('info', 'üç'));

        $this->assertCount(1, $this->sent);
        $this->assertSame(['bir', 'iki', 'üç'], array_column($this->sent[0], 'message'));

        // Sayaç yeni tamponla baştan başlar.
        $this->now += 5;
        $buffer->add($this->line('info', 'dört'));
        $this->assertCount(1, $this->sent);
    }

    /** Kuyruk işinin sonu: yaşayan bütün tamponlar boşalır. */
    public function test_flush_all_butun_tamponlari_bosaltir(): void
    {
        $first = $this->buffer();
        $second = $this->buffer();
        $empty = $this->buffer();

        $first->add($this->line('info', 'birinci kanal'));
        $second->add($this->line('warn', 'ikinci kanal'));

        RadioLogBuffer::flushAll();

        $this->assertCount(2, $this->sent, 'Boş tampon istek üretmemeli.');
        $this->assertSame(['birinci kanal', 'ikinci kanal'], array_merge(
            array_column($this->sent[0], 'message'),
            array_column($this->sent[1], 'message'),
        ));
        $this->assertSame(0, $first->count() + $second->count() + $empty->count());

        // İkinci çağrı aynı satırları yeniden göndermez.
        RadioLogBuffer::flushAll();
        $this->assertCount(2, $this->sent);
    }

    /** Kayıt nesneyi hayatta tutmaz: bırakılan tampon listeden düşer. */
    public function test_birakilan_tampon_bellekte_kalmaz(): void
    {
        $buffer = $this->buffer();
        $weak = \WeakReference::create($buffer);
        $buffer->add($this->line('info'));

        unset($buffer);
        gc_collect_cycles();

        $this->assertNull($weak->get(), 'Kayıt defteri tamponu canlı tutmamalı.');

        RadioLogBuffer::flushAll();
        $this->assertSame([], $this->sent);
    }

    /** Gönderilemeyen paket uygulamayı düşürmez; kayıp tek satırla söylenir. */
    public function test_gonderilemeyen_paket_istisna_firlatmaz_ve_kaybi_yazar(): void
    {
        $this->answers = [['accepted' => 0, 'total' => 3, 'results' => [], 'ok' => false, 'code' => 'NETWORK_ERROR', 'retryable' => false]];
        $buffer = $this->buffer();

        $buffer->add($this->line('info', 'ahmet@example.test giriş yaptı'));
        $buffer->add($this->line('info'));
        $buffer->add($this->line('error', 'kart 4242 reddedildi'));

        $this->assertCount(1, $this->sent, 'Zaman aşımı olabilir: yeniden denenmez.');
        $this->assertCount(1, $this->reported);
        $this->assertStringContainsString('3/3', $this->reported[0]);
        $this->assertStringContainsString('NETWORK_ERROR', $this->reported[0]);
        $this->assertStringContainsString('error=1, info=2', $this->reported[0]);

        // Kayıp satırında mesaj gövdesi yoktur: kişisel veri taşıyabilir.
        $this->assertStringNotContainsString('ahmet@example.test', $this->reported[0]);
        $this->assertStringNotContainsString('4242', $this->reported[0]);
    }

    /** `throwOnError` açık istemci istisna fırlatır; tampon onu da yutar ve söyler. */
    public function test_gonderen_istisna_firlatirsa_da_uygulama_surer(): void
    {
        $this->answers = [new SignalbirdException('Signalbird: UNAUTHENTICATED (HTTP 401)', 'UNAUTHENTICATED', 401)];
        $buffer = $this->buffer();

        $buffer->add($this->line('error'));
        $buffer->flush();

        $this->assertCount(1, $this->sent);
        $this->assertCount(1, $this->reported);
        $this->assertStringContainsString('UNAUTHENTICATED', $this->reported[0]);
    }

    /**
     * Yeniden deneme yalnız istek sunucuya hiç ulaşmadıysa ve yalnız bir kez.
     * Ulaşmış olabilecek istek yeniden gönderilseydi alarm iki kez çalardı.
     */
    public function test_baglanti_kurulamadiysa_bir_kez_yeniden_denenir(): void
    {
        $unreachable = ['accepted' => 0, 'total' => 1, 'results' => [], 'ok' => false, 'code' => 'NETWORK_ERROR', 'retryable' => true];

        // İkinci deneme tutar: kayıp yok, satır bir kez yazıldı.
        $this->answers = [$unreachable];
        $buffer = $this->buffer();
        $buffer->add($this->line('error', 'ödeme düştü'));

        $this->assertCount(2, $this->sent);
        $this->assertSame($this->sent[0], $this->sent[1]);
        $this->assertSame([], $this->reported);

        // İkisi de tutmaz: üçüncü deneme yok, kayıp yazılır.
        $this->sent = [];
        $this->answers = [$unreachable, $unreachable, $unreachable];
        $buffer = $this->buffer();
        $buffer->add($this->line('error', 'ödeme düştü'));

        $this->assertCount(2, $this->sent);
        $this->assertCount(1, $this->reported);
    }

    /**
     * Telsiz'e ulaşılamıyorsa arka arkaya gelen hata satırlarının her biri
     * ayrı bir zaman aşımı beklemez: 30 saniye birikir, sonra yine hemen gider.
     */
    public function test_basarisiz_gonderimden_sonra_her_hata_satiri_beklemez(): void
    {
        $failed = ['accepted' => 0, 'total' => 1, 'results' => [], 'ok' => false, 'code' => 'NETWORK_ERROR', 'retryable' => false];
        $this->answers = [$failed];
        $buffer = $this->buffer();

        $buffer->add($this->line('error', 'bir'));
        $this->assertCount(1, $this->sent);

        $this->now += 1;
        $buffer->add($this->line('error', 'iki'));
        $this->now += 15;
        $buffer->add($this->line('error', 'üç'));
        $this->assertCount(1, $this->sent, 'Bekleme süresinde hemen gönderim yok.');
        $this->assertSame(2, $buffer->count());

        // İş sonu (ya da istek sonu) bekleme süresine bakmaz.
        $buffer->flush();
        $this->assertCount(2, $this->sent);
        $this->assertSame(['iki', 'üç'], array_column($this->sent[1], 'message'));

        // Gönderim tuttu: hata satırı yine hemen gider.
        $buffer->add($this->line('error', 'dört'));
        $this->assertCount(3, $this->sent);
    }

    /** Sunucunun yazmadığı satırlar (kota) söylenir; kapalı kanal kayıp sayılmaz. */
    public function test_sunucunun_reddettigi_satirlar_yazilir_ama_yeniden_denenmez(): void
    {
        $this->answers = [[
            'accepted' => 1,
            'total' => 4,
            'ok' => true,
            'results' => [
                0 => ['ok' => true, 'event_id' => 'rev_1'],
                1 => ['ok' => false, 'code' => 'LIMIT_REACHED'],
                2 => ['ok' => false, 'code' => 'MODULE_KEY_DISABLED'],
                3 => ['ok' => false, 'code' => 'LIMIT_REACHED'],
            ],
        ]];
        $buffer = $this->buffer();

        $buffer->add($this->line('info'));
        $buffer->add($this->line('info'));
        $buffer->add($this->line('warn'));
        $buffer->add($this->line('error'));

        $this->assertCount(1, $this->sent);
        $this->assertCount(1, $this->reported);
        $this->assertStringContainsString('2/4', $this->reported[0]);
        $this->assertStringContainsString('LIMIT_REACHED=2', $this->reported[0]);
        $this->assertStringContainsString('error=1, info=1', $this->reported[0]);
        $this->assertStringNotContainsString('MODULE_KEY_DISABLED', $this->reported[0]);
    }

    /** Gönderim sırasında yazılan satır iç içe gönderim başlatmaz; sonraki boşaltmada gider. */
    public function test_gonderim_sirasinda_yazilan_satir_dongu_yaratmaz(): void
    {
        $sent = [];
        $buffer = null;
        $buffer = new RadioLogBuffer(function (array $events) use (&$sent, &$buffer) {
            $sent[] = array_column($events, 'message');

            if (count($sent) === 1) {
                $buffer->add(['key' => 'laravel', 'message' => 'gönderim sırasında', 'level' => 'error']);
            }

            return ['accepted' => count($events), 'total' => count($events), 'results' => [], 'ok' => true];
        }, fn () => $this->now, fn () => null);

        $buffer->add($this->line('error', 'ilk'));

        $this->assertSame([['ilk']], $sent);
        $this->assertSame(1, $buffer->count());

        $buffer->flush();
        $this->assertSame([['ilk'], ['gönderim sırasında']], $sent);
    }
}
