<?php

namespace App\Domain\Pbx;

/** TCP akışından STX … ETX arasındaki kayıtları ayırır (parça parça gelen veri birleştirilir). */
final class FiasBuffer
{
    private string $data = '';

    /** @return list<string> tamamlanan kayıtlar */
    public function push(string $chunk): array
    {
        $this->data .= $chunk;
        $records = [];
        while (($start = strpos($this->data, FiasRecord::STX)) !== false && ($end = strpos($this->data, FiasRecord::ETX, $start)) !== false) {
            $records[] = substr($this->data, $start, $end - $start + 1);
            $this->data = substr($this->data, $end + 1);
        }
        if (strlen($this->data) > 65536) {
            $this->data = '';
        }

        return $records;
    }
}
