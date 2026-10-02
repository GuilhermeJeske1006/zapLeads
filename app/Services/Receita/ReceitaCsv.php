<?php

namespace App\Services\Receita;

use Generator;
use RuntimeException;
use ZipArchive;

/**
 * Rows of a Receita zip, read straight from the archive (a month unzipped is ≈ 30 GB). The files
 * have no header, use ";" and quotes, and are Latin-1: converted to UTF-8 as the stream is read.
 */
final class ReceitaCsv
{
    /**
     * @return Generator<int, list<string>>
     *
     * @throws RuntimeException when the zip can't be read
     */
    public static function rows(string $zipPath): Generator
    {
        $zip = new ZipArchive();
        $status = $zip->open($zipPath, ZipArchive::RDONLY);
        if ($status !== true) {
            throw new RuntimeException(basename($zipPath) . ": unreadable zip (code {$status})");
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stream = $zip->getStreamIndex($i);
                if ($stream === false) {
                    throw new RuntimeException(basename($zipPath) . ": cannot open {$zip->getNameIndex($i)}");
                }
                stream_filter_append($stream, 'convert.iconv.ISO-8859-1/UTF-8', STREAM_FILTER_READ);

                try {
                    while (($row = fgetcsv($stream, null, ';', '"', '')) !== false) {
                        if ($row !== [null]) {
                            yield $row;
                        }
                    }
                } finally {
                    fclose($stream);
                }
            }
        } finally {
            $zip->close();
        }
    }
}
