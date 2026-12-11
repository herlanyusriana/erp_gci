<?php

namespace App\Services;

use App\Models\IncomingArrival;
use App\Models\IncomingArrivalContainer;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\Location;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\PartSubstitute;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\TruckingCompany;
use App\Support\DocumentNumber;
use App\Support\PurchaseOrderLimit;
use App\Support\UomCatalog;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

class IncomingMigrationImportService
{
    public function __construct(
        private readonly ReceiveMaterialService $receiveMaterialService,
    ) {}

    /**
     * Validasi menyeluruh lalu impor atomik PO -> Arrival -> Receive dari file Excel migrasi.
     *
     * @return array{
     *     po_count: int,
     *     po_items_count: int,
     *     arrival_count: int,
     *     arrival_items_count: int,
     *     containers_count: int,
     *     receive_count: int
     * }
     */
    public function import(UploadedFile $file, int $userId): array
    {
        try {
            $spreadsheet = IOFactory::load($file->getRealPath());
        } catch (Throwable) {
            $this->fail(['File Excel tidak dapat dibaca. Pastikan format .xlsx / .xls valid.']);
        }

        $errors = [];

        $poSheet = $spreadsheet->getSheetByName('1_PO');
        if (! $poSheet) {
            $this->fail(['Sheet "1_PO" wajib ada sesuai template migrasi.']);
        }

        $poRows = $this->readSheetRows($poSheet, ['po_no', 'supplier_code', 'part_number', 'qty'], '1_PO', $errors);
        if ($poRows === [] && $errors === []) {
            $errors[] = '[1_PO] Sheet tidak boleh kosong; minimal isi 1 baris item PO.';
        }

        $arrivalSheet = $spreadsheet->getSheetByName('2_Arrival');
        $arrivalRows = $arrivalSheet
            ? $this->readSheetRows($arrivalSheet, ['arrival_ref', 'po_no', 'part_number', 'qty_goods'], '2_Arrival', $errors)
            : [];

        $receiveSheet = $spreadsheet->getSheetByName('3_Receive');
        $receiveRows = $receiveSheet
            ? $this->readSheetRows($receiveSheet, ['arrival_ref', 'part_number', 'qty'], '3_Receive', $errors)
            : [];

        if ($receiveRows !== [] && $arrivalRows === []) {
            $errors[] = '[3_Receive] Data receive tidak dapat diimpor jika sheet "2_Arrival" kosong.';
        }

        if ($errors !== []) {
            $this->fail($errors);
        }

        $masters = $this->preloadMasters($poRows, $arrivalRows, $receiveRows);

        $validatedPos = $this->validatePoRows($poRows, $masters, $errors);
        $validatedArrivals = $this->validateArrivalRows($arrivalRows, $validatedPos, $masters, $errors);
        $validatedReceives = $this->validateReceiveRows($receiveRows, $validatedArrivals, $masters, $errors);

        if ($errors !== []) {
            $this->fail($errors);
        }

        return DocumentNumber::retry(function () use ($validatedPos, $validatedArrivals, $validatedReceives, $userId): array {
            return DB::transaction(fn (): array => $this->persist($validatedPos, $validatedArrivals, $validatedReceives, $userId));
        }, 'incoming_arrivals_arrival_no_unique');
    }

    /**
     * @param  list<string>  $requiredHeaders
     * @param  list<string>  $errors
     * @return list<array{row_num: int, data: array<string, mixed>}>
     */
    private function readSheetRows(Worksheet $sheet, array $requiredHeaders, string $sheetName, array &$errors): array
    {
        $highestRow = $sheet->getHighestDataRow();
        $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        if ($highestRow < 1 || $highestColumnIndex < 1) {
            return [];
        }

        $headers = [];
        for ($col = 1; $col <= $highestColumnIndex; $col++) {
            $raw = trim((string) ($sheet->getCell([$col, 1])->getValue() ?? ''));
            if ($raw !== '') {
                $headers[$col] = strtolower($raw);
            }
        }

        if ($headers === []) {
            return [];
        }

        $rows = [];
        for ($row = 2; $row <= $highestRow; $row++) {
            $rowData = [];
            $hasValue = false;

            foreach ($headers as $col => $key) {
                $cell = $sheet->getCell([$col, $row]);
                $val = $cell->isFormula() ? $cell->getCalculatedValue() : $cell->getValue();

                if ($val !== null && trim((string) $val) !== '') {
                    $hasValue = true;
                }

                $rowData[$key] = [
                    'raw' => $val,
                    'is_excel_date' => is_numeric($val) && ExcelDate::isDateTime($cell),
                ];
            }

            if ($hasValue) {
                $rows[] = [
                    'row_num' => $row,
                    'data' => $rowData,
                ];
            }
        }

        if ($rows === []) {
            return [];
        }

        $presentHeaders = array_values($headers);
        $missing = array_values(array_diff($requiredHeaders, $presentHeaders));
        if ($missing !== []) {
            $errors[] = "[{$sheetName} Baris 1] Kolom wajib tidak ditemukan: ".implode(', ', $missing).'.';
        }

        return $rows;
    }

    /**
     * @param  list<array{row_num: int, data: array<string, mixed>}>  $poRows
     * @param  list<array{row_num: int, data: array<string, mixed>}>  $arrivalRows
     * @param  list<array{row_num: int, data: array<string, mixed>}>  $receiveRows
     * @return array<string, mixed>
     */
    private function preloadMasters(array $poRows, array $arrivalRows, array $receiveRows): array
    {
        $suppliers = Supplier::query()->get(['id', 'supplier_code', 'supplier_name', 'source', 'is_active']);
        $suppliersByCode = [];
        $suppliersByName = [];
        $supplierNameCounts = [];

        foreach ($suppliers as $supplier) {
            $suppliersByCode[strtoupper(trim($supplier->supplier_code))] = $supplier;
            $nameKey = strtoupper(trim($supplier->supplier_name));
            $supplierNameCounts[$nameKey] = ($supplierNameCounts[$nameKey] ?? 0) + 1;
            $suppliersByName[$nameKey] = $supplier;
        }
        foreach ($supplierNameCounts as $nameKey => $count) {
            if ($count > 1) {
                unset($suppliersByName[$nameKey]);
            }
        }

        $parts = Part::query()
            ->with(['partType:id,code', 'uom:id,code'])
            ->get(['id', 'part_number', 'part_name', 'model', 'part_type_id', 'uom_id', 'is_active']);
        $partsByNumber = [];
        foreach ($parts as $part) {
            $partsByNumber[strtoupper(trim($part->part_number))] = $part;
        }

        $substitutes = [];
        PartSubstitute::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['supplier_id', 'substitute_part_id', 'size', 'material_group'])
            ->each(static function (PartSubstitute $sub) use (&$substitutes): void {
                $key = $sub->supplier_id.'|'.$sub->substitute_part_id;
                if (! isset($substitutes[$key])) {
                    $substitutes[$key] = [
                        'size' => self::cleanString($sub->size),
                        'material_group' => self::cleanString($sub->material_group),
                    ];

                    return;
                }
                if ($substitutes[$key]['size'] === null && self::cleanString($sub->size) !== null) {
                    $substitutes[$key]['size'] = self::cleanString($sub->size);
                }
                if ($substitutes[$key]['material_group'] === null && self::cleanString($sub->material_group) !== null) {
                    $substitutes[$key]['material_group'] = self::cleanString($sub->material_group);
                }
            });

