<?php

namespace App\Domain\Logo;

use RuntimeException;

/** Logo aktarımı hatası (eksik eşleme, dengesiz fiş, yapılandırılmamış gönderim). */
class LogoException extends RuntimeException {}
