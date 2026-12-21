<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Shared CSV template, export, and import parser/validator for customer rosters.
 */
final class CustomerCsvService
{
    public function getProductCsvPrefix(array $product): string
    {
        $code = strtolower((string)($product['code'] ?? ''));
        if ($code === 'cow') {
            return 'Cow';
        }
        if ($code === 'buffalo') {
            return 'Buffalo';
        }
        return trim((string)($product['name'] ?? $code ?: 'Product'));
    }

    /**
     * @param array<int, array<string, mixed>> $products
     * @return array<int, string>
     */
    public function buildProductCsvHeaders(array $products): array
    {
        $headers = [];
        foreach ($products as $p) {
            $prefix = $this->getProductCsvPrefix($p);
            $unit = trim((string)($p['unit'] ?? 'L'));
            $headers[] = $unit !== '' ? "{$prefix} Qty ({$unit})" : "{$prefix} Qty";
            $headers[] = "{$prefix} Rate";
            $headers[] = "{$prefix} Shift";
        }
        return $headers;
    }

    public function normalizeShift(string $rawShift): string
    {
        $clean = strtolower(trim($rawShift));
        if (in_array($clean, ['morning', 'm', 'am'], true)) {
            return 'morning';
        }
        if (in_array($clean, ['evening', 'e', 'pm'], true)) {
            return 'evening';
        }
        return 'both';
    }

