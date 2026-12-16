<?php

namespace Tekkenking\Sheetload;

use DOMElement;
use Generator;
use SimpleXMLElement;
use XMLReader;
use ZipArchive;

/**
 * The rows of an .xlsx file, one at a time, straight from the compressed file: one row in memory, whatever the size.
 *
 * Values are as stored: text, number, true or false, or null. Number formats are not applied, so a date is a number
 * (see ExcelDate). A formula gives the result saved in the file, or MissingResult::Formula when there is none, or only a 0
 * in a workbook whose formulas are still to be worked out.
 */
class XlsxReader implements Reader
{
    private const LAST_COLUMN = 16384;

    private ZipArchive $zip;

    /** A copy with a plain name, when the path itself cannot be written as zip://path#part. */
    private ?string $copy = null;

    /** @var resource|null the texts cells share, one after another, in a temporary file that goes when it is closed */
    private $texts = null;

    /** Where each text starts in that file, 8 bytes each, and where the last one ends. */
    private string $starts = '';

    /** Whether the program that wrote the file left the formulas to Excel. XlsxWriter then saves 0 as the result of each. */
    private bool $formulasWait = false;

    public function __construct(private string $path)
    {
        $this->zip = new ZipArchive();

        if (! is_file($path) || $this->zip->open($path) !== true) {
            throw new SheetloadException('The file cannot be opened as an Excel workbook (.xlsx).');
        }
        if (strpbrk($path, '#%?') !== false) {
            $this->copy = $this->path = tempnam(sys_get_temp_dir(), 'sheetload') ?: throw new SheetloadException('No temporary file can be made.');
            copy($path, $this->copy);
        }
    }

    public function __destruct()
    {
        if ($this->copy !== null) {
            @unlink($this->copy);
        }
    }

    public function sheets(): Generator
    {
        $workbook = $this->target($this->relations('_rels/.rels'), 'officeDocument') ?? 'xl/workbook.xml';
        $folder = ltrim(dirname($workbook).'/', './');
        $relations = $this->relations($folder.'_rels/'.basename($workbook).'.rels', $folder);

        $xml = $this->small($workbook) ?? throw new SheetloadException('The file holds no workbook.');
        if ($this->isOn($xml, 'workbookPr', 'date1904')) {
            throw new SheetloadException(self::FROM_1904);
        }
        $this->formulasWait = $this->isOn($xml, 'calcPr', 'fullCalcOnLoad');
        $this->keepTexts($this->target($relations, 'sharedStrings'));

        foreach ($xml->xpath('//*[local-name()="sheets"]/*[local-name()="sheet"]') as $sheet) {
            $id = (string) ($sheet->xpath('@*[local-name()="id"]')[0] ?? '');
            if (($relations[$id]['type'] ?? '') === 'worksheet') {
                yield (string) $sheet['name'] => $this->rows($relations[$id]['target']);
            }
        }
    }

    private function isOn(SimpleXMLElement $workbook, string $element, string $attribute): bool
    {
        return in_array(trim((string) ($workbook->xpath('/*/*[local-name()="'.$element.'"]/@'.$attribute)[0] ?? '')), ['1', 'true'], true);
    }

    /** @return Generator<int, array<int, mixed>> */
    private function rows(string $part): Generator
    {
        $number = 0;

        foreach ($this->elements($part, 'row') ?? throw new SheetloadException('A sheet of the workbook is missing.') as $row) {
            $number = (int) $row->getAttribute('r') ?: $number + 1;
            $cells = [];
            $column = 0;

            for ($cell = $row->firstChild; $cell; $cell = $cell->nextSibling) {
                if ($cell->localName === 'c') {
                    $at = $cell->getAttribute('r');
                    $column = $at === '' ? $column + 1 : $this->column($at);
                    $cells[$column] = $this->value($cell);
                }
            }

            yield $number => $cells;
        }
    }

