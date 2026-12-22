<?php

namespace App\Domain\Migration\Center;

use RuntimeException;

/**
 * Canlı eşitleme: yazma işleminin içinde, satır kilidiyle yeniden bakıldığında personel alanı bu arada elle değiştirmiş (ya da durum
 * değişmiş). Uygulama geri alınır, "elle korundu" yazılır (inceleme A1).
 */
final class KeptManual extends RuntimeException {}
