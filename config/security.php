<?php

/*
 * Güvenlik ayarları (docs/27, docs/15 §15.3).
 */
return [
    // G-7: Content-Security-Policy önce yalnız raporlanır (Report-Only; ihlaller /csp-report ile loga yazılır, ekran bozulmaz).
    // Ekranlar tarayıcıda CSP açıkken denendikten sonra CSP_ENFORCE=true ile uygulanır. Varsayılan kapalı.
    'csp_enforce' => (bool) env('CSP_ENFORCE', false),
];
