<?php

namespace App\Support;

/**
 * Saklanan hata metni çevrilebilir not olan istisna (HATA-146): getMessage() o anki dilde (günlük, anında gösterim), note() ise
 * MigrationNote biçiminde anahtar + parametre. SafeError::of note()'u yazar; ekran onu kendi dilinde gösterir (MigrationNote::render).
 */
interface NotedError
{
    public function note(): string;
}
