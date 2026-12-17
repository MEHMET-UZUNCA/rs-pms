<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/** Tester bulgusu: APP_DEBUG açıkken bile /api/* cevaplarında iz, dosya yolu ya da istisna sınıfı dönmez. */
class ApiErrorsTest extends TestCase
{
    public function test_debug_mode_does_not_leak_trace_on_api(): void
    {
        config(['app.debug' => true]);
        Route::get('/api/v1/_test-boom', fn () => throw new RuntimeException('gizli /var/www/rs-pms/app/Secret.php'));

        $res = $this->getJson('/api/v1/_test-boom')->assertStatus(500)->assertExactJson(['error' => 'server_error', 'message' => 'Server error.']);
        $this->assertStringNotContainsString('Secret.php', $res->getContent());
        $this->assertStringNotContainsString('RuntimeException', $res->getContent());

        $res = $this->getJson('/api/v1/no-such-endpoint')->assertNotFound()->assertJson(['error' => 'not_found']);
        $this->assertSame(['error', 'message'], array_keys($res->json()));
        $this->assertStringNotContainsString('vendor', $res->getContent());
    }
}
