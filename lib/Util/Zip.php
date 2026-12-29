<?php
declare(strict_types=1);

namespace CertMock\Util;

/** 無圧縮の ZIP を作る（ext-zip や一時ファイルに依存しないため）。 */
final class Zip
{
    /** @param array<string,string> $files ファイル名 => 内容 */
    public static function build(array $files): string
    {
        $body = '';
        $directory = '';
        $time = (int) gmdate('H') << 11 | (int) gmdate('i') << 5 | intdiv((int) gmdate('s'), 2);
        $date = ((int) gmdate('Y') - 1980) << 9 | (int) gmdate('n') << 5 | (int) gmdate('j');
        foreach ($files as $name => $content) {
            $entry = pack('vvvvvVVVvv', 20, 0, 0, $time, $date, crc32($content), strlen($content), strlen($content), strlen($name), 0);
            $directory .= "PK\x01\x02" . pack('v', 20) . $entry . pack('vvvVV', 0, 0, 0, 0, strlen($body)) . $name;
            $body .= "PK\x03\x04" . $entry . $name . $content;
        }
        return $body . $directory
            . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($directory), strlen($body), 0);
    }
}
