<?php

namespace Signalbird\Sdk;

/*
 * Laravel'in `app()` yardımcısının test karşılığı.
 *
 * `RadioLogBuffer` varsayılan gönderende `app(SignalbirdClient::class)` çağırır.
 * PHP önce bu ad alanındaki işleve bakar; depoda Laravel kurulu olmadığı için
 * testler konteyneri buradan taklit eder. Pakete GİRMEZ (tests/ arşiv dışıdır).
 */
function app(?string $abstract = null): mixed
{
    return (Tests\RadioLogBufferTest::$resolver)($abstract);
}
