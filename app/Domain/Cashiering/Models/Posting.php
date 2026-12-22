<?php

namespace App\Domain\Cashiering\Models;

use Illuminate\Support\Collection;
use App\Domain\Rates\Models\TransactionCode;
use App\Support\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Tablo: pms_postings — tasarım: docs/03-veritabani.md */
class Posting extends Model
{
    protected $table = 'pms_postings';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'business_date' => DateOnly::class,
            'stay_date' => DateOnly::class,
            'amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'quantity' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function folio(): BelongsTo
    {
        return $this->belongsTo(Folio::class, 'folio_id');
    }

    public function transactionCode(): BelongsTo
    {
        return $this->belongsTo(TransactionCode::class, 'transaction_code_id');
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(PostingTax::class, 'posting_id');
    }

    /** Kaydın bugünkü hali: aktarıldıysa hedefteki kopyası; gerçekten çevrildiyse null. */
    public function live(): ?self
    {
        $p = $this;
        for ($n = 0; $p && $p->reversed_by_id && $n < 50; $n++) {
            $p = self::query()->where('transfer_from_id', $p->id)->first();
        }

        return $p && ! $p->reversed_by_id ? $p : null;
    }

    /**
     * Kayıt ve ondan doğan bütün satırlar: aktarılan kopyalar ve bölünen parçalar (her sırayla, art arda da). Çevrilmemiş olanlar kaydın
     * bugünkü halidir.
     *
     * @return Collection<int, self>
     */
    public function lineage(): Collection
    {
        $all = new Collection([$this]);
        for ($i = 0; $i < $all->count() && $i < 200; $i++) {
            $p = $all[$i];
            if ($p->reversed_by_id) {
                $all = $all->concat(self::query()->where('transfer_from_id', $p->id)->get())->concat($p->splitParts())->unique('id')->values();
            }
        }

        return $all;
    }

    /**
     * Bölünmüş kaydın iki parçası. Ayrı bağ sütunu yok: PostingService::splitRow folyo kilidi altında ters kaydı ve hemen ardından iki parçayı
     * yazar, araya aynı folyoda başka kayıt giremez. Tutar tutmazsa boş döner.
     *
     * @return Collection<int, self>
     */
    private function splitParts(): Collection
    {
        $out = $this->reversed_by_id ? self::query()->whereKey($this->reversed_by_id)->where('kind', 'split')->first() : null;
        if (! $out) {
            return new Collection;
        }
        $parts = self::query()->where('folio_id', $out->folio_id)->where('id', '>', $out->id)->orderBy('id')->limit(2)->get();
        $same = $parts->every(fn (self $p) => (int) $p->transaction_code_id === (int) $this->transaction_code_id && $p->kind === $this->kind);

        return $same && abs($parts->sum(fn (self $p) => (float) $p->amount) - (float) $this->amount) < 0.005 ? $parts : new Collection;
    }
}