        $locations = [];
        Location::query()
            ->get(['id', 'code', 'name', 'type', 'is_active'])
            ->each(static function (Location $location) use (&$locations): void {
                $locations[strtoupper(trim($location->code))] = $location;
            });

        $truckingsByCode = [];
        $truckingsByName = [];
        TruckingCompany::query()
            ->get(['id', 'company_code', 'company_name', 'is_active'])
            ->each(static function (TruckingCompany $truck) use (&$truckingsByCode, &$truckingsByName): void {
                $truckingsByCode[strtoupper(trim($truck->company_code))] = $truck;
                $truckingsByName[strtoupper(trim($truck->company_name))] = $truck;
            });

        $poNos = array_values(array_unique(array_filter(array_map(
            fn (array $row): string => strtoupper((string) ($this->strVal($row['data'], 'po_no') ?? '')),
            $poRows
        ))));

        $existingPoNos = [];
        if ($poNos !== []) {
            PurchaseOrder::query()
                ->whereIn(DB::raw('UPPER(TRIM(po_no))'), $poNos)
                ->pluck('po_no')
                ->each(static function (string $poNo) use (&$existingPoNos): void {
                    $existingPoNos[strtoupper(trim($poNo))] = true;
                });
        }

        $partIds = [];
        foreach (array_merge($poRows, $arrivalRows, $receiveRows) as $row) {
            $pn = strtoupper((string) ($this->strVal($row['data'], 'part_number') ?? ''));
            if ($pn !== '' && isset($partsByNumber[$pn])) {
                $partIds[$partsByNumber[$pn]->id] = true;
            }
        }

        $existingTagsByPart = [];
        $candidateTags = array_values(array_unique(array_filter(array_map(
            function (array $row): ?string {
                $raw = $this->strVal($row['data'], 'tag');

                return $raw !== null ? $this->receiveMaterialService->normalizeTag($raw) : null;
            },
            $receiveRows
        ))));

        if ($partIds !== [] && $candidateTags !== []) {
            PartStock::query()
                ->whereIn('part_id', array_keys($partIds))
                ->whereIn('tag', $candidateTags)
                ->get(['part_id', 'tag'])
                ->each(static function (PartStock $stock) use (&$existingTagsByPart): void {
                    $existingTagsByPart[$stock->part_id.'|'.strtoupper(trim((string) $stock->tag))] = true;
                });

            IncomingReceive::query()
                ->whereIn('part_id', array_keys($partIds))
                ->whereIn('tag', $candidateTags)
                ->get(['part_id', 'tag'])
                ->each(static function (IncomingReceive $receive) use (&$existingTagsByPart): void {
                    if ($receive->tag !== null) {
                        $existingTagsByPart[$receive->part_id.'|'.strtoupper(trim((string) $receive->tag))] = true;
                    }
                });
        }

