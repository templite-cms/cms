<?php

namespace Templite\Cms\Services\Ai\Gateway;

/** Независимая проверка ответа Gateway до помещения в закрытое хранилище. */
final class ImagePng
{
    private const MAX_BYTES = 2097152;

    public function valid(string $encoded): bool
    {
        if (strlen($encoded) > 4 * intdiv(self::MAX_BYTES + 2, 3)) {
            return false;
        }

        $bytes = base64_decode($encoded, true);
        if (! is_string($bytes) || strlen($bytes) > self::MAX_BYTES || base64_encode($bytes) !== $encoded
            || ! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return false;
        }

        // Разрешаем только RGB/RGBA PNG без текстовых, EXIF и иных дополнительных секций.
        $offset = 8;
        $compressed = '';
        $chunks = 0;
        $rowBytes = 0;
        while ($offset + 12 <= strlen($bytes)) {
            $length = unpack('N', $bytes, $offset)[1];
            if (++$chunks > 512 || $offset + $length + 12 > strlen($bytes)) {
                return false;
            }
            $type = substr($bytes, $offset + 4, 4);
            $data = substr($bytes, $offset + 8, $length);
            $checksum = substr($bytes, $offset + 8 + $length, 4);
            if (hash('crc32b', $type.$data, true) !== $checksum) {
                return false;
            }
            if ($offset === 8) {
                if ($type !== 'IHDR' || $length !== 13 || ! in_array($data, [
                    pack('NNCCCCC', 1024, 1024, 8, 2, 0, 0, 0),
                    pack('NNCCCCC', 1024, 1024, 8, 6, 0, 0, 0),
                ], true)) {
                    return false;
                }
                $rowBytes = 1 + 1024 * (ord($data[9]) === 2 ? 3 : 4);
            } elseif ($type === 'IDAT' && $length > 0) {
                $compressed .= $data;
            } elseif ($type === 'IEND') {
                return $length === 0 && $offset + 12 === strlen($bytes) && $this->validRows($compressed, $rowBytes);
            } else {
                return false;
            }
            $offset += $length + 12;
        }

        return false;
    }

    private function validRows(string $compressed, int $rowBytes): bool
    {
        $size = $rowBytes * 1024;
        $pixels = @gzuncompress($compressed, $size);
        if (! is_string($pixels) || strlen($pixels) !== $size) {
            return false;
        }
        for ($offset = 0; $offset < $size; $offset += $rowBytes) {
            if (ord($pixels[$offset]) > 4) {
                return false;
            }
        }

        return true;
    }
}
