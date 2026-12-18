<?php

namespace App\Console\Commands;

use App\Http\Middleware\RequireApiScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Web API istemcisi açar (anahtar yalnız bir kez gösterilir) ya da kapatır. */
class CreateApiClient extends Command
{
    protected $signature = 'pms:api-client {name? : İstemci adı (ör. "Web sitesi")} {--property=RCK} {--revoke= : Bu numaralı istemciyi kapat} {--list} {--scope=web : Kapsam: web (web sitesi), rooms (oda otomasyonu / KNX) ya da web,rooms} {--days=365 : Geçerlilik (gün); 0 = süresiz}';

    protected $description = 'Web API istemcisi (anahtar) açar, listeler ya da kapatır';

    public function handle(): int
    {
        if ($this->option('list')) {
            $this->table(['No', 'Ad', 'Kapsam', 'Anahtar', 'Aktif', 'Bitiş', 'Son kullanım'], DB::table('pms_api_clients')->orderBy('id')->get()
                ->map(fn ($c) => [$c->id, $c->name, implode(',', RequireApiScope::scopes($c)), $c->token_prefix.'…', $c->is_active ? 'evet' : 'hayır',
                    $c->expires_at ?? 'süresiz', $c->last_used_at])->all());

            return self::SUCCESS;
        }
        if ($id = $this->option('revoke')) {
            $done = DB::table('pms_api_clients')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()]);
            $this->info($done ? "İstemci {$id} kapatıldı." : "İstemci {$id} bulunamadı.");

            return $done ? self::SUCCESS : self::FAILURE;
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
        if (! $scopes || array_diff($scopes, ['web', 'rooms'])) {
            $this->error('Kapsam web, rooms ya da web,rooms olmalı.');

            return self::FAILURE;
        }
        $days = (int) $this->option('days');
        if ($days < 0 || $days > 3650) {
            $this->error('Geçerlilik 0 (süresiz) ile 3650 gün arasında olmalı.');

            return self::FAILURE;
        }
        $expires = $days > 0 ? now()->addDays($days) : null;   // G-5: anahtarın süresi (varsayılan 365 gün)
        $token = 'rspms_'.Str::random(40);
        DB::table('pms_api_clients')->insert(['property_id' => $propertyId, 'name' => $name, 'scopes' => implode(',', $scopes), 'token_hash' => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 8), 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);
        $this->info("API istemcisi açıldı: {$name} (kapsam: ".implode(',', $scopes).', bitiş: '.($expires?->format('d.m.Y') ?? 'süresiz').')');
        $this->line("Anahtar (yalnız şimdi gösterilir, web sitesinin sunucu ayarına yazın): {$token}");

        return self::SUCCESS;
    }
}
