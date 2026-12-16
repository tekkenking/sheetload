<?php

namespace Tekkenking\Sheetload;

use DateTimeInterface;
use ZipArchive;

/**
 * An .xlsx file, one row at a time: each sheet is written to a file of its own on the disk, and they are packed
 * together at the end. Only the first rows are held back, to see how wide the columns must be.
 */
class XlsxWriter implements Writer
{
    /** What Excel allows. */
    public const ROWS = 1048576;
    public const COLUMNS = 16384;
    public const TEXT = 32767;

    /** The numbers of the styles in styles.xml. */
    private const HEADING = 1;
    private const DATE = 2;
    private const TIME = 3;

    private const HELD = 500;

    /** @var list<string> the column letters */
    private array $letters = [];

    /** @var list<int> in characters */
    private array $widths = [];

    /** @var resource|null the sheet being written */
    private $sheet = null;

    private int $sheets = 0;

    /** The last row written in the sheet. */
    private int $at = 0;

    private string $waiting = '';

    /** @var list<array>|null the first rows, until the widths are known */
    private ?array $held = [];

    /**
     * @param  string  $folder  an empty one, for this file alone
     * @param  list<string>  $headings
     * @param  int  $rows  in one sheet, the headings included; then another sheet begins
     */
    public function __construct(
        private readonly string $folder, private readonly array $headings, private readonly string $name = 'Sheet1',
        private readonly string $dateFormat = 'yyyy-mm-dd', private readonly int $rows = self::ROWS,
    ) {
        if (count($headings) > self::COLUMNS) {
            throw new SheetloadException('An Excel sheet has '.number_format(self::COLUMNS).' columns at most.');
        }
        foreach ($headings as $i => $heading) {
            $this->letters[] = Column::letters($i + 1);
            $this->widths[] = $this->width($heading);
        }
    }

    public function row(array $cells): void
    {
        if ($this->held !== null) {
            $this->held[] = $cells;
            foreach ($cells as $i => $value) {
                $this->widths[$i] = max($this->widths[$i], $this->width($value));
            }
            if (count($this->held) >= self::HELD) {
                $this->writeHeld();
            }

            return;
        }

        $this->write($cells);
    }

    public function finish(): string
    {
        $this->writeHeld();
        $this->endSheet();

        $zip = new ZipArchive();
        $path = $this->folder.'/export.xlsx';
        $ready = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;
        foreach ($this->parts() as $part => $xml) {
            $ready = $ready && $zip->addFromString($part, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".$xml);
        }
        for ($i = 1; $i <= $this->sheets; $i++) {
            $ready = $ready && $zip->addFile($this->folder."/sheet$i.xml", "xl/worksheets/sheet$i.xml");
        }
        if (! $ready || ! @$zip->close()) {
            throw new SheetloadException('The workbook cannot be written. The disk may be full.');
        }

        return $path;
    }

    private function writeHeld(): void
    {
        [$held, $this->held] = [$this->held ?? [], null];
        if ($this->sheets === 0) {
            $this->startSheet();
        }
        foreach ($held as $cells) {
            $this->write($cells);
        }
    }

    private function write(array $cells): void
    {
        if ($this->at >= $this->rows) {
            $this->endSheet();
            $this->startSheet();
        }
        $this->at++;

        $xml = '<row r="'.$this->at.'">';
        foreach ($cells as $i => $value) {
            $xml .= $this->cell($this->letters[$i].$this->at, $value, $i);
        }
        $this->put($xml.'</row>');
    }

    private function cell(string $at, mixed $value, int $column): string
    {
        if ($value instanceof DateTimeInterface) {
            $day = $this->day($value);
            if ($day === null) {
                $value = $value->format('Y-m-d');      // Excel knows no days before 1900
            } else {
                return '<c r="'.$at.'" s="'.(is_int($day) ? self::DATE : self::TIME).'"><v>'.json_encode($day).'</v></c>';
            }
        }

        return match (true) {
            $value === null, $value === '' => '',
            is_bool($value) => '<c r="'.$at.'" t="b"><v>'.(int) $value.'</v></c>',
            // Excel keeps 15 digits: a longer number, such as an account number, would end in zeros
            is_int($value) && abs($value) >= 10 ** 15 => $this->textCell($at, (string) $value, $column),
            is_int($value) => '<c r="'.$at.'"><v>'.$value.'</v></c>',
            is_float($value) => is_finite($value) ? '<c r="'.$at.'"><v>'.json_encode($value).'</v></c>' : '',
            default => $this->textCell($at, $value, $column),
        };
    }

    private function textCell(string $at, string $text, int $column, int $style = 0): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
        if (strlen($text) > self::TEXT && strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) > 2 * self::TEXT) {      // as Excel counts them
            throw new SheetloadException('"'.$this->headings[$column].'" holds a text of '.number_format(mb_strlen($text)).' characters, and a cell of Excel takes '.number_format(self::TEXT).'. Export it as .csv, or shorten it in map().');
        }