        return [
            'suppliers_by_code' => $suppliersByCode,
            'suppliers_by_name' => $suppliersByName,
            'parts_by_number' => $partsByNumber,
            'substitutes' => $substitutes,
            'locations' => $locations,
            'truckings_by_code' => $truckingsByCode,
            'truckings_by_name' => $truckingsByName,
            'existing_po_nos' => $existingPoNos,
            'existing_tags' => $existingTagsByPart,
        ];
    }

    /**
     * @param  list<array{row_num: int, data: array<string, mixed>}>  $rows
     * @param  array<string, mixed>  $masters
     * @param  list<string>  $errors
     * @return array<string, array<string, mixed>>
     */
    private function validatePoRows(array $rows, array $masters, array &$errors): array
    {
        $pos = [];

        foreach ($rows as $row) {
            $r = $row['row_num'];
            $d = $row['data'];
            $prefix = "[1_PO Baris {$r}]";

            $poNoRaw = $this->strVal($d, 'po_no');
            $poNo = $poNoRaw !== null ? strtoupper($poNoRaw) : null;
            if ($poNo === null) {
                $errors[] = "{$prefix} po_no wajib diisi.";

                continue;
            }
            if (strlen($poNo) > 255) {
                $errors[] = "{$prefix} po_no maksimal 255 karakter.";
            }
            if (isset($masters['existing_po_nos'][$poNo])) {
                $errors[] = "{$prefix} po_no '{$poNo}' sudah terdaftar di sistem (duplikat ditolak).";
            }

            $supplier = $this->resolveSupplier($this->strVal($d, 'supplier_code'), $masters, $prefix, $errors);
            $poDate = $this->parseDate($d, 'po_date', $prefix, $errors);
            $expectedDate = $this->parseDate($d, 'expected_date', $prefix, $errors);
            $currency = $this->strVal($d, 'currency');
            $currency = $currency !== null ? strtoupper($currency) : null;
            if ($currency !== null && strlen($currency) > 10) {
                $errors[] = "{$prefix} currency maksimal 10 karakter.";
            }

            $status = $this->strVal($d, 'status');
            $status = $status !== null ? strtolower($status) : null;
            if ($status !== null && ! in_array($status, ['draft', 'confirmed'], true)) {
                $errors[] = "{$prefix} status PO harus 'confirmed' atau 'draft'.";
            }

            $poNotes = $this->strVal($d, 'po_notes');

            if (! isset($pos[$poNo])) {
                $pos[$poNo] = [
                    'po_no' => $poNo,
                    'supplier' => $supplier,
                    'supplier_key' => $supplier?->supplier_code ?? $this->strVal($d, 'supplier_code'),
                    'po_date' => $poDate?->toDateString(),
                    'expected_date' => $expectedDate?->toDateString(),
                    'currency' => $currency,
                    'status' => $status,
                    'notes' => $poNotes,
                    'first_row' => $r,
                    'items' => [],
                ];
            } else {
                if ($supplier && $pos[$poNo]['supplier'] && $supplier->id !== $pos[$poNo]['supplier']->id) {
                    $errors[] = "{$prefix} supplier_code untuk PO '{$poNo}' berbeda dari baris {$pos[$poNo]['first_row']}.";
                }
                $this->mergeHeaderValue($pos[$poNo], 'po_date', $poDate?->toDateString(), $prefix, $poNo, $errors);
                $this->mergeHeaderValue($pos[$poNo], 'expected_date', $expectedDate?->toDateString(), $prefix, $poNo, $errors);
                $this->mergeHeaderValue($pos[$poNo], 'currency', $currency, $prefix, $poNo, $errors);
                $this->mergeHeaderValue($pos[$poNo], 'status', $status, $prefix, $poNo, $errors);
                $this->mergeHeaderValue($pos[$poNo], 'notes', $poNotes, $prefix, $poNo, $errors);
            }

            $part = $this->resolveNonFgPart($this->strVal($d, 'part_number'), $masters, $prefix, $errors);
            $qty = $this->parsePositiveDecimal($d, 'qty', true, $prefix, $errors);
            $price = $this->parseNonNegativeDecimal($d, 'price', $prefix, $errors);

            $unitRaw = $this->strVal($d, 'unit');
            $unit = null;
            if ($unitRaw !== null) {
                if (! UomCatalog::exists($unitRaw)) {
                    $errors[] = "{$prefix} unit '{$unitRaw}' tidak terdaftar di master UOM.";
                } else {
                    $unit = UomCatalog::canonical($unitRaw);
                }
            } elseif ($part?->uom?->code) {
                $unit = UomCatalog::canonical($part->uom->code);
            } else {
                $errors[] = "{$prefix} unit wajib diisi karena part belum memiliki UOM default.";
            }

            $size = $this->strVal($d, 'size');
            if ($size !== null && strlen($size) > 100) {
                $errors[] = "{$prefix} size maksimal 100 karakter.";
            }

            if ($supplier && $part) {
                $subKey = $supplier->id.'|'.$part->id;
                if (! isset($masters['substitutes'][$subKey])) {
                    $errors[] = "{$prefix} Part '{$part->part_number}' bukan substitute aktif milik supplier '{$supplier->supplier_code}'.";
                } elseif ($size === null) {
                    $size = $masters['substitutes'][$subKey]['size'];
                }
            }

            if ($part) {
                $partKey = strtoupper($part->part_number);
                if (isset($pos[$poNo]['items'][$partKey])) {
                    $errors[] = "{$prefix} Part '{$part->part_number}' duplikat dalam PO '{$poNo}'.";
                } else {
                    $pos[$poNo]['items'][$partKey] = [
                        'row_num' => $r,
                        'part' => $part,
                        'size' => $size,
                        'qty' => $qty,
                        'unit' => $unit,
                        'price' => $price,
                        'notes' => $this->strVal($d, 'item_notes'),
                    ];
                }
            }
        }

        foreach ($pos as $poNo => &$po) {
            $po['po_date'] = $po['po_date'] ?? now()->toDateString();
            $po['status'] = $po['status'] ?? 'confirmed';

            if ($po['currency'] === null && $po['supplier']) {
                $po['currency'] = $po['supplier']->source === Supplier::SOURCE_IMPORT ? 'USD' : 'IDR';
            }

            if ($po['expected_date'] !== null && $po['expected_date'] < $po['po_date']) {
                $errors[] = "[1_PO Baris {$po['first_row']}] expected_date ({$po['expected_date']}) untuk PO '{$poNo}' harus >= po_date ({$po['po_date']}).";
            }
        }
        unset($po);

        return $pos;
    }

    /**
     * @param  list<array{row_num: int, data: array<string, mixed>}>  $rows
     * @param  array<string, array<string, mixed>>  $pos
     * @param  array<string, mixed>  $masters
     * @param  list<string>  $errors
     * @return array<string, array<string, mixed>>
     */
    private function validateArrivalRows(array $rows, array $pos, array $masters, array &$errors): array
    {
        $arrivals = [];
        $poItemArrivedQty = [];

        foreach ($rows as $row) {
            $r = $row['row_num'];
            $d = $row['data'];
            $prefix = "[2_Arrival Baris {$r}]";

            $refRaw = $this->strVal($d, 'arrival_ref');
            $ref = $refRaw !== null ? strtoupper($refRaw) : null;
            if ($ref === null) {
                $errors[] = "{$prefix} arrival_ref wajib diisi.";

                continue;
            }

            $poNoRaw = $this->strVal($d, 'po_no');
            $poNo = $poNoRaw !== null ? strtoupper($poNoRaw) : null;
            if ($poNo === null) {
                $errors[] = "{$prefix} po_no wajib diisi.";

                continue;
            }

            $po = $pos[$poNo] ?? null;
            if ($po === null) {
                $errors[] = "{$prefix} po_no '{$poNo}' tidak ditemukan di sheet 1_PO.";

                continue;
            }
            if (($po['status'] ?? 'confirmed') !== 'confirmed') {
                $errors[] = "{$prefix} PO '{$poNo}' berstatus 'draft'. Ubah ke 'confirmed' agar dapat dibuatkan arrival.";
            }

            $supplier = $po['supplier'] ?? null;
            $isLocal = $supplier?->source === Supplier::SOURCE_LOCAL;

            $trucking = $this->resolveTrucking($this->strVal($d, 'trucking_code'), $masters, $prefix, $errors);
            $vessel = $this->strVal($d, 'vessel');
            $containersRaw = $this->strVal($d, 'containers');
            $containers = $containersRaw !== null ? $this->parseContainers($containersRaw, $prefix, $errors) : [];

            if ($isLocal && ($vessel !== null || $containersRaw !== null)) {
                $errors[] = "{$prefix} Supplier lokal ('{$supplier->supplier_code}') tidak boleh memiliki vessel atau containers.";
            }

            $headerData = [
                'invoice_no' => $this->strVal($d, 'invoice_no'),
                'invoice_date' => $this->parseDate($d, 'invoice_date', $prefix, $errors)?->toDateString(),
                'delivery_note_no' => $this->strVal($d, 'delivery_note_no'),
                'vessel' => $vessel,
                'etd' => $this->parseDate($d, 'etd', $prefix, $errors)?->toDateString(),
                'eta' => $this->parseDate($d, 'eta', $prefix, $errors)?->toDateString(),
                'eta_gci' => $this->parseDate($d, 'eta_gci', $prefix, $errors)?->toDateString(),
                'bill_of_lading' => $this->strVal($d, 'bill_of_lading'),
                'pen_no' => $this->strVal($d, 'pen_no'),
                'pen_date' => $this->parseDate($d, 'pen_date', $prefix, $errors)?->toDateString(),
                'aju_no' => $this->strVal($d, 'aju_no'),
                'aju_date' => $this->parseDate($d, 'aju_date', $prefix, $errors)?->toDateString(),
                'trucking_company_id' => $trucking?->id,
                'containers_raw' => $containersRaw,
                'price_term' => $this->strVal($d, 'price_term'),
                'hs_code' => $this->strVal($d, 'hs_code'),
                'port_of_loading' => $this->strVal($d, 'port_of_loading'),
                'country' => $this->strVal($d, 'country'),
                'notes' => $this->strVal($d, 'arrival_notes'),
            ];

            if (! isset($arrivals[$ref])) {
                $arrivals[$ref] = array_merge($headerData, [
                    'arrival_ref' => $ref,
                    'po_no' => $poNo,
                    'supplier' => $supplier,
                    'is_local' => $isLocal,
                    'currency' => $po['currency'] ?? null,
                    'containers' => $containers,
                    'first_row' => $r,
                    'items' => [],
                ]);
            } else {
                if ($arrivals[$ref]['po_no'] !== $poNo) {
                    $errors[] = "{$prefix} arrival_ref '{$ref}' tidak boleh mencampur PO berbeda ({$arrivals[$ref]['po_no']} vs {$poNo}).";
                }
                foreach ($headerData as $field => $value) {
                    $this->mergeHeaderValue($arrivals[$ref], $field, $value, $prefix, $ref, $errors);
                }
            }

            $partNoRaw = $this->strVal($d, 'part_number');
            $partKey = $partNoRaw !== null ? strtoupper($partNoRaw) : null;
            if ($partKey === null) {
                $errors[] = "{$prefix} part_number wajib diisi.";

                continue;
            }

            $poItem = $po['items'][$partKey] ?? null;
            if ($poItem === null) {
                $errors[] = "{$prefix} Part '{$partKey}' tidak ada pada PO '{$poNo}' di sheet 1_PO.";

                continue;
            }

            if (isset($arrivals[$ref]['items'][$partKey])) {
                $errors[] = "{$prefix} Part '{$partKey}' duplikat dalam arrival_ref '{$ref}'. Pecah batch/coil di sheet 3_Receive.";

                continue;
            }

            $qtyGoods = $this->parsePositiveDecimal($d, 'qty_goods', true, $prefix, $errors);
            $unitGoodsRaw = $this->strVal($d, 'unit_goods');
            $unitGoods = null;
            if ($unitGoodsRaw !== null) {
                if (! UomCatalog::exists($unitGoodsRaw)) {
                    $errors[] = "{$prefix} unit_goods '{$unitGoodsRaw}' tidak valid di master UOM.";
                } else {
                    $unitGoods = UomCatalog::canonical($unitGoodsRaw);
                }
            } else {
                $unitGoods = $poItem['unit'];
            }

            $qtyBundle = $this->parseNonNegativeDecimal($d, 'qty_bundle', $prefix, $errors);
            $unitBundle = $this->parsePackingUnit($this->strVal($d, 'unit_bundle'), 'unit_bundle', $prefix, $errors);

            $weightNett = $this->parseNonNegativeDecimal($d, 'weight_nett', $prefix, $errors);
            $unitWeightRaw = $this->strVal($d, 'unit_weight');
            $unitWeight = null;
            if ($unitWeightRaw !== null) {
                if (! UomCatalog::isWeight($unitWeightRaw)) {
                    $errors[] = "{$prefix} unit_weight '{$unitWeightRaw}' harus satuan berat (KGM, KG, GRAM, TON).";
                } else {
                    $unitWeight = UomCatalog::canonical($unitWeightRaw);
                }
            }

            if ($unitGoods !== null && UomCatalog::isWeight($unitGoods) && $weightNett === null && $qtyGoods !== null) {
                $weightNett = $qtyGoods;
                $unitWeight = $unitWeight ?? $unitGoods;
            }
            if ($weightNett !== null && $unitWeight === null) {
                $unitWeight = UomCatalog::WEIGHT;
            }

            $weightGross = $this->parseNonNegativeDecimal($d, 'weight_gross', $prefix, $errors);
            $price = $this->parseNonNegativeDecimal($d, 'price', $prefix, $errors) ?? $poItem['price'];
            $isFoc = $this->parseBooleanFlag($d, 'is_foc', $prefix, $errors);

            if ($unitGoods === 'COIL' && ($weightNett === null || $weightNett <= 0)) {
                $errors[] = "{$prefix} weight_nett wajib diisi (> 0) untuk item bersatuan COIL.";
            }

            if ($qtyGoods !== null && $unitGoods !== null && $poItem['unit'] !== null && $poItem['qty'] !== null) {
                $contribution = PurchaseOrderLimit::itemContributionForPoUnit(
                    $qtyGoods,
                    $unitGoods,
                    $weightNett,
                    $unitWeight,
                    $poItem['unit'],
                );

                if ($contribution === null) {
                    $errors[] = "{$prefix} Satuan arrival '{$unitGoods}' tidak bisa dibandingkan ke satuan PO '{$poItem['unit']}'. Isi weight_nett & unit_weight yang valid.";
                } else {
                    $poItemKey = $poNo.'|'.$partKey;
                    $poItemArrivedQty[$poItemKey] = ($poItemArrivedQty[$poItemKey] ?? 0.0) + $contribution;
                    if ($poItemArrivedQty[$poItemKey] > (float) $poItem['qty'] + 0.0001) {
                        $errors[] = "{$prefix} Total kedatangan part '{$partKey}' untuk PO '{$poNo}' ({$poItemArrivedQty[$poItemKey]} {$poItem['unit']}) melebihi qty PO ({$poItem['qty']} {$poItem['unit']}).";
                    }
                }
            }

            $subKey = $supplier ? ($supplier->id.'|'.$poItem['part']->id) : null;
            $materialGroup = $this->strVal($d, 'material_group')
                ?? ($subKey ? ($masters['substitutes'][$subKey]['material_group'] ?? null) : null);
            $size = $this->strVal($d, 'size') ?? $poItem['size'];

            $arrivals[$ref]['items'][$partKey] = [
                'row_num' => $r,
                'part' => $poItem['part'],
                'material_group' => $materialGroup,
                'size' => $size,
                'qty_goods' => $qtyGoods,
                'unit_goods' => $unitGoods,
                'qty_bundle' => $qtyBundle,
                'unit_bundle' => $unitBundle,
                'weight_nett' => $weightNett,
                'unit_weight' => $unitWeight,
                'weight_gross' => $weightGross,
                'price' => $price,
                'total_price' => $isFoc ? 0.0 : ($price !== null && $qtyGoods !== null ? round($price * $qtyGoods, 4) : 0.0),
                'is_foc' => $isFoc,
                'notes' => $this->strVal($d, 'item_notes'),
            ];
        }

        return $arrivals;
    }

    /**
     * @param  list<array{row_num: int, data: array<string, mixed>}>  $rows
     * @param  array<string, array<string, mixed>>  $arrivals
     * @param  array<string, mixed>  $masters
     * @param  list<string>  $errors
     * @return list<array<string, mixed>>
     */
    private function validateReceiveRows(array $rows, array $arrivals, array $masters, array &$errors): array
    {
        $receives = [];
        $receivedQtyByItem = [];
        $seenTags = [];

        foreach ($rows as $row) {
            $r = $row['row_num'];
            $d = $row['data'];
            $prefix = "[3_Receive Baris {$r}]";

            $refRaw = $this->strVal($d, 'arrival_ref');
            $ref = $refRaw !== null ? strtoupper($refRaw) : null;
            if ($ref === null || ! isset($arrivals[$ref])) {
                $errors[] = "{$prefix} arrival_ref '{$refRaw}' tidak ditemukan di sheet 2_Arrival.";

                continue;
            }

            $arrival = $arrivals[$ref];
            $partNoRaw = $this->strVal($d, 'part_number');
            $partKey = $partNoRaw !== null ? strtoupper($partNoRaw) : null;
            if ($partKey === null || ! isset($arrival['items'][$partKey])) {
                $errors[] = "{$prefix} part_number '{$partNoRaw}' tidak ditemukan di arrival_ref '{$ref}' pada sheet 2_Arrival.";

                continue;
            }

            $arrivalItem = $arrival['items'][$partKey];
            $part = $arrivalItem['part'];

            $qty = $this->parsePositiveDecimal($d, 'qty', true, $prefix, $errors);
            $qtyUnitRaw = $this->strVal($d, 'qty_unit');
            $qtyUnit = null;
            if ($qtyUnitRaw !== null) {
                if (! UomCatalog::exists($qtyUnitRaw)) {
                    $errors[] = "{$prefix} qty_unit '{$qtyUnitRaw}' tidak valid di master UOM.";
                } else {
                    $qtyUnit = UomCatalog::canonical($qtyUnitRaw);
                }
            } else {
                $qtyUnit = $arrivalItem['unit_goods'];
            }

            if ($qtyUnit !== null && $arrivalItem['unit_goods'] !== null && ! UomCatalog::areEquivalent($qtyUnit, $arrivalItem['unit_goods'])) {
                $errors[] = "{$prefix} qty_unit '{$qtyUnit}' tidak sesuai unit_goods arrival '{$arrivalItem['unit_goods']}'.";
            }

            $itemKey = $ref.'|'.$partKey;
            if ($qty !== null) {
                $receivedQtyByItem[$itemKey] = ($receivedQtyByItem[$itemKey] ?? 0.0) + $qty;
                if ($arrivalItem['qty_goods'] !== null && $receivedQtyByItem[$itemKey] > (float) $arrivalItem['qty_goods'] + 0.0001) {
                    $errors[] = "{$prefix} Akumulasi qty receive untuk ({$ref}, {$partKey}) = {$receivedQtyByItem[$itemKey]} melebihi qty_goods arrival ({$arrivalItem['qty_goods']}).";
                }
            }

            $netWeight = $this->parseNonNegativeDecimal($d, 'net_weight', $prefix, $errors);
            if ($netWeight === null && $qtyUnit !== null && UomCatalog::isWeight($qtyUnit) && $qty !== null) {
                $netWeight = $this->convertWeightToKgm($qty, $qtyUnit);
            }

            $requiresNetWeight = ($qtyUnit !== null && UomCatalog::isWeight($qtyUnit))
                || $arrivalItem['unit_goods'] === 'COIL'
                || (($arrivalItem['weight_nett'] ?? 0) > 0);

            if ($requiresNetWeight && ($netWeight === null || $netWeight <= 0)) {
                $errors[] = "{$prefix} net_weight wajib diisi (> 0) untuk item berbasis berat/COIL.";
            }

            $grossWeight = $this->parseNonNegativeDecimal($d, 'gross_weight', $prefix, $errors);
            $bundleCount = $this->parseNonNegativeDecimal($d, 'bundle_count', $prefix, $errors);
            $bundleQty = $this->parseNonNegativeDecimal($d, 'bundle_qty', $prefix, $errors);
            $bundleUnit = $this->parsePackingUnit($this->strVal($d, 'bundle_unit'), 'bundle_unit', $prefix, $errors);

            $tagRaw = $this->strVal($d, 'tag');
            $normalizedTag = $tagRaw !== null ? $this->receiveMaterialService->normalizeTag($tagRaw) : null;
            if ($normalizedTag !== null) {
                $tagLookupKey = $part->id.'|'.$normalizedTag;
                if (isset($masters['existing_tags'][$tagLookupKey])) {
                    $errors[] = "{$prefix} TAG '{$normalizedTag}' sudah terdaftar pada stok/penerimaan part '{$part->part_number}'.";
                }
                if (isset($seenTags[$tagLookupKey])) {
                    $errors[] = "{$prefix} TAG '{$normalizedTag}' duplikat untuk part '{$part->part_number}' (sudah dipakai di baris {$seenTags[$tagLookupKey]}).";
                } else {
                    $seenTags[$tagLookupKey] = $r;
                }
            }

            $locationCode = $this->resolveLocationCode($this->strVal($d, 'location_code'), $masters, $prefix, $errors);
            $receivedAt = $this->parseDateTime($d, 'received_at', $prefix, $errors);

            $qcStatusRaw = $this->strVal($d, 'qc_status');
            $qcStatus = 'pass';
            if ($qcStatusRaw !== null) {
                $qcNormalized = strtolower($qcStatusRaw);
                if (in_array($qcNormalized, ['pass', 'passed'], true)) {
                    $qcStatus = 'pass';
                } elseif (in_array($qcNormalized, ['reject', 'rejected'], true)) {
                    $qcStatus = 'reject';
                } else {
                    $errors[] = "{$prefix} qc_status '{$qcStatusRaw}' harus 'pass' atau 'reject'.";
                }
            }

            $receives[] = [
                'row_num' => $r,
                'arrival_ref' => $ref,
                'part_key' => $partKey,
                'part_id' => $part->id,
                'tag' => $normalizedTag,
                'qty' => $qty,
                'qty_unit' => $qtyUnit,
                'bundle_count' => $bundleCount,
                'bundle_qty' => $bundleQty ?? 0.0,
                'bundle_unit' => $bundleUnit,
                'net_weight' => $netWeight,
                'gross_weight' => $grossWeight,
                'location_code' => $locationCode,
                'received_at' => $receivedAt,
                'truck_no' => $this->strVal($d, 'truck_no'),
                'driver_name' => $this->strVal($d, 'driver_name'),
                'jo_po_number' => $this->strVal($d, 'jo_po_number'),
                'invoice_no' => $this->strVal($d, 'invoice_no') ?? $arrival['invoice_no'],
                'delivery_note_no' => $this->strVal($d, 'delivery_note_no') ?? $arrival['delivery_note_no'],
                'aju_no' => $this->strVal($d, 'aju_no'),
                'aju_date' => $this->parseDate($d, 'aju_date', $prefix, $errors)?->toDateString(),
                'qc_status' => $qcStatus,
            ];
        }

        return $receives;
    }

    /**
     * @param  array<string, array<string, mixed>>  $validatedPos
     * @param  array<string, array<string, mixed>>  $validatedArrivals
     * @param  list<array<string, mixed>>  $validatedReceives
     * @return array{
     *     po_count: int,
     *     po_items_count: int,
     *     arrival_count: int,
     *     arrival_items_count: int,
     *     containers_count: int,
     *     receive_count: int
     * }
     */
    private function persist(array $validatedPos, array $validatedArrivals, array $validatedReceives, int $userId): array
    {
        $poModels = [];
        $poItemsCount = 0;

        foreach ($validatedPos as $poNo => $poData) {
            $po = PurchaseOrder::create([
                'po_no' => $poData['po_no'],
                'supplier_id' => $poData['supplier']->id,
                'status' => $poData['status'],
                'currency' => $poData['currency'],
                'po_date' => $poData['po_date'],
                'expected_date' => $poData['expected_date'],
                'notes' => $poData['notes'],
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            foreach ($poData['items'] as $itemData) {
                PurchaseOrderItem::create([
                    'purchase_order_id' => $po->id,
                    'part_id' => $itemData['part']->id,
                    'size' => $itemData['size'],
                    'qty' => $itemData['qty'],
                    'unit' => $itemData['unit'],
                    'price' => $itemData['price'],
                    'notes' => $itemData['notes'],
                ]);
                $poItemsCount++;
            }

            $poModels[$poNo] = $po;
        }

        $receivesByItem = [];
        foreach ($validatedReceives as $rcvData) {
            $receivesByItem[$rcvData['arrival_ref'].'|'.$rcvData['part_key']][] = $rcvData;
        }

        $arrivalCount = 0;
        $arrivalItemsCount = 0;
        $containersCount = 0;
        $receiveCount = 0;
        $now = now();

        foreach ($validatedArrivals as $ref => $arvData) {
            $po = $poModels[$arvData['po_no']];
            $arrival = IncomingArrival::create([
                'arrival_no' => IncomingArrival::generateArrivalNo('ARV'),
                'purchase_order_id' => $po->id,
                'po_no' => null,
                'supplier_id' => $arvData['supplier']->id,
                'is_local' => $arvData['is_local'],
                'arrival_type' => $arvData['is_local'] ? IncomingArrival::TYPE_LOCAL : IncomingArrival::TYPE_IMPORT,
                'currency' => $arvData['currency'],
                'invoice_no' => $arvData['invoice_no'],
                'invoice_date' => $arvData['invoice_date'],
                'delivery_note_no' => $arvData['delivery_note_no'],
                'vessel' => $arvData['vessel'],
                'etd' => $arvData['etd'],
                'eta' => $arvData['eta'],
                'eta_gci' => $arvData['eta_gci'],
                'bill_of_lading' => $arvData['bill_of_lading'],
                'pen_no' => $arvData['pen_no'],
                'pen_date' => $arvData['pen_date'],
                'aju_no' => $arvData['aju_no'],
                'aju_date' => $arvData['aju_date'],
                'trucking_company_id' => $arvData['trucking_company_id'],
                'price_term' => $arvData['price_term'],
                'hs_code' => $arvData['hs_code'],
                'port_of_loading' => $arvData['port_of_loading'],
                'country' => $arvData['country'],
                'notes' => $arvData['notes'],
                'status' => 'pending',
                'iqc_status' => 'pending',
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            $arrivalCount++;

            foreach ($arvData['containers'] as $cont) {
                IncomingArrivalContainer::create([
                    'arrival_id' => $arrival->id,
                    'container_no' => $cont['container_no'],
                    'seal_code' => $cont['seal_code'],
                    'size' => $cont['size'],
                ]);
                $containersCount++;
            }

            $allItemsPassed = true;
            $latestReceiveAt = null;
            $hasAnyReceive = false;

            foreach ($arvData['items'] as $partKey => $itemData) {
                $itemReceives = $receivesByItem[$ref.'|'.$partKey] ?? [];
                $itemPassed = $itemReceives !== [];
                if (! $itemPassed) {
                    $allItemsPassed = false;
                }

                $arrivalItem = IncomingArrivalItem::create([
                    'arrival_id' => $arrival->id,
                    'part_id' => $itemData['part']->id,
                    'material_group' => $itemData['material_group'],
                    'size' => $itemData['size'],
                    'qty_goods' => $itemData['qty_goods'],
                    'unit_goods' => $itemData['unit_goods'],
                    'qty_bundle' => $itemData['qty_bundle'],
                    'unit_bundle' => $itemData['unit_bundle'],
                    'weight_nett' => $itemData['weight_nett'],
                    'unit_weight' => $itemData['unit_weight'],
                    'weight_gross' => $itemData['weight_gross'],
                    'price' => $itemData['price'],
                    'total_price' => $itemData['total_price'],
                    'is_foc' => $itemData['is_foc'],
                    'notes' => $itemData['notes'],
                    'iqc_status' => $itemPassed ? 'passed' : 'pending',
                    'iqc_passed_at' => $itemPassed ? $now : null,
                    'iqc_passed_by' => $itemPassed ? $userId : null,
                ]);
                $arrivalItemsCount++;

                foreach ($itemReceives as $rcvData) {
                    $hasAnyReceive = true;
                    $receiveAt = $rcvData['received_at']
                        ?? $this->fallbackReceiveDate($arrival)
                        ?? $now;

                    if ($latestReceiveAt === null || $receiveAt->gt($latestReceiveAt)) {
                        $latestReceiveAt = $receiveAt;
                    }

                    $arrivalAjuUpdates = [];
                    if (! empty($rcvData['aju_no'])) {
                        $arrivalAjuUpdates['aju_no'] = $rcvData['aju_no'];
                    }
                    if (! empty($rcvData['aju_date'])) {
                        $arrivalAjuUpdates['aju_date'] = $rcvData['aju_date'];
                    }
                    if ($arrivalAjuUpdates !== []) {
                        $arrival->update($arrivalAjuUpdates);
                    }

                    $receive = IncomingReceive::create([
                        'arrival_item_id' => $arrivalItem->id,
                        'part_id' => $rcvData['part_id'],
                        'tag' => $rcvData['tag'],
                        'qty' => $rcvData['qty'],
                        'qty_unit' => $rcvData['qty_unit'],
                        'bundle_count' => $rcvData['bundle_count'],
                        'bundle_qty' => $rcvData['bundle_qty'],
                        'bundle_unit' => $rcvData['bundle_unit'],
                        'weight' => $rcvData['net_weight'],
                        'net_weight' => $rcvData['net_weight'],
                        'gross_weight' => $rcvData['gross_weight'],
                        'location_code' => $rcvData['location_code'],
                        'qc_status' => $rcvData['qc_status'],
                        'qc_audited_at' => $now,
                        'qc_audited_by' => $userId,
                        'invoice_no' => $rcvData['invoice_no'],
                        'delivery_note_no' => $rcvData['delivery_note_no'],
                        'truck_no' => $rcvData['truck_no'],
                        'driver_name' => $rcvData['driver_name'],
                        'jo_po_number' => $rcvData['jo_po_number'],
                        'ata_date' => $receiveAt,
                    ]);

                    $resolvedTag = $this->receiveMaterialService->resolveReceiveTag($rcvData['tag'], (int) $receive->id, $receiveAt);
                    if ($resolvedTag !== null && $receive->tag !== $resolvedTag) {
                        $receive->update(['tag' => $resolvedTag]);
                        $receive->tag = $resolvedTag;
                    }

                    if ($rcvData['qc_status'] === 'pass') {
                        $this->receiveMaterialService->postStock($receive);
                    }

                    $receiveCount++;
                }
            }

            $arrival->load('items.receives');
            $arrivalUpdates = [];

            if ($allItemsPassed && $arrival->items->isNotEmpty()) {
                $arrivalUpdates['iqc_status'] = 'passed';
                $arrivalUpdates['iqc_passed_at'] = $now;
                $arrivalUpdates['iqc_passed_by'] = $userId;
            }

            if ($hasAnyReceive && ! $this->receiveMaterialService->hasPendingReceives($arrival)) {
                $txDate = ($latestReceiveAt ?? $now)->toDateString();
                $arrivalUpdates['status'] = 'completed';
                $arrivalUpdates['transaction_no'] = IncomingArrival::generateTransactionNo($txDate);
            }

            if ($arrivalUpdates !== []) {
                $arrival->update($arrivalUpdates);
            }
        }

        return [
            'po_count' => count($poModels),
            'po_items_count' => $poItemsCount,
            'arrival_count' => $arrivalCount,
            'arrival_items_count' => $arrivalItemsCount,
            'containers_count' => $containersCount,
            'receive_count' => $receiveCount,
        ];
    }

    /**
     * @param  list<string>  $errors
     */
    private function fail(array $errors): never
    {
        $messages = [
            'file' => __('Ditemukan :count kesalahan pada file Excel.', ['count' => count($errors)]),
        ];
        foreach (array_values($errors) as $idx => $error) {
            $messages["rows.{$idx}"] = $error;
        }

        throw ValidationException::withMessages($messages);
    }

    private function fallbackReceiveDate(IncomingArrival $arrival): ?CarbonInterface
    {
        if ($arrival->eta_gci) {
            return $arrival->eta_gci->copy()->startOfDay();
        }
        if ($arrival->eta) {
            return $arrival->eta->copy()->startOfDay();
        }
        if ($arrival->invoice_date) {
            return $arrival->invoice_date->copy()->startOfDay();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  list<string>  $errors
     */
    private function mergeHeaderValue(array &$group, string $field, mixed $value, string $prefix, string $groupKey, array &$errors): void
    {
        if ($value === null) {
            return;
        }
        if (($group[$field] ?? null) === null) {
            $group[$field] = $value;

            return;
        }
        if ($group[$field] !== $value) {
            $errors[] = "{$prefix} Kolom '{$field}' pada '{$groupKey}' berbeda dari baris sebelumnya (baris {$group['first_row']}).";
        }
    }

    /**
     * @param  array<string, mixed>  $masters
     * @param  list<string>  $errors
     */
    private function resolveSupplier(?string $value, array $masters, string $prefix, array &$errors): ?Supplier
    {
        if ($value === null) {
            $errors[] = "{$prefix} supplier_code wajib diisi.";

            return null;
        }

        $key = strtoupper($value);
        $supplier = $masters['suppliers_by_code'][$key] ?? $masters['suppliers_by_name'][$key] ?? null;

        if (! $supplier) {
            $errors[] = "{$prefix} Supplier '{$value}' tidak ditemukan di master supplier.";

            return null;
        }
        if (! $supplier->is_active) {
            $errors[] = "{$prefix} Supplier '{$supplier->supplier_code}' sedang tidak aktif.";

            return null;
        }

        return $supplier;
    }

    /**
     * @param  array<string, mixed>  $masters
     * @param  list<string>  $errors
     */
    private function resolveNonFgPart(?string $value, array $masters, string $prefix, array &$errors): ?Part
    {
        if ($value === null) {
            $errors[] = "{$prefix} part_number wajib diisi.";

            return null;
        }

        $part = $masters['parts_by_number'][strtoupper($value)] ?? null;
        if (! $part) {
            $errors[] = "{$prefix} Part '{$value}' tidak ditemukan di master part.";

            return null;
        }
        if (! $part->is_active) {
            $errors[] = "{$prefix} Part '{$part->part_number}' sedang tidak aktif.";

            return null;
        }
        if (strtolower((string) ($part->partType?->code ?? '')) === 'fg') {
            $errors[] = "{$prefix} Part '{$part->part_number}' bertipe FG dan tidak diizinkan untuk PO incoming.";

            return null;
        }

        return $part;
    }

    /**
     * @param  array<string, mixed>  $masters
     * @param  list<string>  $errors
     */
    private function resolveTrucking(?string $value, array $masters, string $prefix, array &$errors): ?TruckingCompany
    {
        if ($value === null) {
            return null;
        }

        $key = strtoupper($value);
        $trucking = $masters['truckings_by_code'][$key] ?? $masters['truckings_by_name'][$key] ?? null;
        if (! $trucking) {
            $errors[] = "{$prefix} trucking_code '{$value}' tidak ditemukan di master trucking company.";

            return null;
        }
        if (! $trucking->is_active) {
            $errors[] = "{$prefix} Trucking '{$trucking->company_code}' sedang tidak aktif.";

            return null;
        }

        return $trucking;
    }

    /**
     * @param  array<string, mixed>  $masters
     * @param  list<string>  $errors
     */
    private function resolveLocationCode(?string $value, array $masters, string $prefix, array &$errors): ?string
    {
        if ($value === null) {
            return null;
        }

        $location = $masters['locations'][strtoupper($value)] ?? null;
        if (! $location) {
            $errors[] = "{$prefix} location_code '{$value}' tidak ditemukan di master lokasi.";

            return null;
        }
        if (! $location->is_active) {
            $errors[] = "{$prefix} Lokasi '{$location->code}' sedang tidak aktif.";

            return null;
        }
        if ($location->type === Location::TYPE_DELIVERY_PREP) {
            $errors[] = "{$prefix} Lokasi '{$location->code}' adalah area delivery prep dan tidak dipakai untuk receive.";

            return null;
        }

        return $location->code;
    }

    /**
     * @param  list<string>  $errors
     * @return list<array{container_no: string, seal_code: ?string, size: ?string}>
     */
    private function parseContainers(string $raw, string $prefix, array &$errors): array
    {
        $segments = preg_split('/[;\r\n,]+/', $raw) ?: [];
        $parsed = [];
        $seen = [];

        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            $parts = array_map('trim', explode('|', $segment));
            $containerNo = strtoupper($parts[0] ?? '');
            if ($containerNo === '') {
                $errors[] = "{$prefix} Format container '{$segment}' tidak valid (nomor container kosong).";

                continue;
            }
            if (isset($seen[$containerNo])) {
                $errors[] = "{$prefix} Nomor container '{$containerNo}' duplikat pada baris yang sama.";

                continue;
            }
            $seen[$containerNo] = true;

            $parsed[] = [
                'container_no' => $containerNo,
                'seal_code' => self::cleanString($parts[1] ?? null),
                'size' => self::cleanString($parts[2] ?? null),
            ];
        }

        return $parsed;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $errors
     */
    private function parsePositiveDecimal(array $data, string $field, bool $required, string $prefix, array &$errors): ?float
    {
        $raw = $this->strVal($data, $field);
        if ($raw === null) {
            if ($required) {
                $errors[] = "{$prefix} {$field} wajib diisi.";
            }

            return null;
        }

        if (! is_numeric($raw)) {
            $errors[] = "{$prefix} {$field} '{$raw}' harus berupa angka.";

            return null;
        }

        $num = (float) $raw;
        if ($num <= 0) {
            $errors[] = "{$prefix} {$field} harus lebih besar dari 0.";

            return null;
        }

        return round($num, 4);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $errors
     */
    private function parseNonNegativeDecimal(array $data, string $field, string $prefix, array &$errors): ?float
    {
        $raw = $this->strVal($data, $field);
        if ($raw === null) {
            return null;
        }

        if (! is_numeric($raw)) {
            $errors[] = "{$prefix} {$field} '{$raw}' harus berupa angka.";

            return null;
        }

        $num = (float) $raw;
        if ($num < 0) {
            $errors[] = "{$prefix} {$field} tidak boleh bernilai negatif.";

            return null;
        }

        return round($num, 4);
    }

    /**
     * @param  list<string>  $errors
     */
    private function parsePackingUnit(?string $raw, string $field, string $prefix, array &$errors): ?string
    {
        if ($raw === null) {
            return null;
        }

        $upper = strtoupper($raw);
        if (! in_array($upper, UomCatalog::PACKING_UNITS, true) && ! UomCatalog::exists($upper)) {
            $errors[] = "{$prefix} {$field} '{$raw}' tidak valid. Pilihan: ".implode(', ', UomCatalog::PACKING_UNITS).'.';

            return null;
        }

        return UomCatalog::canonical($upper);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $errors
     */
    private function parseBooleanFlag(array $data, string $field, string $prefix, array &$errors): bool
    {
        $raw = $this->strVal($data, $field);
        if ($raw === null) {
            return false;
        }

        $val = strtoupper($raw);
        if (in_array($val, ['1', 'YES', 'Y', 'TRUE', 'YA'], true)) {
            return true;
        }
        if (in_array($val, ['0', 'NO', 'N', 'FALSE', 'TIDAK'], true)) {
            return false;
        }

        $errors[] = "{$prefix} {$field} '{$raw}' harus YES atau NO.";

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $errors
     */
    private function parseDate(array $data, string $field, string $prefix, array &$errors): ?Carbon
    {
        return $this->parseDateInternal($data, $field, $prefix, $errors);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $errors
     */
    private function parseDateTime(array $data, string $field, string $prefix, array &$errors): ?Carbon
    {
        return $this->parseDateInternal($data, $field, $prefix, $errors);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $errors
     */
    private function parseDateInternal(array $data, string $field, string $prefix, array &$errors): ?Carbon
    {
        $cell = $data[$field] ?? null;
        if (! is_array($cell) || $cell['raw'] === null) {
            return null;
        }

        $raw = $cell['raw'];
        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }

        if ($cell['is_excel_date'] || (is_numeric($raw) && (float) $raw >= 20000 && (float) $raw <= 80000)) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $raw));
            } catch (Throwable) {
                $errors[] = "{$prefix} Format tanggal kolom {$field} tidak valid.";

                return null;
            }
        }

        try {
            return Carbon::parse($str);
        } catch (Throwable) {
            $errors[] = "{$prefix} Tanggal '{$str}' pada kolom {$field} tidak valid (gunakan YYYY-MM-DD).";

            return null;
        }
    }

    private function convertWeightToKgm(float $qty, string $unit): float
    {
        return match (strtoupper($unit)) {
            'GRAM', 'G', 'GR' => round($qty / 1000, 4),
            'TON', 'MT' => round($qty * 1000, 4),
            default => round($qty, 4),
        };
    }

    /** @param array<string, mixed> $data */
    private function strVal(array $data, string $field): ?string
    {
        $cell = $data[$field] ?? null;
        if (! is_array($cell) || $cell['raw'] === null) {
            return null;
        }

        return self::cleanString((string) $cell['raw']);
    }

    private static function cleanString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