    /** "AB12" is column 28. */
    private function column(string $at): int
    {
        $column = 0;
        for ($i = 0; isset($at[$i]) && ctype_alpha($at[$i]); $i++) {
            $column = $column * 26 + ord(strtoupper($at[$i])) - 64;
        }

        return $column >= 1 && $column <= self::LAST_COLUMN ? $column : throw new SheetloadException('The workbook is damaged: there is no cell "'.substr($at, 0, 20).'".');
    }

    private function value(DOMElement $cell): mixed
    {
        $type = $cell->getAttribute('t');

        if ($type === 'inlineStr') {
            return $this->text($this->child($cell, 'is'));
        }

        $stored = $this->child($cell, 'v')?->textContent;

        // only a text can be empty and still be a result: Excel writes t="str" with an empty <v>
        if (($stored === null || ($stored === '' && $type !== 'str')) && $this->child($cell, 'f')) {
            return MissingResult::Formula;
        }

        if ($this->formulasWait && in_array($type, ['', 'n'], true) && is_numeric($stored) && (float) $stored === 0.0 && $this->child($cell, 'f')) {
            return MissingResult::Formula;
        }

        if ($type === 's') {
            return (string) $stored === '' ? '' : $this->sharedText((int) $stored);
        }
        if ($stored === null) {
            return null;
        }

        return match ($type) {
            'b' => (bool) $stored,
            'str', 'e', 'd' => $stored,
            default => is_numeric($stored) ? $stored + 0 : $stored,
        };
    }

    /** The text of a shared or inline string: its own, or that of its runs when parts of it are formatted. */
    private function text(?DOMElement $holder): string
    {
        if ($holder === null) {
            return '';
        }
        if ($own = $this->child($holder, 't')) {
            return $this->unescape($own->textContent);
        }

        $text = '';
        for ($run = $holder->firstChild; $run; $run = $run->nextSibling) {
            if ($run->localName === 'r') {
                $text .= $this->unescape((string) $this->child($run, 't')?->textContent);
            }
        }

        return $text;
    }

    /** Excel writes characters XML cannot hold as _x000D_. */
    private function unescape(string $text): string
    {
        return str_contains($text, '_x')
            ? preg_replace_callback('/_x([0-9A-F]{4})_/', fn (array $m) => mb_chr(hexdec($m[1]), 'UTF-8') ?: $m[0], $text)
            : $text;
    }

    private function keepTexts(?string $part): void
    {
        $this->texts = tmpfile() ?: throw new SheetloadException('No temporary file can be made.');
        $this->starts = pack('P', $end = 0);

        $index = $part === null ? false : $this->zip->locateName($part, ZipArchive::FL_NOCASE);
        if ($index === false) {
            return;
        }

        $part = $this->zip->getNameIndex($index);
        foreach ($this->hasMoreThanTexts($part) ? $this->textsWithCare($part) : $this->texts($part) as $text) {
            if (fwrite($this->texts, $text) !== strlen($text)) {
                throw new SheetloadException('The disk is full: the workbook cannot be read.');
            }
            $this->starts .= pack('P', $end += strlen($text));
        }
    }

