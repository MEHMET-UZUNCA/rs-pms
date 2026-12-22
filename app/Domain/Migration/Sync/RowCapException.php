<?php

namespace App\Domain\Migration\Sync;

use RuntimeException;

/** Fidelio sorgusu ROWNUM tavanına değdi: veri kesilmez, okuma bölünür ya da parti yeniden denenir. */
class RowCapException extends RuntimeException {}