    /**
     * @param array<int, string|null> $header
     * @param array<int, array<string, mixed>> $products
     * @return array<string, mixed>
     */
    public function mapHeaderColumns(array $header, array $products): array
    {
        $colMap = ['products' => []];
        $productMatchers = [];

        foreach ($products as $p) {
            $pId = (int)($p['id'] ?? 0);
            if ($pId <= 0) {
                continue;
            }
            $codeNorm = preg_replace('/[^a-z0-9]/', '', strtolower((string)($p['code'] ?? '')));
            $nameNorm = preg_replace('/[^a-z0-9]/', '', strtolower((string)($p['name'] ?? '')));
            $unitNorm = preg_replace('/[^a-z0-9]/', '', strtolower((string)($p['unit'] ?? '')));

            $prefixes = array_values(array_unique(array_filter([$codeNorm, $nameNorm])));
            $productMatchers[$pId] = ['qty' => [], 'rate' => [], 'shift' => []];

            foreach ($prefixes as $prefix) {
                $productMatchers[$pId]['qty'][] = "{$prefix}qty";
                $productMatchers[$pId]['qty'][] = "{$prefix}milkqty";
                $productMatchers[$pId]['qty'][] = "{$prefix}quantity";
                $productMatchers[$pId]['qty'][] = "{$prefix}dailyqty";
                $productMatchers[$pId]['qty'][] = "{$prefix}dailyquantity";
                if ($unitNorm !== '') {
                    $productMatchers[$pId]['qty'][] = "{$prefix}qty{$unitNorm}";
                    $productMatchers[$pId]['qty'][] = "{$prefix}milkqty{$unitNorm}";
                    $productMatchers[$pId]['qty'][] = "{$prefix}quantity{$unitNorm}";
                }
                $productMatchers[$pId]['rate'][] = "{$prefix}rate";
                $productMatchers[$pId]['rate'][] = "{$prefix}rateperunit";
                $productMatchers[$pId]['rate'][] = "{$prefix}customrate";
                $productMatchers[$pId]['shift'][] = "{$prefix}shift";
                $productMatchers[$pId]['shift'][] = "{$prefix}deliveryshift";
            }
        }

        foreach ($header as $idx => $rawCol) {
            $clean = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string)$rawCol)));
            if ($clean === '') {
                continue;
            }
            if (in_array($clean, ['name', 'customername', 'fullname'], true)) {
                $colMap['name'] = $idx;
            } elseif (in_array($clean, ['phone', 'mobile', 'phonenumber', 'whatsapp', 'whatsappnumber'], true)) {
                $colMap['phone'] = $idx;
            } elseif (in_array($clean, ['address', 'deliveryaddress', 'flatno'], true)) {
                $colMap['address'] = $idx;
            } elseif (in_array($clean, ['route', 'routename', 'deliveryroute', 'zone'], true)) {
                $colMap['route'] = $idx;
            } elseif (in_array($clean, ['status'], true)) {
                $colMap['status'] = $idx;
            } elseif (in_array($clean, ['pendingbalance', 'openingbalance', 'previousdue', 'pendingbill', 'pendingamount', 'due', 'balance'], true)) {
                $colMap['opening_balance'] = $idx;
            } elseif (in_array($clean, ['pendingbalancenote', 'openingbalancenote', 'balancenote', 'duenote'], true)) {
                $colMap['opening_balance_note'] = $idx;
            } else {
                foreach ($productMatchers as $pId => $groups) {
                    if (in_array($clean, $groups['qty'], true)) {
                        $colMap['products'][$pId]['qty'] = $idx;
                        break;
                    }
                    if (in_array($clean, $groups['rate'], true)) {
                        $colMap['products'][$pId]['rate'] = $idx;
                        break;
                    }
                    if (in_array($clean, $groups['shift'], true)) {
                        $colMap['products'][$pId]['shift'] = $idx;
                        break;
                    }
                }
            }
        }

        return $colMap;
    }

    /**
     * @param array<int, array<string, mixed>> $products
     * @return array{headers: array<int, string>, csv: string}
     */
    public function buildSampleCsv(array $products, bool $withBom = true): array
    {
        $headers = array_merge(
            ['Name', 'Phone', 'Address', 'Route'],
            $this->buildProductCsvHeaders($products),
            ['Pending Balance', 'Pending Balance Note', 'Status']
        );

        $sampleDefinitions = [
            ['Aarav Sharma', '9822011111', 'Flat 101, Gokul Heights', 'Green Valley Route', [0 => ['2.00', '65.00', 'morning']], '0.00', ''],
            ['Priya Verma', '9822022222', 'B-204, Sunrise Residency', 'Green Valley Route', [1 => ['1.50', '75.00', 'evening']], '450.00', 'Half bill pending from last month'],
            ['Rajesh Gupta', '9822033333', 'House #14, Civil Lines', 'North City Route', [0 => ['1.00', '65.00', 'both'], 1 => ['2.00', '75.00', 'morning']], '', ''],
        ];

        $rows = [$headers];
        foreach ($sampleDefinitions as [$name, $phone, $address, $route, $prodSamples, $pendingBal, $pendingNote]) {
            $row = [$name, $phone, $address, $route];
            foreach ($products as $pIdx => $p) {
                if (isset($prodSamples[$pIdx])) {
                    $row[] = $prodSamples[$pIdx][0];
                    $row[] = $prodSamples[$pIdx][1];
                    $row[] = $prodSamples[$pIdx][2];
                } elseif ($pIdx === 0 && count($products) === 1) {
                    $row[] = '1.00';
                    $row[] = number_format((float)($p['default_rate'] ?? 60), 2, '.', '');
                    $row[] = 'both';
                } else {
                    $row[] = '';
                    $row[] = '';
                    $row[] = '';
                }
            }
            $row[] = $pendingBal;
            $row[] = $pendingNote;
            $row[] = 'active';
            $rows[] = $row;
        }

        return [
            'headers' => $headers,
            'csv' => $this->encodeRowsToCsv($rows, $withBom),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $customers
     * @param array<int, array<string, mixed>> $products
     * @return array{headers: array<int, string>, csv: string}
     */
    public function buildExportCsv(array $customers, array $products, bool $withBom = true): array
    {
        $headers = array_merge(
            ['ID', 'Name', 'Phone', 'Address', 'Route'],
            $this->buildProductCsvHeaders($products),
            ['Pending Balance', 'Pending Balance Note', 'Status', 'Created Date']
        );

        $rows = [$headers];
        foreach ($customers as $c) {
            $subsByPid = [];
            $subsByCode = [];
            foreach ($c['subscriptions'] ?? [] as $s) {
                $subsByPid[(int)($s['product_id'] ?? 0)] = $s;
                if (!empty($s['product_code'])) {
                    $subsByCode[(string)$s['product_code']] = $s;
                }
            }

            $row = [
                (string)$c['id'],
                (string)$c['name'],
                (string)$c['phone'],
                (string)($c['address'] ?? ''),
                (string)($c['route_name'] ?? 'Main Route'),
            ];

            foreach ($products as $p) {
                $pId = (int)($p['id'] ?? 0);
                $pCode = (string)($p['code'] ?? '');
                $sub = $subsByPid[$pId] ?? ($pCode !== '' ? ($subsByCode[$pCode] ?? null) : null);

                if ($sub) {
                    $row[] = number_format((float)$sub['default_quantity'], 2, '.', '');
                    $row[] = number_format((float)($sub['effective_rate'] ?? $sub['custom_rate'] ?? $p['default_rate'] ?? 0), 2, '.', '');
                    $row[] = (string)($sub['shift'] ?? 'both');
                } else {
                    $row[] = '';
                    $row[] = '';
                    $row[] = '';
                }
            }

            $row[] = number_format(max(0.0, (float)($c['opening_balance'] ?? 0.0)), 2, '.', '');
            $row[] = (string)($c['opening_balance_note'] ?? '');
            $row[] = (string)$c['status'];
            $row[] = substr((string)($c['created_at'] ?? ''), 0, 10);
            $rows[] = $row;
        }

        return [
            'headers' => $headers,
            'csv' => $this->encodeRowsToCsv($rows, $withBom),
        ];
    }

    /**
     * Parse CSV text and simulate create/update operations and required active slots.
     *
     * @param array<int, array<string, mixed>> $products
     * @param array<int, array<string, mixed>> $existingCustomers
     * @return array{
     *   operations: array<int, array<string, mixed>>,
     *   skipped: int,
     *   skip_reasons: array<int, string>,
     *   new_active_slots_needed: int,
     *   existing_by_phone: array<string, array<string, mixed>>,
     *   error: ?string
     * }
     */
    public function parseImportCsv(
        string $csvContent,
        array $products,
        array $existingCustomers,
        bool $updateExisting
    ): array {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csvContent);
        rewind($stream);

        $bomCheck = fread($stream, 3);
        if ($bomCheck !== "\xEF\xBB\xBF") {
            rewind($stream);
        }

        $header = fgetcsv($stream, null, ',', '"', "\\");
        if (!$header || empty($header)) {
            fclose($stream);
            return [
                'operations' => [],
                'skipped' => 0,
                'skip_reasons' => [],
                'new_active_slots_needed' => 0,
                'existing_by_phone' => [],
                'error' => 'Uploaded CSV file is empty.',
            ];
        }

        $colMap = $this->mapHeaderColumns($header, $products);
        if (!isset($colMap['name'], $colMap['phone'])) {
            fclose($stream);
            return [
                'operations' => [],
                'skipped' => 0,
                'skip_reasons' => [],
                'new_active_slots_needed' => 0,
                'existing_by_phone' => [],
                'error' => 'CSV header must include Name and Phone columns. Please download the Sample CSV template.',
            ];
        }

        $existingByPhone = [];
        $simulatedPhones = [];
        foreach ($existingCustomers as $ec) {
            $normPhone = preg_replace('/[^0-9]/', '', (string)($ec['phone'] ?? ''));
            $rawPhone = trim((string)($ec['phone'] ?? ''));
            $simEntry = [
                'id' => (int)($ec['id'] ?? 0),
                'status' => strtolower((string)($ec['status'] ?? 'active')),
            ];
            if ($normPhone !== '') {
                $existingByPhone[$normPhone] = $ec;
                $simulatedPhones[$normPhone] = $simEntry;
            }
            if ($rawPhone !== '' && !isset($existingByPhone[$rawPhone])) {
                $existingByPhone[$rawPhone] = $ec;
                $simulatedPhones[$rawPhone] = $simEntry;
            }
        }

        $getCell = static fn(array $row, ?int $idx): string => ($idx !== null && array_key_exists($idx, $row)) ? trim((string)$row[$idx]) : '';

        $operations = [];
        $skipReasons = [];
        $skipped = 0;
        $newActiveSlotsNeeded = 0;
        $rowNum = 1;

        while (($row = fgetcsv($stream, null, ',', '"', "\\")) !== false) {
            $rowNum++;
            if (empty(array_filter($row, static fn($v) => trim((string)$v) !== ''))) {
                continue;
            }

            $name = $getCell($row, $colMap['name'] ?? null);
            $phone = preg_replace('/[^0-9]/', '', $getCell($row, $colMap['phone'] ?? null));
            if ($name === '' || $phone === '') {
                $skipped++;
                $skipReasons[] = "Row {$rowNum}: missing Name or Phone";
                continue;
            }

            $address = $getCell($row, $colMap['address'] ?? null);
            $route = $getCell($row, $colMap['route'] ?? null);
            $status = strtolower($getCell($row, $colMap['status'] ?? null)) === 'inactive' ? 'inactive' : 'active';

            $openingBalance = null;
            if (isset($colMap['opening_balance'])) {
                $balStr = $getCell($row, $colMap['opening_balance']);
                if ($balStr !== '') {
                    if (!is_numeric($balStr) || (float)$balStr < 0) {
                        $skipped++;
                        $skipReasons[] = "Row {$rowNum} ({$name}): Pending Balance must be a non-negative number";
                        continue;
                    }
                    $openingBalance = round((float)$balStr, 2);
                }
            }

            $openingBalanceNote = null;
            if (isset($colMap['opening_balance_note'])) {
                $noteStr = $getCell($row, $colMap['opening_balance_note']);
                if ($noteStr !== '') {
                    $openingBalanceNote = function_exists('mb_substr') ? mb_substr($noteStr, 0, 255) : substr($noteStr, 0, 255);
                }
            }

            $subs = [];
            foreach ($colMap['products'] as $pId => $pCols) {
                $qtyStr = $getCell($row, $pCols['qty'] ?? null);
                $qty = $qtyStr !== '' ? (float)$qtyStr : 0.0;
                if ($qty <= 0) {
                    continue;
                }
                $rateStr = $getCell($row, $pCols['rate'] ?? null);
                $rate = ($rateStr !== '' && (float)$rateStr > 0) ? round((float)$rateStr, 2) : null;
                $shift = $this->normalizeShift($getCell($row, $pCols['shift'] ?? null));

                $subs[] = [
                    'product_id' => (int)$pId,
                    'quantity' => round($qty, 2),
                    'custom_rate' => $rate,
                    'shift' => $shift,
                    'is_active' => true,
                ];
            }

            if (empty($subs)) {
                $skipped++;
                $skipReasons[] = "Row {$rowNum} ({$name}): at least one product quantity > 0 is required";
                continue;
            }

            $payload = [
                'name' => $name,
                'phone' => $phone,
                'address' => $address,
                'route_name' => $route === '' ? 'Main Route' : $route,
                'status' => $status,
                'opening_balance' => $openingBalance,
                'opening_balance_note' => $openingBalanceNote,
                'subscriptions' => $subs,
            ];

            if (isset($simulatedPhones[$phone])) {
                if (!$updateExisting) {
                    $skipped++;
                    $skipReasons[] = "Row {$rowNum} ({$name}): phone {$phone} already exists";
                    continue;
                }

                $prevStatus = $simulatedPhones[$phone]['status'];
                if ($prevStatus === 'inactive' && $status === 'active') {
                    $newActiveSlotsNeeded++;
                }
                $simulatedPhones[$phone]['status'] = $status;

                $operations[] = [
                    'action' => 'update',
                    'phone' => $phone,
                    'payload' => $payload,
                ];
            } else {
                if ($status === 'active') {
                    $newActiveSlotsNeeded++;
                }
                $simulatedPhones[$phone] = [
                    'id' => 0,
                    'status' => $status,
                ];

                $operations[] = [
                    'action' => 'create',
                    'phone' => $phone,
                    'payload' => $payload,
                ];
            }
        }

        fclose($stream);

        return [
            'operations' => $operations,
            'skipped' => $skipped,
            'skip_reasons' => $skipReasons,
            'new_active_slots_needed' => $newActiveSlotsNeeded,
            'existing_by_phone' => $existingByPhone,
            'error' => null,
        ];
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private function encodeRowsToCsv(array $rows, bool $withBom): string
    {
        $out = fopen('php://temp', 'r+');
        if ($withBom) {
            fwrite($out, "\xEF\xBB\xBF");
        }
        foreach ($rows as $row) {
            fputcsv($out, $row, ',', '"', "\\");
        }
        rewind($out);
        $csv = stream_get_contents($out) ?: '';
        fclose($out);
        return $csv;
    }
}