    /** The quick way: all the text inside an item is its text. A large workbook has a million of them. */
    private function texts(string $part): Generator
    {
        $reader = $this->open($part);

        do {
            $more = $this->advance($reader, 'read');
        } while ($more && ! ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si'));

        while ($more) {
            $text = $reader->readString();
            $more = $this->advance($reader, 'next');
            while ($more && ! ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si')) {
                $more = $this->advance($reader, 'next');
            }
            yield $this->unescape($text);
        }
    }

    private function textsWithCare(string $part): Generator
    {
        foreach ($this->walk($part, 'si') as $item) {
            yield $this->text($item);
        }
    }

    /** Whether items hold what is not their text: how a Japanese text is pronounced (rPh), or line breaks between the tags. */
    private function hasMoreThanTexts(string $part): bool
    {
        $stream = $this->zip->getStream($part);
        $end = '';

        while ($stream && ! feof($stream)) {
            $piece = $end.fread($stream, 1 << 20);
            if (preg_match('~<(\w+:)?rPh\b|(?<!\?)>\s+<(?!/(\w+:)?t>)~', $piece)) {      // the line break after the XML declaration is no matter
                return true;
            }
            $end = substr($piece, -200);
        }

        return false;
    }

    private function sharedText(int $index): string
    {
        if ($index < 0 || ($index + 2) * 8 > strlen($this->starts)) {
            throw new SheetloadException('The workbook is damaged: a cell points to a text that is not there.');
        }
        [1 => $start, 2 => $end] = unpack('P2', $this->starts, $index * 8);

        if ($start === $end) {
            return '';
        }
        fseek($this->texts, $start);

        return (string) stream_get_contents($this->texts, $end - $start);
    }

    /** @return Generator<int, DOMElement>|null every element of that name in turn; null when the part is not there */
    private function elements(string $part, string $name): ?Generator
    {
        $index = $this->zip->locateName($part, ZipArchive::FL_NOCASE);

        // the name as the file spells it
        return $index === false ? null : $this->walk($this->zip->getNameIndex($index), $name);
    }

    private function open(string $part): XMLReader
    {
        $reader = new XMLReader();

        return @$reader->open('zip://'.$this->path.'#'.$part, null, LIBXML_NONET) ? $reader : throw new SheetloadException('The workbook is damaged and cannot be read.');
    }

    /** @return Generator<int, DOMElement> */
    private function walk(string $part, string $name): Generator
    {
        $reader = $this->open($part);

        try {
            $more = $this->advance($reader, 'read');
            while ($more) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === $name) {
                    yield $this->advance($reader, 'expand') ?: throw new SheetloadException('The workbook is damaged and cannot be read to the end.');
                    $more = $this->advance($reader, 'next');
                } else {
                    $more = $this->advance($reader, 'read');
                }
            }
        } finally {
            $reader->close();
        }
    }

    /** One step. "No more" is only believed when nothing is wrong: a file cut short must not pass for one that ended. */
    private function advance(XMLReader $reader, string $step): DOMElement|bool
    {
        libxml_clear_errors();
        $result = @$reader->$step();

        if ($result === false && $error = libxml_get_last_error()) {
            libxml_clear_errors();

            throw new SheetloadException('The workbook is damaged and cannot be read to the end ('.trim($error->message).').');
        }

        return $result;
    }

    private function child(DOMElement $of, string $name): ?DOMElement
    {
        for ($node = $of->firstChild; $node; $node = $node->nextSibling) {
            if ($node->localName === $name) {
                return $node;
            }
        }

        return null;
    }

    private function small(string $part): ?SimpleXMLElement
    {
        $index = $this->zip->locateName($part, ZipArchive::FL_NOCASE);

        return $index === false ? null : (@simplexml_load_string((string) $this->zip->getFromIndex($index), options: LIBXML_NONET) ?: null);
    }

    /** @return array<string, array{type: string, target: string}> */
    private function relations(string $part, string $folder = ''): array
    {
        $found = [];
        foreach ($this->small($part)?->xpath('//*[local-name()="Relationship"]') ?? [] as $relation) {
            $target = (string) $relation['Target'];
            $found[(string) $relation['Id']] = [
                'type' => basename((string) $relation['Type']),
                'target' => str_starts_with($target, '/') ? ltrim($target, '/') : $folder.$target,
            ];
        }

        return $found;
    }

    /** @param  array<string, array{type: string, target: string}>  $relations */
    private function target(array $relations, string $type): ?string
    {
        foreach ($relations as $relation) {
            if ($relation['type'] === $type) {
                return $relation['target'];
            }
        }

        return null;
    }
}
