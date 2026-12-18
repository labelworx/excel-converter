<?php

namespace LabelWorx\ExcelConverter\Converters;

use LabelWorx\ExcelConverter\Exceptions\ExcelConverterException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\CellIterator;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

abstract class AbstractConvertFromExcel extends BaseConverter
{
    abstract protected function createReader(): IReader;

    public function convert(): void
    {
        $reader = $this->createReader();
        // setReadDataOnly(false) is required — number formats must be loaded to detect date cells
        $reader->setReadDataOnly(false);
        // Skip cells that only carry formatting so styled-but-empty ranges are never loaded
        if (method_exists($reader, 'setReadEmptyCells')) {
            $reader->setReadEmptyCells(false);
        }
        $spreadsheet = $reader->load($this->source);

        try {
            $this->processSheet($this->getWorksheet($spreadsheet));
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function processSheet(Worksheet $worksheet): void
    {
        $handle = fopen($this->destination, 'wb');

        // Bound iteration to cells holding values: styled-but-empty ranges (e.g. formatting
        // applied to whole columns) would otherwise be walked and materialised cell by cell.
        $highestRow = $worksheet->getHighestDataRow();
        $highestColumn = $worksheet->getHighestDataColumn();

        foreach ($worksheet->getRowIterator(1, $highestRow) as $workSheetRow) {
            $cellIterator = $workSheetRow->getCellIterator('A', $highestColumn);
            $cellIterator->setIterateOnlyExistingCells(false);
            $cellIterator->setIfNotExists(CellIterator::IF_NOT_EXISTS_RETURN_NULL);

            $rowData = [];
            foreach ($cellIterator as $cell) {
                $rowData[] = $this->formatCell($cell);
            }

            $rowData = $this->pruneTrailingEmptyCells($rowData);

            if ($this->destination_enclosure === '') {
                fwrite($handle, implode($this->destination_delimiter, $rowData) . "\n");
            } else {
                fputcsv($handle, $rowData, $this->destination_delimiter, $this->destination_enclosure);
            }
        }

        fclose($handle);
    }

    private function formatCell(?Cell $cell): string
    {
        if ($cell === null) {
            return '';
        }

        $value = $cell->getCalculatedValue();

        return $this->isDateCell($cell, $value)
            ? $this->getDate($cell)
            : $this->removeNewLines($value);
    }

    /**
     * Reads the number format by xf index rather than via Date::isDateTime(), which
     * calls Worksheet::getStyle() and re-selects cells on every invocation.
     */
    private function isDateCell(Cell $cell, mixed $value): bool
    {
        if (! is_numeric($value)) {
            return false;
        }

        $numberFormat = $cell->getWorksheet()->getParentOrThrow()
            ->getCellXfByIndex($cell->getXfIndex())
            ->getNumberFormat();

        return Date::isDateTimeFormat($numberFormat);
    }

    protected function getDate(Cell $cell): string
    {
        $value = $cell->getCalculatedValue();

        if ($value === null || $value === '') {
            return '';
        }

        // Value < 1 represents a time-only serial (no date component)
        if ($value < 1) {
            return Date::excelToDateTimeObject($value)->format('H:i:s');
        }

        return Date::excelToDateTimeObject($value)->format($this->date_format);
    }

    private function getWorksheet(Spreadsheet $spreadsheet): Worksheet
    {
        if ($this->worksheet === null) {
            return $spreadsheet->getActiveSheet();
        }

        if (is_int($this->worksheet)) {
            $index = $this->worksheet - 1;
            if ($index < 0 || $index >= $spreadsheet->getSheetCount()) {
                throw new ExcelConverterException("Worksheet not found [$this->worksheet]");
            }

            return $spreadsheet->getSheet($index);
        }

        $sheet = $spreadsheet->getSheetByName($this->worksheet);

        if ($sheet === null) {
            throw new ExcelConverterException("Worksheet not found [$this->worksheet]");
        }

        return $sheet;
    }

    protected function removeNewLines(mixed $value): string
    {
        if (is_array($value)) {
            return '';
        }

        return str_replace(["\r\n", "\r", "\n"], ' ', (string) ($value ?? ''));
    }

    private function pruneTrailingEmptyCells(array $rowData): array
    {
        while (! empty($rowData) && end($rowData) === '') {
            array_pop($rowData);
        }

        return $rowData;
    }
}
