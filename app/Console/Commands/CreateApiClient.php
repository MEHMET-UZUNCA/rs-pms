<?php

namespace App\Console\Commands;

use App\Domain\Core\Services\ApiClientService;
use App\Http\Middleware\RequireApiScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Web API istemcisi açar (anahtar yalnız bir kez gösterilir) ya da kapatır; kurallar Ayarlar → Web API anahtarları ile ortak (ApiClientService). */
class CreateApiClient extends Command
{
    protected $signature = 'pms:api-client {name? : İstemci adı (ör. "Web sitesi")} {--property=RCK} {--revoke= : Bu numaralı istemciyi kapat} {--list} {--scope=web : Kapsam: web (web sitesi), rooms (oda otomasyonu / KNX) ya da web,rooms} {--days=365 : Geçerlilik (gün); 0 = süresiz}';

    protected $description = 'Web API istemcisi (anahtar) açar, listeler ya da kapatır';

    public function handle(ApiClientService $service): int
    {
        if ($this->option('list')) {
            $this->table(['No', 'Ad', 'Kapsam', 'Anahtar', 'Aktif', 'Bitiş', 'Son kullanım'], DB::table('pms_api_clients')->orderBy('id')->get()
                ->map(fn ($c) => [$c->id, $c->name, implode(',', RequireApiScope::scopes($c)), $c->token_prefix.'…', $c->is_active ? 'evet' : 'hayır',
                    $c->expires_at ?? 'süresiz', $c->last_used_at])->all());

            return self::SUCCESS;
        }
        if ($id = $this->option('revoke')) {
            $client = DB::table('pms_api_clients')->where('id', $id)->first();
            $client && $service->revoke($client);
            $this->info($client ? "İstemci {$id} kapatıldı." : "İstemci {$id} bulunamadı.");

            return $client ? self::SUCCESS : self::FAILURE;
        }
        $name = (string) ($this->argument('name') ?? '');
        if ($name === '') {
            $this->error('İstemci adı gerekli.');

            return self::FAILURE;
        }
        $propertyId = DB::table('pms_properties')->where('code', $this->option('property'))->value('id');
        if (! $propertyId) {
            $this->error('Tesis bulunamadı.');

            return self::FAILURE;
        }
        $scopes = array_values(array_unique(array_filter(array_map('trim', explode(',', strtolower((string) $this->option('scope')))))));
        if (! $scopes || array_diff($scopes, ApiClientService::SCOPES)) {
            $this->error('Kapsam web, rooms ya da web,rooms olmalı.');

            return self::FAILURE;
        }
        $days = (int) $this->option('days');
        if ($days < 0 || $days > ApiClientService::MAX_DAYS) {
            $this->error('Geçerlilik 0 (süresiz) ile 3650 gün arasında olmalı.');

            return self::FAILURE;
        }
        ['id' => $id, 'token' => $token] = $service->create((int) $propertyId, mb_substr($name, 0, 100), $scopes, $days);
        $expires = DB::table('pms_api_clients')->where('id', $id)->value('expires_at');
        $this->info("API istemcisi açıldı: {$name} (kapsam: ".implode(',', $scopes).', bitiş: '.($expires ? date('d.m.Y', strtotime($expires)) : 'süresiz').')');
        $this->line("Anahtar (yalnız şimdi gösterilir, web sitesinin sunucu ayarına yazın): {$token}");

        return self::SUCCESS;
    }
}
