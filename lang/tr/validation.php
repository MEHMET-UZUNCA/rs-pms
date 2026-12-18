<?php

// Türkçe doğrulama mesajları — yalnız RS PMS ekranlarında kullanılan kurallar.
return [
    'array' => ':attribute bir liste olmalı.',
    'boolean' => ':attribute evet ya da hayır olmalı.',
    'date' => ':attribute geçerli bir tarih olmalı.',
    'exists' => 'Seçilen :attribute geçersiz.',
    'in' => 'Seçilen :attribute geçersiz.',
    'integer' => ':attribute tam sayı olmalı.',
    'max' => ['numeric' => ':attribute en çok :max olabilir.', 'string' => ':attribute en çok :max karakter olabilir.', 'array' => ':attribute en çok :max öğe içerebilir.'],
    'min' => ['numeric' => ':attribute en az :min olmalı.', 'string' => ':attribute en az :min karakter olmalı.'],
    'numeric' => ':attribute sayı olmalı.',
    'regex' => ':attribute biçimi geçersiz.',
    'required' => ':attribute zorunlu.',
    'required_if' => ':other :value olduğunda :attribute zorunlu.',
    'string' => ':attribute metin olmalı.',
    'unique' => 'Bu :attribute zaten kullanılıyor.',
    // Düşük (b): alan adı ekranda tanımlanmadıysa (ör. JSON uç noktaları) ham sütun adı yerine
    'attributes' => ['nationality_code' => 'uyruk', 'country_code' => 'ülke', 'language_code' => 'dil', 'document_number' => 'belge numarası'],
];
