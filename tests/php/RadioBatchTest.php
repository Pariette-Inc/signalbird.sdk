<?php

namespace Signalbird\Sdk\Tests;

use PHPUnit\Framework\TestCase;
use Signalbird\Sdk\RadioPayload;
use Signalbird\Sdk\SignalbirdClient;

/**
 * Toplu gönderim gövdesi: olay zamanı (`occurred_at`) ve başarısızlık bilgisi.
 *
 * Satırlar biriktirilip sonra gönderilir; zaman satırla birlikte gitmezse
 * sunucu alındığı saati yazar ve panel olayı yanlış saatte gösterir.
 */
class RadioBatchTest extends TestCase
{
    /** cURL yerine verilen yanıtı dönen ve gövdeyi saklayan istemci. */
    private function client(array $response): SignalbirdClient
    {
        return new class ('sb_secret_live_'.str_repeat('x', 32), $response) extends SignalbirdClient {
            /** @var list<array{path: string, payload: array}> */
            public array $posts = [];

            public function __construct(string $key, private array $response)
            {
                parent::__construct($key, source: 'api-01');
            }

            protected function post(string $path, array $payload): array
            {
                $this->posts[] = ['path' => $path, 'payload' => $payload];

                return $this->response;
            }
        };
    }

    public function test_olay_zamani_toplu_govdede_gider(): void
    {
        $client = $this->client(['ok' => true, 'accepted' => 3, 'total' => 3, 'results' => []]);

        $result = $client->batch([
            ['key' => 'laravel', 'message' => 'tarih nesnesi', 'occurred_at' => new \DateTimeImmutable('2026-12-30 11:43:10.250', new \DateTimeZone('Europe/Istanbul'))],
            ['key' => 'laravel', 'message' => 'metin', 'occurred_at' => '2026-12-30T08:43:12Z'],
            ['key' => 'laravel', 'message' => 'zamansız'],
        ]);

        $events = $client->posts[0]['payload']['events'];

        $this->assertSame('/v1/radio/log/batch', $client->posts[0]['path']);
        // Tarih nesnesi UTC'ye çevrilir, milisaniye korunur.
        $this->assertSame('2026-12-30T08:43:10.250Z', $events[0]['occurred_at']);
        $this->assertSame('2026-12-30T08:43:12Z', $events[1]['occurred_at']);
        // Verilmeyen alan gövdeye hiç girmez: eski davranış.
        $this->assertArrayNotHasKey('occurred_at', $events[2]);
        $this->assertSame(['key' => 'laravel', 'message' => 'zamansız', 'source' => 'api-01'], $events[2]);

        $this->assertTrue($result['ok']);
        $this->assertSame(3, $result['accepted']);
        $this->assertArrayNotHasKey('code', $result);
    }

    /** Eski anahtarlar (`accepted`, `total`, `results`) yerinde kalır; `ok` ve `code` eklenir. */
    public function test_basarisiz_istek_kodunu_ve_yeniden_denenebilirligini_doner(): void
    {
        $unreachable = $this->client(['ok' => false, 'code' => 'NETWORK_ERROR', 'retryable' => true])
            ->batch([['key' => 'laravel', 'message' => 'x']]);

        $this->assertSame(0, $unreachable['accepted']);
        $this->assertSame(1, $unreachable['total']);
        $this->assertSame([], $unreachable['results']);
        $this->assertFalse($unreachable['ok']);
        $this->assertSame('NETWORK_ERROR', $unreachable['code']);
        $this->assertTrue($unreachable['retryable']);

        $rejected = $this->client(['ok' => false, 'code' => 'MODULE_DISABLED'])
            ->batch([['key' => 'laravel', 'message' => 'x']]);

        $this->assertSame('MODULE_DISABLED', $rejected['code']);
        $this->assertFalse($rejected['retryable'], 'Sunucuya ulaşan istek yeniden gönderilmez.');
    }

    public function test_olay_zamani_bicimi(): void
    {
        $this->assertNull(RadioPayload::occurredAt(null));
        $this->assertNull(RadioPayload::occurredAt('  '));
        $this->assertSame('2026-12-31T08:43:10Z', RadioPayload::occurredAt(' 2026-12-31T08:43:10Z '));
        $this->assertSame(
            '2026-12-31T21:30:00.000Z',
            RadioPayload::occurredAt(new \DateTime('2027-01-01 00:30:00', new \DateTimeZone('+03:00'))),
        );
    }
}
