<?php

namespace App\Imports;

use App\Models\BankAccount;
use App\Models\Invoice;
use App\Support\InvoiceExcelLayout;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class InvoiceImport
{
    public array $errors = [];

    public array $warnings = [];

    public int $imported = 0;

    public int $updated = 0;

    public int $skipped = 0;

    public int $paymentsCreated = 0;

    private string $mode = 'create';

    /**
     * Kolom invoice dasar untuk template lama.
     */
    private const INVOICE_COLUMNS = [
        'invoice_number' => 'No. Invoice',
        'date' => 'Tanggal',
        'due_date' => 'Jatuh Tempo',
        'student_name' => 'Nama Siswa',
        'student_level' => 'Level',
        'notes' => 'Catatan',
    ];

    public function import(string $filePath, string $mode = 'create'): void
    {
        @set_time_limit(0);
        DB::disableQueryLog();

        $this->mode = in_array($mode, InvoiceExcelLayout::IMPORT_MODES, true)
            ? $mode
            : 'create';

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $spreadsheet = $reader->load($filePath);
        $rows = $this->parseWorkbook($spreadsheet);

        if ($this->errors !== []) {
            return;
        }

        if ($rows === []) {
            throw new InvalidArgumentException('Tidak ada data invoice yang bisa diimport.');
        }

        $this->validateRows($rows);

        if ($this->errors !== []) {
            return;
        }

        DB::beginTransaction();
        try {
            foreach ($rows as $row) {
                if (! empty($row['skip'])) {
                    continue;
                }

                $this->processRow($row);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseWorkbook(Spreadsheet $spreadsheet): array
    {
        $rows = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $title = trim($sheet->getTitle());

            if ($this->isGuideSheet($title)) {
                continue;
            }

            $data = $sheet->toArray(null, true, false, false);

            if (count($data) < 2) {
                continue;
            }

            $header = array_shift($data);
            $layout = $this->detectLayout($header);

            if ($layout === 'legacy') {
                [$legacyMap] = $this->parseLegacyHeaders($header);

                if (($legacyMap['invoice_number'] ?? null) === null
                    || ($legacyMap['student_name'] ?? null) === null) {
                    $this->warnings[] = "Sheet {$title}: dilewati karena tidak memiliki kolom No. Invoice dan Nama Siswa.";

                    continue;
                }

                $rows = array_merge($rows, $this->parseLegacySheet($title, $header, $data));
            } elseif ($layout === 'student_payment') {
                [$identity] = $this->parseStudentPaymentHeaders($header);

                if ($identity['invoice_number'] === null || $identity['student_name'] === null) {
                    $this->warnings[] = "Sheet {$title}: dilewati karena tidak memiliki kolom New INVOICE dan Student's Name.";

                    continue;
                }

                $rows = array_merge($rows, $this->parseStudentPaymentSheet($title, $header, $data));
            }
        }

        return $rows;
    }

    private function isGuideSheet(string $title): bool
    {
        return in_array(strtolower($title), [
            'petunjuk',
            'contoh',
            'guide',
            'summary',
            'rekap',
            'ringkasan',
        ], true);
    }

    private function detectLayout(array $headerRow): ?string
    {
        $headers = array_map(
            fn ($header) => $this->normalizeHeader((string) $header),
            $headerRow
        );

        foreach ($headers as $header) {
            if (str_contains($header, 'harga awal')) {
                return 'legacy';
            }
        }

        foreach ($headers as $header) {
            if (str_contains($header, 'new invoice')
                || str_contains($header, 'registration fee')
                || str_contains($header, 'admission fee')
                || str_contains($header, 'spp')
                || str_contains($header, 'development fee')) {
                return 'student_payment';
            }
        }

        if (in_array('no invoice', $headers, true) || in_array('nama siswa', $headers, true)) {
            return 'legacy';
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseStudentPaymentSheet(string $title, array $headerRow, array $data): array
    {
        [$identity, $blocks] = $this->parseStudentPaymentHeaders($headerRow);

        if ($identity['invoice_number'] === null || $identity['student_name'] === null) {
            throw new InvalidArgumentException(
                "Sheet {$title}: kolom New INVOICE dan Student's Name wajib ada."
            );
        }

        $rows = [];

        foreach ($data as $index => $row) {
            $rowNum = $index + 2;
            $invoiceNumber = $this->cell($row, $identity['invoice_number']);
            $studentName = $this->cell($row, $identity['student_name']);

            if ($invoiceNumber === '' && $studentName === '') {
                continue;
            }

            if (stripos($invoiceNumber, 'CONTOH') === 0 || stripos($studentName, 'CONTOH') === 0) {
                continue;
            }

            $label = "Sheet {$title} baris {$rowNum}";

            try {
                $level = InvoiceExcelLayout::normalizeLevel(
                    $this->cell($row, $identity['student_level'])
                ) ?? InvoiceExcelLayout::normalizeLevel($title);

                $rowDate = $identity['date'] !== null
                    ? $this->parseDate($row[$identity['date']] ?? null)
                    : null;

                $dueDate = $identity['due_date'] !== null
                    ? $this->parseDate($row[$identity['due_date']] ?? null)
                    : null;

                $built = $this->buildStudentPaymentItems($row, $blocks, $label);
                $items = $built['items'];

                $invoiceDate = $built['registration_date']
                    ?? $rowDate
                    ?? $this->earliestPaymentDate($items)
                    ?? now()->toDateString();

                $this->fillFallbackPaymentDates($items, $invoiceDate);
                $this->finalizeSppDescriptions($items, $invoiceDate);

                $rows[] = [
                    'sheet' => $title,
                    'row' => $rowNum,
                    'invoice_number' => $invoiceNumber,
                    'student_name' => $studentName,
                    'student_level' => $level,
                    'date' => $invoiceDate,
                    'due_date' => $dueDate ?: Carbon::parse($invoiceDate)->addDays(30)->toDateString(),
                    'notes' => $this->studentPaymentNotes($row, $identity),
                    'items' => $items,
                ];

                foreach ($built['warnings'] as $warning) {
                    $this->warnings[] = "{$label}: {$warning}";
                }
            } catch (InvalidArgumentException $e) {
                $this->errors[] = "{$label}: ".$e->getMessage();
            }
        }

        return $rows;
    }

    /**
     * @return array{0: array<string, int|null>, 1: array<string, array<string, mixed>>}
     */
    private function parseStudentPaymentHeaders(array $headerRow): array
    {
        $identity = array_fill_keys([
            'invoice_number',
            'student_name',
            'parent_name',
            'old_invoice',
            'phone',
            'student_level',
            'screening',
            'payment_status',
            'due_date',
            'date',
            'notes',
        ], null);

        $blocks = [];
        $lastBlockKey = null;

        foreach ($headerRow as $index => $rawCell) {
            $raw = trim((string) $rawCell);

            if ($raw === '') {
                continue;
            }

            $norm = $this->normalizeHeader($raw);

            if ($this->assignIdentityColumn($norm, $index, $identity)) {
                continue;
            }

            if (str_contains($norm, 'registration fee')) {
                $this->ensureBlock($blocks, 'registration', 'registration', 'Registration Fee');
                $this->assignBlockColumn($blocks['registration'], $norm, $index, 'registration');
                $lastBlockKey = 'registration';

                continue;
            }

            if ((str_contains($norm, 'admission fee') && ! str_contains($norm, 'spp'))
                || preg_match('/^(date of payment|amount)\s+term\s*\d+$/', $norm)) {
                $this->ensureBlock($blocks, 'admission', 'admission', 'Admission Fee');
                $this->assignBlockColumn($blocks['admission'], $norm, $index, 'admission');
                $lastBlockKey = 'admission';

                continue;
            }

            if (str_contains($norm, 'development fee')
                || (($norm === 'discount' || $norm === 'discount %') && $lastBlockKey === 'development')) {
                $this->ensureBlock($blocks, 'development', 'development', 'Development Fee');
                $this->assignBlockColumn($blocks['development'], $norm, $index, 'development');
                $lastBlockKey = 'development';

                continue;
            }

            $sppKey = $this->parseSppHeader($raw, $index, $blocks);
            if ($sppKey !== null) {
                $lastBlockKey = $sppKey;

                continue;
            }

            if ($norm === 'status'
                || $norm === 'outstanding balance'
                || str_starts_with($norm, 'total paid ')) {
                continue;
            }

            $genericKey = $this->parseGenericHeader($raw, $index, $blocks);
            if ($genericKey !== null) {
                $lastBlockKey = $genericKey;
            }
        }

        return [$identity, $blocks];
    }

    private function assignIdentityColumn(string $norm, int $index, array &$identity): bool
    {
        if ($norm === 'no' || $norm === 'no.') {
            return true;
        }

        if (str_contains($norm, 'new invoice')
            || str_contains($norm, 'no invoice')
            || str_contains($norm, 'nomor invoice')) {
            $identity['invoice_number'] = $index;

            return true;
        }

        if (str_contains($norm, 'invoice lama') || str_contains($norm, 'old invoice')) {
            $identity['old_invoice'] = $index;

            return true;
        }

        if ((str_contains($norm, 'student') && str_contains($norm, 'name'))
            || str_contains($norm, 'nama siswa')) {
            $identity['student_name'] = $index;

            return true;
        }

        if ((str_contains($norm, 'parent') && str_contains($norm, 'name'))
            || str_contains($norm, 'nama orang tua')) {
            $identity['parent_name'] = $index;

            return true;
        }

        if (str_contains($norm, 'phone') || str_contains($norm, 'telepon')) {
            $identity['phone'] = $index;

            return true;
        }

        if (str_contains($norm, 'class')
            || str_contains($norm, 'level')
            || str_contains($norm, 'kelas')) {
            $identity['student_level'] = $index;

            return true;
        }

        if (str_contains($norm, 'screening')) {
            $identity['screening'] = $index;

            return true;
        }

        if (str_contains($norm, 'payment status')) {
            $identity['payment_status'] = $index;

            return true;
        }

        if (str_contains($norm, 'jatuh tempo') || str_contains($norm, 'due date')) {
            $identity['due_date'] = $index;

            return true;
        }

        if (str_contains($norm, 'catatan') || $norm === 'notes') {
            $identity['notes'] = $index;

            return true;
        }

        if ($norm === 'date' || $norm === 'tanggal') {
            $identity['date'] = $index;

            return true;
        }

        return false;
    }

    private function assignBlockColumn(array &$block, string $norm, int $index, string $type): void
    {
        $columns = &$block['columns'];

        if ($type === 'registration') {
            if (str_contains($norm, 'normal registration')) {
                $columns['normal'] = $index;
            } elseif (str_contains($norm, 'nominal after discount registration')) {
                $columns['final'] = $index;
            } elseif (str_contains($norm, 'date of payment registration')) {
                $columns['date'] = $index;
            } elseif (str_contains($norm, 'amount paid registration')
                || str_contains($norm, 'paid registration')) {
                $columns['amount'] = $index;
            } elseif (str_contains($norm, 'discount registration') && str_contains($norm, '%')) {
                $columns['percent'] = $index;
            } elseif (str_contains($norm, 'discount registration')) {
                $columns['discount'] = $index;
            }

            return;
        }

        if ($type === 'admission') {
            if (str_contains($norm, 'normal admission')) {
                $columns['normal'] = $index;

                return;
            }

            if (str_contains($norm, 'nominal after discount admission')) {
                $columns['final'] = $index;

                return;
            }

            if (preg_match('/(date of payment|amount)\s+term\s*(\d+)/', $norm, $matches)) {
                $term = (int) $matches[2];
                $key = str_contains($matches[1], 'date') ? 'date' : 'amount';
                $columns['terms'][$term][$key] = $index;

                return;
            }

            if (str_contains($norm, 'discount admission') && str_contains($norm, '%')) {
                $columns['percent'] = $index;

                return;
            }

            if (str_contains($norm, 'discount admission')) {
                $columns['discount'] = $index;
            }

            return;
        }

        if ($type === 'development') {
            if (str_contains($norm, 'normal development')) {
                $columns['normal'] = $index;

                return;
            }

            if (str_contains($norm, 'nominal after discount development')) {
                $columns['final'] = $index;

                return;
            }

            if (str_contains($norm, 'date of development')
                || str_contains($norm, 'date of payment development')) {
                $columns['date'] = $index;

                return;
            }

            if (str_contains($norm, 'amount paid development')
                || str_contains($norm, 'amount development')) {
                $columns['amount'] = $index;

                return;
            }

            if ($norm === 'discount' || $norm === 'discount %') {
                $columns['percent'] = $index;

                return;
            }

            if (str_contains($norm, 'discount development') && str_contains($norm, '%')) {
                $columns['percent'] = $index;

                return;
            }

            if (str_contains($norm, 'discount development')) {
                $columns['discount'] = $index;
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     */
    private function parseSppHeader(string $raw, int $index, array &$blocks): ?string
    {
        $patterns = [
            ['/^normal\s+(SPP\b.*)$/i', 'normal', false],
            ['/^nominal after discount\s+(SPP\b.*)$/i', 'final', false],
            ['/^amount discount\s+(SPP\b.*)$/i', 'discount', false],
            ['/^discount\s+(SPP\b.*?)\s*%\s*$/i', 'percent', false],
            ['/^discount\s+(SPP\b.*)$/i', 'discount', false],
            ['/^date of payment\s+(SPP\b.*?)(?:\s+term\s*(\d+))?$/i', 'date', true],
            ['/^amount paid\s+(SPP\b.*?)(?:\s+term\s*(\d+))?$/i', 'amount', true],
            ['/^amount\s+(SPP\b.*?)(?:\s+term\s*(\d+))?$/i', 'amount', true],
            ['/^total paid\s+(SPP\b.*)$/i', 'total', false],
            ['/^outstanding\s+(SPP\b.*)$/i', 'outstanding', false],
            ['/^status\s+(SPP\b.*)$/i', 'status', false],
        ];

        foreach ($patterns as [$pattern, $part, $hasTerm]) {
            if (! preg_match($pattern, $raw, $matches)) {
                continue;
            }

            $label = $this->cleanLabel($matches[1]);

            if ($label === '') {
                continue;
            }

            $key = 'spp:'.strtolower($label);
            $this->ensureBlock($blocks, $key, 'spp', $label);
            $block = &$blocks[$key];

            if ($hasTerm) {
                $term = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : null;

                if ($term !== null) {
                    $block['terms'][$term][$part] = $index;
                } elseif ($part === 'date') {
                    $block['dates'][] = $index;
                } else {
                    $block['amounts'][] = $index;
                }
            } else {
                $block['columns'][$part] = $index;
            }

            return $key;
        }

        return null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     */
    private function parseGenericHeader(string $raw, int $index, array &$blocks): ?string
    {
        $patterns = [
            ['/^normal\s+(.+)$/i', 'normal'],
            ['/^nominal after discount\s+(.+)$/i', 'final'],
            ['/^amount discount\s+(.+)$/i', 'discount'],
            ['/^discount\s+(.+?)\s*%\s*$/i', 'percent'],
            ['/^discount\s+(.+)$/i', 'discount'],
            ['/^date of payment\s+(.+)$/i', 'date'],
            ['/^amount paid\s+(.+)$/i', 'amount'],
            ['/^amount\s+(.+)$/i', 'amount'],
        ];

        foreach ($patterns as [$pattern, $part]) {
            if (! preg_match($pattern, $raw, $matches)) {
                continue;
            }

            $label = $this->cleanLabel($matches[1]);

            if ($this->isReservedLabel($label)) {
                return null;
            }

            $key = 'generic:'.strtolower($label);
            $this->ensureBlock($blocks, $key, 'generic', $label);
            $blocks[$key]['columns'][$part] = $index;

            return $key;
        }

        return null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @return array<string, mixed>
     */
    private function ensureBlock(array &$blocks, string $key, string $type, string $label): void
    {
        if (isset($blocks[$key])) {
            return;
        }

        $blocks[$key] = [
            'key' => $key,
            'type' => $type,
            'label' => $label,
            'columns' => [],
            'terms' => [],
            'dates' => [],
            'amounts' => [],
        ];
    }

    private function isReservedLabel(string $label): bool
    {
        $norm = strtolower(trim($label));

        if ($norm === '' || $norm === '%') {
            return true;
        }

        if (str_starts_with($norm, 'term')) {
            return true;
        }

        if ((str_contains($norm, 'registration fee')
            || str_contains($norm, 'admission fee')
            || str_contains($norm, 'development fee'))
            && ! str_contains($norm, '+')
            && ! str_contains($norm, '&')) {
            return true;
        }

        if (str_starts_with($norm, 'spp')
            || str_starts_with($norm, 'discount')
            || str_starts_with($norm, 'total')
            || str_starts_with($norm, 'outstanding')
            || str_starts_with($norm, 'status')) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<string, array<string, mixed>>  $blocks
     * @return array{items: array<int, array<string, mixed>>, warnings: array<int, string>, registration_date: ?string}
     */
    private function buildStudentPaymentItems(array $row, array $blocks, string $rowLabel): array
    {
        $items = [];
        $warnings = [];
        $registrationDate = null;

        foreach ($blocks as $block) {
            $item = $this->buildItemFromBlock($row, $block, $rowLabel, $warnings);

            if ($item === null) {
                continue;
            }

            if ($block['type'] === 'registration') {
                $registrationDate = $item['registration_date'] ?? $registrationDate;
                unset($item['registration_date']);
            }

            $items[] = $item;
        }

        return [
            'items' => $items,
            'warnings' => $warnings,
            'registration_date' => $registrationDate,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildItemFromBlock(array $row, array $block, string $rowLabel, array &$warnings): ?array
    {
        $type = $block['type'];
        $columns = $block['columns'];

        $normal = $this->numberFrom($row, $columns['normal'] ?? null);
        $percent = InvoiceExcelLayout::normalizePercent(
            $this->numberFrom($row, $columns['percent'] ?? null)
        );
        $discountAmount = $this->numberFrom($row, $columns['discount'] ?? null);
        $final = $this->numberFrom($row, $columns['final'] ?? null);

        if ($normal < 0) {
            throw new InvalidArgumentException('Harga awal tidak boleh negatif.');
        }

        if ($percent > 100) {
            throw new InvalidArgumentException('Diskon persentase tidak boleh lebih dari 100.');
        }

        if ($normal <= 0) {
            if ($percent > 0
                || $discountAmount > 0
                || $final > 0
                || $this->blockHasPaymentValues($row, $block)) {
                throw new InvalidArgumentException(
                    "{$block['label']} terisi diskon/pembayaran tetapi harga awal kosong."
                );
            }

            return null;
        }

        if ($discountAmount <= 0 && $final > 0 && $final < $normal) {
            $discountAmount = $normal - $final;
        }

        if ($discountAmount > $normal) {
            throw new InvalidArgumentException("Diskon {$block['label']} melebihi harga awal.");
        }

        $discount = $this->resolveDiscount($normal, $percent, $discountAmount);
        $payments = $this->collectPayments($row, $block, $final, $rowLabel, $warnings);

        $registrationDate = null;
        if ($type === 'registration') {
            $registrationDate = $columns['date'] !== null
                ? $this->parseDate($row[$columns['date']] ?? null)
                : null;
        }

        return [
            'description' => $this->blockDescription($block),
            'amount' => $normal,
            'discount_type' => $discount['type'],
            'discount_value' => $discount['value'],
            'payments' => $payments,
            'type' => $type,
            'label' => $block['label'],
            'allow_invoice_date_fallback' => in_array($type, ['registration', 'development', 'generic'], true),
            'registration_date' => $registrationDate,
        ];
    }

    /**
     * @return array{type: ?string, value: ?float}
     */
    private function resolveDiscount(float $amount, float $percent, float $fixed): array
    {
        if ($fixed > 0) {
            return ['type' => 'fixed', 'value' => min($fixed, $amount)];
        }

        if ($percent > 0) {
            return ['type' => 'percentage', 'value' => min(100, $percent)];
        }

        return ['type' => null, 'value' => null];
    }

    /**
     * @return array<int, array{amount: float, payment_date: string, notes: null}>
     */
    private function collectPayments(
        array $row,
        array $block,
        float $final,
        string $rowLabel,
        array &$warnings
    ): array {
        $type = $block['type'];
        $payments = [];

        if (in_array($type, ['registration', 'development', 'generic'], true)) {
            $dateCol = $block['columns']['date'] ?? null;
            $amountCol = $block['columns']['amount'] ?? null;
            $date = $dateCol !== null ? $this->parseDate($row[$dateCol] ?? null) : null;
            $amount = $amountCol !== null ? $this->numberFrom($row, $amountCol) : 0;

            if ($amountCol === null) {
                $amount = $date !== null && $final > 0 ? $final : 0;
            }

            if ($amount > 0) {
                $payments[] = [
                    'amount' => $amount,
                    'payment_date' => $date,
                    'notes' => null,
                ];
            }

            return $payments;
        }

        foreach ($this->termColumns($block) as $term => $columns) {
            $amount = $columns['amount'] !== null
                ? $this->numberFrom($row, $columns['amount'])
                : 0;

            if ($amount <= 0) {
                continue;
            }

            $date = $columns['date'] !== null
                ? $this->parseDate($row[$columns['date']] ?? null)
                : null;

            if ($date === null) {
                throw new InvalidArgumentException(
                    "Tanggal pembayaran {$block['label']} termin {$term} wajib diisi."
                );
            }

            $payments[] = [
                'amount' => $amount,
                'payment_date' => $date,
                'notes' => null,
            ];
        }

        $totalPaid = array_sum(array_column($payments, 'amount'));

        if ($totalPaid > $final + 1) {
            $warnings[] = "Total pembayaran {$block['label']} melebihi nominal setelah diskon.";
        }

        return $payments;
    }

    /**
     * @return array<int, array{date: ?int, amount: ?int}>
     */
    private function termColumns(array $block): array
    {
        if (in_array($block['type'], ['registration', 'development', 'generic'], true)) {
            return [
                1 => [
                    'date' => $block['columns']['date'] ?? null,
                    'amount' => $block['columns']['amount'] ?? null,
                ],
            ];
        }

        $terms = array_replace_recursive(
            $block['columns']['terms'] ?? [],
            $block['terms'] ?? []
        );
        $dates = $block['dates'] ?? [];
        $amounts = $block['amounts'] ?? [];

        $max = max(
            array_keys($terms) === [] ? 0 : max(array_keys($terms)),
            count($dates),
            count($amounts)
        );

        $result = [];

        for ($term = 1; $term <= $max; $term++) {
            $date = $terms[$term]['date'] ?? ($dates[$term - 1] ?? null);
            $amount = $terms[$term]['amount'] ?? ($amounts[$term - 1] ?? null);

            if ($date !== null || $amount !== null) {
                $result[$term] = ['date' => $date, 'amount' => $amount];
            }
        }

        return $result;
    }

    private function blockHasPaymentValues(array $row, array $block): bool
    {
        if (in_array($block['type'], ['registration', 'development', 'generic'], true)) {
            $dateCol = $block['columns']['date'] ?? null;
            $amountCol = $block['columns']['amount'] ?? null;

            return ($dateCol !== null && $this->cell($row, $dateCol) !== '')
                || ($amountCol !== null && $this->numberFrom($row, $amountCol) > 0);
        }

        foreach ($this->termColumns($block) as $columns) {
            if ($columns['amount'] !== null && $this->numberFrom($row, $columns['amount']) > 0) {
                return true;
            }

            if ($columns['date'] !== null && $this->cell($row, $columns['date']) !== '') {
                return true;
            }
        }

        return false;
    }

    private function blockDescription(array $block): string
    {
        return match ($block['type']) {
            'registration' => 'Registration Fee',
            'admission' => 'Admission Fee',
            'development' => 'Development Fee',
            'spp' => InvoiceExcelLayout::sppDescription($block['label']),
            default => $block['label'],
        };
    }

    private function studentPaymentNotes(array $row, array $identity): ?string
    {
        $parts = [];

        if ($identity['payment_status'] !== null) {
            $parts[] = $this->cell($row, $identity['payment_status']);
        }

        if ($identity['notes'] !== null) {
            $parts[] = $this->cell($row, $identity['notes']);
        }

        $parts = array_values(array_filter(array_unique($parts)));

        return $parts === [] ? null : implode("\n", $parts);
    }

    private function earliestPaymentDate(array $items): ?string
    {
        $dates = [];

        foreach ($items as $item) {
            foreach ($item['payments'] as $payment) {
                if (! empty($payment['payment_date'])) {
                    $dates[] = $payment['payment_date'];
                }
            }
        }

        if ($dates === []) {
            return null;
        }

        sort($dates);

        return $dates[0];
    }

    private function fillFallbackPaymentDates(array &$items, string $invoiceDate): void
    {
        foreach ($items as &$item) {
            if (empty($item['allow_invoice_date_fallback'])) {
                continue;
            }

            foreach ($item['payments'] as &$payment) {
                if (empty($payment['payment_date'])) {
                    $payment['payment_date'] = $invoiceDate;
                }
            }
        }
    }

    private function finalizeSppDescriptions(array &$items, string $invoiceDate): void
    {
        foreach ($items as &$item) {
            if (($item['type'] ?? null) === 'spp') {
                $item['description'] = InvoiceExcelLayout::sppDescription($item['label'], $invoiceDate);
            }

            unset($item['type'], $item['label'], $item['allow_invoice_date_fallback']);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function validateRows(array &$rows): void
    {
        $seen = [];

        foreach ($rows as &$row) {
            $label = "Sheet {$row['sheet']} baris {$row['row']}";

            if ($row['invoice_number'] === '') {
                $this->errors[] = "{$label}: New INVOICE wajib diisi.";
                continue;
            }

            if ($row['student_name'] === '') {
                $this->errors[] = "{$label}: Student's Name wajib diisi.";
                continue;
            }

            if ($row['student_level'] === null) {
                $this->errors[] = "{$label}: Class/Level tidak valid.";
                continue;
            }

            if ($row['date'] === '' || $row['due_date'] === '') {
                $this->errors[] = "{$label}: tanggal invoice/jatuh tempo tidak valid.";
                continue;
            }

            if (isset($seen[$row['invoice_number']])) {
                $this->errors[] = "{$label}: New INVOICE '{$row['invoice_number']}' duplikat dalam file.";
                continue;
            }

            $seen[$row['invoice_number']] = true;

            if ($row['items'] === []) {
                $this->errors[] = "{$label}: tidak ada item dengan harga awal.";
                continue;
            }

            foreach ($row['items'] as $item) {
                if (($item['amount'] ?? 0) <= 0) {
                    $this->errors[] = "{$label}: item '{$item['description']}' tidak memiliki harga awal.";
                }

                if (($item['discount_type'] ?? null) === 'percentage'
                    && ($item['discount_value'] ?? 0) > 100) {
                    $this->errors[] = "{$label}: diskon '{$item['description']}' melebihi 100%.";
                }

                foreach ($item['payments'] as $payment) {
                    if (($payment['amount'] ?? 0) <= 0) {
                        continue;
                    }

                    if (empty($payment['payment_date'])) {
                        $this->errors[] = "{$label}: tanggal pembayaran '{$item['description']}' kosong.";
                    }
                }
            }

            $existing = Invoice::where('invoice_number', $row['invoice_number'])->first();

            if ($this->mode === 'create') {
                if ($existing) {
                    $this->warnings[] = "{$label}: invoice '{$row['invoice_number']}' sudah ada, dilewati.";
                    $row['skip'] = true;
                    $this->skipped++;
                }
            } elseif (! $existing) {
                $this->errors[] = "{$label}: invoice '{$row['invoice_number']}' tidak ditemukan untuk mode {$this->mode}.";
            } else {
                $row['invoice_id'] = $existing->id;
            }
        }
    }

    private function processRow(array $row): void
    {
        match ($this->mode) {
            'replace_all' => $this->replaceAll($row),
            'replace_items' => $this->replaceItems($row),
            'payment_only' => $this->paymentOnly($row),
            default => $this->createInvoice($row),
        };
    }

    private function createInvoice(array $row): void
    {
        $invoice = Invoice::create([
            'invoice_number' => $row['invoice_number'],
            'date' => $row['date'],
            'due_date' => $row['due_date'],
            'student_name' => $row['student_name'],
            'student_level' => $row['student_level'],
            'bank_account_id' => $this->resolveBankId($row['student_level']),
            'total_amount' => 0,
            'amount_received' => 0,
            'notes' => $row['notes'] ?: null,
        ]);

        $this->createItems($invoice, $row['items']);

        $invoice->load('items.payments');
        $invoice->save();

        $this->imported++;
    }

    private function replaceAll(array $row): void
    {
        $invoice = Invoice::with('items.payments')->findOrFail($row['invoice_id']);

        $invoice->update([
            'date' => $row['date'],
            'due_date' => $row['due_date'],
            'student_name' => $row['student_name'],
            'student_level' => $row['student_level'],
            'total_amount' => 0,
            'amount_received' => 0,
            'notes' => $row['notes'] ?: null,
        ]);

        $invoice->items()->delete();
        $this->createItems($invoice, $row['items']);

        $invoice->load('items.payments');
        $invoice->save();

        $this->updated++;
    }

    private function replaceItems(array $row): void
    {
        $invoice = Invoice::with('items.payments')->findOrFail($row['invoice_id']);

        $invoice->update([
            'date' => $row['date'],
            'due_date' => $row['due_date'],
            'student_name' => $row['student_name'],
            'student_level' => $row['student_level'],
            'total_amount' => 0,
            'amount_received' => 0,
            'notes' => $row['notes'] ?: null,
        ]);

        $existingItems = $invoice->items->all();
        $used = [];

        foreach ($row['items'] as $index => $payload) {
            $match = $this->findMatchingItem($existingItems, $payload['description'], $used);

            if ($match) {
                $match->update([
                    'amount' => $payload['amount'],
                    'discount_type' => $payload['discount_type'],
                    'discount_value' => $payload['discount_value'],
                    'sort_order' => $index,
                ]);

                $used[$match->id] = true;

                if ($payload['payments'] !== []) {
                    $this->warnings[] = "Sheet {$row['sheet']} baris {$row['row']}: pembayaran '{$payload['description']}' diabaikan pada mode replace_items.";
                }

                continue;
            }

            $item = $invoice->items()->create([
                'description' => $payload['description'],
                'amount' => $payload['amount'],
                'discount_type' => $payload['discount_type'],
                'discount_value' => $payload['discount_value'],
                'sort_order' => $index,
            ]);

            $this->createPayments($item, $payload['payments']);
            $used[$item->id] = true;
        }

        foreach ($existingItems as $item) {
            if (isset($used[$item->id])) {
                continue;
            }

            if ($item->payments()->exists()) {
                $this->warnings[] = "Sheet {$row['sheet']} baris {$row['row']}: item '{$item->description}' dipertahankan karena masih punya pembayaran.";
            } else {
                $item->delete();
            }
        }

        $invoice->load('items.payments');
        $invoice->save();

        $this->updated++;
    }

    private function paymentOnly(array $row): void
    {
        $invoice = Invoice::with('items.payments')->findOrFail($row['invoice_id']);
        $existingItems = $invoice->items->all();
        $used = [];

        foreach ($row['items'] as $payload) {
            $match = $this->findMatchingItem($existingItems, $payload['description'], $used);

            if (! $match) {
                $this->warnings[] = "Sheet {$row['sheet']} baris {$row['row']}: item '{$payload['description']}' tidak ditemukan, pembayaran dilewati.";
                continue;
            }

            $used[$match->id] = true;

            foreach ($payload['payments'] as $payment) {
                if (($payment['amount'] ?? 0) <= 0) {
                    continue;
                }

                $exists = $match->payments()
                    ->whereDate('payment_date', $payment['payment_date'])
                    ->where('amount', $payment['amount'])
                    ->exists();

                if ($exists) {
                    $this->warnings[] = "Sheet {$row['sheet']} baris {$row['row']}: pembayaran {$payment['payment_date']} sebesar {$payment['amount']} sudah ada, dilewati.";
                    continue;
                }

                $match->payments()->create([
                    'amount' => $payment['amount'],
                    'payment_date' => $payment['payment_date'],
                    'notes' => null,
                ]);

                $this->paymentsCreated++;
            }
        }

        $invoice->load('items.payments');
        $invoice->save();

        $this->updated++;
    }

    private function createItems(Invoice $invoice, array $items): void
    {
        foreach ($items as $index => $payload) {
            $item = $invoice->items()->create([
                'description' => $payload['description'],
                'amount' => $payload['amount'],
                'discount_type' => $payload['discount_type'],
                'discount_value' => $payload['discount_value'],
                'sort_order' => $index,
            ]);

            $this->createPayments($item, $payload['payments']);
        }
    }

    private function createPayments($item, array $payments): void
    {
        foreach ($payments as $payment) {
            if (($payment['amount'] ?? 0) <= 0) {
                continue;
            }

            $item->payments()->create([
                'amount' => $payment['amount'],
                'payment_date' => $payment['payment_date'],
                'notes' => null,
            ]);
        }
    }

    private function findMatchingItem(array $items, string $description, array $used)
    {
        $target = $this->normalizedDescription($description);

        foreach ($items as $item) {
            if (isset($used[$item->id])) {
                continue;
            }

            if ($this->normalizedDescription((string) $item->description) === $target) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseLegacySheet(string $title, array $headerRow, array $data): array
    {
        [$map, $categories] = $this->parseLegacyHeaders($headerRow);

        $missing = [];
        foreach (self::INVOICE_COLUMNS as $key => $label) {
            if ($key !== 'notes' && ($map[$key] ?? null) === null) {
                $missing[] = $label;
            }
        }

        if ($missing !== []) {
            throw new InvalidArgumentException(
                'Format file tidak sesuai template lama. Kolom tidak ditemukan: '.implode(', ', $missing).'.'
            );
        }

        if ($categories === []) {
            throw new InvalidArgumentException(
                'Format file tidak sesuai template lama. Tidak ada kolom kategori pembayaran.'
            );
        }

        $rows = [];

        foreach ($data as $index => $row) {
            $rowNum = $index + 2;
            $invoiceNumber = $this->cell($row, $map['invoice_number']);
            $studentName = $this->cell($row, $map['student_name']);

            if ($invoiceNumber === '' && $studentName === '') {
                continue;
            }

            $label = "Sheet {$title} baris {$rowNum}";

            try {
                $level = InvoiceExcelLayout::normalizeLevel(
                    $this->cell($row, $map['student_level'])
                ) ?? InvoiceExcelLayout::normalizeLevel($title);

                $date = $this->parseDate($row[$map['date']] ?? null);
                $dueDate = $this->parseDate($row[$map['due_date']] ?? null);

                if ($date === null) {
                    throw new InvalidArgumentException('Tanggal invoice wajib diisi.');
                }

                if ($dueDate === null) {
                    throw new InvalidArgumentException('Jatuh tempo wajib diisi.');
                }

                [$legacyItems, $itemErrors] = $this->buildLegacyItems($row, $categories);

                if ($itemErrors !== []) {
                    throw new InvalidArgumentException(implode(' ', $itemErrors));
                }

                if ($legacyItems === []) {
                    throw new InvalidArgumentException('Tidak ada item dengan harga awal.');
                }

                $items = [];
                foreach ($legacyItems as $legacyItem) {
                    $items[] = [
                        'description' => $legacyItem['description'],
                        'amount' => $legacyItem['amount'],
                        'discount_type' => $legacyItem['discount_type'],
                        'discount_value' => $legacyItem['discount_value'],
                        'payments' => $legacyItem['paid'] > 0
                            ? [[
                                'amount' => $legacyItem['paid'],
                                'payment_date' => $date,
                                'notes' => null,
                            ]]
                            : [],
                    ];
                }

                $rows[] = [
                    'sheet' => $title,
                    'row' => $rowNum,
                    'invoice_number' => $invoiceNumber,
                    'student_name' => $studentName,
                    'student_level' => $level,
                    'date' => $date,
                    'due_date' => $dueDate,
                    'notes' => $this->cell($row, $map['notes']) ?: null,
                    'items' => $items,
                ];
            } catch (InvalidArgumentException $e) {
                $this->errors[] = "{$label}: ".$e->getMessage();
            }
        }

        return $rows;
    }

    /**
     * @return array{0: array<string, int|null>, 1: array<string, array<string, int>>}
     */
    private function parseLegacyHeaders(array $headerRow): array
    {
        $map = array_fill_keys(array_keys(self::INVOICE_COLUMNS), null);
        $categories = [];

        foreach ($headerRow as $index => $raw) {
            $raw = trim((string) $raw);

            if ($raw === '') {
                continue;
            }

            if (preg_match('/^(.*?)\s*-\s*(Harga Awal|Diskon\s*\(\s*%\s*\)|Diskon\s*\(\s*Rp\s*\)|Dibayar)\s*$/i', $raw, $matches)) {
                $category = trim($matches[1], " \t\n\r\0\x0B*");
                $kind = strtolower(preg_replace('/\s+/', ' ', $matches[2]) ?? $matches[2]);

                $key = match (true) {
                    str_contains($kind, 'harga awal') => 'amount',
                    str_contains($kind, '%') => 'percent',
                    str_contains($kind, 'rp') => 'fixed',
                    default => 'paid',
                };

                if ($category !== '') {
                    $categories[$category][$key] = $index;
                }

                continue;
            }

            $normalized = $this->normalizeHeader($raw);

            if (str_contains($normalized, 'no invoice') || str_contains($normalized, 'nomor invoice')) {
                $map['invoice_number'] = $index;
            } elseif (str_contains($normalized, 'jatuh tempo')) {
                $map['due_date'] = $index;
            } elseif (str_contains($normalized, 'tanggal')) {
                $map['date'] = $index;
            } elseif (str_contains($normalized, 'nama siswa')) {
                $map['student_name'] = $index;
            } elseif (str_starts_with($normalized, 'level')) {
                $map['student_level'] = $index;
            } elseif (str_contains($normalized, 'catatan')) {
                $map['notes'] = $index;
            }
        }

        return [$map, $categories];
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>}
     */
    private function buildLegacyItems(array $row, array $categories): array
    {
        $items = [];
        $errors = [];

        foreach ($categories as $category => $columns) {
            $amount = $this->parseNumber($this->cell($row, $columns['amount'] ?? null));
            $percent = $this->parseNumber($this->cell($row, $columns['percent'] ?? null));
            $fixed = $this->parseNumber($this->cell($row, $columns['fixed'] ?? null));
            $paid = $this->parseNumber($this->cell($row, $columns['paid'] ?? null));

            if ($amount < 0) {
                $errors[] = "Kategori '{$category}': Harga Awal tidak boleh negatif.";

                continue;
            }

            if ($amount <= 0) {
                if ($percent > 0 || $fixed > 0 || $paid > 0) {
                    $errors[] = "Kategori '{$category}': Diskon/Dibayar terisi tetapi Harga Awal kosong.";
                }

                continue;
            }

            if ($percent > 100) {
                $errors[] = "Kategori '{$category}': Diskon (%) tidak boleh lebih dari 100.";

                continue;
            }

            $discountType = null;
            $discountValue = null;

            if ($fixed > 0) {
                $discountType = 'fixed';
                $discountValue = min($fixed, $amount);
            } elseif ($percent > 0) {
                $discountType = 'percentage';
                $discountValue = $percent;
            }

            $items[] = [
                'description' => $category,
                'amount' => $amount,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'paid' => max(0, $paid),
            ];
        }

        return [$items, $errors];
    }

    private function normalizeHeader(string $header): string
    {
        $header = str_replace("\xC2\xA0", ' ', $header);
        $header = strtolower($header);
        $header = preg_replace('/[^a-z0-9%]+/', ' ', $header);

        return trim(preg_replace('/\s+/', ' ', $header) ?? $header);
    }

    private function normalizedDescription(string $description): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', $description) ?? $description));
    }

    private function cleanLabel(string $label): string
    {
        return trim(preg_replace('/\s+/', ' ', $label) ?? $label);
    }

    private function cell(array $row, ?int $index): string
    {
        if ($index === null) {
            return '';
        }

        $value = $row[$index] ?? '';

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return trim((string) $value);
    }

    private function numberFrom(array $row, ?int $index): float
    {
        return $this->parseNumber($this->cell($row, $index));
    }

    /**
     * Baca nominal dari angka maupun teks ("Rp 5.000.000", "5,000,000", dsb).
     */
    private function parseNumber(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $raw = trim((string) $value);

        if ($raw === '') {
            return 0.0;
        }

        $numeric = preg_replace('/[^0-9,.\-]/', '', $raw) ?? '';

        if (str_contains($numeric, ',') && str_contains($numeric, '.')) {
            $numeric = str_replace('.', '', $numeric);
            $numeric = str_replace(',', '.', $numeric);
        } elseif (str_contains($numeric, ',')) {
            $numeric = preg_match('/,\d{1,2}$/', $numeric)
                ? str_replace(',', '.', $numeric)
                : str_replace(',', '', $numeric);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $numeric)
            && ! str_starts_with($numeric, '0')) {
            $numeric = str_replace('.', '', $numeric);
        }

        return (float) $numeric;
    }

    private function parseDate(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        if ($raw instanceof \DateTimeInterface) {
            return Carbon::instance($raw)->toDateString();
        }

        if (is_int($raw) || is_float($raw)) {
            return Carbon::instance(Date::excelToDateTimeObject((float) $raw))->toDateString();
        }

        $value = trim((string) $raw);

        if ($value === '' || in_array(strtolower($value), ['free', 'gratis', '-', 'lunas'], true)) {
            return null;
        }

        if (preg_match('/^\d{8}$/', $value)) {
            return Carbon::createFromFormat('Ymd', $value)->toDateString();
        }

        if (is_numeric($value) && (float) $value > 1000 && (float) $value < 100000) {
            return Carbon::instance(Date::excelToDateTimeObject((float) $value))->toDateString();
        }

        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y', 'd-m-y'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $value);

                if ($parsed !== false) {
                    return $parsed->toDateString();
                }
            } catch (\Throwable $e) {
                // Lanjut ke format berikutnya.
            }
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $e) {
            throw new InvalidArgumentException("Tanggal tidak valid: {$value}.");
        }
    }

    private function resolveBankId(string $studentLevel): ?int
    {
        $category = in_array($studentLevel, InvoiceExcelLayout::PRESCHOOL_LEVELS, true)
            ? 'preschool'
            : 'primary';

        return BankAccount::where('category', $category)->value('id')
            ?? BankAccount::where('category', 'umum')->value('id');
    }
}