        // what XML cannot hold is written as _x0007_, and a text that looks like that gets its _ written so
        $text = preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $text);
        $text = preg_replace_callback('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\x{FFFE}|\x{FFFF}/u', fn (array $m) => sprintf('_x%04X_', mb_ord($m[0], 'UTF-8')), $text);

        return '<c r="'.$at.'" t="inlineStr"'.($style ? ' s="'.$style.'"' : '').'><is><t xml:space="preserve">'.htmlspecialchars($text, ENT_XML1 | ENT_QUOTES).'</t></is></c>';
    }

    /** The number Excel has for a date: whole for a day, with a fraction for a time of day. Null when it has none. */
    private function day(DateTimeInterface $date): int|float|null
    {
        [$year, $month, $day, $hour, $minute, $second] = array_map(intval(...), explode(' ', $date->format('Y n j G i s')));
        if ($year > 9999 || $year < 1900 || ($year === 1900 && $month < 3)) {      // and it believes in 29 February 1900
            return null;
        }
        $seconds = $hour * 3600 + $minute * 60 + $second;
        $whole = intdiv(gmmktime(12, 0, 0, $month, $day, $year) - 43200, 86400) + 25569;

        return $seconds === 0 ? $whole : $whole + $seconds / 86400;
    }

    private function width(mixed $value): int
    {
        return match (true) {
            $value instanceof DateTimeInterface => strlen($this->dateFormat) + ($value->format('His') === '000000' ? 0 : 9),
            is_string($value) => mb_strlen(strtok($value, "\n") ?: ''),
            is_scalar($value) => strlen((string) $value),
            default => 0,
        };
    }

    private function startSheet(): void
    {
        $this->sheet = fopen($this->folder.'/sheet'.++$this->sheets.'.xml', 'w') ?: throw new SheetloadException('No temporary file can be made.');
        $this->at = 1;

        $columns = $cells = '';
        foreach ($this->headings as $i => $heading) {
            $columns .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.min(60, max(8, $this->widths[$i] + 3)).'" customWidth="1"/>';
            $cells .= $this->textCell($this->letters[$i].'1', $heading, $i, self::HEADING);
        }
        $this->put('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            // the headings stay in sight
            .'<sheetViews><sheetView workbookViewId="0"'.($this->sheets === 1 ? ' tabSelected="1"' : '').'><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<cols>'.$columns.'</cols><sheetData><row r="1">'.$cells.'</row>');
    }

    private function endSheet(): void
    {
        $this->put('</sheetData></worksheet>', true);
        if (! fclose($this->sheet)) {
            throw new SheetloadException('The disk is full: the file cannot be written.');
        }
    }

    private function put(string $xml, bool $now = false): void
    {
        $this->waiting .= $xml;
        if ($now || strlen($this->waiting) >= 65536) {
            if (fwrite($this->sheet, $this->waiting) !== strlen($this->waiting)) {
                throw new SheetloadException('The disk is full: the file cannot be written.');
            }
            $this->waiting = '';
        }
    }

    /** "Payments", "Payments 2"…: 31 characters at most, and without those Excel refuses. */
    private function sheetName(int $number): string
    {
        $end = $number === 1 ? '' : ' '.$number;
        $name = trim(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', mb_scrub($this->name, 'UTF-8')), " '\n\r\t");

        return mb_substr($name === '' ? 'Sheet' : $name, 0, 31 - strlen($end)).$end;
    }

    /** @return array<string, string> */
    private function parts(): array
    {
        $types = $list = $relations = '';
        for ($i = 1; $i <= $this->sheets; $i++) {
            $types .= '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $list .= '<sheet name="'.htmlspecialchars($this->sheetName($i), ENT_XML1 | ENT_QUOTES).'" sheetId="'.$i.'" r:id="rId'.$i.'"/>';
            $relations .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
        }
        $date = htmlspecialchars($this->dateFormat, ENT_XML1 | ENT_QUOTES);

        return [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$types.'</Types>',
            '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView/></bookViews><sheets>'.$list.'</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relations
                .'<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<numFmts count="2"><numFmt numFmtId="164" formatCode="'.$date.'"/><numFmt numFmtId="165" formatCode="'.$date.' hh:mm:ss"/></numFmts>'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                .'<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
                .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        ];
    }
}
