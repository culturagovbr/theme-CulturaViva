<?php

namespace CulturaViva\Tests;

use CulturaViva\Importer;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/Importer.php';

class ImporterSpreadsheetTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /** Monta um .xlsx com as linhas dadas a partir de A1; vazio em $rows mantém a linha sem células. */
    private function makeXlsx(array $rows, ?callable $configure = null): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $row_number => $values) {
            foreach ($values as $column => $value) {
                $sheet->setCellValue($column . $row_number, $value);
            }
        }
        if ($configure) {
            $configure($sheet);
        }

        $path = tempnam(sys_get_temp_dir(), 'pnab_test_') . '.xlsx';
        $this->files[] = $path;
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    /** Acrescenta linhas vazias formatadas até $last_row no XML da aba, como faz o Excel ao formatar a planilha inteira. */
    private function appendEmptyRows(string $path, int $first_row, int $last_row, string $format = 'self-closing'): void
    {
        $zip = new \ZipArchive();
        $zip->open($path);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');

        $empty_rows = '';
        for ($row = $first_row; $row <= $last_row; $row++) {
            $empty_rows .= $format === 'pair'
                ? "<row r=\"{$row}\" ht=\"15.75\" customHeight=\"1\"></row>"
                : "<row r=\"{$row}\" ht=\"15.75\" customHeight=\"1\" x14ac:dyDescent=\"0.25\"/>";
        }

        $xml = str_replace('</sheetData>', $empty_rows . '</sheetData>', $xml);
        $xml = preg_replace('#<dimension ref="([A-Z]+1):[A-Z]+\d+"/>#', '<dimension ref="$1:M' . $last_row . '"/>', $xml);
        if (!str_contains($xml, 'xmlns:x14ac=')) {
            $xml = preg_replace('#<worksheet #', '<worksheet xmlns:x14ac="http://schemas.microsoft.com/office/spreadsheetml/2009/9/ac" ', $xml, 1);
        }

        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->close();
    }

    private function dataRows(): array
    {
        $rows = [];
        for ($row = 2; $row <= 48; $row++) {
            $rows[$row] = [];
            foreach (range('A', 'M') as $column) {
                $rows[$row][$column] = "{$column}{$row}";
            }
            $rows[$row]['A'] = $row - 1;
        }

        return $rows;
    }

    private function header(): array
    {
        $header = [];
        foreach (range('A', 'M') as $column) {
            $header[$column] = "Coluna {$column}";
        }

        return [1 => $header];
    }

    private function sheetArray($sheet): array
    {
        $last_row = $sheet->getHighestDataRow();
        $last_column = $sheet->getHighestDataColumn();

        return $sheet->rangeToArray("A1:{$last_column}{$last_row}", null, true, true, true);
    }

    private function temporaryCopies(): array
    {
        return array_merge(
            glob(sys_get_temp_dir() . '/pnab_xlsx_*') ?: [],
            glob(sys_get_temp_dir() . '/pnab_xml_*') ?: []
        );
    }

    function testRemoveLinhaVaziaAutoFechada(): void
    {
        $this->assertSame('<sheetData></sheetData>', Importer::removeEmptyRowElements('<sheetData><row r="5" ht="15.75" customHeight="1"/></sheetData>'));
    }

    function testRemoveLinhaVaziaComAberturaEFechamento(): void
    {
        $this->assertSame('<sheetData></sheetData>', Importer::removeEmptyRowElements('<sheetData><row r="6" spans="1:13"></row><row r="7">  </row></sheetData>'));
    }

    function testRemoveLinhaVaziaComPrefixoDeNamespace(): void
    {
        $this->assertSame('<x:sheetData></x:sheetData>', Importer::removeEmptyRowElements('<x:sheetData><x:row r="5"/><x:row r="6"></x:row></x:sheetData>'));
    }

    function testMantemLinhaComCelula(): void
    {
        $xml = '<sheetData><row r="2" spans="1:13"><c r="A2"><v>1</v></c></row><x:row r="3"><x:c r="A3"><x:v>2</x:v></x:c></x:row></sheetData>';

        $this->assertSame($xml, Importer::removeEmptyRowElements($xml));
    }

    function testMantemElementosParecidosComRow(): void
    {
        $xml = '<rowBreaks count="1" manualBreakCount="1"><brk id="5" max="16383" man="1"/></rowBreaks><rows/><t>&lt;row r="9"/&gt;</t>';

        $this->assertSame($xml, Importer::removeEmptyRowElements($xml));
    }

    function testPlanilhaPequenaNaoGeraCopia(): void
    {
        $path = $this->makeXlsx($this->header() + $this->dataRows());
        $this->appendEmptyRows($path, 49, 1000);

        $this->assertNull(Importer::copyWithoutEmptyRows($path));
    }

    function testArquivoQueNaoEZipNaoGeraCopia(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pnab_test_');
        $this->files[] = $path;
        file_put_contents($path, 'não é uma planilha');

        $this->assertNull(Importer::copyWithoutEmptyRows($path));
    }

    function testCopiaRemoveSoAsLinhasVaziasEPreservaOResto(): void
    {
        $path = $this->makeXlsx($this->header() + $this->dataRows());
        $this->appendEmptyRows($path, 49, 120000);

        $copy = Importer::copyWithoutEmptyRows($path);
        $this->assertNotNull($copy);
        $this->files[] = $copy;

        $original = new \ZipArchive();
        $original->open($path);
        $cleaned = new \ZipArchive();
        $cleaned->open($copy);

        $this->assertSame($original->numFiles, $cleaned->numFiles);
        for ($index = 0; $index < $original->numFiles; $index++) {
            $name = $original->getNameIndex($index);
            if ($name === 'xl/worksheets/sheet1.xml') {
                continue;
            }
            $this->assertSame($original->getFromName($name), $cleaned->getFromName($name), $name);
        }

        $original_xml = $original->getFromName('xl/worksheets/sheet1.xml');
        $cleaned_xml = $cleaned->getFromName('xl/worksheets/sheet1.xml');
        $original->close();
        $cleaned->close();

        $this->assertLessThan(Importer::EMPTY_ROWS_CLEANUP_MIN_BYTES, strlen($cleaned_xml));
        $this->assertSame(48, substr_count($cleaned_xml, '<row '));
        $this->assertSame(substr_count($original_xml, '<c '), substr_count($cleaned_xml, '<c '));
        $this->assertSame(Importer::removeEmptyRowElements($original_xml), $cleaned_xml);
    }

    function testPlanilhaNormalLeOMesmoQueALeituraPadrao(): void
    {
        $path = $this->makeXlsx($this->header() + $this->dataRows());

        $this->assertSame($this->sheetArray(IOFactory::load($path)->getActiveSheet()), $this->sheetArray(Importer::loadSheet($path)));
    }

    function testPlanilhaComUmMilhaoDeLinhasVaziasLeSoOsDados(): void
    {
        $reference = $this->makeXlsx($this->header() + $this->dataRows());
        $path = $this->makeXlsx($this->header() + $this->dataRows());
        $this->appendEmptyRows($path, 49, 1048576);

        $start = microtime(true);
        $sheet = Importer::loadSheet($path);

        $this->assertLessThan(10, microtime(true) - $start);
        $this->assertSame(48, $sheet->getHighestDataRow());
        $this->assertSame('M', $sheet->getHighestDataColumn());
        $this->assertSame($this->sheetArray(IOFactory::load($reference)->getActiveSheet()), $this->sheetArray($sheet));
    }

    function testLinhasVaziasEmParTambemSaoIgnoradas(): void
    {
        $reference = $this->makeXlsx($this->header() + $this->dataRows());
        $path = $this->makeXlsx($this->header() + $this->dataRows());
        $this->appendEmptyRows($path, 49, 200000, 'pair');

        $this->assertNotNull($copy = Importer::copyWithoutEmptyRows($path));
        @unlink($copy);
        $this->assertSame($this->sheetArray(IOFactory::load($reference)->getActiveSheet()), $this->sheetArray(Importer::loadSheet($path)));
    }

    function testMantemLinhaDeDadosDepoisDeLinhasVazias(): void
    {
        $rows = $this->header() + $this->dataRows();
        $rows[60] = ['A' => 48, 'C' => 'Organização depois do intervalo', 'M' => 'última coluna'];
        $rows[90] = ['M' => 'só na coluna M'];
        $reference = $this->makeXlsx($rows);
        $path = $this->makeXlsx($rows);
        $this->appendEmptyRows($path, 91, 150000);

        $sheet = Importer::loadSheet($path);

        $this->assertSame(90, $sheet->getHighestDataRow());
        $this->assertSame('Organização depois do intervalo', $sheet->getCell('C60')->getValue());
        $this->assertSame('só na coluna M', $sheet->getCell('M90')->getValue());
        $this->assertSame($this->sheetArray(IOFactory::load($reference)->getActiveSheet()), $this->sheetArray($sheet));
    }

    function testMantemColunaExtraParaAValidacaoDoModelo(): void
    {
        $rows = $this->header() + $this->dataRows();
        $rows[30]['Q'] = 'dado fora do modelo';
        $path = $this->makeXlsx($rows);
        $this->appendEmptyRows($path, 49, 150000);

        $sheet = Importer::loadSheet($path);

        $this->assertSame('Q', $sheet->getHighestDataColumn());
        $this->assertSame('dado fora do modelo', $sheet->getCell('Q30')->getValue());
    }

    function testMantemDataFormatadaFormulaZeroELinhaOculta(): void
    {
        $rows = $this->header() + $this->dataRows();
        $rows[10]['G'] = 46000;
        $rows[11]['C'] = '="Org "&"Fórmula"';
        $rows[12]['B'] = 0;
        $configure = function ($sheet) {
            $sheet->getStyle('G10')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $sheet->getRowDimension(20)->setVisible(false);
        };
        $reference = $this->makeXlsx($rows, $configure);
        $path = $this->makeXlsx($rows, $configure);
        $this->appendEmptyRows($path, 49, 150000);

        $sheet = Importer::loadSheet($path);
        $values = $this->sheetArray($sheet);

        $this->assertSame('09/12/2025', $values[10]['G']);
        $this->assertSame('Org Fórmula', $values[11]['C']);
        $this->assertSame('0', (string) $values[12]['B']);
        $this->assertSame('M20', $values[20]['M']);
        $this->assertSame($this->sheetArray(IOFactory::load($reference)->getActiveSheet()), $values);
    }

    function testNaoDeixaArquivosTemporarios(): void
    {
        $before = $this->temporaryCopies();
        $path = $this->makeXlsx($this->header() + $this->dataRows());
        $this->appendEmptyRows($path, 49, 150000);

        Importer::loadSheet($path);

        $this->assertSame($before, $this->temporaryCopies());
    }
}
