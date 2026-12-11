<?php

namespace App\Exports;

use App\Models\Invoice;
use App\Support\InvoiceExcelLayout;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;

class InvoiceExport
{
    protected ?string $studentLevel;

    /** @var array<int, string> */
    private array $parentNames = [];

    public function __construct(?string $studentLevel = null)
    {
        $this->studentLevel = $studentLevel;
    }

    public function download(): Response
    {
        $spreadsheet = $this->build();
        $writer = new Xlsx($spreadsheet);
        $filename = 'Invoice-Export-'.now()->format('Y-m-d').'.xlsx';

        return response()->stream(function () use ($writer) {
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'max-age=0',
        ]);
    }

    protected function build(): Spreadsheet
    {
        $levels = InvoiceExcelLayout::levelsFromRequest($this->studentLevel);
        $invoices = Invoice::query()
            ->with(['items.payments'])
            ->orderByRaw('LOWER(student_name) ASC')
            ->orderBy('id', 'asc')
            ->get();

        $this->loadParentNames($invoices);

        $grouped = [];
        $unknown = [];

        foreach ($invoices as $invoice) {
            $level = InvoiceExcelLayout::normalizeLevel($invoice->student_level);

            if ($level === null) {
                $unknown[] = $invoice;

                continue;
            }

            if ($this->studentLevel && ! in_array($level, $levels, true)) {
                continue;
            }

            $grouped[$level][] = $invoice;
        }

        $sheetLevels = $levels;
        if (! $this->studentLevel && $unknown !== []) {
            $sheetLevels[] = 'Lainnya';
            $grouped['Lainnya'] = $unknown;
        }

        $spreadsheet = new Spreadsheet;
        $first = true;

        foreach ($sheetLevels as $level) {
            $sheet = $first ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $first = false;

            $sheet->setTitle($level);
            $this->writeSheet($sheet, $level, $grouped[$level] ?? []);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    public static function template(?string $studentLevel = null): Response
    {
        $export = new self($studentLevel);
        $spreadsheet = $export->buildTemplate();
        $writer = new Xlsx($spreadsheet);

        return response()->stream(function () use ($writer) {
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="Template-Import-Invoice.xlsx"',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    protected function buildTemplate(): Spreadsheet
    {
        $levels = InvoiceExcelLayout::levelsFromRequest($this->studentLevel);
        $spreadsheet = new Spreadsheet;
        $first = true;

        foreach ($levels as $level) {
            $sheet = $first ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $first = false;

            $sheet->setTitle($level);
            $this->writeTemplateSheet($sheet, $level);
        }

        $this->buildGuideSheet($spreadsheet);
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    private function loadParentNames($invoices): void
    {
        $studentIds = $invoices->pluck('student_id')->filter()->unique()->values();

        if ($studentIds->isEmpty()) {
            return;
        }

        try {
            $this->parentNames = DB::table('students')
                ->whereIn('id', $studentIds)
                ->pluck('parent_name', 'id')
                ->all();
        } catch (\Throwable $e) {
            $this->parentNames = [];
        }
    }

    /**
     * @param  array<int, Invoice>  $invoices
     */
    private function writeSheet(Worksheet $sheet, string $level, array $invoices): void
    {
        $blocks = $this->buildBlocks($level, $invoices);
        [$headers, $columns, $formats, $firstBlockColumn] = $this->buildColumns($blocks);

        $this->writeHeader($sheet, $headers);

        $row = 2;
        foreach ($invoices as $index => $invoice) {
            $this->writeIdentityRow($sheet, $row, $index + 1, $invoice);

            foreach ($blocks as $block) {
                $this->writeBlockRow($sheet, $row, $block, $invoice);
            }

            $this->writeSummaryRow($sheet, $row, $blocks);

            if ($row % 2 === 0) {
                $sheet->getStyle([1, $row, count($headers), $row])
                    ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('f0f4f8');
            }

            $row++;
        }

        $this->applyFormats($sheet, $formats, $row - 1, count($headers));
        $this->finalizeSheet($sheet, $firstBlockColumn, count($headers), max(2, $row - 1));
    }

    private function writeTemplateSheet(Worksheet $sheet, string $level): void
    {
        $blocks = $this->buildBlocks($level, []);
        [$headers, $columns, $formats, $firstBlockColumn] = $this->buildColumns($blocks);

        $this->writeHeader($sheet, $headers);

        foreach ($formats['money'] as $col) {
            $sheet->getStyle([$col, 2, $col, 200])->getNumberFormat()->setFormatCode('#,##0');
        }
        foreach ($formats['percent'] as $col) {
            $sheet->getStyle([$col, 2, $col, 200])->getNumberFormat()->setFormatCode('0.##%');
        }
        foreach ($formats['date'] as $col) {
            $sheet->getStyle([$col, 2, $col, 200])->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        }

        $this->finalizeSheet($sheet, $firstBlockColumn, count($headers), 1);
    }

    /**
     * @param  array<int, Invoice>  $invoices
     * @return array<string, array<string, mixed>>
     */
    private function buildBlocks(string $level, array $invoices): array
    {
        $admissionTerms = InvoiceExcelLayout::defaultTerms($level);
        $sppLabels = [];
        $genericLabels = [];

        foreach ($invoices as $invoice) {
            foreach ($invoice->items as $item) {
                $description = trim((string) $item->description);
                $normalized = $this->normalizedDescription($description);

                if ($normalized === '') {
                    continue;
                }

                if ($this->isSpp($normalized)) {
                    $sppLabels[strtolower($description)] = $description;
                } elseif (! $this->isRegistration($normalized)
                    && ! $this->isAdmission($normalized)
                    && ! $this->isDevelopment($normalized)) {
                    $genericLabels[strtolower($description)] = $description;
                }

                if ($this->isAdmission($normalized)) {
                    $admissionTerms = max($admissionTerms, $item->payments->count());
                }
            }
        }

        if ($invoices === []) {
            $sppLabels['spp juli'] = 'SPP Juli';
        }

        ksort($sppLabels, SORT_NATURAL | SORT_FLAG_CASE);
        ksort($genericLabels, SORT_NATURAL | SORT_FLAG_CASE);

        $blocks = [];
        $blocks['registration'] = $this->defineBlock('registration', 'Registration Fee', 1);
        $blocks['admission'] = $this->defineBlock('admission', 'Admission Fee', max(1, $admissionTerms));

        foreach ($sppLabels as $key => $label) {
            $terms = InvoiceExcelLayout::DEFAULT_SPP_TERMS;

            foreach ($invoices as $invoice) {
                foreach ($invoice->items as $item) {
                    if (strtolower(trim((string) $item->description)) === $key) {
                        $terms = max($terms, $item->payments->count());
                    }
                }
            }

            $blocks['spp:'.$key] = $this->defineBlock('spp', $label, max(2, $terms));
        }

        $blocks['development'] = $this->defineBlock('development', 'Development Fee', 1);

        foreach ($genericLabels as $key => $label) {
            $blocks['generic:'.$key] = $this->defineBlock('generic', $label, 1);
        }

        return $blocks;
    }

    /**
     * @return array<string, mixed>
     */
    private function defineBlock(string $type, string $label, int $terms): array
    {
        return [
            'type' => $type,
            'label' => $label,
            'terms' => max(1, $terms),
            'columns' => [],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @return array{0: array<int, array{label: string, width: int, kind: string}>, 1: array<string, int>, 2: array<string, array<int, int>>, 3: int}
     */
    private function buildColumns(array &$blocks): array
    {
        $headers = [];
        $columns = [];

        $identity = [
            ['No.', 7, 'identity'],
            ["Student's Name", 30, 'identity'],
            ["Parent's Name", 28, 'identity'],
            ['New INVOICE', 24, 'identity'],
            ['INVOICE lama', 24, 'identity'],
            ['Phone Number', 18, 'identity'],
            ['Class', 10, 'identity'],
            ['Screening', 10, 'identity'],
            ['Payment Status', 45, 'notes'],
            ['Jatuh Tempo', 13, 'date'],
        ];

        foreach ($identity as [$label, $width, $kind]) {
            $this->addColumn($headers, $columns, $label, $width, $kind);
        }

        $firstBlockColumn = count($headers) + 1;

        foreach ($blocks as $key => $block) {
            $blocks[$key] = $this->addBlockColumns($headers, $columns, $block);
        }

        $summary = [
            ['Total Tagihan', 18, 'computed'],
            ['Total Dibayar', 18, 'computed'],
            ['Sisa Tagihan', 18, 'computed'],
            ['Status', 14, 'status'],
        ];

        foreach ($summary as [$label, $width, $kind]) {
            $this->addColumn($headers, $columns, $label, $width, $kind);
        }

        $formats = ['money' => [], 'percent' => [], 'date' => []];
        foreach ($headers as $index => $header) {
            $col = $index + 1;
            if ($header['kind'] === 'money' || $header['kind'] === 'computed') {
                $formats['money'][] = $col;
            } elseif ($header['kind'] === 'percent') {
                $formats['percent'][] = $col;
            } elseif ($header['kind'] === 'date') {
                $formats['date'][] = $col;
            }
        }

        return [$headers, $columns, $formats, $firstBlockColumn];
    }

    /**
     * @param  array<int, array{label: string, width: int, kind: string}>  $headers
     * @param  array<string, int>  $columns
     */
    private function addColumn(array &$headers, array &$columns, string $label, int $width, string $kind): int
    {
        $col = count($headers) + 1;
        $headers[] = ['label' => $label, 'width' => $width, 'kind' => $kind];
        $columns[$label] = $col;

        return $col;
    }

    /**
     * @param  array<int, array{label: string, width: int, kind: string}>  $headers
     * @param  array<string, int>  $columns
     * @return array<string, mixed>
     */
    private function addBlockColumns(array &$headers, array &$columns, array $block): array
    {
        $type = $block['type'];
        $label = $block['label'];
        $terms = (int) $block['terms'];

        $normal = $this->addColumn($headers, $columns, $this->blockHeader($type, $label, 'normal'), 18, 'money');
        $percent = $this->addColumn($headers, $columns, $this->blockHeader($type, $label, 'percent'), 12, 'percent');
        $discount = $this->addColumn($headers, $columns, $this->blockHeader($type, $label, 'discount'), 17, 'money');
        $final = $this->addColumn($headers, $columns, $this->blockHeader($type, $label, 'final'), 20, 'computed');

        $termDateColumns = [];
        $termAmountColumns = [];

        for ($term = 1; $term <= $terms; $term++) {
            $termDateColumns[$term] = $this->addColumn(
                $headers,
                $columns,
                $this->blockHeader($type, $label, 'date', $term),
                15,
                'date'
            );
            $termAmountColumns[$term] = $this->addColumn(
                $headers,
                $columns,
                $this->blockHeader($type, $label, 'amount', $term),
                17,
                'money'
            );
        }

        $total = $this->addColumn($headers, $columns, $this->blockHeader($type, $label, 'total'), 18, 'computed');
        $outstanding = $this->addColumn($headers, $columns, $this->blockHeader($type, $label, 'outstanding'), 18, 'computed');
        $status = $this->addColumn($headers, $columns, $this->blockHeader($type, $label, 'status'), 14, 'status');

        return [
            'type' => $type,
            'label' => $label,
            'terms' => $terms,
            'columns' => [
                'normal' => $normal,
                'percent' => $percent,
                'discount' => $discount,
                'final' => $final,
                'term_dates' => $termDateColumns,
                'term_amounts' => $termAmountColumns,
                'total' => $total,
                'outstanding' => $outstanding,
                'status' => $status,
            ],
        ];
    }

    private function blockHeader(string $type, string $label, string $part, ?int $term = null): string
    {
        return match ($type) {
            'registration' => match ($part) {
                'normal' => 'Normal Registration Fee',
                'percent' => 'Discount Registration Fee %',
                'discount' => 'Amount Discount Registration Fee',
                'final' => 'Nominal After Discount Registration Fee',
                'date' => 'Date of Payment Registration Fee',
                'amount' => 'Amount Paid Registration Fee',
                'total' => 'Total Paid Registration Fee',
                'outstanding' => 'Outstanding Registration Fee',
                'status' => 'Status Registration Fee',
            },
            'admission' => match ($part) {
                'normal' => 'Normal Admission Fee',
                'percent' => 'Discount Admission Fee %',
                'discount' => 'Amount Discount Admission Fee',
                'final' => 'Nominal After Discount Admission Fee',
                'date' => "Date of Payment Term {$term}",
                'amount' => "Amount Term {$term}",
                'total' => 'Total Paid Admission',
                'outstanding' => 'Outstanding Admission',
                'status' => 'Status Admission',
            },
            'development' => match ($part) {
                'normal' => 'Normal Development Fee',
                'percent' => 'Discount Development Fee %',
                'discount' => 'Amount Discount Development Fee',
                'final' => 'Nominal After Discount Development Fee',
                'date' => 'Date of Payment Development Fee',
                'amount' => 'Amount Development Fee',
                'total' => 'Total Paid Development Fee',
                'outstanding' => 'Outstanding Development Fee',
                'status' => 'Status Development Fee',
            },
            'spp' => match ($part) {
                'normal' => "Normal {$label}",
                'percent' => "Discount {$label} %",
                'discount' => "Amount Discount {$label}",
                'final' => "Nominal After Discount {$label}",
                'date' => "Date of Payment {$label} Term {$term}",
                'amount' => "Amount {$label} Term {$term}",
                'total' => "Total Paid {$label}",
                'outstanding' => "Outstanding {$label}",
                'status' => "Status {$label}",
            },
            default => match ($part) {
                'normal' => "Normal {$label}",
                'percent' => "Discount {$label} %",
                'discount' => "Amount Discount {$label}",
                'final' => "Nominal After Discount {$label}",
                'date' => "Date of Payment {$label}",
                'amount' => "Amount Paid {$label}",
                'total' => "Total Paid {$label}",
                'outstanding' => "Outstanding {$label}",
                'status' => "Status {$label}",
            },
        };
    }

    private function writeHeader(Worksheet $sheet, array $headers): void
    {
        $colors = [
            'identity' => '1e3a5f',
            'notes' => '1e3a5f',
            'money' => '2563eb',
            'percent' => '2563eb',
            'date' => '2563eb',
            'computed' => '0f766e',
            'status' => '0f766e',
        ];

        foreach ($headers as $index => $header) {
            $col = $index + 1;

            $sheet->setCellValue([$col, 1], $header['label']);
            $sheet->getColumnDimensionByColumn($col)->setWidth($header['width']);
            $sheet->getStyle([$col, 1])->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => $colors[$header['kind']] ?? '1e3a5f'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                    'wrapText' => true,
                ],
            ]);
        }

        $sheet->getRowDimension(1)->setRowHeight(34);
    }

    private function writeIdentityRow(Worksheet $sheet, int $row, int $number, Invoice $invoice): void
    {
        $parentName = $invoice->student_id
            ? ($this->parentNames[$invoice->student_id] ?? null)
            : null;

        $sheet->setCellValue([1, $row], $number);
        $sheet->setCellValue([2, $row], $invoice->student_name);
        $sheet->setCellValue([3, $row], $parentName);
        $sheet->setCellValue([4, $row], $invoice->invoice_number);
        $sheet->setCellValue([5, $row], null);
        $sheet->setCellValue([6, $row], null);
        $sheet->setCellValue([7, $row], $invoice->student_level);
        $sheet->setCellValue([8, $row], null);
        $sheet->setCellValue([9, $row], $invoice->notes);
        $this->writeDate($sheet, 10, $row, $invoice->due_date);
    }

    private function writeBlockRow(Worksheet $sheet, int $row, array $block, Invoice $invoice): void
    {
        $data = $this->blockData($invoice, $block);

        if ($data === null) {
            return;
        }

        $amount = (float) $data['amount'];
        $discount = (float) $data['discount'];
        $payments = $data['payments'];
        $columns = $block['columns'];

        $normalLetter = Coordinate::stringFromColumnIndex($columns['normal']);
        $percentLetter = Coordinate::stringFromColumnIndex($columns['percent']);
        $discountLetter = Coordinate::stringFromColumnIndex($columns['discount']);
        $finalLetter = Coordinate::stringFromColumnIndex($columns['final']);
        $totalLetter = Coordinate::stringFromColumnIndex($columns['total']);

        $sheet->setCellValue([$columns['normal'], $row], $amount > 0 ? $amount : null);
        $sheet->setCellValue(
            [$columns['percent'], $row],
            $amount > 0 ? InvoiceExcelLayout::discountFraction($discount, $amount) : null
        );
        $sheet->setCellValue([$columns['discount'], $row], "={$normalLetter}{$row}*{$percentLetter}{$row}");
        $sheet->setCellValue([$columns['final'], $row], "={$normalLetter}{$row}-{$discountLetter}{$row}");

        $termRefs = [];

        foreach ($columns['term_amounts'] as $term => $amountCol) {
            $payment = $payments[$term - 1] ?? null;
            $dateCol = $columns['term_dates'][$term] ?? null;

            if ($payment !== null) {
                if ($dateCol !== null) {
                    $this->writeDate($sheet, $dateCol, $row, $payment['date'] ?? null);
                }

                $sheet->setCellValue([$amountCol, $row], $payment['amount']);
            }

            $termRefs[] = Coordinate::stringFromColumnIndex($amountCol).$row;
        }

        $sheet->setCellValue([$columns['total'], $row], '='.($termRefs === [] ? '0' : 'SUM('.implode(',', $termRefs).')'));
        $sheet->setCellValue(
            [$columns['outstanding'], $row],
            "=MAX(0,{$finalLetter}{$row}-{$totalLetter}{$row})"
        );
        $sheet->setCellValue(
            [$columns['status'], $row],
            "=IF({$finalLetter}{$row}<=0,\"Lunas\",IF({$totalLetter}{$row}<=0,\"Belum Lunas\",IF({$totalLetter}{$row}>={$finalLetter}{$row},\"Lunas\",\"Sebagian\")))"
        );
    }

    /**
     * @return array{amount: float, discount: float, payments: array<int, array{amount: float, date: ?string}>}|null
     */
    private function blockData(Invoice $invoice, array $block): ?array
    {
        $items = $invoice->items->filter(fn ($item) => $this->itemMatchesBlock($item, $block));

        if ($items->isEmpty()) {
            return null;
        }

        $amount = 0.0;
        $discount = 0.0;
        $payments = [];

        foreach ($items as $item) {
            $amount += (float) $item->amount;
            $discount += (float) $item->discount_amount;

            foreach ($item->payments as $payment) {
                $payments[] = [
                    'amount' => (float) $payment->amount,
                    'date' => $payment->payment_date?->toDateString(),
                    'id' => $payment->id,
                ];
            }
        }

        usort($payments, function (array $a, array $b) {
            return [$a['date'], $a['id']] <=> [$b['date'], $b['id']];
        });

        if (in_array($block['type'], ['registration', 'development', 'generic'], true)) {
            $totalPaid = array_sum(array_column($payments, 'amount'));
            $latestDate = null;

            foreach ($payments as $payment) {
                if ($payment['date'] && ($latestDate === null || $payment['date'] > $latestDate)) {
                    $latestDate = $payment['date'];
                }
            }

            $payments = $totalPaid > 0
                ? [['amount' => $totalPaid, 'date' => $latestDate]]
                : [];
        }

        if ($amount <= 0 && $payments === []) {
            return null;
        }

        return [
            'amount' => $amount,
            'discount' => $discount,
            'payments' => $payments,
        ];
    }

    private function writeSummaryRow(Worksheet $sheet, int $row, array $blocks): void
    {
        $finalRefs = [];
        $totalRefs = [];

        foreach ($blocks as $block) {
            $finalRefs[] = Coordinate::stringFromColumnIndex($block['columns']['final']).$row;
            $totalRefs[] = Coordinate::stringFromColumnIndex($block['columns']['total']).$row;
        }

        $lastColumn = $this->lastBlockColumn($blocks);
        $totalCol = $lastColumn + 1;
        $paidCol = $lastColumn + 2;
        $remainingCol = $lastColumn + 3;
        $statusCol = $lastColumn + 4;

        $totalLetter = Coordinate::stringFromColumnIndex($totalCol);
        $paidLetter = Coordinate::stringFromColumnIndex($paidCol);

        $sheet->setCellValue([$totalCol, $row], '='.($finalRefs === [] ? '0' : 'SUM('.implode(',', $finalRefs).')'));
        $sheet->setCellValue([$paidCol, $row], '='.($totalRefs === [] ? '0' : 'SUM('.implode(',', $totalRefs).')'));
        $sheet->setCellValue([$remainingCol, $row], "=MAX(0,{$totalLetter}{$row}-{$paidLetter}{$row})");
        $sheet->setCellValue(
            [$statusCol, $row],
            "=IF({$totalLetter}{$row}<=0,\"Lunas\",IF({$paidLetter}{$row}<=0,\"Belum Lunas\",IF({$paidLetter}{$row}>={$totalLetter}{$row},\"Lunas\",\"Sebagian\")))"
        );
    }

    private function lastBlockColumn(array $blocks): int
    {
        $last = 10;

        foreach ($blocks as $block) {
            $last = max($last, (int) $block['columns']['status']);
        }

        return $last;
    }

    private function writeDate(Worksheet $sheet, int $col, int $row, mixed $date): void
    {
        if (! $date) {
            return;
        }

        $sheet->setCellValue([$col, $row], ExcelDate::PHPToExcel(Carbon::parse($date)->toDateTime()));
    }

    private function applyFormats(Worksheet $sheet, array $formats, int $lastRow, int $lastColumn): void
    {
        if ($lastRow < 2) {
            return;
        }

        foreach ($formats['money'] as $col) {
            $sheet->getStyle([$col, 2, $col, $lastRow])->getNumberFormat()->setFormatCode('#,##0');
        }
        foreach ($formats['percent'] as $col) {
            $sheet->getStyle([$col, 2, $col, $lastRow])->getNumberFormat()->setFormatCode('0.##%');
        }
        foreach ($formats['date'] as $col) {
            $sheet->getStyle([$col, 2, $col, $lastRow])->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        }

        $sheet->getStyle([1, 1, $lastColumn, $lastRow])
            ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    }

    private function finalizeSheet(Worksheet $sheet, int $firstBlockColumn, int $lastColumn, int $lastRow): void
    {
        $lastColumnLetter = Coordinate::stringFromColumnIndex($lastColumn);
        $freezeColumn = Coordinate::stringFromColumnIndex($firstBlockColumn);

        $sheet->setAutoFilter("A1:{$lastColumnLetter}1");
        $sheet->freezePane("{$freezeColumn}2");
        $sheet->getStyle([1, 1, $lastColumn, max(1, $lastRow)])->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
    }

    private function buildGuideSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Petunjuk');
        $sheet->getColumnDimension('A')->setWidth(130);

        $lines = [
            'PETUNJUK IMPORT INVOICE',
            '',
            '1. Satu baris mewakili satu invoice. Gunakan sheet sesuai level: P1, P2, K1, K2, Primary.',
            '2. Kolom New INVOICE wajib diisi dan tidak boleh duplikat.',
            '3. Tanggal invoice diambil dari Date of Payment Registration Fee. Jika kosong/Free, dipakai tanggal pembayaran paling awal.',
            '4. Jatuh Tempo opsional. Jika kosong, sistem memakai tanggal invoice + 30 hari.',
            '5. Persentase boleh ditulis 0.3 (30%) atau 30 (30%).',
            '6. Diskon (Rp) dan Nominal After Discount dihitung dari kolom persen. Jika Diskon (Rp) diisi, nilainya dipakai agar total tetap persis.',
            '7. Jumlah termin Admission mengikuti level: P1 4, P2 6, K1 4, K2 8, Primary 5. Import menerima jumlah termin berapa pun.',
            '8. SPP boleh memiliki beberapa blok, misalnya SPP Juli dan SPP Agustus.',
            '9. Kolom Payment Status disimpan sebagai catatan invoice.',
            '10. Total Paid, Outstanding, dan Status dihitung otomatis oleh server.',
            '',
            'MODE IMPORT:',
            'create         : hanya membuat invoice baru; nomor yang sudah ada dilewati.',
            'replace_all    : update header, ganti seluruh item dan pembayaran.',
            'replace_items  : update header dan item/diskon; pembayaran lama dipertahankan.',
            'payment_only   : hanya menambah pembayaran yang belum ada.',
            '',
            'Status item yang dipakai: Lunas, Belum Lunas, Sebagian.',
        ];

        foreach ($lines as $index => $line) {
            $row = $index + 1;
            $sheet->setCellValue([1, $row], $line);
            $sheet->getStyle([1, $row])->getAlignment()->setWrapText(true);
        }

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
    }

    private function itemMatchesBlock($item, array $block): bool
    {
        $normalized = $this->normalizedDescription((string) $item->description);

        return match ($block['type']) {
            'registration' => $this->isRegistration($normalized),
            'admission' => $this->isAdmission($normalized),
            'development' => $this->isDevelopment($normalized),
            'spp' => $this->isSpp($normalized)
                && $normalized === $this->normalizedDescription((string) $block['label']),
            default => ! $this->isRegistration($normalized)
                && ! $this->isAdmission($normalized)
                && ! $this->isDevelopment($normalized)
                && ! $this->isSpp($normalized)
                && $normalized === $this->normalizedDescription((string) $block['label']),
        };
    }

    private function normalizedDescription(string $description): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', $description) ?? $description));
    }

    private function isRegistration(string $description): bool
    {
        return str_contains($description, 'registration');
    }

    private function isAdmission(string $description): bool
    {
        return str_contains($description, 'admission')
            && ! str_contains($description, 'spp');
    }

    private function isDevelopment(string $description): bool
    {
        return str_contains($description, 'development');
    }

    private function isSpp(string $description): bool
    {
        return str_starts_with($description, 'spp');
    }
}
