<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

class XlsxLayout
{
    /** Add readable widths, a frozen heading, and filters to Spout's streamed sheets. */
    public static function apply(string $path, array $sheetWidths): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Không thể định dạng file Excel đã xuất.');
        }

        try {
            foreach ($sheetWidths as $index => $widths) {
                $name = 'xl/worksheets/sheet'.($index + 1).'.xml';
                $xml = $zip->getFromName($name);
                if ($xml === false || ! str_contains($xml, '<sheetData>')) {
                    throw new RuntimeException('Trang Excel thiếu dữ liệu: '.$name);
                }
                $columns = '';
                foreach ($widths as $column => $width) {
                    $position = $column + 1;
                    $columns .= '<col min="'.$position.'" max="'.$position.'" width="'.$width.'" customWidth="1"/>';
                }
                $views = $index === 0 ? '' : '<sheetViews><sheetView workbookViewId="0">'
                    .'<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                    .'</sheetView></sheetViews>';
                $xml = str_replace('<sheetData>', $views.'<cols>'.$columns.'</cols><sheetData>', $xml);
                if ($index > 0) {
                    preg_match_all('/<row r="(\d+)"/', $xml, $matches);
                    $lastRow = max(array_map('intval', $matches[1] ?: [1]));
                    $lastColumn = self::columnName(count($widths));
                    $xml = str_replace('</sheetData>', '</sheetData><autoFilter ref="A1:'
                        .$lastColumn.$lastRow.'"/>', $xml);
                }
                if (! $zip->addFromString($name, $xml)) {
                    throw new RuntimeException('Không thể lưu định dạng Excel: '.$name);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function columnName(int $number): string
    {
        $name = '';
        while ($number > 0) {
            $number--;
            $name = chr(65 + $number % 26).$name;
            $number = intdiv($number, 26);
        }

        return $name;
    }
}
